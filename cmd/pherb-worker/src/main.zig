//! pherb-worker: runs one pipeline stage as a local command for each JetStream message.
//!
//! A worker handles one message at a time. Scale by running more workers with the same durable
//! consumer. The NATS client and the heartbeats run on the main thread's event loop; the command
//! is supervised on a separate thread, so the connection stays alive however long a stage takes.
//!
//! A stage message is acknowledged only after JetStream has stored the event that reports its
//! result, so a job always learns how its stage ended.

const std = @import("std");
const builtin = @import("builtin");
const nats = @import("nats");
const zio = @import("zio");
const sdk = @import("opentelemetry-sdk");

const config_file = @import("config.zig");
const message = @import("message.zig");
const process = @import("process.zig");

const Allocator = std.mem.Allocator;
const Config = config_file.Config;

pub const std_options: std.Options = .{
    .logFn = sdk.logs.std_log_bridge.logFn,
};

const log = std.log.scoped(.pherb_worker);

pub const version = "0.10.0";

const subject_completed = "pherb.pipeline.completed";
/// These two are not stored. pherb-consumer repeats a request to stop until the stage has ended.
const subject_stop = "pherb.control.stop";
const subject_progress = "pherb.control.progress";
const config_path_default = "/usr/local/etc/pherb/worker.conf";

const connect_attempts_max = 24;
const connect_retry = zio.Duration.fromSeconds(5);
const subscribe_attempts_max = 24;
const subscribe_retry = zio.Duration.fromSeconds(5);
/// A request the server forgot, for example in a restart, is given up after twice this time.
const fetch_expires_ms = 10_000;
const fetch_retry = zio.Duration.fromSeconds(1);
/// The library needs a limit for a wait. Nothing happens when it passes.
const stop_wait_ms = std.time.ms_per_hour;
/// At most one report about the progress of a stage in this time.
const progress_interval = zio.Duration.fromSeconds(2);
const publish_attempts_max = 24;
const publish_retry = zio.Duration.fromSeconds(5);

extern "c" fn setproctitle(format: [*:0]const u8, ...) void;

var debug_allocator: std.heap.DebugAllocator(.{}) = .init;

pub fn main() !void {
    const gpa = if (builtin.mode == .Debug) debug_allocator.allocator() else std.heap.smp_allocator;
    defer if (builtin.mode == .Debug) {
        _ = debug_allocator.deinit();
    };
    var arena_state: std.heap.ArenaAllocator = .init(gpa);
    defer arena_state.deinit();
    const arena = arena_state.allocator();

    const config_path = parseArguments(try std.process.argsAlloc(arena)) orelse {
        return std.fs.File.stdout().writeAll("pherb-worker " ++ version ++ "\n");
    };
    const config = config_file.load(arena, config_path) catch |err| {
        log.err("cannot use config {s}: {}", .{ config_path, err });
        std.process.exit(1);
    };
    log.info("pherb-worker {s} starting with {s}", .{ version, config_path });
    log.info("NATS: {s}, stream: {s}", .{ config.nats_url, config.stream });
    log.info("stage: {s} → {s} (consumer={s})", .{
        config.subject, config.command[0], config.consumer,
    });

    // Tells the workers of one host apart in ps and top.
    setproctitle("%s", (try arena.dupeZ(u8, config.stageName())).ptr);

    const runtime = try zio.Runtime.init(gpa, .{});
    defer runtime.deinit();

    // A closed connection never reopens, so the client must not give up reconnecting.
    var connection: nats.Connection = .init(gpa, .{
        .reconnect = .{ .max_reconnect = std.math.maxInt(u32) },
    });
    defer connection.deinit();
    try connect(&connection, config.nats_url);

    const js = nats.JetStream.init(&connection, .{});
    var worker: Worker = .{
        .gpa = gpa,
        .config = &config,
        .connection = &connection,
        .js = &js,
        .subscription = try waitForSubscription(&js, &config),
    };
    defer worker.subscription.deinit();
    const stops = try connection.subscribeSync(subject_stop);
    defer stops.deinit();
    var stop_listener = try zio.spawn(Worker.listenForStops, .{ &worker, stops });
    defer stop_listener.cancel();
    log.info("pull consumer ready, waiting for jobs...", .{});
    try worker.serve();
    try connection.flush();
}

/// Returns the config path, or null when only the version is wanted.
fn parseArguments(args: []const [:0]const u8) ?[]const u8 {
    var path: []const u8 = config_path_default;
    var i: usize = 1;
    while (i < args.len) : (i += 1) {
        if (std.mem.eql(u8, args[i], "-c") and i + 1 < args.len) {
            i += 1;
            path = args[i];
        } else if (std.mem.eql(u8, args[i], "-v") or std.mem.eql(u8, args[i], "--version")) {
            return null;
        }
    }
    return path;
}

/// Connect for the first time. NATS may still be starting when the host boots.
fn connect(connection: *nats.Connection, url: []const u8) !void {
    const gpa = connection.allocator;
    const options = connection.options;
    for (1..connect_attempts_max + 1) |attempt| {
        if (connection.connect(url)) {
            return log.info("connected to NATS", .{});
        } else |err| {
            log.warn("connect attempt {d}/{d} failed: {}", .{ attempt, connect_attempts_max, err });
        }
        connection.deinit();
        connection.* = .init(gpa, options);
        try zio.sleep(connect_retry);
    }
    log.err("cannot connect to NATS at {s}", .{url});
    std.process.exit(1);
}

/// Subscribe to the stage. Creates the durable consumer if it does not exist.
fn subscribe(js: *const nats.JetStream, config: *const Config) !*nats.PullSubscription {
    return js.pullSubscribe(config.subject, config.consumer, .{
        .stream = config.stream,
        .config = .{
            .ack_wait = @as(u64, config.ack_wait_s) * std.time.ns_per_s,
            .filter_subject = config.subject,
        },
    });
}

/// Subscribe at start. pherb-consumer creates the stream, and it may start after the worker.
fn waitForSubscription(js: *const nats.JetStream, config: *const Config) !*nats.PullSubscription {
    for (1..subscribe_attempts_max + 1) |attempt| {
        if (subscribe(js, config)) |subscription| {
            return subscription;
        } else |err| {
            if (!isTemporary(err)) {
                log.err("cannot subscribe to {s}: {}", .{ config.subject, err });
                std.process.exit(1);
            }
            log.warn("waiting for stream {s} ({d}/{d}): {}", .{
                config.stream, attempt, subscribe_attempts_max, err,
            });
        }
        try zio.sleep(subscribe_retry);
    }
    log.err("stream {s} is not available, is pherb-consumer running?", .{config.stream});
    std.process.exit(1);
}

/// Whether a failed subscription can succeed later without a change to the configuration.
fn isTemporary(err: anyerror) bool {
    return switch (err) {
        error.StreamNotFound,
        // JetStream is still starting, or the connection was lost and is being restored.
        error.ClusterNotAvail,
        error.NoResponders,
        error.Timeout,
        => true,
        else => false,
    };
}

const Worker = struct {
    gpa: Allocator,
    config: *const Config,
    js: *const nats.JetStream,
    connection: *nats.Connection,
    subscription: *nats.PullSubscription,
    /// The stage that runs now. Only the event loop thread uses this and `stopped`.
    current: ?struct { sequence: u64, control: *process.Control } = null,
    /// The last requests to stop. One can arrive shortly before the stage it is about.
    stopped: [16]u64 = @splat(0),
    stopped_next: usize = 0,

    const Disposition = enum { done, unreadable, retry, stop };

    /// Handle messages one at a time until the worker is asked to stop during a stage.
    fn serve(self: *Worker) !void {
        while (true) {
            var batch = self.subscription.fetch(1, fetch_expires_ms) catch |err| {
                log.err("fetch failed: {}", .{err});
                try zio.sleep(fetch_retry);
                continue;
            };
            defer batch.deinit();
            // A timeout means that no message was waiting. Any other error is a refusal.
            if (batch.err) |err| if (err != error.Timeout) try self.resubscribe(err);
            for (batch.messages) |stage_message| {
                const disposition = try self.handle(stage_message);
                const acknowledged = switch (disposition) {
                    .done => stage_message.ack(),
                    .unreadable => stage_message.term(),
                    .retry, .stop => stage_message.nak(),
                };
                // Without the acknowledgement JetStream delivers the message again after ack_wait.
                acknowledged catch |err| log.err("cannot acknowledge a message: {}", .{err});
                if (disposition == .stop) return;
            }
        }
    }

    /// Subscribe again after the server refused a fetch, which happens when the stream or the
    /// durable consumer was deleted. If this fails, the next fetch is refused and it is repeated.
    fn resubscribe(self: *Worker, reason: anyerror) !void {
        log.warn("fetch refused: {}, subscribing again", .{reason});
        try zio.sleep(subscribe_retry);
        const subscription = subscribe(self.js, self.config) catch |err| {
            return log.err("cannot subscribe to {s}: {}", .{ self.config.subject, err });
        };
        self.subscription.deinit();
        self.subscription = subscription;
        log.info("pull consumer ready again", .{});
    }

    fn listenForStops(self: *Worker, requests: *nats.Subscription) void {
        while (true) {
            const msg = requests.nextMsg(stop_wait_ms) catch |err| switch (err) {
                // A closed connection reports the same, and at once.
                error.Timeout => if (self.connection.getStatus() == .closed) return else continue,
                error.Canceled => return,
            };
            defer msg.deinit();
            self.handleStop(msg.data);
        }
    }

    /// End the stage that a request is about, if it runs here or comes next.
    fn handleStop(self: *Worker, data: []const u8) void {
        var buffer: [1024]u8 = undefined;
        var fixed: std.heap.FixedBufferAllocator = .init(&buffer);
        const sequence = message.parseStop(fixed.allocator(), data) orelse {
            return log.warn("ignoring an unreadable request to stop", .{});
        };
        self.stopped[self.stopped_next] = sequence;
        self.stopped_next = (self.stopped_next + 1) % self.stopped.len;
        if (self.current) |current| {
            if (current.sequence == sequence) current.control.cancel();
        }
    }

    fn handle(self: *Worker, stage_message: *nats.JetStreamMessage) !Disposition {
        // An existing consumer keeps the ack_wait it was created with.
        const ack_wait_ns = self.subscription.consumer_info.value.config.ack_wait;
        const heartbeat: zio.Duration = .fromNanoseconds(ack_wait_ns / 3);
        var heartbeats = try zio.spawn(sendHeartbeats, .{ stage_message, heartbeat });
        defer heartbeats.cancel();
        var arena_state: std.heap.ArenaAllocator = .init(self.gpa);
        defer arena_state.deinit();
        const arena = arena_state.allocator();

        const data = stage_message.msg.data;
        const parsed = try message.parseRequest(arena, self.config.command, data);
        var event: message.Event = switch (parsed) {
            .unreadable => |reason| {
                log.err("discarding a message: {s}", .{reason});
                return .unreadable;
            },
            .invalid => |invalid| self.failure(invalid.job_id, invalid.reason),
            .request => |request| try self.runStage(
                arena,
                &request,
                stage_message.metadata.sequence.stream,
            ) orelse return .stop,
        };
        event.stage_seq = stage_message.metadata.sequence.stream;
        if (event.status == .cancelled) {
            log.info("[{s}] {s} cancelled", .{ event.job_id, event.stage });
        } else if (event.@"error") |reason| {
            log.err("[{s}] {s} failed: {s}", .{ event.job_id, event.stage, reason });
        } else {
            const output_path = event.output_path.?;
            log.info("[{s}] {s} done, output at {s}", .{ event.job_id, event.stage, output_path });
        }
        return if (try self.publish(arena, event)) .done else .retry;
    }

    /// Run the command and return the event to report, or null when the worker must stop.
    fn runStage(
        self: *Worker,
        arena: Allocator,
        request: *const message.Request,
        sequence: u64,
    ) !?message.Event {
        const id = request.job_id;
        log.info("[{s}] {s}: → {s}", .{ id, self.config.stageName(), request.output_path });
        const time_limit_ms = @as(u64, self.config.time_limit_s) * std.time.ms_per_s;
        const options: process.Options = .{
            .time_limit_ms = time_limit_ms,
            .progress = request.progress,
        };
        var control: process.Control = try .init();
        defer control.deinit();
        self.current = .{ .sequence = sequence, .control = &control };
        defer self.current = null;
        if (std.mem.indexOfScalar(u64, &self.stopped, sequence) != null) control.cancel();
        var reports = try zio.spawn(reportProgress, .{ self, id, sequence, &control });
        defer reports.cancel();
        const arguments = .{ self.gpa, request.argv, options, &control };
        var supervised = try zio.spawnBlocking(process.run, arguments);
        const result = supervised.join() catch |err| {
            const text = "cannot run {s}: {t}";
            return self.failure(id, try std.fmt.allocPrint(arena, text, .{ request.argv[0], err }));
        };
        switch (result.outcome) {
            .interrupted => {
                log.warn("[{s}] stopping, the stage will be run again", .{id});
                return null;
            },
            .canceled => return .{
                .job_id = id,
                .stage = self.config.stageName(),
                .status = .cancelled,
            },
            .timed_out => return self.failure(id, try std.fmt.allocPrint(
                arena,
                "stopped at the time limit of {d} s",
                .{self.config.time_limit_s},
            )),
            .signaled => |signal| return self.failure(id, try std.fmt.allocPrint(
                arena,
                "killed by signal {d}: {f}",
                .{ signal, result.stderr },
            )),
            .exited => |code| if (code != 0) return self.failure(id, try std.fmt.allocPrint(
                arena,
                "exit {d}: {f}",
                .{ code, result.stderr },
            )),
        }
        if (try collectOutput(arena, request)) |problem| return self.failure(id, problem);
        return .{
            .job_id = id,
            .stage = self.config.stageName(),
            .status = .completed,
            .output_path = request.output_path,
        };
    }

    /// Tell how far the stage is whenever that has changed, until canceled.
    fn reportProgress(
        self: *Worker,
        id: []const u8,
        sequence: u64,
        control: *const process.Control,
    ) void {
        var reported: u8 = 0;
        while (true) {
            zio.sleep(progress_interval) catch return;
            const percent = control.percent.load(.monotonic);
            if (percent == reported) continue;
            reported = percent;
            self.sendProgress(.{
                .job_id = id,
                .stage_seq = sequence,
                .progress = percent,
            }) catch |err| log.warn("cannot report the progress: {}", .{err});
        }
    }

    fn sendProgress(self: *Worker, progress: message.Progress) !void {
        const body = try std.json.Stringify.valueAlloc(self.gpa, progress, .{});
        defer self.gpa.free(body);
        try self.connection.publish(subject_progress, body);
    }

    fn failure(self: *const Worker, job_id: []const u8, reason: []const u8) message.Event {
        return .{
            .job_id = job_id,
            .stage = self.config.stageName(),
            .status = .failed,
            .@"error" = reason,
        };
    }

    /// Store an event in JetStream. Returns false if that is not possible for a long time.
    /// JetStream drops a repeated event by its ID, which names the stage message it answers.
    fn publish(self: *Worker, arena: Allocator, event: message.Event) !bool {
        const body = try message.encodeEvent(arena, event);
        const id = try std.fmt.allocPrint(arena, "{s}:event:{d}", .{
            event.job_id, event.stage_seq.?,
        });
        for (1..publish_attempts_max + 1) |attempt| {
            if (self.js.publish(subject_completed, body, .{ .msg_id = id })) |stored| {
                stored.deinit();
                return true;
            } else |err| log.warn("[{s}] storing the event failed ({d}/{d}): {}", .{
                event.job_id, attempt, publish_attempts_max, err,
            });
            try zio.sleep(publish_retry);
        }
        log.err("[{s}] cannot store the event, the stage will be run again", .{event.job_id});
        return false;
    }
};

/// Move the output into place and check that it exists. Returns what is wrong, or null.
fn collectOutput(arena: Allocator, request: *const message.Request) error{OutOfMemory}!?[]const u8 {
    const directory = std.fs.cwd();
    if (request.post_rename) |source| {
        directory.rename(source, request.output_path) catch |err| return try std.fmt.allocPrint(
            arena,
            "cannot move output {s} to {s}: {t}",
            .{ source, request.output_path, err },
        );
    }
    directory.access(request.output_path, .{}) catch |err| return try std.fmt.allocPrint(
        arena,
        "no output at {s}: {t}",
        .{ request.output_path, err },
    );
    return null;
}

/// Extend the redelivery timeout of a message until canceled.
fn sendHeartbeats(stage_message: *nats.JetStreamMessage, interval: zio.Duration) void {
    while (true) {
        zio.sleep(interval) catch return;
        stage_message.inProgress() catch |err| log.warn("heartbeat failed: {}", .{err});
    }
}

test {
    _ = config_file;
    _ = message;
    _ = process;
}

test "only a missing stream or an unavailable server is worth waiting for" {
    try std.testing.expect(isTemporary(error.StreamNotFound));
    try std.testing.expect(isTemporary(error.NoResponders));
    try std.testing.expect(!isTemporary(error.ConsumerCreate));
    try std.testing.expect(!isTemporary(error.AuthorizationViolation));
}

test "collectOutput moves the output and reports what is missing" {
    var arena: std.heap.ArenaAllocator = .init(std.testing.allocator);
    defer arena.deinit();
    const a = arena.allocator();
    var tmp = std.testing.tmpDir(.{});
    defer tmp.cleanup();
    const dir = try tmp.dir.realpathAlloc(a, ".");
    const source = try std.fs.path.join(a, &.{ dir, "source" });
    const output = try std.fs.path.join(a, &.{ dir, "output" });
    const request: message.Request = .{
        .job_id = "j",
        .output_path = output,
        .post_rename = source,
        .argv = &.{},
    };
    try std.testing.expect(try collectOutput(a, &request) != null);
    try tmp.dir.writeFile(.{ .sub_path = "source", .data = "x" });
    try std.testing.expectEqual(null, try collectOutput(a, &request));
    try tmp.dir.access("output", .{});

    var direct = request;
    direct.post_rename = null;
    try std.testing.expectEqual(null, try collectOutput(a, &direct));
    try tmp.dir.deleteFile("output");
    try std.testing.expect(try collectOutput(a, &direct) != null);
}
