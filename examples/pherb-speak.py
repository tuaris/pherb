#!/usr/local/bin/python3
"""
pherb-speak.py: reads a script aloud with Phonon, for pherb-worker

Usage: pherb-speak.py <model_dir> <script> <wav> <transcript> [threads] [voice] [pronounce]

model_dir holds the Phonon model, and more voices as voices/<name>.safetensors.
pronounce is a JSON object that maps words to the way they are said. The
transcript keeps the words as they are written.

The command "ptts" speaks the script in pieces of a few sentences, several at
once. Blank lines in the script make a longer pause. The progress in percent is
printed for pherb-worker.

The transcript has the form of whisper's JSON output, with one token per word.
Its times are estimates from the length of the words, for the alignment to correct.
"""

import array
import json
import os
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import wave
from concurrent.futures import ThreadPoolExecutor

PIECE_LETTERS_MAX = 300
PIECE_THREADS = 2  # more pieces at once are faster than more threads for each
PAUSE = 0.35  # seconds between pieces
PARAGRAPH_PAUSE = 0.8
EDGE = 0.06  # seconds of quiet kept around a piece
QUIET = 200  # of 32767

SENTENCE_END = re.compile(r"(?<=[.!?\u2026])[\"')\u201d\u2019]*\s+")


def split_script(text):
    """Return the pieces to speak as (words, pause after them in seconds)."""
    pieces = []
    for paragraph in re.split(r"\n\s*\n", text.replace("\r\n", "\n")):
        groups = []
        start = 0
        ends = [m.end() for m in SENTENCE_END.finditer(paragraph)] + [len(paragraph)]
        for end in ends:
            words = paragraph[start:end].split()
            start = end
            if groups and len(" ".join(groups[-1] + words)) <= PIECE_LETTERS_MAX:
                groups[-1] += words
            elif words:
                groups.append(words)
        groups = [words for words in groups if any(c.isalnum() for c in " ".join(words))]
        pieces += [(words, PAUSE) for words in groups[:-1]] + [(words, PARAGRAPH_PAUSE) for words in groups[-1:]]
    return pieces


def pronounce(text, spoken):
    """Replace whole words by the way they are said."""
    if not spoken:
        return text
    words = "|".join(re.escape(word) for word in sorted(spoken, key=len, reverse=True))
    return re.sub(rf"(?<!\w)({words})(?!\w)", lambda m: spoken[m[1]], text)


def find_voice(model, name):
    if name in ("", "default"):
        return None
    path = os.path.join(model, "voices", os.path.basename(name) + ".safetensors")
    if not os.path.exists(path):
        sys.exit(f"This server has no voice '{name}'")
    return path


def find_program():
    """Return the path of ptts. A service that starts at boot has no /usr/local/bin in PATH."""
    path = os.environ.get("PATH", os.defpath) + os.pathsep + "/usr/local/bin"
    return shutil.which("ptts", path=path) or sys.exit("The program 'ptts' is not installed")


def say(text, path, model, voice, threads):
    """Speak a text into a WAV file."""
    command = [find_program(), "--model", model, "--quant", "q8", "--device", "cpu", "--lang", "en",
               "--threads", str(threads), "-o", path]
    if voice:
        command += ["--voice", voice]
    result = subprocess.run(command + ["--", text], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                            stderr=subprocess.PIPE, text=True, errors="replace")
    if result.returncode:
        raise RuntimeError(f"ptts failed: {result.stderr.strip()[-1000:]}")


def read_speech(path):
    """Return (samples without the quiet at both ends, sample rate)."""
    with wave.open(path) as w:
        if w.getnchannels() != 1 or w.getsampwidth() != 2:
            raise RuntimeError("ptts wrote an unexpected sound format")
        rate = w.getframerate()
        samples = array.array("h", w.readframes(w.getnframes()))
    step = rate // 100
    loud = [n for n in range(0, len(samples), step) if max(map(abs, samples[n:n + step])) > QUIET]
    if not loud:
        raise RuntimeError("ptts wrote no speech")
    edge = int(EDGE * rate)
    return samples[max(0, loud[0] - edge):loud[-1] + step + edge], rate


def estimate_tokens(words, start, end):
    """Divide the time of a piece between its words, in milliseconds."""
    total = sum(len(word) + 1 for word in words)
    tokens, letters = [], 0
    for word in words:
        begin = start + (end - start) * letters / total
        letters += len(word) + 1
        tokens.append({"text": " " + word, "p": 1.0, "offsets": {
            "from": round(begin * 1000), "to": round((start + (end - start) * letters / total) * 1000)}})
    return tokens


def join(pieces, sounds, wav_path):
    """Write the sounds with pauses between them. Return the segments of the transcript."""
    segments, position = [], 0
    with wave.open(wav_path, "wb") as out:
        for number, ((words, pause), (samples, rate)) in enumerate(zip(pieces, sounds)):
            if number == 0:
                out.setnchannels(1)
                out.setsampwidth(2)
                out.setframerate(rate)
            tokens = estimate_tokens(words, position / rate, (position + len(samples)) / rate)
            segments.append({"text": " " + " ".join(words), "tokens": tokens, "offsets": {
                "from": tokens[0]["offsets"]["from"], "to": tokens[-1]["offsets"]["to"]}})
            silence = bytes(2 * int(pause * rate))
            out.writeframes(samples.tobytes() + silence)
            position += len(samples) + len(silence) // 2
    return segments


def speak(pieces, spoken, model, voice, threads):
    """Yield the sound of each piece in order."""
    each = min(PIECE_THREADS, threads)
    with tempfile.TemporaryDirectory(prefix="pherb-speak-") as folder, ThreadPoolExecutor(threads // each) as pool:
        def run(number):
            path = os.path.join(folder, f"{number}.wav")
            say(pronounce(" ".join(pieces[number][0]), spoken), path, model, voice, each)
            sound = read_speech(path)
            os.unlink(path)
            return sound

        try:
            for number, sound in enumerate(pool.map(run, range(len(pieces))), 1):
                print(f"progress = {99 * number // len(pieces)}%", flush=True)
                yield sound
        finally:
            pool.shutdown(wait=True, cancel_futures=True)


def main():
    if len(sys.argv) < 5:
        sys.exit("Usage: pherb-speak.py <model_dir> <script> <wav> <transcript> [threads] [voice] [pronounce]")
    # An exception, so that the temporary folder is removed
    signal.signal(signal.SIGTERM, lambda *_: sys.exit("Stopped"))
    model, script, wav_path, transcript_path = sys.argv[1:5]
    threads, voice, spoken = (sys.argv[5:8] + ["1", "", "{}"][len(sys.argv[5:8]):])
    with open(script, encoding="utf-8") as f:
        pieces = split_script(f.read())
    if not pieces:
        sys.exit("The script has no words")
    sounds = speak(pieces, json.loads(spoken), model, find_voice(model, voice), max(1, int(threads)))
    segments = join(pieces, sounds, wav_path)
    with open(transcript_path, "w", encoding="utf-8") as f:
        json.dump({"transcription": segments}, f, ensure_ascii=False)
    print(f"Spoke {len(pieces)} pieces, {segments[-1]['offsets']['to'] / 1000:.1f} seconds")


if __name__ == "__main__":
    main()
