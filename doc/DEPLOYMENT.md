# Pherb Deployment Guide

Pherb is designed to run on FreeBSD with a jail-based architecture. Workers
are generic NATS-to-process bridges deployed in each jail alongside their
respective ML tools. The consumer (orchestrator) runs in its own jail and
coordinates the pipeline via NATS messages.

## Components

| Component | Location | Description |
|-----------|----------|-------------|
| pherb-worker | Any jail/host | Generic command executor (Zig binary) |
| pherb-consumer | Jail: `/usr/local/libexec/pherb/` | Pipeline orchestrator daemon (PHP) |
| pherb-api | Jail: `/usr/local/www/pherb/` | REST API (PHP, Apache) |
| NATS | Jail: `:4222` | Message broker with JetStream |
| MariaDB | Jail: `:3306` | Job database |
| HAProxy | Host | TLS termination and routing |

## Architecture

The worker is stage-agnostic — a generic NATS-to-process bridge. Each instance
pulls from a single JetStream durable consumer and runs the configured command.
Multiple workers for the same stage compete for jobs (load balancing). The
consumer (orchestrator) owns all paths and pipeline logic.

```
┌──────────────────────────────────────────────────────────────────────┐
│ Consumer (orchestrator)                                               │
│   - Publishes stage messages to JetStream subjects                    │
│   - Advances pipeline on completion events                            │
│   - Merges + formats final output                                     │
│   - Optionally dispatches delivery stage                              │
└───────────┬──────────────┬──────────────┬──────────┬──────────┬──────┘
            │              │              │          │          │
    ┌───────▼──────┐ ┌────▼─────┐ ┌──────▼──────┐ ┌▼────────┐ ┌▼────────┐
    │ convert      │ │ whisper  │ │ pyannote    │ │ align   │ │ deliver │
    │ worker(s)    │ │ worker(s)│ │ worker(s)   │ │ worker  │ │ worker  │
    │ (any host)   │ │ (GPU)    │ │ (GPU)       │ │ (CPU)   │ │ (CPU)   │
    └──────────────┘ └──────────┘ └─────────────┘ └─────────┘ └─────────┘
         ↑                ↑              ↑             ↑            ↑
    Pull consumer    Pull consumer  Pull consumer Pull consumer Pull consumer
    pherb-stage-     pherb-stage-   pherb-stage-  pherb-stage- pherb-stage-
    convert          whisper        pyannote      align        deliver
```

## Jails

| Jail | Purpose | Audio Mount |
|------|---------|-------------|
| pherb | Consumer + API (PHP, Apache) | /data/audio (rw) |
| webdav | Audio upload/download | /data/audio (rw) |
| nats | NATS JetStream | — |
| mariadb | MariaDB | — |
| whisper | pherb-worker + whisper-cli + models | /data/audio (rw) |
| pyannote | pherb-worker + pyannote (Python) | /data/audio (rw) |
| wav2vec2 | pherb-worker + wav2vec2 (Python) | /data/audio (rw) |

Workers on other hosts need the audio folder under the same path, for example over NFS, and a
NATS server that they can reach. Pherb uses neither a password nor TLS for NATS, so let it listen
only on loopback or on a network that nobody else can reach.

## NATS Subjects

All subjects are captured by the PHERB JetStream stream. Workers use pull
consumers with competing consumer load balancing. Delivery is at least once: a
stage runs again if its worker dies or is stopped while the command runs.

| Subject | Purpose |
|---------|---------|
| `pherb.jobs.transcribe` | New job requests (API → consumer) |
| `pherb.stage.convert` | Consumer → convert workers |
| `pherb.stage.whisper` | Consumer → whisper workers |
| `pherb.stage.pyannote` | Consumer → pyannote workers |
| `pherb.stage.align` | Consumer → alignment workers |
| `pherb.stage.deliver` | Consumer → delivery workers (optional) |
| `pherb.pipeline.completed` | Worker → consumer: stage completion/failure |

### Durable Consumers

| Consumer Name | Filter Subject | Ack Wait | Purpose |
|---|---|---|---|
| `pherb-jobs` | `pherb.jobs.transcribe` | 120s | Orchestrator pulls new jobs |
| `pherb-stage-convert` | `pherb.stage.convert` | 60s | Convert workers compete |
| `pherb-stage-whisper` | `pherb.stage.whisper` | 300s | Whisper workers compete |
| `pherb-stage-pyannote` | `pherb.stage.pyannote` | 300s | Pyannote workers compete |
| `pherb-stage-align` | `pherb.stage.align` | 300s | Alignment workers compete |
| `pherb-stage-deliver` | `pherb.stage.deliver` | 120s | Delivery workers compete |
| `pherb-pipeline` | `pherb.pipeline.completed` | 30s | Orchestrator processes completions |

## NATS Payload Contract

**Dispatch (consumer → worker):**
```json
{"job_id": "abc123", "audio_path": "/data/audio/file.wav", "output_path": "/data/audio/outputs/abc123.whisper.json"}
```

**Completion (worker → consumer):**
```json
{"job_id": "abc123", "stage": "whisper", "status": "completed", "output_path": "/data/audio/outputs/abc123.whisper.json", "stage_seq": 42}
```

`stage_seq` is the stream sequence of the dispatch message the event answers. A failed stage
has `"status": "failed"` and `"error"` in place of `output_path`.

## Recovery

The jobs table is the record of every job: `current_stage` names the stage it is in and
`stage_seq` the message it waits for. Every `[recovery] interval` seconds the consumer:

- starts queued jobs whose job message did not arrive,
- sends the stage message again if a dispatch was interrupted,
- treats a stage as failed if its message is no longer waiting or being handled although no event
  about it is left ("the stage ended without reporting a result").

A failed stage is tried again after 30 seconds and after 2 more minutes (`[recovery] stage_retries`
and `retry_delay`). Until then the job has `status` `processing`, and `retry_at` tells when the next
try is due. Other jobs do not wait for it. After the last try the job fails, and
`POST /jobs/{id}/retry` resumes it at that stage. A stage that was stopped at its time limit is not
tried again.

A stage whose worker is down keeps waiting. A command that never ends is stopped at the
worker's `time_limit`. After losing NATS or the database, the consumer reconnects with a delay
of 1 to 30 seconds and the workers reconnect without a limit.

## What a job may use

The API refuses a job, or the retry of one, that goes beyond these limits of `settings.ini`:

| Field of the job | Limit |
|---|---|
| `audio` | A file in `[storage] audio_path`, also after following links |
| `options.models_dir` | `[storage] models_path` or a folder in it |
| `options.delivery.path` | A file in one of `[delivery] folders`, none at first |
| `callback_url` | `http` or `https` to one of `[callbacks] hosts`, none at first |

## CPU budget

The stages `whisper`, `pyannote` and `align` use many threads for a long time, and slow each other
down many times over when they compete for cores. The consumer therefore sends such a stage only
while the threads of all running ones stay within `[cpu] threads` of `settings.ini`. With the default
`stage_threads = 0`, each gets the whole budget and one runs at a time. This is the fastest for a single
job. Keep `threads` a few below the number of cores, because other programs need some too.

- Jobs are served in the order they were created: an older job finishes its stages before a newer
  one starts its own. `convert` and `deliver` are not limited.
- A job whose stage waits for room has `status` `processing`, its `current_stage`, and no `stage_seq`.
- The option `threads` of a job changes the number for Whisper, up to the whole budget.
- A stage that no worker takes within `[recovery] interval` seconds stops counting, so a worker that
  is down does not hold up other jobs. When it returns, its stage can exceed the budget once.
- Stages get their number as an argument: `-t` for `whisper-cli`, the third argument for
  `pherb-diarize.py` and `pherb-align.py`. Older copies of these scripts ignore it and use every core.
- With workers on several hosts, set `threads` to the sum of the hosts and `stage_threads` to the
  share of one.

## Callbacks

When a job with a `callback_url` ends, `callback_at` in the jobs table says when its callback is due.
The consumer sends each callback in a process of its own, up to 8 at once, so a slow address holds up
neither jobs nor other callbacks. Without a 2xx answer within 10 seconds it tries again after 30 s,
2 min, 10 min, 1 h, 6 h and 24 h, also if the consumer was restarted, and then gives up. Each failure is
in the log. Retrying a failed job drops a callback about the failure that is still due.

## Pipeline Flow

```
API POST /jobs → JetStream (pherb.jobs.transcribe)
  → Consumer dispatches pherb.stage.convert
    → Worker pulls from pherb-stage-convert, runs ffmpeg, writes .convert.wav
    → Worker publishes pherb.pipeline.completed {stage: "convert"}
  → Consumer dispatches pherb.stage.whisper
    → Worker pulls from pherb-stage-whisper, runs whisper-cli, writes .whisper.json
    → Worker publishes pherb.pipeline.completed {stage: "whisper"}
  → Consumer dispatches pherb.stage.pyannote (if diarize=true)
    → Worker pulls from pherb-stage-pyannote, runs pyannote, writes .pyannote.json
    → Worker publishes pherb.pipeline.completed {stage: "pyannote"}
  → Consumer dispatches pherb.stage.align (if align=true)
    → Worker pulls from pherb-stage-align, runs wav2vec2, writes .align.json
    → Worker publishes pherb.pipeline.completed {stage: "align"}
  → Consumer finalizes: merge outputs, format, write result
  → Consumer dispatches pherb.stage.deliver (if delivery config present)
    → Worker pulls from pherb-stage-deliver, routes artifact to destination
    → Worker publishes pherb.pipeline.completed {stage: "deliver"}
  → Consumer marks job completed
```

## Shared Storage

ZFS dataset `models/audio` mounted at `/data/audio` (lz4 compression):

```
/data/audio/              — audio input files
/data/audio/outputs/      — stage outputs + final results
```

nullfs-mounted into all worker jails (rw) and webdav (rw).

Each jail that needs audio access must have `mount.fstab` set in its
jail.conf.d entry:

```sh
# /etc/jail.conf.d/pherb.conf
pherb { mount.fstab = /etc/fstab.pherb; }

# /etc/fstab.pherb
/data/audio /usr/local/jails/pherb/data/audio nullfs rw 0 0
```

Repeat for webdav, ffmpeg, pyannote, wav2vec2, and any other jails
that run workers. Without `mount.fstab`, the nullfs entry in fstab
will not be mounted when the jail starts.

## Configuration

- **Worker**: `/usr/local/etc/pherb/worker.conf` (per-jail, defines stages)
- **Consumer**: `/usr/local/etc/pherb/settings.ini` (symlinked into libexec)
- **API**: same settings.ini via Apache in pherb jail

### Example worker.conf (pyannote jail)

```ini
nats_url = nats://nats.transcribe.morante.com:4222

[stage]
subject = pherb.stage.pyannote
consumer = pherb-stage-pyannote
command = /usr/local/bin/python3.11 /usr/local/libexec/pherb/pherb-diarize.py
ack_wait = 300
```

## RC Services

### Host

```sh
service pherb_worker start|stop|restart|status
```

### Pherb Jail

```sh
jexec pherb service pherb_consumer start|stop|restart|status
jexec pherb service apache24 start|stop|restart|status
```

## Monit

All services monitored via monit (`/usr/local/etc/monit.d/`):

| Config File | Service | PID File |
|-------------|---------|----------|
| `pherb-worker.rc` | pherb_worker | `/var/run/pherb_worker/pherb_worker.pid` |
| `pherb-consumer.rc` | pherb_consumer | Jail: `/var/run/pherb_consumer/pherb_consumer.pid` |
| `nats.rc` | nats | Jail pidfile |
| `mariadb.rc` | mariadb | Jail pidfile |
| `haproxy.rc` | haproxy | Host pidfile |
| `pyannote.rc` | pyannote_diarize | Jail pidfile |
| `wav2vec2.rc` | wav2vec2_align | Jail pidfile |

## Updating pherb-worker

1. Tag release in the Pherb repo (`git tag vX.Y.Z && git push --tags`)
2. Update `www/pherb-worker` FreeBSD port (DISTVERSION, distinfo)
3. Build updated package via poudriere
4. Deploy:
   ```sh
   service pherb_worker stop
   pkg update && pkg upgrade pherb-worker
   service pherb_worker start
   ```

## Updating pherb-consumer / pherb-api

1. Tag release, update `www/pherb` master port + slave ports
2. Build updated packages via poudriere
3. Deploy consumer:
   ```sh
   jexec pherb service pherb_consumer stop
   jexec pherb pkg update && jexec pherb pkg upgrade pherb-consumer
   jexec pherb service pherb_consumer start
   ```

The consumer applies new database migrations when it starts. Start it before an API of the same
release, which needs them.

## Upgrading from 0.5 to 0.8

The consumer, the API and all workers must change together: 0.8 sends stages on other subjects
and the workers read another configuration format.

1. Wait until no job runs. Close or accept jobs left in `processing`: 0.8 resumes them.
2. Stop the API, the consumer and all workers.
3. Upgrade the packages.
4. Replace `[stages]` in each `worker.conf` with one `[stage]` section, see
   `worker.conf.sample`. A worker runs one stage; use one process for each stage.
5. Install `examples/pherb-align.py`. Older versions fail on punctuation and digits.
6. Start the consumer. It applies migration 003 and adds the new subjects to the `PHERB` stream,
   which is kept.
7. Start the workers, then the API. The API needs the columns of migration 003.

To go back, stop everything, reinstall the 0.5 packages and restore the old `worker.conf` files.
0.5 works with the changed database and stream.

## Tests

The pipeline tests start private NATS, MariaDB, consumer and worker processes, with a script in
place of the stage commands. They need `nats-server`, `nats`, `mariadbd` and `phpunit`.

```sh
(cd cmd/pherb-worker && zig build && zig build test)
tests/run
```

## Bootstrap Path Fix

The consumer binary path in the package assumes `bin/pherb-consumer` with
`require_once __DIR__ . '/../system/bootstrap.inc.php'`. When installed to
`/usr/local/libexec/pherb/pherb-consumer` (flat layout), the port Makefile
must apply a REINPLACE_CMD to change `/../system` to `/system`.

## Troubleshooting

### Health check

`GET /api/v1/health` answers 200 while the API is in service. Monitoring must read `status`: with
`degraded`, jobs are accepted but wait, and `nats` tells why. `unavailable` means that NATS does
not answer, `no_stream` that `pherb-consumer` has not created the `PHERB` stream.

### Worker not processing jobs

1. Check NATS connectivity: `tail /var/log/pherb_worker.log`
2. Verify pull consumer: look for `pull consumer ready, waiting for jobs...`. With
   `waiting for stream PHERB`, start `pherb-consumer`, which creates the stream. A worker waits
   about 2 minutes for it, then exits. A running worker that loses its stream or its
   durable consumer logs the reason and subscribes again every 5 seconds until it succeeds.
3. Check consumer pending: `nats consumer info PHERB pherb-stage-whisper`
4. Check stream messages: `nats stream info PHERB`

### Consumer not advancing pipeline

1. Check consumer log: `jexec pherb tail /var/log/pherb_consumer.log`
2. Verify NATS subscription to `pherb.pipeline.completed`
3. Check DB connectivity: verify settings.ini symlink resolves

### Stage output missing

- All temp/output files must be on the same filesystem (`/data/audio/outputs/`)
- Worker writes temp files as `.tmp_whisper_*` and `.tmp_wav_*` in output_dir
- Cross-mount rename will fail if temp files are on `/tmp/` (root UFS)
