# nats.zig

Source: https://github.com/lalinsky/nats.zig, commit `c7eb72dbdbf5e71c453c22b66a29356d0e6d2ad4`.

Upstream versions with these fixes need Zig 0.16. Replace this copy with an upstream release
once pherb-worker builds with that.

Changes to the original:

- `src/queue.zig`: backport of upstream commit `f2cd064` (seal the destination tail in
  `moveToBuffer`) with its test. Without it, a message published while the connection is down
  makes the client hang after it reconnects.
- `src/connection.zig`: `managerLoop` waits `reconnect_wait_ms` between failed attempts. Without
  it, the client retries without a pause and uses up `max_reconnect` within a second.
- `src/queue.zig`, `src/response_manager.zig`, `src/connection.zig`: waits with a timeout measure
  the elapsed time with `zio.Stopwatch`, the clock that also ends the wait. On FreeBSD
  `std.time.Timer` advances only once per kernel tick, so a wait that ended on time seemed too
  short and was repeated until the next tick.
- `src/jetstream.zig`: `PullSubscription.fetch` reports status 503 as `error.NoResponders`.
  Without it, a fetch from a deleted consumer looks like one that found no messages.
