from contextlib import closing
from pathlib import Path
from tempfile import TemporaryDirectory
import os
import sqlite3
import unittest
from mail_store import Store
from support_triage_one_mail import run_one

MARKER="BYL-SUPPORT-UAT-"+"A"*24
BOX="a"*32
RAW=("From: svakomandy@gmail.com\r\nTo: support@beyourlover.com\r\nSubject: "+MARKER+"\r\n\r\nSYNTHETIC-NOT-FOR-ERP").encode()

class FakeImap:
    def __init__(self, *args, **kw): self.history=[]
    def __enter__(self): return self
    def __exit__(self,*args): pass
    def login(self,address,password): return 'OK',[b'login']
    def select(self,name,readonly):
        assert name=='INBOX' and readonly is True
        return 'OK',[b'1']
    def response(self,name): return 'UIDVALIDITY',[b'1']
    def uid(self,action,*args):
        if action=='SEARCH':
            assert args==(None,'HEADER','SUBJECT','"'+MARKER+'"')
            return 'OK',[b'13']
        assert action=='FETCH' and args[0]=='13'
        if args[1]=='(UID RFC822.SIZE)':
            return 'OK',[f"1 (UID 13 RFC822.SIZE {len(RAW)})".encode()]
        assert args[1]=='(UID BODY.PEEK[])'
        return 'OK',[(f"1 (UID 13 BODY[] {{{len(RAW)}}}".encode(),RAW),b')']

class OneMailTest(unittest.TestCase):
    def test_pilot_and_replay(self):
        with TemporaryDirectory() as td:
            root=Path(td)
            store=Store(root/'archive',os.urandom(32))
            store.configure('admin',BOX,'support@beyourlover.com','fixture','personal',True,admin=True)
            store.grant('admin',BOX,'erp-18',True,False,False)
            store.observe_epoch(BOX,'INBOX',1,'2026-12-17')
            store.ingest_uid(BOX,'INBOX',1,10,b'Subject: unrelated\r\n\r\nexclude',advance=True)
            received=[]
            def run(sender):
                return run_one(store,BOX,'erp-18',MARKER,lambda:None,root/'acks',sender,FakeImap)
            def receiver(rows):
                received.extend(rows)
                return [r['id'] for r in rows]
            def drop(rows):
                receiver(rows)
                raise TimeoutError()
            with self.assertRaises(TimeoutError): run(drop)
            self.assertEqual(run(receiver),1)
            self.assertEqual(run(receiver),0)
            self.assertEqual(len(received),2)
            self.assertEqual(received[0],received[1])
            self.assertEqual(received[0]['subject'],MARKER)
            self.assertNotIn('SYNTHETIC-NOT-FOR-ERP',repr(received))
            with closing(sqlite3.connect(store.db)) as db:
                self.assertEqual(db.execute("SELECT last_uid FROM folder_cursor").fetchone(),(10,))
                self.assertEqual(db.execute("SELECT COUNT(*) FROM message").fetchone(),(2,))
