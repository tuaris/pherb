"""
Tests for examples/pherb-diarize.py.

Run: python3 -m unittest discover -s tests
"""

import contextlib
import importlib.util
import io
import os
import unittest
from types import SimpleNamespace

SCRIPT = os.environ.get("PHERB_DIARIZE") or os.path.join(
    os.path.dirname(os.path.abspath(__file__)), "..", "examples", "pherb-diarize.py")
spec = importlib.util.spec_from_file_location("pherb_diarize", SCRIPT)
pd = importlib.util.module_from_spec(spec)
spec.loader.exec_module(pd)


class FakePipeline:
    """Windows of 10 seconds, 1 second apart, as in pyannote's own settings."""

    def __init__(self, clustering):
        self._segmentation = SimpleNamespace(duration=10.0, step=1.0)
        self.values = {"clustering": clustering, "segmentation": {"min_duration_off": 0.0}}

    def parameters(self, instantiated):
        return {name: dict(values) for name, values in self.values.items()}

    def instantiate(self, parameters):
        self.values = parameters


class Step(unittest.TestCase):
    def test_short_recordings_keep_the_step_of_pyannote(self):
        self.assertEqual([0.1, 0.1, 0.25, 0.25], [pd.choose_step(seconds) for seconds in (5, 119.9, 120, 3600)])

    def test_brief_speakers_need_fewer_windows(self):
        pipeline = FakePipeline({"method": "centroid", "min_cluster_size": 12, "threshold": 0.7})
        pd.set_step(pipeline, 0.25)
        self.assertEqual(2.5, pipeline._segmentation.step)
        self.assertEqual({"method": "centroid", "min_cluster_size": 5, "threshold": 0.7}, pipeline.values["clustering"])
        self.assertEqual({"min_duration_off": 0.0}, pipeline.values["segmentation"])

    def test_the_step_of_pyannote_changes_nothing(self):
        pipeline = FakePipeline({"min_cluster_size": 12})
        pd.set_step(pipeline, 0.1)
        self.assertEqual((1.0, 12), (pipeline._segmentation.step, pipeline.values["clustering"]["min_cluster_size"]))

    def test_models_without_that_limit_work(self):
        pipeline = FakePipeline({"threshold": 0.6})
        pd.set_step(pipeline, 0.25)
        self.assertEqual((2.5, {"threshold": 0.6}), (pipeline._segmentation.step, pipeline.values["clustering"]))

class Progress(unittest.TestCase):
    def test_progress_only_grows(self):
        calls = [("segmentation", 0, 4), ("segmentation", 4, 4), ("segmentation", None, None), ("speaker_counting", None, None),
                 ("embeddings", 0, 2), ("embeddings", 1, 2), ("embeddings", 2, 2), ("discrete_diarization", None, None)]
        output = io.StringIO()
        with contextlib.redirect_stdout(output):
            for step, completed, total in calls:
                pd.report_progress(step, None, file={}, total=total, completed=completed)
        self.assertEqual([0, 25, 25, 60, 95], [int(line.split("=")[1].strip(" %")) for line in output.getvalue().splitlines()])


if __name__ == "__main__":
    unittest.main()
