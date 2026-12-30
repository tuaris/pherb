//! Worker configuration: the NATS connection and the single stage this process serves.

const std = @import("std");
const Allocator = std.mem.Allocator;

const content_len_max = 64 * 1024;

pub const Config = struct {
    nats_url: []const u8 = "nats://127.0.0.1:4222",
    stream: []const u8 = "PHERB",
    subject: []const u8 = "",
    consumer: []const u8 = "",
    /// Redelivery timeout for a consumer this worker creates. Heartbeats extend it during a stage.
    ack_wait_s: u32 = 300,
    /// A stage running longer than this is stopped and reported as failed. Zero means no limit.
    time_limit_s: u32 = 24 * 60 * 60,
    command: []const []const u8 = &.{},

    /// The last segment of the subject.
    pub fn stageName(self: *const Config) []const u8 {
        const dot = std.mem.lastIndexOfScalar(u8, self.subject, '.') orelse return self.subject;
        return self.subject[dot + 1 ..];
    }
};

pub const ParseError = error{
    InvalidAckWait,
    InvalidTimeLimit,
    MissingSubject,
    MissingConsumer,
    MissingCommand,
    OutOfMemory,
};

/// Everything in the result is allocated from `arena`.
pub fn load(arena: Allocator, path: []const u8) !Config {
    return parse(arena, try std.fs.cwd().readFileAlloc(arena, path, content_len_max));
}

/// The result refers to `content` and to memory from `arena`.
pub fn parse(arena: Allocator, content: []const u8) ParseError!Config {
    var config: Config = .{};
    var in_stage = false;
    var lines = std.mem.splitScalar(u8, content, '\n');
    while (lines.next()) |raw_line| {
        const line = std.mem.trim(u8, raw_line, &std.ascii.whitespace);
        if (line.len == 0 or line[0] == '#' or line[0] == ';') continue;
        if (line[0] == '[') {
            in_stage = std.mem.eql(u8, line, "[stage]");
            continue;
        }
        const equals = std.mem.indexOfScalar(u8, line, '=') orelse continue;
        const key = std.mem.trim(u8, line[0..equals], &std.ascii.whitespace);
        const value = std.mem.trim(u8, line[equals + 1 ..], &std.ascii.whitespace);
        if (value.len == 0) continue;
        if (in_stage) {
            try setStageKey(&config, arena, key, value);
        } else if (std.mem.eql(u8, key, "nats_url")) {
            config.nats_url = value;
        } else if (std.mem.eql(u8, key, "stream")) {
            config.stream = value;
        }
    }
    if (config.subject.len == 0) return error.MissingSubject;
    if (config.consumer.len == 0) return error.MissingConsumer;
    if (config.command.len == 0) return error.MissingCommand;
    return config;
}

fn setStageKey(config: *Config, arena: Allocator, key: []const u8, value: []const u8) !void {
    if (std.mem.eql(u8, key, "subject")) {
        config.subject = value;
    } else if (std.mem.eql(u8, key, "consumer")) {
        config.consumer = value;
    } else if (std.mem.eql(u8, key, "ack_wait")) {
        config.ack_wait_s = std.fmt.parseInt(u32, value, 10) catch return error.InvalidAckWait;
        if (config.ack_wait_s == 0) return error.InvalidAckWait;
    } else if (std.mem.eql(u8, key, "time_limit")) {
        config.time_limit_s = std.fmt.parseInt(u32, value, 10) catch return error.InvalidTimeLimit;
    } else if (std.mem.eql(u8, key, "command")) {
        var words: std.ArrayList([]const u8) = .empty;
        var tokens = std.mem.tokenizeAny(u8, value, " \t");
        while (tokens.next()) |token| try words.append(arena, token);
        config.command = try words.toOwnedSlice(arena);
    }
}

test "parse reads the stage section" {
    var arena: std.heap.ArenaAllocator = .init(std.testing.allocator);
    defer arena.deinit();
    const config = try parse(arena.allocator(),
        \\# comment
        \\nats_url = nats://host:1
        \\[stage]
        \\subject = pherb.stage.align
        \\consumer = pherb-stage-align
        \\command = /bin/a b c d e f g h i j
        \\ack_wait = 60
        \\time_limit = 0
    );
    try std.testing.expectEqualStrings("nats://host:1", config.nats_url);
    try std.testing.expectEqualStrings("align", config.stageName());
    try std.testing.expectEqual(10, config.command.len);
    try std.testing.expectEqual(60, config.ack_wait_s);
    try std.testing.expectEqual(0, config.time_limit_s);
}

test "parse rejects incomplete and invalid settings" {
    var arena: std.heap.ArenaAllocator = .init(std.testing.allocator);
    defer arena.deinit();
    const cases = [_]struct { ParseError, []const u8 }{
        .{ error.MissingSubject, "[stage]\nconsumer = c\ncommand = x" },
        .{ error.MissingConsumer, "[stage]\nsubject = s\ncommand = x" },
        .{ error.MissingCommand, "[stage]\nsubject = s\nconsumer = c" },
        .{ error.InvalidAckWait, "[stage]\nack_wait = 5m" },
        .{ error.InvalidAckWait, "[stage]\nack_wait = 0" },
        .{ error.InvalidTimeLimit, "[stage]\ntime_limit = -1" },
    };
    for (cases) |case| {
        try std.testing.expectError(case[0], parse(arena.allocator(), case[1]));
    }
}
