#!/usr/local/bin/python3
"""
pherb-diarize.py: speaker diarization wrapper for pherb-worker

Uses pyannote.audio 3.x Pipeline API to perform speaker diarization.
Writes JSON output in the format expected by the Pherb consumer.

Usage: pherb-diarize.py <audio_path> <output_path> [threads]

The progress in percent is printed for pherb-worker.

Environment variables (optional):
    HF_TOKEN          HuggingFace auth token (for gated models)
    PYANNOTE_MODEL    model name (default: pyannote/speaker-diarization-3.1)
    PYANNOTE_STEP     distance between the windows pyannote looks at, as a part of their length
                        (default: 0.25, or 0.1 for recordings under 2 minutes). 0.1 is pyannote's
                        own, and takes 2.5 times longer.
"""

import json
import os
import sys


def limit_threads(count):
    """Limit the math libraries. They read this once, when they are imported."""
    os.environ["OMP_NUM_THREADS"] = str(int(count))


def choose_step(seconds):
    """A short recording has so few windows that two odd ones would count as another person."""
    return 0.25 if seconds >= 120 else 0.1


def set_step(pipeline, step):
    """Change the distance between windows, which have a fixed length.

    pyannote ignores a voice that it finds in too few windows. That number shrinks with the
    number of windows, so that somebody who speaks briefly is still found.
    """
    segmentation = pipeline._segmentation
    change = segmentation.step / (step * segmentation.duration)
    segmentation.step = step * segmentation.duration
    parameters = pipeline.parameters(instantiated=True)
    size = parameters.get("clustering", {}).get("min_cluster_size")
    if size:
        parameters["clustering"]["min_cluster_size"] = max(1, round(size * change))
        pipeline.instantiate(parameters)


def report_progress(step, _, file=None, total=None, completed=None):
    """pyannote calls this. Finding out who a voice belongs to takes most of the time."""
    first, share = {"segmentation": (0, 25), "embeddings": (25, 70)}.get(step, (0, 0))
    if share and total:
        # pyannote counts whole batches, so the last one can go beyond the total
        print(f"progress = {int(first + share * min(1, completed / total))}%", flush=True)


def main():
    if len(sys.argv) < 3:
        print("Usage: pherb-diarize.py <audio_path> <output_path> [threads]", file=sys.stderr)
        sys.exit(1)

    audio_path = sys.argv[1]
    output_path = sys.argv[2]
    if len(sys.argv) > 3:
        limit_threads(sys.argv[3])

    if not os.path.exists(audio_path):
        print(f"Audio file not found: {audio_path}", file=sys.stderr)
        sys.exit(1)

    model_name = os.environ.get("PYANNOTE_MODEL", "pyannote/speaker-diarization-3.1")
    hf_token = os.environ.get("HF_TOKEN") or None

    from pyannote.audio import Audio, Pipeline

    pipeline = Pipeline.from_pretrained(model_name, token=hf_token)

    set_step(pipeline, float(os.environ.get("PYANNOTE_STEP") or choose_step(Audio().get_duration(audio_path))))

    result = pipeline(audio_path, hook=report_progress)

    # pyannote 4.x returns DiarizeOutput dataclass; 3.x returns Annotation directly
    if hasattr(result, 'speaker_diarization'):
        diarization = result.speaker_diarization
    else:
        diarization = result

    segments = []
    for turn, _, speaker in diarization.itertracks(yield_label=True):
        segments.append({
            "start": round(turn.start, 3),
            "end": round(turn.end, 3),
            "speaker": speaker,
        })

    output = {"segments": segments}

    os.makedirs(os.path.dirname(output_path), exist_ok=True)
    with open(output_path, "w") as f:
        json.dump(output, f)

    print(f"Diarization complete: {len(segments)} segments written to {output_path}")


if __name__ == "__main__":
    main()
