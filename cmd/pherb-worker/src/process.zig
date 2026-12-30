//! Runs one stage command to its end.
//!
//! `run` blocks the calling thread in a single kqueue wait for the command's exit, its error
//! output, its deadline and the signals that stop the worker. It must not run on an event loop
//! thread. At most one call may be active, because it owns SIGTERM and SIGINT while it runs.

const std = @import("std");
const posix = std.posix;
const c = std.c;
const assert = std.debug.assert;

/// How much is kept of the beginning and of the end of the error output. Some commands report why
/// they failed before printing their help, others report it last.
pub const excerpt_part_len_max = 1024;
const terminate_grace_ms = 10_000;
const read_len_max = 64 * 1024;

const timer_deadline = 1;
const timer_grace = 2;
const stop_signals = [_]u8{ posix.SIG.TERM, posix.SIG.INT };

pub const Outcome = union(enum) {
    exited: u8,
    signaled: u32,
    /// Stopped because the time limit passed.
    timed_out,
    /// Stopped because the worker itself was asked to stop.
    interrupted,
};

pub const Result = struct {
    outcome: Outcome,
    stderr: Excerpt,
};

/// The first and the last bytes of a stream. Print it with `{f}`.
pub const Excerpt = struct {
    head: [excerpt_part_len_max]u8 = undefined,
    head_len: usize = 0,
    /// The last bytes that did not fit in `head`.
    tail: [excerpt_part_len_max]u8 = undefined,
    tail_len: usize = 0,
    /// Bytes between `head` and `tail` that were dropped.
    omitted: u64 = 0,

    pub fn append(self: *Excerpt, bytes: []const u8) void {
        const first = bytes[0..@min(bytes.len, self.head.len - self.head_len)];
        @memcpy(self.head[self.head_len..][0..first.len], first);
        self.head_len += first.len;
        const rest = bytes[first.len..];
        if (rest.len == 0) return;

        assert(self.head_len == self.head.len);
        const new = rest[rest.len -| self.tail.len..];
        const kept = @min(self.tail_len, self.tail.len - new.len);
        self.omitted += (rest.len - new.len) + (self.tail_len - kept);
        const old = self.tail[self.tail_len - kept .. self.tail_len];
        std.mem.copyForwards(u8, self.tail[0..kept], old);
        @memcpy(self.tail[kept..][0..new.len], new);
        self.tail_len = kept + new.len;
        assert(self.tail_len <= self.tail.len);
    }

    pub fn format(self: *const Excerpt, writer: *std.Io.Writer) std.Io.Writer.Error!void {
        const whitespace = &std.ascii.whitespace;
        const head = self.head[0..self.head_len];
        const tail = self.tail[0..self.tail_len];
        if (self.omitted > 0) {
            return writer.print("{s}\n[... {d} bytes omitted ...]\n{s}", .{
                std.mem.trim(u8, head, whitespace),
                self.omitted,
                std.mem.trim(u8, tail, whitespace),
            });
        }
        var joined: [2 * excerpt_part_len_max]u8 = undefined;
        @memcpy(joined[0..head.len], head);
        @memcpy(joined[head.len..][0..tail.len], tail);
        const text = joined[0 .. head.len + tail.len];
        try writer.writeAll(std.mem.trim(u8, text, whitespace));
    }
};

/// Run `argv` in its own process group and wait for it. A `time_limit_ms` of zero means no limit.
pub fn run(
    allocator: std.mem.Allocator,
    argv: []const []const u8,
    time_limit_ms: u64,
) !Result {
    assert(argv.len > 0);
    const kq = try posix.kqueue();
    defer posix.close(kq);

    var child: std.process.Child = .init(argv, allocator);
    child.stdin_behavior = .Ignore;
    child.stdout_behavior = .Ignore;
    child.stderr_behavior = .Pipe;
    child.pgid = 0;
    try child.spawn();
    const stderr_fd = child.stderr.?.handle;
    defer posix.close(stderr_fd);
    child.waitForSpawn() catch |err| {
        _ = posix.waitpid(child.id, 0);
        return err;
    };

    var supervisor: Supervisor = .{ .kq = kq, .pid = child.id, .stderr_fd = stderr_fd };
    errdefer {
        supervisor.signalGroup(posix.SIG.KILL);
        _ = posix.waitpid(child.id, 0);
    }
    return supervisor.wait(time_limit_ms);
}

const Supervisor = struct {
    kq: posix.fd_t,
    pid: posix.pid_t,
    stderr_fd: posix.fd_t,
    stderr: Excerpt = .{},
    stopped_by: ?Outcome = null,
    /// Changes handed to the kernel with the next wait.
    changes: [4]posix.Kevent = undefined,
    changes_len: usize = 0,

    fn wait(self: *Supervisor, time_limit_ms: u64) !Result {
        const flags = try posix.fcntl(self.stderr_fd, posix.F.GETFL, 0);
        const nonblock: u32 = @bitCast(posix.O{ .NONBLOCK = true });
        _ = try posix.fcntl(self.stderr_fd, posix.F.SETFL, flags | nonblock);

        // The watch must exist before the signals are ignored, or one in between would be lost.
        var watches: [stop_signals.len]posix.Kevent = undefined;
        for (&watches, stop_signals) |*watch, signal| {
            watch.* = change(signal, c.EVFILT.SIGNAL, c.EV.ADD, 0, 0);
        }
        _ = try posix.kevent(self.kq, &watches, &.{}, null);
        var previous: [stop_signals.len]posix.Sigaction = undefined;
        const ignore: posix.Sigaction = .{
            .handler = .{ .handler = posix.SIG.IGN },
            .mask = posix.sigemptyset(),
            .flags = 0,
        };
        for (stop_signals, &previous) |signal, *old| posix.sigaction(signal, &ignore, old);
        defer for (stop_signals, &previous) |signal, *old| posix.sigaction(signal, old, null);

        const once = c.EV.ADD | c.EV.ONESHOT;
        self.stage(change(@intCast(self.pid), c.EVFILT.PROC, once, c.NOTE.EXIT, 0));
        self.stage(change(@intCast(self.stderr_fd), c.EVFILT.READ, c.EV.ADD, 0, 0));
        if (time_limit_ms > 0) self.stageTimer(timer_deadline, time_limit_ms);

        while (!try self.waitOnce()) {}
        return self.finish();
    }

    /// Handle one batch of events. Returns true once the command has exited.
    fn waitOnce(self: *Supervisor) !bool {
        var events: [8]posix.Kevent = undefined;
        const count = try posix.kevent(self.kq, self.changes[0..self.changes_len], &events, null);
        self.changes_len = 0;
        var exited = false;
        for (events[0..count]) |event| {
            if (event.flags & c.EV.ERROR != 0) return error.EventRegistrationFailed;
            switch (event.filter) {
                c.EVFILT.PROC => exited = true,
                c.EVFILT.READ => if (!try self.readStderr()) {
                    self.stage(change(event.ident, c.EVFILT.READ, c.EV.DELETE, 0, 0));
                },
                c.EVFILT.SIGNAL => self.terminate(.interrupted),
                c.EVFILT.TIMER => switch (event.ident) {
                    timer_deadline => self.terminate(.timed_out),
                    timer_grace => self.signalGroup(posix.SIG.KILL),
                    else => unreachable,
                },
                else => unreachable,
            }
        }
        return exited;
    }

    /// Collect the exit status and the error output still in the pipe.
    fn finish(self: *Supervisor) !Result {
        // A process the command left behind may hold the pipe open, so this does not wait for its
        // end. What the command itself wrote fits in the pipe and is read by a few calls.
        for (0..4) |_| {
            if (!try self.readStderr()) break;
        }
        // The group cannot be reused by another process before its leader is reaped below.
        if (self.stopped_by != null) self.signalGroup(posix.SIG.KILL);
        const status = posix.waitpid(self.pid, 0).status;
        const outcome: Outcome = self.stopped_by orelse if (posix.W.IFEXITED(status))
            .{ .exited = posix.W.EXITSTATUS(status) }
        else
            .{ .signaled = posix.W.TERMSIG(status) };
        return .{ .outcome = outcome, .stderr = self.stderr };
    }

    /// Read once. Returns false at the end of the stream.
    fn readStderr(self: *Supervisor) !bool {
        var buffer: [read_len_max]u8 = undefined;
        const len = posix.read(self.stderr_fd, &buffer) catch |err| switch (err) {
            error.WouldBlock => return true,
            else => return err,
        };
        self.stderr.append(buffer[0..len]);
        return len > 0;
    }

    fn terminate(self: *Supervisor, reason: Outcome) void {
        if (self.stopped_by != null) return;
        self.stopped_by = reason;
        self.signalGroup(posix.SIG.TERM);
        self.stageTimer(timer_grace, terminate_grace_ms);
    }

    fn signalGroup(self: *const Supervisor, signal: u8) void {
        assert(self.pid > 1);
        posix.kill(-self.pid, signal) catch |err| switch (err) {
            error.ProcessNotFound => {},
            else => std.log.scoped(.pherb_worker).err(
                "cannot signal process group {d}: {}",
                .{ self.pid, err },
            ),
        };
    }

    fn stageTimer(self: *Supervisor, ident: usize, delay_ms: u64) void {
        const flags = c.EV.ADD | c.EV.ONESHOT;
        self.stage(change(ident, c.EVFILT.TIMER, flags, c.NOTE.MSECONDS, @intCast(delay_ms)));
    }

    fn stage(self: *Supervisor, new: posix.Kevent) void {
        self.changes[self.changes_len] = new;
        self.changes_len += 1;
    }
};

fn change(ident: usize, filter: i16, flags: u16, fflags: u32, data: i64) posix.Kevent {
    return .{
        .ident = ident,
        .filter = filter,
        .flags = flags,
        .fflags = fflags,
        .data = data,
        .udata = 0,
    };
}

const testing = std.testing;

fn runShell(script: []const u8, time_limit_ms: u64) !Result {
    return run(testing.allocator, &.{ "/bin/sh", "-c", script }, time_limit_ms);
}

fn expectText(expected: []const u8, excerpt: *const Excerpt) !void {
    try testing.expectFmt(expected, "{f}", .{excerpt});
}

test "Excerpt keeps everything that fits" {
    var excerpt: Excerpt = .{};
    try expectText("", &excerpt);
    excerpt.append("\n" ++ "a" ** 1000);
    excerpt.append("b" ** 100);
    excerpt.append("c" ** 946 ++ "\n");
    try expectText("a" ** 1000 ++ "b" ** 100 ++ "c" ** 946, &excerpt);
    try testing.expectEqual(0, excerpt.omitted);
}

test "Excerpt keeps the first and the last bytes of a longer text" {
    const text = "a" ** 1024 ++ "b" ** 3000 ++ "c" ** 1024;
    const expected = "a" ** 1024 ++ "\n[... 3000 bytes omitted ...]\n" ++ "c" ** 1024;
    // The result must not depend on how the text is split into reads.
    for ([_]usize{ 1, 7, 1000, 1024, 1025, 4000, text.len }) |step| {
        var excerpt: Excerpt = .{};
        var start: usize = 0;
        while (start < text.len) : (start += step) {
            excerpt.append(text[start..@min(start + step, text.len)]);
        }
        try expectText(expected, &excerpt);
    }
}

test "run reports the exit code and the error output" {
    const result = try runShell("echo reason >&2; exit 7", 0);
    try testing.expectEqual(7, result.outcome.exited);
    try expectText("reason", &result.stderr);
}

test "run drains more error output than a pipe holds" {
    const script = "echo start >&2; dd if=/dev/zero bs=64k count=64 >&2 2>/dev/null; echo end >&2";
    const result = try runShell(script, 10_000);
    try testing.expectEqual(0, result.outcome.exited);
    const text = try std.fmt.allocPrint(testing.allocator, "{f}", .{result.stderr});
    defer testing.allocator.free(text);
    try testing.expect(std.mem.startsWith(u8, text, "start\n"));
    try testing.expect(std.mem.endsWith(u8, text, "end"));
    try testing.expect(result.stderr.omitted > 4_000_000);
}

test "run returns when the command exits, not at an interval" {
    var timer = try std.time.Timer.start();
    for (0..20) |_| _ = try run(testing.allocator, &.{"/usr/bin/true"}, 0);
    try testing.expect(timer.read() < 1500 * std.time.ns_per_ms);
}

test "run does not wait for a process the command left behind" {
    var timer = try std.time.Timer.start();
    const result = try runShell("sleep 5 & exit 0", 0);
    try testing.expectEqual(0, result.outcome.exited);
    try testing.expect(timer.read() < 3 * std.time.ns_per_s);
}

test "run keeps waiting quietly after the command closes its error output" {
    const before = try posix.clock_gettime(.PROCESS_CPUTIME_ID);
    const result = try runShell("exec 2>&-; sleep 1; exit 3", 0);
    const after = try posix.clock_gettime(.PROCESS_CPUTIME_ID);
    try testing.expectEqual(3, result.outcome.exited);
    const cpu_ns = (after.sec - before.sec) * std.time.ns_per_s + after.nsec - before.nsec;
    try testing.expect(cpu_ns < 200 * std.time.ns_per_ms);
}

test "run reports a signal" {
    const result = try runShell("kill -9 $$", 0);
    try testing.expectEqual(9, result.outcome.signaled);
}

test "run stops the whole process group at the time limit" {
    var timer = try std.time.Timer.start();
    const result = try runShell("sleep 60; echo not reached", 200);
    try testing.expect(result.outcome == .timed_out);
    try testing.expect(timer.read() < 5 * std.time.ns_per_s);
}

test "run stops the command when the worker is asked to stop" {
    var buffer: [64]u8 = undefined;
    const script = try std.fmt.bufPrint(&buffer, "kill -TERM {d}; sleep 60", .{c.getpid()});
    const result = try runShell(script, 0);
    try testing.expect(result.outcome == .interrupted);
}

test "run reports a command that does not exist" {
    try testing.expectError(error.FileNotFound, run(testing.allocator, &.{"/nonexistent"}, 0));
}
