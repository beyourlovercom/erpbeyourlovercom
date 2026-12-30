from pathlib import Path
from tempfile import TemporaryDirectory
from contextlib import closing
import os, sqlite3, unittest
from mail_store import Store
from protocols import SyncFailure
from support_sent_sync import activate_sent_once, run_sent_once, verified_sent_folder

BOX="a"*32
RAW=b"Subject: Sent fixture\r\nMessage-ID: <synthetic@example.test>\r\n\r\nSynthetic only"
class Provider:
    epoch=10
    listing=[b'(\\Sent) "/" "Sent Messages"']
    expected="Sent Messages"
    fetched=[]
    def __init__(self,*a,**kw): pass
    def __enter__(self): return self
    def __exit__(self,*a): self.logout()
    def login(self,a,p):
        assert a=="support@beyourlover.com" and p=="fixture"
        return "OK",[]
    def list(self): return "OK",self.listing
    def select(self,folder,readonly):
        assert folder=='"'+self.expected+'"' and readonly
        return "OK",[]
    def response(self,name): return name,[str(self.epoch if name=="UIDVALIDITY" else 101).encode()]
    def logout(self): pass
    def uid(self,command,*args):
        if command=="SEARCH":
            assert args in ((None,"UID","101:*"),(None,"UID","104:*"))
            return "OK",[b"90 100 103"]
        uid=int(args[0]);assert uid==103
        if args[1]=="(UID RFC822.SIZE)":
            return "OK",[f"1 (UID {uid} RFC822.SIZE {len(RAW)})".encode()]
        assert args[1]=="(UID BODY.PEEK[])"
        self.fetched.append(uid)
        return "OK",[(f"1 (UID {uid} BODY[] {{{len(RAW)}}}".encode(),RAW),b")"]

class SentSync(unittest.TestCase):
    def setUp(self):
        Provider.epoch=10;Provider.listing=[b'(\\Sent) "/" "Sent Messages"'];Provider.fetched=[]
        self.tmp=TemporaryDirectory();self.addCleanup(self.tmp.cleanup)
        root=Path(self.tmp.name)
        self.store=Store(root/"archive",os.urandom(32))
        self.store.configure("owner",BOX,"support@beyourlover.com","fixture","personal",True,admin=True)
        self.store.grant("owner",BOX,"erp-18",True,False,False)
        self.store.observe_epoch(BOX,"INBOX",11,"2026-12-17")
        self.store.ingest_uid(BOX,"INBOX",11,91,b"Subject: inbox\r\n\r\nretain",advance=True)
        self.store.observe_epoch(BOX,"Sent",10,"2026-12-17")
        self.store.ingest_uid(BOX,"Sent",10,90,b"Subject: historical sent\r\n\r\nretain",advance=True)
        self.state=root/"state.sqlite3"
        self.args=(self.store,BOX,"erp-18",self.state,lambda:None)
    def rows(self):
        with closing(sqlite3.connect(self.store.db)) as db:
            return db.execute("SELECT folder,epoch,last_uid FROM folder_cursor ORDER BY folder").fetchall()
    def test_independent_future_sent(self):
        act=activate_sent_once(*self.args,factory=Provider)
        self.assertEqual((act.epoch,act.floor),(10,100))
        with self.assertRaises(RuntimeError):activate_sent_once(*self.args,factory=Provider)
        self.assertEqual(run_sent_once(*self.args,factory=Provider)["processed"],1)
        self.assertEqual(run_sent_once(*self.args,factory=Provider)["processed"],0)
        self.assertEqual(Provider.fetched,[103])
        self.assertEqual(self.rows(),[("INBOX",11,91),("Sent",10,103)])
        Provider.epoch=12
        with self.assertRaises(SyncFailure):run_sent_once(*self.args,factory=Provider)
        self.assertEqual(self.rows(),[("INBOX",11,91),("Sent",10,103)])
    def test_activation_and_empty_future_do_not_jump_existing_cursor(self):
        before=self.rows()
        act=activate_sent_once(*self.args,factory=Provider)
        self.assertEqual((act.epoch,act.floor),(10,100))
        self.assertEqual(self.rows(),before)
        class Empty(Provider):
            def uid(self,command,*args):
                if command=="SEARCH":return "OK",[b"90 100"]
                raise AssertionError("historical fetch forbidden")
        self.assertEqual(run_sent_once(*self.args,factory=Empty)["processed"],0)
        self.assertEqual(self.rows(),before)
        self.assertEqual(Provider.fetched,[])
    def test_ambiguous_changed_and_deny(self):
        with self.assertRaises(PermissionError):activate_sent_once(self.store,BOX,"erp-1",self.state,lambda:None,factory=Provider)
        with self.assertRaises(PermissionError):activate_sent_once(*self.args)
        self.assertEqual(verified_sent_folder([b'() "/" "Sent"']),"Sent")
        for listing in ([],[b'(\\Sent) "/" "Sent"',b'(\\Sent) "/" "Sent Messages"']):
            Provider.listing=listing
            with self.assertRaises(RuntimeError):activate_sent_once(*self.args,factory=Provider)
        Provider.listing=[b'(\\Sent) "/" "Sent Messages"']
        activate_sent_once(*self.args,factory=Provider)
        Provider.listing=[b'(\\Sent) "/" "Sent"']
        with self.assertRaises(SyncFailure):run_sent_once(*self.args,factory=Provider)
        self.assertEqual(Provider.fetched,[])
        self.assertEqual(self.rows(),[("INBOX",11,91),("Sent",10,90)])
