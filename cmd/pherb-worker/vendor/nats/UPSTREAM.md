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
