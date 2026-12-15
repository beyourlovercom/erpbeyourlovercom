import os
import shutil
import sqlite3
import tempfile
from pathlib import Path
import unittest
from concurrent.futures import ThreadPoolExecutor
from mail_store import Store

class TestStore(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.key = os.urandom(32)
        self.store = Store(self.root / "mail", self.key)
        self.store.seed_test_grant("m1", "actor-1", send=True)
        self.store.seed_test_grant("m2", "actor-2", send=True)

    def tearDown(self):
        self.tmp.cleanup()

    def test_isolated_store(self):
        other = Store(self.root / "other", self.key)
        self.assertTrue(self.store.health())
        self.assertTrue(other.health())
        self.assertNotEqual(self.store.db, other.db)
        with self.assertRaises(PermissionError):
            other.enqueue("actor-1","m1","k",b"fixture")

    def test_enqueue_idempotency(self):
        job = self.store.enqueue("actor-1","m1","k",b"fixture")
        self.assertEqual(job, self.store.enqueue("actor-1","m1","k",b"fixture"))
        with self.assertRaises(ValueError):
            self.store.enqueue("actor-1","m1","k",b"changed")
        self.assertEqual("queued", Store(self.root/"mail", self.key).state("actor-1","m1",job))

    def test_acl_and_revocation(self):
        job = self.store.enqueue("actor-1","m1","k",b"fixture")
        with self.assertRaises(PermissionError):
            self.store.enqueue("actor-2","m1","k",b"fixture")
        with self.assertRaises(PermissionError):
            self.store.state("actor-2","m1",job)
        self.store.seed_test_grant("m1","actor-1",read=True,send=False)
        self.assertFalse(self.store.claim(job))
        self.assertEqual("queued",self.store.state("actor-1","m1",job))

    def test_single_claim_under_concurrency(self):
        job = self.store.enqueue("actor-1","m1","k",b"fixture")
        with ThreadPoolExecutor(max_workers=4) as pool:
            result = list(pool.map(lambda _: self.store.claim(job),range(8)))
        self.assertEqual(1,sum(result))

    def test_uncertain_restart_not_resent(self):
        job = self.store.enqueue("actor-1","m1","k",b"fixture")
        self.assertTrue(self.store.claim(job))
        reopened = Store(self.root/"mail", self.key)
        self.assertEqual(1,reopened.recover_after_exclusive_stop())
        self.assertEqual("uncertain",reopened.state("actor-1","m1",job))
        self.assertFalse(reopened.claim(job))
        self.assertEqual(0,reopened.recover_after_exclusive_stop())

    def test_accepted_not_requeued(self):
        job = self.store.enqueue("actor-1","m1","k",b"fixture")
        self.assertTrue(self.store.claim(job))
        self.store.finish(job,"accepted")
        self.assertEqual("accepted",self.store.state("actor-1","m1",job))
        self.assertFalse(self.store.claim(job))

    def test_durable_payload_after_restart(self):
        job = self.store.enqueue("actor-1","m1","k",b"fixture")
        reopened = Store(self.root/"mail", self.key)
        self.assertTrue(reopened.claim(job))
        self.assertEqual(b"fixture",reopened.claimed_payload(job))
        reopened.finish(job,"accepted")
        with self.assertRaises(KeyError):
            reopened.claimed_payload(job)

    def test_claimed_payload_rechecks_grant(self):
        job = self.store.enqueue("actor-1","m1","k",b"fixture")
        self.assertTrue(self.store.claim(job))
        self.store.seed_test_grant("m1","actor-1",read=True,send=False)
        with self.assertRaises(PermissionError):
            self.store.claimed_payload(job)
        self.assertEqual("sending",self.store.state("actor-1","m1",job))

    def test_uid_epoch_and_duplicate(self):
        self.assertTrue(self.store.ingest_uid("m1","INBOX",1,7,b"synthetic mail"))
        self.assertFalse(self.store.ingest_uid("m1","INBOX",1,7,b"synthetic mail"))
        with self.assertRaises(ValueError):
            self.store.ingest_uid("m1","INBOX",1,7,b"changed")
        self.assertTrue(self.store.ingest_uid("m1","INBOX",2,7,b"new epoch"))

    def test_attachment_scope_and_integrity(self):
        ident = self.store.put_attachment("actor-1","m1",b"synthetic")
        self.assertEqual(b"synthetic",self.store.get_attachment("actor-1","m1",ident))
        with self.assertRaises(PermissionError):
            self.store.get_attachment("actor-2","m1",ident)
        with self.assertRaises(KeyError):
            self.store.get_attachment("actor-2","m2",ident)
        (self.store.files/ident).write_bytes(b"tamper")
        with self.assertRaises(ValueError):
            self.store.get_attachment("actor-1","m1",ident)

    def test_quiesced_snapshot_restore(self):
        # No worker or writer runs during this synthetic snapshot.
        ident = self.store.put_attachment("actor-1","m1",b"fixture")
        job = self.store.enqueue("actor-1","m1","k",b"fixture")
        target = self.root/"restored"
        target.mkdir(mode=0o700)
        with sqlite3.connect(str(self.store.db)) as source, sqlite3.connect(str(target/"mail-center.sqlite3")) as dest:
            source.backup(dest)
        shutil.copytree(self.store.files,target/"attachments")
        (target/"mail-center.sqlite3").chmod(0o600)
        restored = Store(target, self.key)
        self.assertTrue(restored.health())
        self.assertEqual("queued",restored.state("actor-1","m1",job))
        self.assertEqual(b"fixture",restored.get_attachment("actor-1","m1",ident))
