"""
Tests for the thread limit of examples/pherb-diarize.py and examples/pherb-align.py.

Run: python3 -m unittest discover -s tests
"""

import json
import os
import subprocess
import sys
import tempfile
import unittest

EXAMPLES = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "examples")
# Stands in for the math libraries: tells the limit in force when it is imported, then quits
REPORT = "import os, sys; print('limit', os.environ.get('OMP_NUM_THREADS')); sys.exit(0)"


class ThreadLimit(unittest.TestCase):
    def limit(self, script, *arguments):
        with tempfile.TemporaryDirectory() as folder:
            audio = os.path.join(folder, "job.convert.wav")
            for name, content in (("torch.py", REPORT), ("pyannote.py", REPORT), ("job.convert.wav", ""),
                                  ("job.whisper.json", json.dumps({"transcription": [{"tokens": [{"text": " hi"}]}]}))):
                with open(os.path.join(folder, name), "w") as f:
                    f.write(content)
            environment = {k: v for k, v in os.environ.items() if k != "OMP_NUM_THREADS"}
            run = subprocess.run(
                [sys.executable, os.path.join(EXAMPLES, script), audio, os.path.join(folder, "job.out.json"), *arguments],
                env=environment | {"PYTHONPATH": folder}, capture_output=True, text=True, timeout=30)
            return run.stdout.strip() or run.stderr

    def test_limit_is_set_before_the_libraries_load(self):
        for script in ("pherb-diarize.py", "pherb-align.py"):
            self.assertEqual("limit 6", self.limit(script, "6"), script)

    def test_without_a_number_the_libraries_decide(self):
        for script in ("pherb-diarize.py", "pherb-align.py"):
            self.assertEqual("limit None", self.limit(script), script)

class Transcript(unittest.TestCase):
    def run_align(self, folder, *arguments):
        run = subprocess.run([sys.executable, os.path.join(EXAMPLES, "pherb-align.py"), os.path.join(folder, "a.wav"), os.path.join(folder, "j.align.json"), "1", *arguments],
                             capture_output=True, text=True, timeout=30)
        return run

    def test_given_transcript_is_read_and_may_be_empty(self):
        with tempfile.TemporaryDirectory() as folder:
            for name, content in (("a.wav", ""), ("said.json", '{"transcription": []}')):
                with open(os.path.join(folder, name), "w") as f:
                    f.write(content)
            self.assertIn("j.whisper.json", self.run_align(folder).stderr)
            self.assertEqual(0, self.run_align(folder, os.path.join(folder, "said.json")).returncode)
            with open(os.path.join(folder, "j.align.json")) as f:
                self.assertEqual({"words": []}, json.load(f))


if __name__ == "__main__":
    unittest.main()
