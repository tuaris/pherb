# Pherb

Speech processing orchestrator. Coordinates audio conversion, whisper.cpp transcription, pyannote speaker diarization, and wav2vec2 forced alignment via NATS and generic workers.

## Architecture

```
Client → WebDAV (upload audio) → POST /api/v1/jobs → NATS JetStream
         ↓
         Consumer (orchestrator) dispatches stages via NATS:
           1. convert  — ffmpeg: any format → 16kHz mono WAV
           2. whisper  — whisper-cli: transcription
           3. pyannote — pyannote.audio: speaker diarization
           4. align    — torchaudio: forced word-level alignment
         ↓
         Consumer finalizes: merge → Output (JSON/SRT/VTT)
```

Each stage runs on a generic `pherb-worker` binary (Zig) that can be deployed in separate jails, or on other hosts that reach NATS and the shared audio folder. Workers take messages from NATS, run a configured command, and report back.

## Components

- **pherb-consumer** (PHP) — Pipeline orchestrator. Owns all paths and stage ordering.
- **pherb-worker** (Zig) — Generic NATS-to-process bridge. Configured per-stage via `worker.conf`.
- **pherb-api** (PHP) — REST API for job submission and status queries.
- **examples/** — Scripts for the stages that need one: diarization, alignment and delivery.

## Requirements

- PHP 8.4+ with curl, json, pcntl, pdo_mysql, posix
- MariaDB 10.11+
- NATS Server with JetStream
- ffmpeg (for audio conversion stage)
- whisper.cpp (for transcription stage)
- pyannote.audio + PyTorch (for diarization stage)
- torchaudio (for alignment stage, optional)

## Quick Start

```sh
# 1. Copy config
cp config/settings.ini.sample config/settings.ini
# Edit with your database credentials and NATS host

# 2. Create a worker config for each stage: one worker process runs one stage
for stage in convert whisper pyannote; do cp config/worker.conf.sample worker-$stage.conf; done
# Uncomment and edit the [stage] settings in each. The file has an example for every stage.

# 3. Start the consumer. It creates the database tables and the NATS stream
php bin/pherb-consumer

# 4. Build the worker and start one for each stage
(cd cmd/pherb-worker && zig build)
./cmd/pherb-worker/zig-out/bin/pherb-worker -c worker-convert.conf

# 5. Submit a job via API
curl -X POST http://localhost/api/v1/jobs \
  -H 'Content-Type: application/json' \
  -d '{"audio": "meeting.m4a", "options": {"model": "medium.en", "diarize": true}}'
```

## API Endpoints

| Method | Path | Description |
|--------|------|-------------|
| POST | /api/v1/jobs | Submit a transcription job |
| GET | /api/v1/jobs/{id} | Get job status |
| GET | /api/v1/jobs | List recent jobs |
| POST | /api/v1/jobs/{id}/retry | Continue a failed job at the stage that failed |
| GET | /api/v1/health | Health check, including NATS |
| GET | /api/v1/metrics | Prometheus metrics |

## Job Options

`doc/openapi.yaml` describes every option. Three depend on the Whisper model:

- **language** and **task**: a model with `.en` in its name knows only English. Another language, or `"task": "translate"`, needs a model such as `medium`. Without a language, such a model detects it.
- **align** works only for a transcript of English speech.

The API refuses a job whose options cannot work. With `callback_url`, Pherb reports when the job is completed or failed. The hosts it may name are in `settings.ini`, and so are the folders that `delivery` may copy to. Both lists are empty at first.

## Output Formats

- **json** — Full transcript with speaker segments and word-level timestamps
- **srt** — SubRip subtitles with `[Speaker]` prefix
- **vtt** — WebVTT with `<v Speaker>` voice cues

## License

BSD 2-Clause. Copyright 2026 The Daniel Morante Company, Inc.
