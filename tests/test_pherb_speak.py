"""
Tests for examples/pherb-speak.py, with a stand-in for ptts.

Run: python3 -m unittest discover -s tests
"""

import importlib.util
import json
import os
import subprocess
import sys
import tempfile
import unittest
import wave
from unittest import mock

SCRIPT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "examples", "pherb-speak.py")
spec = importlib.util.spec_from_file_location("pherb_speak", SCRIPT)
ps = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ps)

# Writes a tone of 10 ms per letter between two silent seconds, and notes the text
PTTS = """#!%s
import array, os, sys, wave
text = sys.argv[-1]
if "broken" in text:
    sys.exit("no luck")
with open(os.environ["SAID"], "a") as f:
    f.write(text + "\\n")
quiet = array.array("h", [0] * 24000)
with wave.open(sys.argv[sys.argv.index("-o") + 1], "wb") as w:
    w.setnchannels(1); w.setsampwidth(2); w.setframerate(24000)
    w.writeframes((quiet + array.array("h", [9000, -9000] * 120 * len(text)) + quiet).tobytes())
""" % sys.executable


class Split(unittest.TestCase):
    def test_every_word_is_kept_and_pieces_stay_short(self):
        text = "One two three. " * 100 + "\n\nDr. Who said \"no.\" Then left!"
        pieces = ps.split_script(text)
        self.assertEqual(text.split(), [word for words, _ in pieces for word in words])
        self.assertLessEqual(max(len(" ".join(words)) for words, _ in pieces), ps.PIECE_LETTERS_MAX)
        self.assertEqual([ps.PARAGRAPH_PAUSE] * 2, [pause for _, pause in pieces if pause != ps.PAUSE])

    def test_line_breaks_within_a_paragraph_are_spaces(self):
        self.assertEqual([(["a", "b"], ps.PARAGRAPH_PAUSE)], ps.split_script("a\r\nb\r\n"))

    def test_what_cannot_be_said_is_left_out(self):
        self.assertEqual([["Hi"]], [words for words, _ in ps.split_script("***\n\nHi\n\n---\n\n")])
        self.assertEqual([], ps.split_script(" \n\n ... "))

    def test_whole_words_are_pronounced(self):
        self.assertEqual("Ferb, Pherbs and C plus plus", ps.pronounce("Pherb, Pherbs and C++", {"Pherb": "Ferb", "C++": "C plus plus"}))
        self.assertEqual("b a", ps.pronounce("a b", {"a": "b", "b": "a"}))


class Program(unittest.TestCase):
    def test_it_is_found_with_the_path_of_a_service(self):
        with mock.patch.dict(os.environ, {"PATH": "/sbin:/bin:/usr/sbin:/usr/bin"}), \
                mock.patch.object(ps.shutil, "which", return_value="/usr/local/bin/ptts") as which:
            self.assertEqual("/usr/local/bin/ptts", ps.find_program())
        self.assertIn("/usr/local/bin", which.call_args.kwargs["path"].split(":"))

    def test_a_missing_program_is_reported(self):
        with mock.patch.object(ps.shutil, "which", return_value=None):
            self.assertRaisesRegex(SystemExit, "not installed", ps.find_program)


class Run(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.dir = folder.name
        os.mkdir(f"{self.dir}/tmp")
        with open(f"{self.dir}/ptts", "w") as f:
            f.write(PTTS)
        os.chmod(f"{self.dir}/ptts", 0o755)

    def speak(self, text, *options):
        with open(f"{self.dir}/script", "w") as f:
            f.write(text)
        environment = {**os.environ, "PATH": f"{self.dir}:{os.environ['PATH']}", "SAID": f"{self.dir}/said", "TMPDIR": f"{self.dir}/tmp"}
        result = subprocess.run([sys.executable, SCRIPT, self.dir, f"{self.dir}/script", f"{self.dir}/wav", f"{self.dir}/json", *options],
                                env=environment, capture_output=True, text=True)
        self.assertEqual([], os.listdir(f"{self.dir}/tmp"))
        return result

    def test_speech_and_transcript_match(self):
        result = self.speak("Pherb speaks.\n\nAgain.", "4", "", '{"Pherb": "Ferb"}')
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("progress = 99%", result.stdout)
        with open(f"{self.dir}/said") as f:
            self.assertEqual(["Again.", "Ferb speaks."], sorted(f.read().splitlines()))
        with open(f"{self.dir}/json") as f:
            segments = json.load(f)["transcription"]
        self.assertEqual([[" Pherb", " speaks."], [" Again."]], [[t["text"] for t in s["tokens"]] for s in segments])
        # The silence around the tones is cut, and the pause is in between
        first = 0.12 + 2 * ps.EDGE
        self.assertAlmostEqual(first, segments[0]["offsets"]["to"] / 1000, delta=0.02)
        self.assertAlmostEqual(first + ps.PARAGRAPH_PAUSE, segments[1]["offsets"]["from"] / 1000, delta=0.02)
        with wave.open(f"{self.dir}/wav") as w:
            self.assertAlmostEqual(segments[1]["offsets"]["to"] / 1000 + ps.PARAGRAPH_PAUSE, w.getnframes() / w.getframerate(), delta=0.02)

    def test_failures_are_reported(self):
        self.assertIn("no luck", self.speak("Fine.\n\nThis is broken.").stderr)
        self.assertIn("no voice 'nobody'", self.speak("Fine.", "1", "nobody").stderr)
        self.assertIn("no words", self.speak("...").stderr)


if __name__ == "__main__":
    unittest.main()
