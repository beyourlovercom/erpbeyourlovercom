from contextlib import closing
import os
from pathlib import Path
import sqlite3
from tempfile import TemporaryDirectory
import unittest

from mail_store import Store
from protocols import SyncFailure
from support_incremental import activate_once, run_once

BOX = "a" * 32
RAW = b"Subject: synthetic confirmation\r\n\r\nPRIVATE FIXTURE BODY"

class Provider:
    epoch = 10
    fetched = []
    def __init__(self, *args, **kwargs): pass
    def __enter__(self): return self
    def __exit__(self, *args): self.logout()
    def login(self, address, password):
        assert address == "support@beyourlover.com"
        return "OK", []
    def select(self, folder, readonly):
        assert folder.strip('"') == 'INBOX' and readonly
        return "OK", []
    def response(self, tag):
        return tag, [str(self.epoch if tag=="UIDVALIDITY" else 101).encode()]
    def logout(self): pass
    def uid(self, cmd, *args):
        if cmd == "SEARCH":
            assert args in ((None, "UID", "101:*"), (None, "UID", "104:*"))
            return "OK", [b"90 99 101 103"] # lower UIDs deliberately include provider over-inclusive range
        ident = int(args[0])
        assert ident >= 101
        if args[1] == "(UID RFC822.SIZE)":
            return "OK", [f"1 (UID {ident} RFC822.SIZE {len(RAW)})".encode()]
        assert args[1] == "(UID BODY.PEEK[])"
        type(self).fetched.append(ident)
        if ident == 101:
            return "OK", [] # malformed; recorded as pending without stopping 103
        return "OK", [(f"1 (UID {ident} BODY[] {{{len(RAW)}}}".encode(), RAW), b")"]

class SupportIncremental(unittest.TestCase):
    def test_cutover_pending_replay_rollover(self):
        Provider.epoch = 10
        Provider.fetched = []
        with TemporaryDirectory() as td:
            root = Path(td)
            store = Store(root/"archive", os.urandom(32))
            store.configure("owner",BOX,"support@beyourlover.com","fixture","personal",True,admin=True)
            store.grant("owner",BOX,"erp-18",True,False,False)
            store.observe_epoch(BOX,"INBOX",10,"2026-12-17")
            store.ingest_uid(BOX,"INBOX",10,90,b"Subject: history\r\n\r\nretain",advance=True)
            state = root/"private.sqlite3"
            guard = lambda: None
            act = activate_once(store,BOX,"erp-18",state,guard,factory=Provider)
            self.assertEqual((act.epoch,act.floor),(10,100))
            with self.assertRaises(RuntimeError): activate_once(store,BOX,"erp-18",state,guard,factory=Provider)
            accepted = {}
            def receiver(rows):
                accepted.update((r["id"],r) for r in rows)
                return [r["id"] for r in rows]
            def lost_ack(rows):
                receiver(rows)
                raise TimeoutError()
            with self.assertRaises(TimeoutError): run_once(store,BOX,"erp-18",state,guard,lost_ack,factory=Provider)
            result = run_once(store,BOX,"erp-18",state,guard,receiver,factory=Provider)
            self.assertEqual(result["projected"],1)
            self.assertEqual(run_once(store,BOX,"erp-18",state,guard,receiver,factory=Provider)["projected"],0)
            self.assertEqual(len(accepted),1)
            self.assertEqual(Provider.fetched,[101,103])
            self.assertNotIn("PRIVATE FIXTURE BODY",repr(accepted))
            staged=[]
            def failed_thread(packet):
                staged.append(packet)
                raise TimeoutError()
            failure=run_once(store,BOX,"erp-18",state,guard,receiver,thread_exchange=failed_thread,factory=Provider)
            self.assertTrue(failure["thread_projection_failed"])
            self.assertEqual(failure["projected"],0)
            def accept_thread(packet):
                self.assertEqual(packet,staged[0])
                return {"version":2,"accepted":[r["id"] for r in packet["rows"]]}
            restored=run_once(store,BOX,"erp-18",state,guard,receiver,thread_exchange=accept_thread,factory=Provider)
            self.assertEqual(restored["thread_projected"],1)
            self.assertEqual(run_once(store,BOX,"erp-18",state,guard,receiver,thread_exchange=accept_thread,factory=Provider)["thread_projected"],0)
            Provider.epoch = 11
            with self.assertRaises(SyncFailure):
                run_once(store,BOX,"erp-18",state,guard,receiver,factory=Provider)
            with closing(sqlite3.connect(store.db)) as db:
                self.assertEqual(db.execute("SELECT epoch,last_uid FROM folder_cursor").fetchone(),(10,103))
                self.assertEqual(db.execute("SELECT uid FROM workspace_message_pending").fetchall(),[(101,)])
                self.assertEqual(db.execute("SELECT COUNT(*) FROM message").fetchone(),(2,))
