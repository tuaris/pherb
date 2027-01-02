#!/usr/local/bin/python3
"""
pherb-align.py: forced word-level alignment wrapper for pherb-worker

Uses torchaudio's forced alignment utilities (wav2vec2-based) to produce
precise word-level timestamps from a transcript and audio file.

Usage: pherb-align.py <audio_path> <output_path> [threads] [transcript_path]

The transcript is the JSON output of whisper. Without transcript_path it is
<job_id>.whisper.json next to output_path, whose name starts with the job ID.
The progress in percent is printed for pherb-worker.

Output: {"words": [{"word", "start", "end"}, ...]} with exactly one entry per
whisper token, in order. The consumer pairs entries with tokens by position.
"start" and "end" are left out for tokens that could not be aligned, which makes
the consumer keep whisper's own times.

The acoustic model only knows A-Z and the apostrophe:
    letters       aligned directly, accents removed first
    digits, $, %  aligned to a wildcard that matches any speech
    punctuation   not spoken, placed at the end of the preceding token

Long recordings are processed in windows, so memory use stays flat. Whisper's
own times only decide which tokens to look for in a window.
"""

import json
import math
import os
import re
import sys
import unicodedata
from typing import NamedTuple, Optional

WHITESPACE = " \t\n\r\0\x0b"  # what PHP trim() removes in the consumer
SPECIAL_TOKEN = re.compile(r"\[.*\]|>{2,}")  # [_BEG_], [_TT_208], ..., >> for a new speaker
APOSTROPHES = str.maketrans("\u2018\u2019", "''")
SEPARATOR = "|"

# Acoustic model geometry, in samples: one frame per STRIDE, each seeing FIELD.
SAMPLE_RATE, STRIDE, FIELD = 16000, 320, 400
FRAMES_PER_SECOND = SAMPLE_RATE // STRIDE
MODEL_CORE = 30 * SAMPLE_RATE  # samples kept from each model window
MODEL_CONTEXT = 5 * SAMPLE_RATE  # extra samples on both sides, discarded
ALIGN_WINDOW = 120 * FRAMES_PER_SECOND  # frames aligned at once
ALIGN_MARGIN = 30 * FRAMES_PER_SECOND  # end of a window that is aligned again

UNALIGNED = ()  # time of a token that did not fit in the audio


class Token(NamedTuple):
    text: str
    starts_word: bool
    start: Optional[float] = None  # whisper's estimate, in seconds


def read_tokens(whisper_data):
    """Return the Tokens matching the consumer's word list."""
    tokens = []
    for seg in whisper_data.get("transcription", whisper_data.get("segments", [])):
        if "tokens" in seg:
            for i, token in enumerate(seg["tokens"]):
                raw = token.get("text", "")
                text = raw.strip(WHITESPACE)
                if text and text != "[BLANK_AUDIO]":
                    # A token without a leading space continues the previous word.
                    offset = token.get("offsets", {}).get("from")
                    tokens.append(Token(text, i == 0 or raw[0] in WHITESPACE,
                                        None if offset is None else offset / 1000))
        elif "words" in seg:
            for w in seg["words"]:
                text = w.get("word", w.get("text", "")).strip(WHITESPACE)
                tokens.append(Token(text, True, w.get("start")))
        elif "text" in seg:
            tokens.extend(Token(word, True, seg.get("start")) for word in seg["text"].split())
    return tokens


def normalize(text):
    """Uppercase, without accents; only dashes remain of an unspoken token."""
    if SPECIAL_TOKEN.fullmatch(text):
        return ""
    text = unicodedata.normalize("NFKD", text.translate(APOSTROPHES))
    text = "".join(c for c in text if not unicodedata.combining(c)).upper()
    if any(is_spoken(c) for c in text):
        return text
    return "".join(c for c in text if is_dash(c))


def is_spoken(char):
    return char.isalnum() or char in "%&@#" or unicodedata.category(char) in ("Sc", "Sm")


def is_dash(char):
    return unicodedata.category(char) == "Pd"


def build_targets(tokens, labels, continued=False, blank=0):
    """Return (targets, owners).

    targets are label indexes, with len(labels) as the wildcard. owners holds
    the token indexes each target belongs to; it is empty for separators.
    continued means that other words come before these tokens.
    """
    index = {c: i for i, c in enumerate(labels) if i != blank and c != SEPARATOR}
    separator, wildcard = labels.index(SEPARATOR), len(labels)
    targets, owners = [], []
    boundary = False
    for n, token in enumerate(tokens):
        boundary = boundary or token.starts_word
        for char in normalize(token.text):
            if is_dash(char):
                boundary = True  # "well-known" is spoken as two words
                continue
            target = index.get(char)
            if target is None:
                if not is_spoken(char):
                    continue
                target = wildcard
            if boundary and (targets or continued):
                targets.append(separator)
                owners.append([])
            boundary = False
            if target == wildcard and targets and targets[-1] == wildcard:
                # "2026" or "3" + "." + "5": one stretch of unknown speech.
                if n not in owners[-1]:
                    owners[-1].append(n)
                continue
            targets.append(target)
            owners.append([n])
    return targets, owners


def frames_needed(targets):
    """CTC needs a frame per target and a blank between equal neighbours."""
    return len(targets) + sum(a == b for a, b in zip(targets, targets[1:]))


def target_spans(path, blank=0):
    """Collapse a frame-by-frame CTC path into [start, end) frame spans."""
    spans, previous = [], blank
    for frame, label in enumerate(path):
        if label != blank:
            if label == previous:
                spans[-1][1] = frame + 1
            else:
                spans.append([frame, frame + 1])
        previous = label
    return spans


def token_times(count, targets, owners, spans, speech, wildcard):
    """Return one (start, end) frame pair per token, or None for unspoken ones.

    speech tells for each frame whether the model hears a letter there. The
    wildcard also matches silence, so its spans are trimmed with it.
    """
    if len(spans) != len(targets):
        raise RuntimeError(f"alignment returned {len(spans)} spans for {len(targets)} targets")
    times = [None] * count
    for target, tokens, (start, end) in zip(targets, owners, spans):
        if target == wildcard:
            heard = [f for f in range(start, end) if speech[f]]
            start, end = (heard[0], heard[-1] + 1) if heard else (start, start + 1)
        share = (end - start) / max(len(tokens), 1)
        for k, n in enumerate(tokens):
            low, high = start + k * share, start + (k + 1) * share
            times[n] = (times[n][0], high) if times[n] else (low, high)
    return times


def place_unspoken(times):
    """Give unspoken tokens the end of the token before, or the first start.

    UNALIGNED tokens become None.
    """
    last = next((t[0] for t in times if t), None)
    placed = []
    for t in times:
        if t:
            last = t[1]
        if t == UNALIGNED or last is None:
            placed.append(None)
        else:
            placed.append(t or (last, last))
    return placed


def report_progress(percent):
    print(f"progress = {int(percent)}%", flush=True)


def model_windows(samples):
    """Yield (start, stop, skip, keep): the samples to feed and frames to use."""
    total = (samples - FIELD) // STRIDE + 1
    for core in range(0, total * STRIDE, MODEL_CORE):
        start = max(0, core - MODEL_CONTEXT)
        stop = min(samples, core + MODEL_CORE + MODEL_CONTEXT)
        keep = min(MODEL_CORE // STRIDE, total - core // STRIDE)
        yield start, stop, (core - start) // STRIDE, keep


def compute_logits(model, waveform):
    """Run the model over a [1, samples] tensor; return [frames, labels]."""
    import torch

    if waveform.shape[1] < FIELD:
        waveform = torch.nn.functional.pad(waveform, (0, FIELD - waveform.shape[1]))
    parts = []
    for start, stop, skip, keep in model_windows(waveform.shape[1]):
        logits, _ = model(waveform[:, start:stop])
        parts.append(logits[0, skip:skip + keep].cpu())
        report_progress(90 * stop / waveform.shape[1])
    return torch.cat(parts)


def align_window(logits, tokens, labels, continued=False, blank=0):
    """Align tokens to a [frames, labels] tensor; return frame pairs.

    Returns None when there are too few frames for the tokens.
    """
    import torch
    import torchaudio

    targets, owners = build_targets(tokens, labels, continued, blank)
    if not targets:
        return [None] * len(tokens)
    if frames_needed(targets) > len(logits):
        return None

    log_probs = torch.log_softmax(logits, dim=-1)
    best, best_label = log_probs.max(dim=-1, keepdim=True)
    speech = (best_label != blank) & (best_label != labels.index(SEPARATOR))
    path, _ = torchaudio.functional.forced_align(
        torch.cat([log_probs, best], dim=-1).unsqueeze(0),
        torch.tensor([targets], dtype=torch.int32),
        blank=blank,
    )
    return token_times(len(tokens), targets, owners, target_spans(path[0].tolist(), blank),
                       speech[:, 0].tolist(), len(labels))


def align(logits, tokens, labels, window=ALIGN_WINDOW, margin=ALIGN_MARGIN, aligner=align_window):
    """Align all tokens, one stretch of audio at a time; return frame pairs.

    The words near the end of a window may belong to audio beyond it. They are
    dropped and aligned again in the next window, which starts where the last
    kept word ended.
    """
    total, count = len(logits), len(tokens)
    if any(t.start is None for t in tokens):
        window = total  # no estimate of which tokens a window holds
    times, frame = [], 0
    while len(times) < count:
        first, stop = len(times), min(total, frame + window)
        last = count
        if stop < total:
            last = first
            while last < count and tokens[last].start * FRAMES_PER_SECOND < stop:
                last += 1
            if last == first:  # nothing is said here
                frame = min(int(tokens[first].start * FRAMES_PER_SECOND), total) - margin
                continue

        found = aligner(logits[frame:stop], tokens[first:last], labels, any(times))
        if found is None:  # more text than speech, such as words whisper made up
            times.extend([UNALIGNED] * (last - first))
            frame = max(frame, stop - margin)
            continue
        found = [t and (t[0] + frame, t[1] + frame) for t in found]
        if stop == total:
            times.extend(found)
            break

        limit = stop - margin
        cuts = [n for n in range(1, last - first + 1)
                if first + n == count or tokens[first + n].starts_word]
        reliable = next((n for n, t in enumerate(found) if t and t[1] > limit), len(found))
        keep = max((n for n in cuts if n <= reliable), default=0)
        if not any(found):
            keep = len(found)
        elif not keep:
            start = next(t[0] for t in found if t)
            later = int(min(start, limit)) - margin
            if later > frame:  # the first word is near the end: look from closer by
                frame = later
                continue
            keep = min(cuts, default=len(found))
        times.extend(found[:keep])
        frame = max([frame] + [math.ceil(t[1]) for t in found[:keep] if t])
    return place_unspoken(times)


def limit_threads(count):
    """Limit the math libraries. They read this once, when they are imported."""
    os.environ["OMP_NUM_THREADS"] = str(int(count))


def write_words(path, words):
    os.makedirs(os.path.dirname(path) or ".", exist_ok=True)
    with open(path, "w") as f:
        json.dump({"words": words}, f)


def main():
    if len(sys.argv) < 3:
        print("Usage: pherb-align.py <audio_path> <output_path> [threads] [transcript_path]", file=sys.stderr)
        sys.exit(1)

    audio_path = sys.argv[1]
    output_path = sys.argv[2]
    if len(sys.argv) > 3:
        limit_threads(sys.argv[3])

    if not os.path.exists(audio_path):
        print(f"Audio file not found: {audio_path}", file=sys.stderr)
        sys.exit(1)

    output_dir = os.path.dirname(output_path)
    job_id = os.path.basename(output_path).split(".")[0]
    whisper_path = sys.argv[4] if len(sys.argv) > 4 else os.path.join(output_dir, f"{job_id}.whisper.json")

    if not os.path.exists(whisper_path):
        print(f"Whisper output not found: {whisper_path}", file=sys.stderr)
        sys.exit(1)

    with open(whisper_path, encoding="utf-8", errors="replace") as f:
        tokens = read_tokens(json.load(f))

    if not tokens:
        write_words(output_path, [])
        print("Nothing is said in this recording")
        return

    import torch
    import torchaudio

    device = torch.device("cuda" if torch.cuda.is_available() else "cpu")

    waveform, sample_rate = torchaudio.load(audio_path)
    bundle = torchaudio.pipelines.WAV2VEC2_ASR_BASE_960H
    if sample_rate != SAMPLE_RATE:
        waveform = torchaudio.functional.resample(waveform, sample_rate, SAMPLE_RATE)

    model = bundle.get_model().to(device)
    with torch.inference_mode():
        logits = compute_logits(model, waveform.to(device))
        times = align(logits, tokens, bundle.get_labels())

    words_out = []
    for token, span in zip(tokens, times):
        word = {"word": token.text}
        if span:
            word["start"] = round(span[0] / FRAMES_PER_SECOND, 3)
            word["end"] = round(span[1] / FRAMES_PER_SECOND, 3)
        words_out.append(word)

    write_words(output_path, words_out)
    aligned = sum(1 for t in times if t)
    print(f"Alignment complete: {aligned} of {len(words_out)} words timed, written to {output_path}")


if __name__ == "__main__":
    main()
