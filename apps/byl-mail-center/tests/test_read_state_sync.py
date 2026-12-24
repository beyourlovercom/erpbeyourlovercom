import hashlib, sqlite3, unittest
from contextlib import contextmanager
from read_state_sync import apply, observe, resolve, ReadConflict
M="a"*32; MID="b"*32; RAW=b"Message-ID: <test@example.net>\r\n\r\nhello"
class Store:
    def __init__(self):
        self.db=sqlite3.connect(":memory:")
        self.db.executescript("CREATE TABLE message(id,mailbox_id,fingerprint); CREATE TABLE inbox_uid(mailbox_id,folder,epoch,uid,digest,message_id); CREATE TABLE folder_cursor(mailbox_id,folder,epoch);")
        d=self.fingerprint(RAW)
        self.db.execute("INSERT INTO message VALUES (?,?,?)",(MID,M,d))
        self.db.execute("INSERT INTO folder_cursor VALUES (?,?,?)",(M,"INBOX",8))
        self.db.execute("INSERT INTO inbox_uid VALUES (?,?,?,?,?,?)",(M,"INBOX",8,12,d,MID))
    @contextmanager
    def tx(self): yield self.db
    def fingerprint(self,raw,*scope): return hashlib.sha256(raw).hexdigest()
class Fake:
    def __init__(self,seen=False,epoch=8,raw=RAW,uid=12,store_works=True):
        self.seen,self.epoch,self.raw,self.original_uid,self.store_works=seen,epoch,raw,uid,store_works
        self.calls=[]; self.pending=False
    def select(self,folder,readonly): self.calls.append(("select",folder,readonly));self.pending=True;return "OK",[b"1"]
    def response(self,what):
        if self.pending: self.pending=False;return what,[str(self.epoch).encode()]
        return what,[None]
    def uid(self,command,uid,args,other=None):
        self.calls.append((command,uid,args,other))
        pre=f"1 (UID {self.original_uid} ".encode()
        if command=="STORE":
            if self.store_works:self.seen=args.startswith("+")
            return "OK",[None]
        if "RFC822.SIZE" in args:return "OK",[pre+f"RFC822.SIZE {len(self.raw)})".encode()]
        if "BODY.PEEK" in args:return "OK",[(pre+f"BODY[] {{{len(self.raw)}}}".encode(),self.raw),b")"]
        return "OK",[pre+(b"FLAGS (\\Seen))" if self.seen else b"FLAGS ())")]
class TestReadSync(unittest.TestCase):
    def setUp(self): self.store=Store();self.guard=lambda:None
    def call(self,c,desired=True,historical=False):return apply(self.store,M,MID,c,self.guard,desired=desired,historical=historical)
    def test_seen_and_idempotent(self):
        c=Fake();self.assertTrue(self.call(c, historical=True)["seen"]);self.call(c)
        self.assertEqual(sum(x[0]=="STORE" for x in c.calls),1)
    def test_unread_requested(self):
        c=Fake(True);self.assertFalse(self.call(c,False)["seen"]);self.assertIn(("STORE","12","-FLAGS.SILENT",r"(\Seen)"),c.calls)
    def test_historical_never_unread(self):
        c=Fake(True)
        with self.assertRaises(ReadConflict):self.call(c,False,True)
        self.assertEqual(c.calls,[])
    def test_epoch_change(self):
        c=Fake(epoch=9)
        with self.assertRaises(ReadConflict):self.call(c)
        self.assertFalse(any(x[0]=="STORE" for x in c.calls))
    def test_wrong_digest(self):
        c=Fake(raw=b"wrong")
        with self.assertRaises(ReadConflict):self.call(c)
        self.assertFalse(any(x[0]=="STORE" for x in c.calls))
    def test_wrong_uid(self):
        c=Fake(uid=13)
        with self.assertRaises(ReadConflict):self.call(c)
        self.assertFalse(any(x[0]=="STORE" for x in c.calls))
    def test_ambiguous(self):
        self.store.db.execute("INSERT INTO inbox_uid SELECT mailbox_id,folder,epoch,13,digest,message_id FROM inbox_uid")
        with self.assertRaises(ReadConflict):resolve(self.store,M,MID)
    def test_failed_readback(self):
        c=Fake(store_works=False)
        with self.assertRaises(ReadConflict):self.call(c)
    def test_observe_no_store(self):
        c=Fake(True);self.assertTrue(observe(self.store,M,MID,c,self.guard))
        self.assertEqual(c.calls[0],("select","INBOX",True));self.assertFalse(any(x[0]=="STORE" for x in c.calls))
if __name__=="__main__":unittest.main()

