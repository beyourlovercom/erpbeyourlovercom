import os,socket,tempfile,unittest
from datetime import datetime,timezone,timedelta,date
from pathlib import Path
from mail_store import Store,UNKNOWN_ORDER_TIME
from mailbox_workspace import folder_search
from protocols import SyncFailure,sync_folder
from pilot_worker import PilotWorker
from workspace_sync import WorkspaceSync
from test_protocols import FakeIMAP
NOW=int(datetime(2026,12,28,3,tzinfo=timezone.utc).timestamp())
def raw(uid,date_line=None):
    lines=[f"Message-ID: <{uid}@example.test>", "From: sender@example.test","To: fixture@example.test","Subject: fixture"]
    if date_line is not None:lines.append("Date: "+date_line)
    return ("\r\n".join(lines)+"\r\n\r\nfixture "+str(uid)+"\r\n").encode()
class RecentProvider(FakeIMAP):
    def __init__(self,messages,arrivals,epoch=7):
        super().__init__(messages,epoch);self.arrivals=arrivals;self.body_calls=[];self.metadata_calls=[]
    def uid(self,command,*args):
        if command=="FETCH" and args[1]=="(UID RFC822.SIZE INTERNALDATE)":
            uid=int(args[0]);self.metadata_calls.append(uid)
            stamp=datetime.fromtimestamp(self.arrivals[uid],timezone.utc).strftime("%d-%b-%Y %H:%M:%S %z")
            return "OK",[f'1 (UID {uid} RFC822.SIZE {len(self.messages[uid])} INTERNALDATE "{stamp}")'.encode()]
        if command=="FETCH" and args[1]=="(UID BODY.PEEK[])":self.body_calls.append(int(args[0]))
        return super().uid(command,*args)
class Reliability(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.store=Store(Path(self.tmp.name)/"private",os.urandom(32))
        self.actor="erp-42"
        self.mid=self.store.provision(self.actor,"fixture@example.test","synthetic","personal",30)
        self.store.configure("fixture-admin",self.mid,"fixture@example.test","synthetic","personal",True,admin=True)
        self.store.observe_epoch(self.mid,"INBOX",7,"2026-11-16")
        self.clock=NOW
    def tearDown(self):self.tmp.cleanup()
    def worker(self,factory):return PilotWorker(self.store,self.actor,self.mid,"fixture@example.test",imap_factory=factory)
    def pull(self,provider,limit=20):
        return self.worker(provider).sync_page(limit=limit,now=self.clock)
    def test_missing_timezone_uses_provider_timestamp_preserves_raw_and_known_date(self):
        valid=raw(1,"25 Dec 2026 20:00:00 +0800")
        naive=raw(2,"26 Dec 2026 10:52:08")
        invalid=raw(3,"invalid")
        missing=raw(4)
        stamps={i:NOW-100+i for i in range(1,5)}
        p=RecentProvider({1:valid,2:naive,3:invalid,4:missing},stamps)
        self.assertEqual(4,self.pull(p)["processed"])
        rows=folder_search(self.store,self.actor,self.mid,"inbox","",0,20,"desc")["items"]
        self.assertEqual([4,3,2,1],[r["uid"] for r in rows])
        self.assertEqual(["provider_internaldate"]*3+["date_header"],[r["time_source"] for r in rows])
        self.assertEqual([stamps[4],stamps[3],stamps[2]],[r["sort_at"] for r in rows[:3]])
        self.assertEqual(naive,self.store.message_raw(self.actor,self.mid,rows[2]["id"]))
        self.assertEqual(0,self.pull(p)["processed"])
        self.assertEqual([1,2,3,4],p.body_calls)
    def test_exact_recent_gap_below_cursor_and_stale_epoch(self):
        self.store.ingest_uid(self.mid,"INBOX",7,5,raw(5),advance=True,internaldate=NOW-5)
        self.store.defer_uid(self.mid,"INBOX",7,6,"imap_message_too_large")
        p=RecentProvider({2:raw(2),3:raw(3),5:raw(5),6:raw(6),7:raw(7)}, {2:NOW-3*86400,3:NOW-60,5:NOW-5,6:NOW-4,7:NOW-1})
        r=self.pull(p,limit=1)
        self.assertEqual((1,True),(r["processed"],r["more"]))
        self.assertEqual((4,2,1,1),tuple(r["reconcile"][k] for k in ("provider_count","imported","pending","missing")))
        self.assertEqual([3],p.body_calls)
        r=self.pull(p)
        self.assertEqual((1,False),(r["processed"],r["more"]))
        self.assertEqual([3,7],p.body_calls)
        self.assertEqual((4,3,1,0),tuple(r["reconcile"][k] for k in ("provider_count","imported","pending","missing")))
        self.assertEqual(0,self.pull(p)["processed"])
        self.assertEqual([3,7],p.body_calls)
        with self.assertRaisesRegex(SyncFailure,"imap_uidvalidity_changed"):
            self.pull(RecentProvider({3:raw(3)},{3:NOW},epoch=8))
        with self.store.tx() as c:
            self.assertEqual((7,7),c.execute("select epoch,last_uid from folder_cursor").fetchone())
    def test_targeted_metadata_repair_dryrun_and_idempotent_no_body_changes(self):
        self.store.ingest_uid(self.mid,"INBOX",7,12,raw(12),advance=True)
        with self.store.tx() as c:
            mid,before=c.execute("SELECT id,raw FROM message").fetchone()
            self.assertEqual((UNKNOWN_ORDER_TIME,),c.execute("SELECT sort_at FROM message_order_time").fetchone())
        args=(self.mid,"INBOX",7,12,NOW)
        self.assertEqual("would_repair",self.store.repair_order_time(*args,expected_message_id=mid))
        with self.assertRaisesRegex(ValueError,"stale repair"):
            self.store.repair_order_time(self.mid,"INBOX",8,12,NOW,expected_message_id=mid,apply=True)
        with self.assertRaisesRegex(ValueError,"stale repair"):
            self.store.repair_order_time(*args,expected_message_id="f"*32,apply=True)
        with self.store.tx() as c:self.assertEqual((UNKNOWN_ORDER_TIME,),c.execute("SELECT sort_at FROM message_order_time").fetchone())
        self.assertEqual("applied",self.store.repair_order_time(*args,expected_message_id=mid,apply=True))
        self.assertEqual("already_applied",self.store.repair_order_time(*args,expected_message_id=mid,apply=True))
        with self.assertRaisesRegex(ValueError,"conflicting"):self.store.repair_order_time(self.mid,"INBOX",7,12,NOW+1,expected_message_id=mid,apply=True)
        with self.store.tx() as c:
            self.assertEqual((before,),c.execute("SELECT raw FROM message").fetchone())
            self.assertEqual((NOW,),c.execute("SELECT sort_at FROM message_order_time").fetchone())
    def test_transient_backoff_persistent_and_no_auth_or_scope_retry(self):
        class Offline:
            def __call__(self,*a,**k):raise TimeoutError()
        class AuthRejected(RecentProvider):
            def login(self,*args):return "NO",[b"fixture"]
        w=self.worker(Offline());sync=WorkspaceSync(w,clock=lambda:self.clock)
        sync.request(self.actor,self.mid,"inbox")
        self.assertEqual("failed",sync.step("inbox")["state"])
        s=sync.status(self.actor,self.mid,"inbox")
        self.assertEqual((1,NOW+30),(s["retry_attempt"],s["retry_at"]))
        self.assertIsNone(sync.step("inbox"))
        self.clock+=30
        self.assertEqual("failed",sync.step("inbox")["state"])
        self.assertEqual((2,NOW+90),(sync.status(self.actor,self.mid,"inbox")["retry_attempt"],sync.status(self.actor,self.mid,"inbox")["retry_at"]))
        self.clock+=60
        w.imap=RecentProvider({1:raw(1)},{1:NOW})
        self.assertEqual("idle",sync.step("inbox")["state"])
        self.assertEqual(0,sync.status(self.actor,self.mid,"inbox")["retry_attempt"])
        self.clock+=120
        w.imap=AuthRejected({1:raw(1)},{1:NOW})
        self.assertEqual("failed",sync.step("inbox")["state"])
        self.assertIsNone(sync.status(self.actor,self.mid,"inbox")["retry_at"])
        self.clock+=1000
        self.assertIsNone(sync.step("inbox"))
        with self.assertRaises(PermissionError):sync.status("erp-1",self.mid,"inbox")
    def test_explicit_provider_throttle_is_retryable_and_window_overflow_does_not_guess(self):
        class Throttled(RecentProvider):
            def uid(self,command,*args):
                if command=="SEARCH":return "NO",[b"[UNAVAILABLE] 503"]
                return super().uid(command,*args)
        with self.assertRaises(SyncFailure) as result:self.pull(Throttled({},{}))
        self.assertTrue(result.exception.retryable)
        p=RecentProvider({i:raw(i) for i in range(1,202)},{i:NOW for i in range(1,202)})
        with self.assertRaisesRegex(SyncFailure,"imap_reconcile_window_limit"):self.pull(p)
        self.assertEqual([],p.body_calls)
        self.assertEqual([],p.metadata_calls)
    def test_bad_metadata_never_advances_or_calls_body(self):
        class Bad(RecentProvider):
            def uid(self,command,*args):
                if command=="FETCH" and args[1]=="(UID RFC822.SIZE INTERNALDATE)":
                    return "OK",[b'1 (UID 999 RFC822.SIZE 17 INTERNALDATE "26-Dec-2026 10:52:08 +0800")']
                return super().uid(command,*args)
        p=Bad({1:raw(1)},{1:NOW})
        with self.assertRaisesRegex(SyncFailure,"imap_reconcile_metadata"):self.pull(p)
        self.assertEqual([],p.body_calls)
        with self.store.tx() as c:self.assertEqual((0,),c.execute("SELECT last_uid FROM folder_cursor").fetchone())
if __name__=="__main__":unittest.main()
