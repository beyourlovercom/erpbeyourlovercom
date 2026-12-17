"""R5 portable archive isolation; Windows ACL/SCM restore is a separate gate."""
from contextlib import closing
from pathlib import Path
import shutil
import sqlite3
import tempfile
import unittest

from backup_stream import encrypt_archive, verified_archive
from cryptography.exceptions import InvalidTag
from five_source_topology import SOURCES
from mail_store import Store
from test_protocols import mail


class ExmailArchiveIsolationTest(unittest.TestCase):
    def test_five_canonical_archives_cannot_be_opened_with_other_source_key(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp).resolve()
            for i, source in enumerate(SOURCES, 1):
                store_key, backup_key = bytes([i]) * 32, bytes([i + 10]) * 32
                store = Store(root / source, store_key)
                mailbox = store.provision(f"erp-{i}", source + "@example.test", "fixture", "personal", 30)
                store.observe_epoch(mailbox, "INBOX", i, "2026-12-01")
                store.ingest_uid(mailbox, "INBOX", i, i + 20, mail(), advance=True)
                archive = root / (source + ".enc")
                with closing(sqlite3.connect(store.db)) as live:
                    snapshot = root / (source + "-snapshot.sqlite")
                    with closing(sqlite3.connect(snapshot)) as dst:
                        live.backup(dst)
                encrypt_archive([("mail-center.sqlite3", snapshot)], backup_key, archive)
                wrong_key = bytes([(i % len(SOURCES)) + 11]) * 32
                with self.assertRaises(InvalidTag), verified_archive(archive, wrong_key, root):
                    self.fail("A different mailbox backup key opened its archive")
                restored = root / (source + "-verified.sqlite")
                with verified_archive(archive, backup_key, root) as z:
                    self.assertEqual(z.namelist(), ["mail-center.sqlite3"])
                    with z.open("mail-center.sqlite3") as src, restored.open("xb") as dst:
                        shutil.copyfileobj(src, dst)
                with closing(sqlite3.connect(restored)) as db:
                    self.assertEqual(db.execute("PRAGMA integrity_check").fetchone(), ("ok",))
                    self.assertEqual(db.execute("SELECT id FROM mailbox").fetchall(), [(mailbox,)])
                    self.assertEqual(db.execute("SELECT last_uid FROM folder_cursor").fetchone(), (i + 20,))
                    self.assertEqual(db.execute("SELECT COUNT(*) FROM message").fetchone(), (1,))
            self.assertFalse((root / "vita").exists())
            self.assertFalse((root / "greta").exists())
