"""
Tests for examples/pherb-align.py.

Run: python3 -m unittest discover -s tests
The forced alignment tests are skipped where torchaudio is not installed.
"""

import importlib.util
import os
import unittest

SCRIPT = os.environ.get("PHERB_ALIGN") or os.path.join(
    os.path.dirname(os.path.abspath(__file__)), "..", "examples", "pherb-align.py")
spec = importlib.util.spec_from_file_location("pherb_align", SCRIPT)
pa = importlib.util.module_from_spec(spec)
spec.loader.exec_module(pa)

LABELS = tuple("-|ETAONIHSRDLUMWCFGYPBVK'XJQZ")  # WAV2VEC2_ASR_BASE_960H
STAR = len(LABELS)

try:
    import torch
    import torchaudio  # noqa: F401
except ImportError:
    torch = None


def whisper(*segments):
    return {"transcription": [{"tokens": [{"text": t} for t in seg]} for seg in segments]}


def spell(targets):
    return "".join("*" if t == STAR else LABELS[t] for t in targets)


def targets_for(*texts):
    return spell(pa.build_targets(pa.read_tokens(whisper(texts)), LABELS)[0])


class SpeakerMarks(unittest.TestCase):
    def test_arrows_are_not_spoken(self):
        self.assertEqual(targets_for(" hi", " there"), targets_for(" hi", " >>", " there"))

    def test_a_single_arrow_is_spoken(self):
        self.assertIn("*", targets_for(" x", " >", " y"))


class ReadTokens(unittest.TestCase):
    def test_keeps_every_token_the_consumer_keeps(self):
        data = whisper(["[_BEG_]", " Hi", ",", " ", "", "[BLANK_AUDIO]", " B", "SD", ".", "[_TT_9]"], [" Yes"])
        self.assertEqual([t.text for t in pa.read_tokens(data)],
                         ["[_BEG_]", "Hi", ",", "B", "SD", ".", "[_TT_9]", "Yes"])

    def test_word_starts(self):
        tokens = pa.read_tokens(whisper([" B", "SD"], ["x"]))
        self.assertEqual([(t.text, t.starts_word) for t in tokens],
                         [("B", True), ("SD", False), ("x", True)])

    def test_words_format_keeps_positions(self):
        data = {"segments": [{"words": [{"word": "a"}, {"word": ""}, {"text": " b "}]}]}
        self.assertEqual([t.text for t in pa.read_tokens(data)], ["a", "", "b"])

    def test_whisper_start_times(self):
        data = {"transcription": [{"tokens": [{"text": " a", "offsets": {"from": 1500}}, {"text": "b"}]}]}
        self.assertEqual([t.start for t in pa.read_tokens(data)], [1.5, None])


class BuildTargets(unittest.TestCase):
    def test_targets(self):
        cases = {
            (" Hello", ",", " world", "."): "HELLO|WORLD",
            ("[_BEG_]", " Hi", "[_TT_208]"): "HI",
            (" Free", "B", "SD"): "FREEBSD",
            (" don", "\u2019", "t"): "DONT",
            (" don\u2019t",): "DON'T",
            (" caf\u00e9",): "CAFE",
            (" 16", " cores"): "*|CORES",
            (" 20", "26"): "*",
            (" 3", ".", "5"): "*",
            (" $", "5", " million"): "*|MILLION",
            (" B", "2", "B"): "B*B",
            (" 1", " 2"): "*|*",
            (" well", "-", "known"): "WELL|KNOWN",
            (" well-known",): "WELL|KNOWN",
            (" -", " Yeah"): "YEAH",
            (" ...", "!", "[_TT_1]"): "",
        }
        for texts, expected in cases.items():
            with self.subTest(texts=texts):
                self.assertEqual(targets_for(*texts), expected)

    def test_continued_tokens_start_with_a_separator(self):
        for text, starts_word, expected in (("a", True, "|A"), ("7", True, "|*"), ("a", False, "A")):
            with self.subTest(text=text, starts_word=starts_word):
                targets, owners = pa.build_targets([pa.Token(text, starts_word)], LABELS, True)
                self.assertEqual(spell(targets), expected)
                self.assertEqual(len(owners), len(targets))

    def test_never_targets_blank(self):
        text = "".join(chr(c) for c in range(32, 0x2100))
        targets, _ = pa.build_targets([pa.Token(text, True)], LABELS)
        self.assertNotIn(0, targets)


class TokenTimes(unittest.TestCase):
    def times(self, texts, path, speech=None):
        tokens = pa.read_tokens(whisper(texts))
        targets, owners = pa.build_targets(tokens, LABELS)
        ids = [0 if c == "-" else STAR if c == "*" else LABELS.index(c) for c in path]
        return pa.place_unspoken(pa.token_times(
            len(tokens), targets, owners, pa.target_spans(ids),
            speech or [c not in "-|" for c in path], STAR))

    def test_repeated_separator_frames_do_not_shift_words(self):
        self.assertEqual(self.times([" A", " B", " C"], "A|||B--||C"), [(0, 1), (4, 5), (9, 10)])

    def test_punctuation_follows_previous_token(self):
        self.assertEqual(self.times(["[_BEG_]", " A", ",", " B", "."], "--A|-BB-"),
                         [(2, 2), (2, 3), (3, 3), (5, 7), (7, 7)])

    def test_wildcard_is_trimmed_to_speech(self):
        speech = [f in (3, 6) for f in range(10)]
        self.assertEqual(self.times([" 7"], "**********", speech), [(3, 7)])

    def test_number_split_over_tokens_shares_the_span(self):
        self.assertEqual(self.times([" 20", "26"], "-****-"), [(1, 3), (3, 5)])

    def test_mismatch_is_an_error(self):
        with self.assertRaises(RuntimeError):
            self.times([" A", " B"], "A--")


class ModelWindows(unittest.TestCase):
    def test_windows_cover_every_frame_once(self):
        core, context = pa.MODEL_CORE, pa.MODEL_CONTEXT
        for samples in (400, 719, 720, 16000, core - 1, core, core + 1, core + 400,
                        core + context, 3 * core + 12345, 100 * core + 7):
            with self.subTest(samples=samples):
                frames = []
                for start, stop, skip, keep in pa.model_windows(samples):
                    self.assertEqual(start % pa.STRIDE, 0)
                    self.assertLessEqual(stop - start, core + 2 * context)
                    produced = (stop - start - pa.FIELD) // pa.STRIDE + 1
                    self.assertLessEqual(skip + keep, produced)
                    self.assertGreater(keep, 0)
                    first = start // pa.STRIDE + skip
                    frames.extend(range(first, first + keep))
                self.assertEqual(frames, list(range((samples - pa.FIELD) // pa.STRIDE + 1)))


class AlignInWindows(unittest.TestCase):
    """Drives align() with a stand-in for the aligner that knows the truth."""

    def run_align(self, truth, total, window=100, margin=20, estimate=lambda s: s):
        """truth: [(text, starts_word, start, end)] in frames, start None if unspoken."""
        fps = pa.FRAMES_PER_SECOND
        last, tokens = 0, []
        for n, (_, starts_word, start, _) in enumerate(truth):
            last = last if start is None else start
            tokens.append(pa.Token(str(n), starts_word, max(0, estimate(last)) / fps))
        self.windows = []

        def aligner(frames, chunk, labels, continued):
            low, high = frames[0], frames[-1] + 1
            self.windows.append((low, high))
            found = []
            for token in chunk:
                _, _, start, end = truth[int(token.text)]
                if start is None:
                    found.append(None)
                elif start >= low and end <= high:
                    found.append((start - low, end - low))
                else:  # squeezed in at the edge, as a real aligner would do
                    found.append((high - low - 1, high - low))
            return found

        times = pa.align(range(total), tokens, LABELS, window, margin, aligner)
        for (low, high) in self.windows:
            self.assertLessEqual(high - low, window)
        self.assertEqual(len(times), len(truth))
        return times

    def check(self, truth, total, **options):
        times = self.run_align(truth, total, **options)
        for t, (_, _, start, end) in zip(times, truth):
            if start is not None:
                self.assertEqual(t, (start, end))
        self.assertEqual([t[0] for t in times], sorted(t[0] for t in times))

    def test_steady_speech(self):
        self.check([("w", True, n * 10, n * 10 + 7) for n in range(200)], 2000)
        self.assertGreater(len(self.windows), 20)

    def test_inaccurate_estimates(self):
        words = [("w", True, n * 10, n * 10 + 7) for n in range(200)]
        for shift in (-15, 15):
            with self.subTest(shift=shift):
                self.check(words, 2000, estimate=lambda s: s + shift)

    def test_long_silence(self):
        words = [("w", True, s, s + 5) for s in (3, 12, 900, 910, 1700)]
        self.check(words, 2000)

    def test_unspoken_tokens_between_windows(self):
        truth = []
        for n in range(100):
            truth += [("w", True, n * 15, n * 15 + 9), (",", False, None, None)]
        self.check([("[_BEG_]", True, None, None)] + truth, 1500)

    def test_word_pieces_stay_in_one_window(self):
        truth = [("w", n % 3 == 0, n * 7, n * 7 + 6) for n in range(210)]
        self.check(truth, 1500)

    def test_word_longer_than_a_window_still_ends(self):
        truth = [("w", n == 0, n * 7, n * 7 + 6) for n in range(60)]
        self.assertTrue(all(self.run_align(truth, 500)))

    def test_only_unspoken_tokens(self):
        truth = [(".", False, None, None)] * 5
        self.assertEqual(self.run_align(truth, 1000), [None] * 5)

    def test_text_that_does_not_fit_keeps_whisper_times(self):
        tokens = [pa.Token(str(n), True, n * 0.5) for n in range(40)]  # one per 25 frames

        def aligner(frames, chunk, labels, continued):
            if any(10 <= int(t.text) < 14 for t in chunk):
                return None
            return [(int(t.text) * 25 - frames[0], int(t.text) * 25 - frames[0] + 5) for t in chunk]

        times = pa.align(range(1000), tokens, LABELS, 100, 20, aligner)
        self.assertEqual(len(times), 40)
        self.assertTrue(all(t is None for t in times[10:14]))
        self.assertEqual(times[0], (0, 5))
        self.assertEqual(times[-1], (975, 980))

    def test_without_estimates_everything_is_one_window(self):
        tokens = [pa.Token("a", True), pa.Token("b", True)]
        seen = []
        pa.align(range(1000), tokens, LABELS, 100, 20,
                 lambda frames, chunk, labels, continued: seen.append(len(frames)) or [(1, 2), (3, 4)])
        self.assertEqual(seen, [1000])


@unittest.skipUnless(torch, "torchaudio is not installed")
class ForcedAlign(unittest.TestCase):
    def align(self, texts, heard):
        """heard spells what the model hears, one label per frame."""
        return pa.align(self.logits(heard), pa.read_tokens(whisper(texts)), LABELS)

    def logits(self, heard):
        logits = torch.zeros(len(heard), len(LABELS))
        for frame, char in enumerate(heard):
            logits[frame, LABELS.index(char)] = 12.0
        return logits

    def test_punctuation_and_digits(self):
        heard = "--HI--||-S-I-X-|-T-O-P--"
        times = self.align(["[_BEG_]", " Hi", ",", " 6", " top", ".", "[_TT_5]"], heard)
        self.assertEqual(times[1], (2, 4))
        self.assertEqual(times[2], (4, 4))
        self.assertEqual(times[3], (9, 14))
        self.assertEqual(times[4], (17, 22))
        self.assertEqual(times[5], (22, 22))

    def test_windows_match_whole_file(self):
        words = ["CAT", "SIX", "TOP", "AND", "RED"]
        heard, tokens = "", []
        for n in range(300):
            word = words[n * n % 5]
            tokens += [pa.Token(word.lower(), True, len(heard) / pa.FRAMES_PER_SECOND),
                       pa.Token(",", False, len(heard) / pa.FRAMES_PER_SECOND)]
            heard += "-".join(word) + "-|" + "-" * (n % 7)
        logits = self.logits(heard)
        whole = pa.align(logits, tokens, LABELS, window=len(heard))
        self.assertEqual(pa.align(logits, tokens, LABELS, window=300, margin=80), whole)

    def test_stitched_model_output(self):
        def model(samples):  # a frame reports the first sample it sees
            return samples.unfold(1, pa.FIELD, pa.STRIDE)[:, :, :1], None

        wave = torch.arange(2 * pa.MODEL_CORE + 54321, dtype=torch.float64).unsqueeze(0)
        torch.testing.assert_close(pa.compute_logits(model, wave), model(wave)[0][0], rtol=0, atol=0)
        self.assertEqual(pa.compute_logits(model, wave[:, :10]).shape[0], 1)

    def test_frames_needed_matches_the_aligner(self):
        for text in ("HELLO", "AAA", "CAT"):
            need = pa.frames_needed(pa.build_targets([pa.Token(text, True)], LABELS)[0])
            token = [pa.Token(text, True)]
            self.assertIsNotNone(pa.align_window(self.logits("-" * need), token, LABELS))
            self.assertIsNone(pa.align_window(self.logits("-" * (need - 1)), token, LABELS))

    def test_made_up_ending(self):
        heard = "-C-A-T-|-" * 40
        tokens = [pa.Token("cat", True, n * 9 / 50) for n in range(40)]
        tokens += [pa.Token(w, True, 7.1) for w in ("thanks", "for", "watching", ".")]
        times = pa.align(self.logits(heard), tokens, LABELS, window=120, margin=30)
        self.assertEqual(len(times), 44)
        self.assertTrue(all(times[:35]))

    def test_only_punctuation(self):
        self.assertEqual(self.align([" ...", "!"], "-----"), [None, None])


if __name__ == "__main__":
    unittest.main()
