# Pherb

A self-hosted media pipeline for speech and video. Pherb runs each job through the stages of a pipeline, on your own server and without a GPU.

| Pipeline | Input | Results |
|---|---|---|
| `transcribe` | A recording | Transcript with speakers and word times, as JSON, SRT or WebVTT |
| `caption` | A video with English speech | The video with captions in its picture, and the captions as SRT and WebVTT |
| `narrate` | An English text | The text read aloud as WAV, and subtitles as SRT and WebVTT |

## Architecture

```
Client → WebDAV (upload) → POST /api/v1/jobs → NATS JetStream
         ↓
         pherb-consumer starts each stage when its inputs are ready:

         transcribe:  convert → whisper ─┬→ align ─┬→ finalize → deliver
                              → pyannote ┴─────────┘
         caption:     extract → whisper → align → captions → video
         narrate:     script → speech → align → subtitles
```

The files in `pipelines/` define which stages a pipeline has and what each one reads. The stage types are in `classes/Pherb/StageTypes.class.php`. Quick ones run in the consumer. The others run on a generic `pherb-worker` (Zig), which can be deployed in separate jails, or on other hosts that reach NATS and the shared audio folder. A worker takes messages from NATS, runs its configured command, and reports back.

## Components

- **pherb-consumer** (PHP): runs the pipelines. It owns all paths and decides when a stage starts.
- **pherb-worker** (Zig): runs one command for one stage type, set in `worker.conf`.
- **pherb-api** (PHP): REST API to submit, follow, cancel and retry jobs.
- **examples/**: scripts for the stages that need one: diarization, alignment, speech and delivery.

## Requirements

- PHP 8.4+ with curl, json, pcntl, pdo_mysql, posix
- MariaDB 10.11+
- NATS Server with JetStream
- ffmpeg, for captions with libass, x264 and the font Noto Sans
- whisper.cpp (for transcription stage)
- pyannote.audio + PyTorch (for diarization stage)
- torchaudio (for the alignment stage, which `caption` and `narrate` need)
- [ptts](https://github.com/gradium-ai/xn-ptts) with the model Phonon 31M (for the speech stage of `narrate`)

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

To caption a video:

```sh
curl -X POST http://localhost/api/v1/jobs \
  -H 'Content-Type: application/json' \
  -d '{"pipeline": "caption", "inputs": {"video": "talk.mp4"}, "options": {"highlight": true}}'
```

To read a text aloud:

```sh
curl -X POST http://localhost/api/v1/jobs \
  -H 'Content-Type: application/json' \
  -d '{"pipeline": "narrate", "text": "Pherb reads this aloud.", "options": {"pronounce": {"Pherb": "Ferb"}}}'
```

## API Endpoints

| Method | Path | Description |
|--------|------|-------------|
| POST | /api/v1/jobs | Submit a job |
| GET | /api/v1/jobs/{id} | Get the status of a job and the progress of its stages |
| GET | /api/v1/jobs/{id}/artifacts | List the results of a job |
| GET | /api/v1/jobs | List recent jobs |
| POST | /api/v1/jobs/{id}/retry | Continue a failed job at the stage that failed |
| POST | /api/v1/jobs/{id}/cancel | Stop a job |
| GET | /api/v1/pipelines | List the pipelines |
| GET | /api/v1/health | Health check, including NATS |
| GET | /api/v1/metrics | Prometheus metrics |

## Job Options

`doc/openapi.yaml` describes every option. Three depend on the Whisper model:

- **language** and **task**: a model with `.en` in its name knows only English. Another language, or `"task": "translate"`, needs a model such as `medium`. Without a language, such a model detects it.
- **align** works only for a transcript of English speech.

The API refuses a job whose options cannot work. With `callback_url`, Pherb reports when the job is completed, failed or cancelled. The hosts it may name are in `settings.ini`, and so are the folders that `delivery` may copy to. Both lists are empty at first.

The pipeline `caption` has its own options: **position** (`bottom`, `top`, `middle`), **size** (`small`, `medium`, `large`) and **highlight** (the spoken word in color). Of the others it takes `model`, `models_dir`, `language`, `prompt` and `threads`. Names that Whisper should spell correctly belong in `prompt`.

The pipeline `narrate` takes up to 50,000 characters, about an hour of speech. A blank line makes a longer pause. Its options are **voice**, the name of a voice on the server, and **pronounce**, which gives words another pronunciation and leaves the subtitles as written.

The API refuses requests that a browser sends from a website, unless `settings.ini` lists the website.

## Output Formats

- **json**: full transcript with speaker segments and word-level timestamps
- **srt**: SubRip subtitles with `[Speaker]` prefix
- **vtt**: WebVTT with `<v Speaker>` voice cues

## License

BSD 2-Clause. Copyright 2026 The Daniel Morante Company, Inc.
