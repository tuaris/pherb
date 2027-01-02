//! The JSON messages of a stage: the request a worker receives and the event it reports.

const std = @import("std");
const Allocator = std.mem.Allocator;
const ProgressFormat = @import("process.zig").ProgressFormat;

pub const Request = struct {
    job_id: []const u8,
    output_path: []const u8,
    /// File the command writes, to be moved to `output_path` afterwards.
    post_rename: ?[]const u8,
    argv: []const []const u8,
    progress: ?ProgressFormat = null,
};

pub const Parsed = union(enum) {
    request: Request,
    /// The job is known but its request cannot be run, so the job must be reported as failed.
    invalid: struct { job_id: []const u8, reason: []const u8 },
    /// Nothing identifies a job, so there is nobody to report to.
    unreadable: []const u8,
};

/// `command` comes first in the resulting argv. The result refers to `arena` and `data`.
pub fn parseRequest(
    arena: Allocator,
    command: []const []const u8,
    data: []const u8,
) error{OutOfMemory}!Parsed {
    const root = std.json.parseFromSliceLeaky(std.json.Value, arena, data, .{}) catch |err| {
        if (err == error.OutOfMemory) return error.OutOfMemory;
        return .{ .unreadable = "not valid JSON" };
    };
    if (root != .object) return .{ .unreadable = "not a JSON object" };
    const fields = root.object;
    const job_id = getString(fields, "job_id") orelse return .{ .unreadable = "no job_id" };

    const output_path = getString(fields, "output_path") orelse
        return .{ .invalid = .{ .job_id = job_id, .reason = "request has no output_path" } };

    var argv: std.ArrayList([]const u8) = .empty;
    try argv.appendSlice(arena, command);
    if (fields.get("args")) |args| {
        if (args != .array) {
            return .{ .invalid = .{ .job_id = job_id, .reason = "request args is not a list" } };
        }
        for (args.array.items) |arg| {
            if (arg != .string) {
                const reason = "request has a non-text argument";
                return .{ .invalid = .{ .job_id = job_id, .reason = reason } };
            }
            try argv.append(arena, arg.string);
        }
    }
    return .{ .request = .{
        .job_id = job_id,
        .output_path = output_path,
        .post_rename = getString(fields, "post_rename"),
        .argv = argv.items,
        .progress = getProgress(fields),
    } };
}

/// A stage can run without its progress being known, so a mistake in it is no error.
fn getProgress(fields: std.json.ObjectMap) ?ProgressFormat {
    const value = fields.get("progress") orelse return null;
    if (value != .object) return null;
    const key = getString(value.object, "key") orelse return null;
    const total = value.object.get("total") orelse return null;
    if (total != .integer or total.integer <= 0) return null;
    return .{ .key = key, .total = @intCast(total.integer) };
}

/// The number of the stage message that a request to stop is about.
pub fn parseStop(arena: Allocator, data: []const u8) ?u64 {
    const Stop = struct { stage_seq: u64 };
    const stop = std.json.parseFromSliceLeaky(Stop, arena, data, .{
        .ignore_unknown_fields = true,
    }) catch return null;
    return stop.stage_seq;
}

/// How far a stage is, in percent.
pub const Progress = struct {
    job_id: []const u8,
    stage_seq: u64,
    progress: u8,
};

fn getString(fields: std.json.ObjectMap, key: []const u8) ?[]const u8 {
    const value = fields.get(key) orelse return null;
    if (value != .string or value.string.len == 0) return null;
    return value.string;
}

pub const Event = struct {
    job_id: []const u8,
    stage: []const u8,
    status: enum { completed, failed, cancelled },
    output_path: ?[]const u8 = null,
    @"error": ?[]const u8 = null,
    /// Stream sequence of the stage message this event answers.
    stage_seq: ?u64 = null,
};

/// Encode an event. Bytes of the error text that are not UTF-8 become U+FFFD.
pub fn encodeEvent(arena: Allocator, event: Event) error{OutOfMemory}![]const u8 {
    var clean = event;
    if (event.@"error") |text| {
        clean.@"error" = try std.fmt.allocPrint(arena, "{f}", .{std.unicode.fmtUtf8(text)});
    }
    return std.json.Stringify.valueAlloc(arena, clean, .{ .emit_null_optional_fields = false });
}

test "encodeEvent survives quotes, control characters, invalid UTF-8 and long text" {
    var arena: std.heap.ArenaAllocator = .init(std.testing.allocator);
    defer arena.deinit();
    const a = arena.allocator();
    const text = "bad \"path\"\\x\n\x1b[31m \xff end " ++ "y" ** 5000;
    const json = try encodeEvent(a, .{
        .job_id = "j",
        .stage = "whisper",
        .status = .failed,
        .@"error" = text,
    });
    const decoded = try std.json.parseFromSliceLeaky(Event, a, json, .{});
    try std.testing.expectEqualStrings(
        "bad \"path\"\\x\n\x1b[31m \u{fffd} end " ++ "y" ** 5000,
        decoded.@"error".?,
    );
    try std.testing.expect(std.mem.indexOf(u8, json, "output_path") == null);
}

test "parseRequest appends every argument to the command" {
    var arena: std.heap.ArenaAllocator = .init(std.testing.allocator);
    defer arena.deinit();
    const a = arena.allocator();
    var json: std.Io.Writer.Allocating = .init(a);
    try json.writer.writeAll("{\"job_id\":\"j\",\"output_path\":\"/o\",\"args\":[\"0\"");
    for (1..100) |i| try json.writer.print(",\"{d}\"", .{i});
    try json.writer.writeAll("]}");
    const request = (try parseRequest(a, &.{ "cmd", "fixed" }, json.written())).request;
    try std.testing.expectEqual(102, request.argv.len);
    try std.testing.expectEqualStrings("fixed", request.argv[1]);
    try std.testing.expectEqualStrings("99", request.argv[101]);
    try std.testing.expect(request.post_rename == null);
}

test "parseRequest separates failed jobs from unreadable messages" {
    var arena: std.heap.ArenaAllocator = .init(std.testing.allocator);
    defer arena.deinit();
    const a = arena.allocator();
    for ([_][]const u8{ "", "not json", "[1]", "\"text\"", "{}", "{\"job_id\":7}" }) |data| {
        try std.testing.expect(try parseRequest(a, &.{"cmd"}, data) == .unreadable);
    }
    for ([_][]const u8{
        "{\"job_id\":\"j\"}",
        "{\"job_id\":\"j\",\"output_path\":\"/o\",\"args\":\"x\"}",
        "{\"job_id\":\"j\",\"output_path\":\"/o\",\"args\":[1]}",
    }) |data| {
        const parsed = try parseRequest(a, &.{"cmd"}, data);
        try std.testing.expectEqualStrings("j", parsed.invalid.job_id);
    }
}

test "parseRequest reads how to find the progress and ignores what it cannot use" {
    var arena: std.heap.ArenaAllocator = .init(std.testing.allocator);
    defer arena.deinit();
    const a = arena.allocator();
    const start = "{\"job_id\":\"j\",\"output_path\":\"/o\",\"progress\":";
    const good = try parseRequest(a, &.{"cmd"}, start ++ "{\"key\":\"t=\",\"total\":7}}");
    try std.testing.expectEqualStrings("t=", good.request.progress.?.key);
    try std.testing.expectEqual(7, good.request.progress.?.total);
    inline for (.{ "7", "{}", "{\"key\":\"t=\",\"total\":0}", "{\"key\":7,\"total\":7}" }) |bad| {
        const parsed = try parseRequest(a, &.{"cmd"}, start ++ bad ++ "}");
        try std.testing.expectEqual(null, parsed.request.progress);
    }
}

test "parseStop accepts only a message number" {
    var arena: std.heap.ArenaAllocator = .init(std.testing.allocator);
    defer arena.deinit();
    const a = arena.allocator();
    try std.testing.expectEqual(12, parseStop(a, "{\"stage_seq\":12,\"x\":1}"));
    for ([_][]const u8{ "", "12", "{}", "{\"stage_seq\":-1}", "{\"stage_seq\":\"x\"}" }) |data| {
        try std.testing.expectEqual(null, parseStop(a, data));
    }
}
