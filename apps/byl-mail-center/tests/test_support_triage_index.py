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
