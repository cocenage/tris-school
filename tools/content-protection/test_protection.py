"""Registry and control-flow tests without model downloads. Not robustness tests."""
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch
from types import SimpleNamespace
import protection as p


class FakeImage:
    def __init__(self, path):
        self.path = Path(path)

    def save(self, path, **kwargs):
        Path(path).write_bytes(self.path.read_bytes())


class FakeEngine:
    def encode(self, cover, code, **kwargs):
        return SimpleNamespace(save=lambda path, **kw: Path(path).write_bytes(code.encode()))

    def decode(self, photo, **kwargs):
        s = photo.path.read_bytes().decode()
        return s, len(s) == 61 and set(s) <= {"0", "1"}, 1


class PilotTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        for directory in ("copies", "originals"):
            (self.root / directory).mkdir()
        self.source = self.root / "source.jpg"
        self.source.write_bytes(b"synthetic-original")
        for target, value in (("storage", lambda: self.root),
                              ("image", FakeImage),
                              ("engine", FakeEngine)):
            patcher = patch.object(p, target, value)
            patcher.start()
            self.addCleanup(patcher.stop)

    def issue(self, account="qa-1"):
        return p.issue(SimpleNamespace(image=str(self.source), account=account, material="article-1"))

    def test_issue_cache_and_account_isolation(self):
        first = self.issue()
        self.assertEqual(first["status"], "issued")
        second = self.issue()
        self.assertEqual(second["status"], "cached")
        self.assertEqual(first["code"], second["code"])
        self.assertNotEqual(first["code"], self.issue("qa-2")["code"])
        self.assertEqual(self.source.read_bytes(), b"synthetic-original")
        match = p.verify(SimpleNamespace(image=first["file"]))
        self.assertEqual(match["account"], "qa-1")
        self.assertTrue(match["exact_file"])

    def test_no_mark_and_unknown_mark(self):
        self.assertEqual(p.verify(SimpleNamespace(image=str(self.source)))["status"], "not_detected")
        self.source.write_bytes(b"1" * 61)
        self.assertEqual(p.verify(SimpleNamespace(image=str(self.source)))["status"], "unregistered")

    def test_corrupted_cache_is_not_reused(self):
        first = self.issue()
        Path(first["file"]).write_bytes(b"broken")
        with self.assertRaises(ValueError):
            self.issue()

    def test_failed_self_verification_leaves_no_copy_or_record(self):
        with patch.object(p, "code_from", return_value=None):
            with self.assertRaises(ValueError):
                self.issue()
        self.assertEqual(list((self.root / "copies").iterdir()), [])
        with p.registry(self.root) as db:
            self.assertEqual(db.execute("SELECT COUNT(*) FROM copies").fetchone()[0], 0)


if __name__ == "__main__":
    unittest.main()
