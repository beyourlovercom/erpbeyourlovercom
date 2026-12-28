from datetime import date
import os,tempfile,unittest,smtplib
from pathlib import Path
from mail_store import Store
from protocols import prepare
from pilot_worker import PilotWorker
from auth_job import AuthJob
from test_protocols import FakeSMTP,FakeIMAP,mail

class AuthIMAP:
    def __init__(self):self.calls=[]
    def __call__(self,*args,**kw):self.calls.append("connect");return self
    def login(self,*args):self.calls.append("login");return "OK",[b"fixture"]
    def logout(self):self.calls.append("logout")

class AuthSMTP:
    def __init__(self,fail=False):self.calls=[];self.fail=fail
    def __call__(self,*args,**kw):self.calls.append("connect");return self
    def ehlo_or_helo_if_needed(self):self.calls.append("hello")
    def login(self,*args):
        self.calls.append("login")
        if self.fail:raise smtplib.SMTPAuthenticationError(535,b"fixture")
        return 235,b"fixture"
    def close(self):self.calls.append("close")

class TestFirstMailbox(unittest.TestCase):
    def test_runtime_requires_current_auth_and_preserves_config(self):
        from workspace_runtime import WorkspaceRuntime
        from service_api import signature
        import time
        key=os.urandom(32)
        config=dict(actor=self.actor,mailbox=self.mid,approved_address=self.address)
        r=WorkspaceRuntime(self.store,key,config,lambda:None,imap=FakeIMAP({1:mail()}),smtp=FakeSMTP('ok'))
        a=self.auth()
        with self.assertRaises(PermissionError):r.activate()
        a.run(self.mid,a.request(self.mid),imap_factory=AuthIMAP(),smtp_factory=AuthSMTP())
        r.start()
        try:
            def get(path):
                stamp=str(int(time.time()))
                nonce=os.urandom(16).hex()
                headers={'X-BYL-Actor':self.actor,'X-BYL-Timestamp':stamp,'X-BYL-Nonce':nonce,
                    'X-BYL-Signature':signature(key,'GET',path,self.actor,stamp,nonce,b'')}
                return r.request('GET',path,headers,b'')
            self.assertTrue(get('/v1/settings')[1]['mailboxes'][0]['enabled'])
            self.assertEqual(401,get('/v1/mailboxes/other/tags')[0])
            self.assertEqual(200,get('/v1/mailboxes/'+self.mid+'/tags')[0])
            self.assertTrue(r.healthy())
            r.sync_jobs.request(self.actor,self.mid,'inbox')
            job=self.queue('fixture')
            for _ in range(60):
                if self.store.state(self.actor,self.mid,job)=='accepted' and r.sync_jobs.status(self.actor,self.mid,'inbox')['message_count']==1:
                    break
                time.sleep(.05)
            else:self.fail('worker failed to process queue and inbox')
        finally:r.stop()
        self.assertFalse(self.store.settings(self.actor)['mailboxes'][0]['enabled'])
        self.assertEqual('passed',a.latest(self.mid)['state'])
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.store=Store(Path(self.tmp.name)/"store",os.urandom(32))
        self.actor="erp-7"
        self.address="mailbox@example.test"
        self.mid=self.store.provision(self.actor,self.address,"fixture","personal",30)
        import time
        self.now=int(time.time())
    def tearDown(self):self.tmp.cleanup()
    def auth(self):return AuthJob(self.store,self.actor,self.address,clock=lambda:self.now)
    def enable(self):
        self.store.configure("fixture-admin",self.mid,self.address,"fixture","personal",True,admin=True)
    def queue(self,key):
        return self.store.enqueue(self.actor,self.mid,key,prepare({"to":[self.address],"subject":"Fixture","body":"Synthetic only"}),configured_only=True)
    def worker(self,**kw):return PilotWorker(self.store,self.actor,self.mid,self.address,**kw)
    def test_auth_persists_without_read_send_or_enable(self):
        a=self.auth();j=a.request(self.mid);self.assertEqual(j,a.request(self.mid))
        self.assertEqual("queued",a.status(self.mid,j)["state"])
        i,s=AuthIMAP(),AuthSMTP()
        self.assertEqual("passed",a.run(self.mid,j,imap_factory=i,smtp_factory=s))
        self.assertEqual({"state":"passed","imap":True,"smtp":True},self.auth().status(self.mid,j))
        self.assertEqual(["connect","login","logout"],i.calls)
        self.assertEqual(["connect","hello","login","close"],s.calls)
        self.assertIsNone(a.run(self.mid,j,imap_factory=i,smtp_factory=s))
        self.assertFalse(self.store.settings(self.actor)["mailboxes"][0]["enabled"])
        with self.assertRaises(ValueError):a.request(self.mid)
    def test_signed_auth_queue_and_settings_readback(self):
        from activation_settings import ActivationSettings
        from service_api import signature
        from mail_store import canonical
        a=self.auth();key=os.urandom(32)
        svc=ActivationSettings(self.store,key,self.actor,self.address,auth_jobs=a,clock=lambda:self.now)
        def request(method,path,actor=None):
            actor=actor or self.actor
            body=canonical({}) if method=="POST" else b""
            ts=str(self.now);nonce=os.urandom(16).hex()
            h={"X-BYL-Actor":actor,"X-BYL-Timestamp":ts,"X-BYL-Nonce":nonce,
               "X-BYL-Signature":signature(key,method,path,actor,ts,nonce,body)}
            return svc.request(method,path,h,body)
        path="/v1/mailboxes/"+self.mid+"/test"
        self.assertEqual(401,request("POST",path,"erp-8")[0])
        code,data=request("POST",path)
        self.assertEqual(200,code);self.assertEqual("queued",data["auth_state"])
        job=data["job_id"]
        self.assertEqual("queued",request("GET","/v1/settings")[1]["mailboxes"][0]["auth_state"])
        self.assertEqual("passed",a.run(self.mid,job,imap_factory=AuthIMAP(),smtp_factory=AuthSMTP()))
        row=request("GET","/v1/settings")[1]["mailboxes"][0]
        self.assertEqual("passed",row["auth_state"]);self.assertTrue(row["auth_imap"]);self.assertTrue(row["auth_smtp"])
        self.assertFalse(row["enabled"]);self.assertNotIn("password",row)
        self.assertEqual(401,request("GET","/v1/settings","erp-8")[0])
        with self.assertRaises(ValueError):
            ActivationSettings(self.store,key,self.actor,"other@example.test",auth_jobs=a)
    def test_auth_fail_partial_and_rotation(self):
        a=self.auth();j=a.request(self.mid)
        self.assertEqual("failed",a.run(self.mid,j,imap_factory=AuthIMAP(),smtp_factory=AuthSMTP(True)))
        self.assertEqual({"state":"failed","imap":True,"smtp":False},a.status(self.mid,j))
        self.store.update_disabled_settings(self.actor,self.mid,"new-fixture",30)
        self.assertEqual("interrupted",a.status(self.mid,j)["state"])
    def test_auth_expiry_and_recovery(self):
        a=self.auth();j=a.request(self.mid);self.now+=301
        i=AuthIMAP();self.assertIsNone(a.run(self.mid,j,imap_factory=i,smtp_factory=AuthSMTP()))
        self.assertEqual([],i.calls);self.assertEqual("interrupted",a.status(self.mid,j)["state"])
        j=a.request(self.mid)
        self.assertEqual(1,a.recover_after_exclusive_stop())
        self.assertEqual("interrupted",a.status(self.mid,j)["state"])
    def test_auth_live_and_other_address_blocked(self):
        a=self.auth();j=a.request(self.mid)
        with self.assertRaises(PermissionError):a.run(self.mid,j)
        with self.assertRaises(PermissionError):a.run(self.mid,j,allow_network=True)
        with self.assertRaises(PermissionError):AuthJob(self.store,self.actor,"other@example.test").request(self.mid)
        self.assertEqual("queued",a.status(self.mid,j)["state"])
    def test_worker_stops_on_uncertainty_never_resends(self):
        self.enable();one,two=self.queue("one"),self.queue("two")
        s=FakeSMTP("timeout");w=self.worker(smtp_factory=s)
        self.assertEqual(["uncertain"],w.send_page(limit=5))
        self.assertEqual("uncertain",self.store.state(self.actor,self.mid,one))
        self.assertEqual("queued",self.store.state(self.actor,self.mid,two))
        self.assertEqual(1,s.data_calls)
        s2=FakeSMTP("ok")
        self.assertEqual(["accepted"],self.worker(smtp_factory=s2).send_page())
        self.assertEqual("accepted",self.store.state(self.actor,self.mid,two))
        self.assertEqual([],self.worker(smtp_factory=s2).send_page())
        self.assertEqual(1,s2.data_calls)
    def test_worker_bounded_incremental_and_epoch(self):
        self.enable();today=date(2026,12,15)
        msgs={1:mail(),2:mail("<two@example.test>","<one@example.test>")}
        self.assertTrue(self.worker(imap_factory=FakeIMAP(msgs)).sync_page(limit=1,today=today)["more"])
        self.assertEqual(1,self.worker(imap_factory=FakeIMAP(msgs)).sync_page(today=today)["processed"])
        self.assertEqual(0,self.worker(imap_factory=FakeIMAP(msgs)).sync_page(today=today)["processed"])
        from protocols import SyncFailure
        with self.assertRaisesRegex(SyncFailure,"imap_uidvalidity_changed"):
            self.worker(imap_factory=FakeIMAP(msgs,epoch=2)).sync_page(today=today)
        with self.store.tx() as c:
            self.assertEqual((1,),c.execute("SELECT epoch FROM folder_cursor WHERE mailbox_id=?",(self.mid,)).fetchone())
        self.assertEqual(2,len(self.store.list_messages(self.actor,self.mid)))
        with self.store.tx() as c:
            self.assertEqual(("2026-11-15",),c.execute("SELECT since_date FROM folder_cursor WHERE mailbox_id=?",(self.mid,)).fetchone())
    def test_worker_guard_and_acl(self):
        with self.assertRaises(PermissionError):self.worker(smtp_factory=FakeSMTP("ok")).send_page()
        self.enable();j=self.queue("one")
        with self.assertRaises(PermissionError):self.worker().send_page()
        with self.assertRaises(PermissionError):self.worker(allow_network=True)
        self.store.grant("fixture-admin",self.mid,self.actor,True,False,True)
        s=FakeSMTP("ok")
        with self.assertRaises(PermissionError):self.worker(smtp_factory=s).send_page()
        self.assertEqual("queued",self.store.state(self.actor,self.mid,j));self.assertEqual(0,s.data_calls)

    def test_workspace_sync_progress_resume_and_actor_scope(self):
        from workspace_sync import WorkspaceSync
        self.enable()
        msgs={1:mail(),2:mail("<two@example.test>")}
        class FailBody(FakeIMAP):
            def uid(self,command,*args):
                if command=="FETCH" and args[0]=="2" and args[1]=="(UID BODY.PEEK[])":
                    return "NO",[b"fixture"]
                return super().uid(command,*args)
        worker=self.worker(imap_factory=FailBody(msgs))
        sync=WorkspaceSync(worker,clock=lambda:self.now)
        self.assertIsNone(sync.step("inbox",today=date(2026,12,15)))
        with self.assertRaises(PermissionError):sync.request("erp-99",self.mid,"inbox")
        self.assertEqual("queued",sync.request(self.actor,self.mid,"inbox")["state"])
        self.assertEqual("failed",sync.step("inbox",today=date(2026,12,15))["state"])
        self.assertEqual(1,sync.status(self.actor,self.mid,"inbox")["message_count"])
        self.assertIsNone(sync.step("inbox"))
        worker.imap=FakeIMAP(msgs)
        sync.request(self.actor,self.mid,"inbox")
        self.assertEqual("idle",sync.step("inbox",today=date(2026,12,15))["state"])
        self.assertEqual(2,sync.status(self.actor,self.mid,"inbox")["message_count"])
        self.assertIsNone(sync.step("inbox"))
        self.now+=120
        self.assertEqual(0,sync.step("inbox")["processed"])
        self.assertEqual("2026-11-15",sync.status(self.actor,self.mid,"inbox")["since_date"])
        with self.store.tx() as c:c.execute("UPDATE workspace_sync SET state='running'")
        self.assertEqual(1,sync.recover_after_exclusive_stop())
        self.assertEqual("interrupted",sync.status(self.actor,self.mid,"inbox")["state"])

    def test_workspace_counts_pending_separately_after_reconnect(self):
        from protocols import SyncFailure
        from workspace_sync import WorkspaceSync
        self.enable()
        class LargeFirst(FakeIMAP):
            def uid(self,command,*args):
                if command=="FETCH" and args[0]=="1" and "BODY.PEEK" in args[1]:
                    raise SyncFailure("imap_message_too_large")
                return super().uid(command,*args)
        worker=self.worker(imap_factory=LargeFirst({1:mail(),2:mail("<normal@example.test>")}))
        sync=WorkspaceSync(worker,clock=lambda:self.now)
        sync.request(self.actor,self.mid,"inbox")
        self.assertEqual("queued",sync.step("inbox",today=date(2026,12,15))["state"])
        self.assertEqual("idle",sync.step("inbox",today=date(2026,12,15))["state"])
        out=sync.status(self.actor,self.mid,"inbox")
        self.assertEqual(1,out["message_count"])
        self.assertEqual(1,out["pending_count"])
        self.assertEqual([{"uid":1,"reason":"imap_message_too_large"}],out["pending"])
        self.assertEqual(0,sync.status(self.actor,self.mid,"sent")["pending_count"])
        with self.assertRaises(PermissionError):
            sync.status("erp-99",self.mid,"inbox")

    def test_workspace_guard_stops_after_scope_revocation(self):
        self.enable()
        owner=self
        class RevokedIMAP(FakeIMAP):
            def uid(self,command,*args):
                result=super().uid(command,*args)
                if command=="FETCH" and "BODY.PEEK" in args[1]:
                    owner.store.grant("fixture-admin",owner.mid,owner.actor,False,True,True)
                return result
        with self.assertRaises(PermissionError):
            self.worker(imap_factory=RevokedIMAP({1:mail()})).sync_page(today=date(2026,12,15))
        with self.store.tx() as c:
            self.assertEqual(0,c.execute("SELECT COUNT(*) FROM message").fetchone()[0])
