from contextlib import closing
from pathlib import Path
import sqlite3
import tempfile
import unittest

from support_triage_index import run_batch


class FixtureStore:
    def __init__(self, db):
        self.db = db

    def require(self, connection, actor, mailbox, operation):
        if (actor, mailbox, operation) != ('erp-18', 'a'*32, 'can_read'):
            raise PermissionError()

    def open(self, value, *scope):
        return value


class SupportIndexTest(unittest.TestCase):
    def test_restart_replay_and_no_bodies(self):
        with tempfile.TemporaryDirectory() as root:
            db = Path(root) / 'mail.sqlite3'
            ack = Path(root) / 'ack.sqlite3'
            store = FixtureStore(db)
            with closing(sqlite3.connect(db)) as conn, conn:
                conn.executescript('''
                CREATE TABLE mailbox (id TEXT,kind TEXT,config BLOB,enabled INTEGER);
                CREATE TABLE meta (name TEXT);
                CREATE TABLE message (id TEXT, raw BLOB, mailbox_id TEXT);
                CREATE TABLE message_order_time (message_id TEXT,sort_at INTEGER);
                CREATE TABLE inbox_uid (mailbox_id TEXT,message_id TEXT,folder TEXT);
                ''')
                conn.execute('INSERT INTO mailbox VALUES(?,?,?,?)',
                             ('a'*32,'personal','{"address":"support@beyourlover.com"}',1))
                for n, mailbox, folder in [(1, 'a'*32, 'INBOX'), (2, 'a'*32, 'Sent'), (3, 'b'*32, 'INBOX')]:
                    ident = str(n)*32
                    conn.execute('INSERT INTO message VALUES(?,?,?)', (ident, b'Subject: fixture\r\n\r\nBODY_SECRET', mailbox))
                    conn.execute('INSERT INTO message_order_time VALUES(?,100)', (ident,))
                    conn.execute('INSERT INTO inbox_uid VALUES(?,?,?)', (mailbox, ident, folder))
            remote = {}

            def receive(rows):
                for row in rows:
                    remote.setdefault(row['id'], row)
                return [row['id'] for row in rows]

            def lost_receipt(rows):
                receive(rows)
                raise TimeoutError()

            with self.assertRaises(TimeoutError):
                run_batch(store, 'a'*32, 'erp-18', ack, lost_receipt)
            self.assertEqual(2, run_batch(FixtureStore(db), 'a'*32, 'erp-18', ack, receive))
            self.assertEqual(0, run_batch(FixtureStore(db), 'a'*32, 'erp-18', ack, receive))
            self.assertTrue(all(type(row['received_at']) is int for row in remote.values()))
            self.assertEqual(['inbox', 'sent'], [r['direction'] for r in remote.values()])
            self.assertEqual({'id', 'received_at', 'direction', 'subject'}, set(remote['1'*32]))
            self.assertNotIn('BODY_SECRET', str(remote))
            with self.assertRaises(PermissionError):
                run_batch(store, 'b'*32, 'erp-18', ack, receive)


class SupportReplyProjectionTest(unittest.TestCase):
    def setUp(self):
        from mail_store import Store
        from support_incremental_policy import Activation

        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        root = directory.name
        self.box = "a" * 32
        self.actor = "erp-18"
        self.store = Store(Path(root) / "archive", b"x" * 32)
        self.ack = Path(root) / "ack.sqlite3"
        self.activation = Activation.from_uidnext(7, 20)
        self.store.configure("owner", self.box, "support@beyourlover.com", "fixture", "personal", True, admin=True)
        self.store.grant("owner", self.box, self.actor, True, False, False)
        self.store.observe_epoch(self.box, "INBOX", 7, "2026-12-17")
        self.v1 = []

    def ingest(self, uid, message_id, extra="", subject="same fixture", epoch=7):
        raw = (f"Subject: {subject}\r\nMessage-ID: <{message_id}@example.invalid>\r\n"
               f"From: not-erp@example.invalid\r\n{extra}\r\nPRIVATE FIXTURE CONTENT {uid}").encode()
        self.store.ingest_uid(self.box, "INBOX", epoch, uid, raw, advance=False)
        with closing(sqlite3.connect(self.store.db)) as conn:
            return conn.execute("SELECT message_id FROM inbox_uid WHERE mailbox_id=? AND folder='INBOX' AND epoch=? AND uid=?",
                                (self.box, epoch, uid)).fetchone()[0]

    def v1_ack(self, only_id=None):
        def receive(rows):
            self.v1.extend(rows)
            return [r["id"] for r in rows]
        return run_batch(self.store, self.box, self.actor, self.ack, receive, only_id=only_id)

    def project(self, exchange, **options):
        from support_reply_projection import run_reply_batch
        return run_reply_batch(self.store, self.box, self.actor, self.ack, exchange,
                               **({"enabled": True, "peer_version": 2, "activation": self.activation} | options))

    @staticmethod
    def accept(packet):
        return {"version": 2, "accepted": [row["id"] for row in packet["rows"]]}

    def test_same_archive_parent_and_no_provider_assertion_or_v1_change(self):
        parent = self.ingest(19, "root")
        child = self.ingest(20, "child", "In-Reply-To: <root@example.invalid>\r\n"
                           "Authentication-Results: fake.example.invalid; dmarc=pass\r\n")
        no_parent = self.ingest(21, "other")
        self.assertEqual(self.project(self.accept, enabled=False), 0)
        self.assertEqual(self.project(self.accept, peer_version=1), 0)
        self.assertFalse(self.ack.exists())
        self.assertEqual(self.v1_ack(only_id=parent), 1)
        self.assertEqual(self.project(self.accept), 0)  # Child has not been committed to v1.
        self.assertEqual(self.v1_ack(), 2)
        self.assertTrue(all(set(r) == {"id", "received_at", "direction", "subject"} for r in self.v1))
        receipts = []
        def capture(packet):
            receipts.append(packet)
            return self.accept(packet)
        self.assertEqual(self.project(capture), 2)
        self.assertEqual(receipts, [{"version": 2, "rows": [
            {"id": child, "parent_id": parent, "sender_verified": False},
            {"id": no_parent, "parent_id": None, "sender_verified": False},
        ]}])
        self.assertEqual(self.project(capture), 0)
        self.assertNotIn("example.invalid", str(receipts))
        self.assertNotIn("PRIVATE", str(receipts))

    def test_unknown_missing_duplicate_or_conflicting_parent_do_not_resolve(self):
        self.ingest(10, "ambiguous")
        self.ingest(11, "ambiguous")
        root = self.ingest(12, "root")
        self.ingest(13, "different")
        cases = (
            (20, "unknown-child", "In-Reply-To: <missing@example.invalid>\r\n"),
            (21, "references-only", "References: <root@example.invalid>\r\n"),
            (22, "duplicate-parent", "In-Reply-To: <ambiguous@example.invalid>\r\n"),
            (23, "conflicting", "In-Reply-To: <root@example.invalid>\r\nReferences: <different@example.invalid>\r\n"),
            (24, "duplicate-header", "In-Reply-To: <root@example.invalid>\r\nIn-Reply-To: <root@example.invalid>\r\n"),
            (25, "multiple-tokens", "In-Reply-To: <root@example.invalid> <different@example.invalid>\r\n"),
        )
        children = [self.ingest(*row) for row in cases]
        self.assertEqual(self.v1_ack(), 10)
        packets = []
        self.assertEqual(self.project(lambda p: packets.append(p) or self.accept(p)), len(children))
        self.assertEqual([r["id"] for r in packets[0]["rows"]], children)
        self.assertTrue(all(r["parent_id"] is None for r in packets[0]["rows"]))
        self.assertNotIn(root, str(packets))

    def test_invalid_receipt_frozen_replay_and_epoch_gate(self):
        self.ingest(18, "root")
        self.ingest(20, "child", "In-Reply-To: <root@example.invalid>\r\n")
        self.ingest(21, "child2")
        self.v1_ack()
        attempts = []
        def incomplete(packet):
            attempts.append(packet)
            return {"version": 2, "accepted": list(reversed(self.accept(packet)["accepted"]))}
        with self.assertRaisesRegex(RuntimeError, "acknowledgement"):
            self.project(incomplete)
        def lost(packet):
            attempts.append(packet)
            raise TimeoutError()
        with self.assertRaises(TimeoutError):
            self.project(lost)
        self.ingest(22, "root")  # Replay cannot silently change the staged decision.
        self.assertEqual(self.project(lambda p: attempts.append(p) or self.accept(p)), 2)
        self.assertEqual(len(attempts), 3)
        self.assertEqual(attempts[0], attempts[1])
        self.assertEqual(attempts[0], attempts[2])
        self.store.observe_epoch(self.box, "INBOX", 8, None)
        with self.assertRaisesRegex(RuntimeError, "epoch changed"):
            self.project(self.accept)

    def test_sent_parent_resolves_only_unique_indexed_inbound_reference(self):
        first = self.ingest(18, "first")
        sent = b"Subject: reply\r\nMessage-ID: <sent@example.invalid>\r\nIn-Reply-To: <first@example.invalid>\r\n\r\nSENT"
        self.store.ingest_uid(self.box, "Sent", 11, 1, sent)
        child = self.ingest(20, "child-to-sent", "In-Reply-To: <sent@example.invalid>\r\nReferences: <first@example.invalid> <sent@example.invalid>\r\n")
        self.v1_ack(only_id=first)
        self.v1_ack(only_id=child)
        packets=[]
        self.assertEqual(self.project(lambda p:packets.append(p) or self.accept(p)),1)
        self.assertEqual(packets[0]["rows"], [{"id":child,"parent_id":first,"sender_verified":False}])

    def test_bounded_batches_walk_current_inbox_uid_and_skip_sent(self):
        historical = self.ingest(19, "historical")
        expected = [self.ingest(i, f"item-{i}") for i in range(20, 73)]
        self.store.ingest_uid(self.box, "Sent", 11, 1, b"Message-ID: <sent@example.invalid>\r\n\r\nSENT FIXTURE")
        self.assertEqual(self.v1_ack(), 50)
        self.assertEqual(self.v1_ack(), 5)
        batches = []
        def capture(packet):
            batches.append([r["id"] for r in packet["rows"]])
            return self.accept(packet)
        self.assertEqual(self.project(capture), 50)
        self.assertEqual(self.project(capture), 3)
        self.assertEqual(self.project(capture), 0)
        self.assertNotIn(historical, batches[0])
        self.assertEqual(batches, [expected[:50], expected[50:]])
