import hashlib
import tempfile
from pathlib import Path
import unittest
from unittest.mock import patch
from types import SimpleNamespace
from support_incremental_identity import load_identity


class SupportIncrementalIdentityTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.source = self.root / "support_read_sidecar.py"
        self.identity = f"ARCHIVE = Path({str(self.root)!r})\nENTROPY = b'fixture-only'\nMAILBOX = {'a'*32!r}\n"

    def test_reader_module_is_never_executed(self):
        self.source.write_text("raise RuntimeError('must not import service')\n" + self.identity, encoding="utf-8")
        with patch("support_incremental_identity.find_spec", return_value=SimpleNamespace(
                origin=str(self.source), submodule_search_locations=None)):
            self.assertEqual((self.root, b"fixture-only", "a"*32), load_identity())

    def test_existing_sha256_label_is_derived_without_executing_module(self):
        self.source.write_text("raise RuntimeError('must not import service')\n" +
            self.identity.replace("b'fixture-only'", "hashlib.sha256(b'fixture-only').digest()"), encoding="utf-8")
        self.assertEqual((self.root, hashlib.sha256(b"fixture-only").digest(), "a"*32), load_identity(self.source))

    def test_duplicate_or_executable_values_rejected(self):
        for source in (self.identity + "MAILBOX = 'b' * 32\n",
                       self.identity.replace("b'fixture-only'", "get_entropy()"),
                       self.identity.replace("b'fixture-only'", "hashlib.sha1(b'fixture-only').digest()"),
                       self.identity.replace("b'fixture-only'", "hashlib.sha256(get_entropy()).digest()"),
                       self.identity.replace("Path(", "other_function(")):
            with self.subTest():
                self.source.write_text(source, encoding="utf-8")
                with self.assertRaises(RuntimeError):
                    load_identity(self.source)

    def test_missing_relative_or_invalid_values_rejected(self):
        for source in (self.identity.split("MAILBOX")[0],
                       self.identity.replace(repr(str(self.root)), repr("relative")),
                       self.identity.replace("a"*32, "not-a-mailbox")):
            with self.subTest():
                self.source.write_text(source, encoding="utf-8")
                with self.assertRaises(RuntimeError):
                    load_identity(self.source)
        with patch("support_incremental_identity.find_spec", return_value=None):
            with self.assertRaises(RuntimeError):
                load_identity()
