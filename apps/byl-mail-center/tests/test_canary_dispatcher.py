import os,tempfile,unittest
from pathlib import Path
from mail_store import Store
from auth_job import AuthJob
from self_canary_job import SelfCanaryJob
from canary_dispatcher import CanaryDispatcher
from activation_settings import ActivationSettings
from service_api import signature
from test_first_mailbox_worker import AuthIMAP,AuthSMTP
from test_self_canary_job import ReceiptIMAP
from test_protocols import FakeSMTP

class CanaryRuntimeTest(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.store=Store(Path(self.temp.name)/"store",os.urandom(32))
        self.actor="erp-1";self.address="mailbox@example.test"
        self.mid=self.store.provision(self.actor,self.address,"fixture-only","personal",30)
        self.now=1800000000
        self.auth=AuthJob(self.store,self.actor,self.address,clock=lambda:self.now)
        self.canary=SelfCanaryJob(self.auth,clock=lambda:self.now)
        self.smtp=FakeSMTP("ok")
        self.read_count=0
        self.receipt_available=True
        def read(*a,**kw):
            self.read_count+=1
            return ReceiptIMAP({1:self.smtp.raw} if self.receipt_available else {})(*a,**kw)
        self.dispatch=CanaryDispatcher(self.auth,self.canary,lambda:None,imap_factory=read,smtp_factory=self.smtp,clock=lambda:self.now)

    def tearDown(self):self.temp.cleanup()
    def authenticate(self):
        job=self.auth.request(self.mid)
        self.assertEqual("passed",self.auth.run(self.mid,job,imap_factory=AuthIMAP(),smtp_factory=AuthSMTP()))
    def row(self):
        with self.store.tx() as c:return c.execute("SELECT id,state,receipt FROM self_canary_job").fetchone()

    def test_exact_self_only_after_auth_and_readback(self):
        self.dispatch.step();self.assertIsNone(self.row())
        self.authenticate();self.dispatch.step()
        job,state,receipt=self.row()
        self.assertEqual(("accepted","verified"),(state,receipt))
        self.assertEqual([self.address],self.smtp.recipients)
        self.assertEqual(1,self.smtp.data_calls)
        self.dispatch.step();self.assertEqual(1,self.smtp.data_calls);self.assertEqual(1,self.read_count)
        self.assertFalse(self.store.settings(self.actor)["mailboxes"][0]["enabled"])
        key=os.urandom(32)
        svc=ActivationSettings(self.store,key,self.actor,self.address,auth_jobs=self.auth,canary_jobs=self.canary,clock=lambda:self.now)
        def get(actor,path="/v1/settings"):
            ts=str(self.now);nonce=os.urandom(16).hex();body=b""
            h={"X-BYL-Actor":actor,"X-BYL-Timestamp":ts,"X-BYL-Nonce":nonce,
                "X-BYL-Signature":signature(key,"GET",path,actor,ts,nonce,body)}
            return svc.request("GET",path,h,body)
        status,result=get(self.actor);self.assertEqual(200,status)
        m=result["mailboxes"][0]
        self.assertEqual("accepted",m["canary_state"]);self.assertEqual("verified",m["canary_receipt"])
        self.assertNotIn("password",m);self.assertNotIn("marker",m);self.assertNotIn("job_id",m)
        self.assertEqual(401,get("erp-4")[0])
        self.assertEqual(401,get(self.actor,"/v1/mailboxes/"+self.mid+"/messages")[0])

    def test_stale_auth_never_sends(self):
        self.authenticate();self.now+=601
        self.dispatch.step()
        self.assertIsNone(self.row());self.assertEqual(0,self.smtp.data_calls)

    def test_receipt_recheck_is_bounded_no_resend(self):
        self.authenticate();self.receipt_available=False
        self.dispatch.step()
        self.assertEqual(("accepted","pending"),self.row()[1:])
        self.dispatch.step();self.assertEqual(1,self.read_count)
        self.now+=10;self.receipt_available=True;self.dispatch.step()
        self.assertEqual(("accepted","verified"),self.row()[1:])
        self.assertEqual(1,self.smtp.data_calls);self.assertEqual(2,self.read_count)

    def test_revoked_scope_does_not_send(self):
        self.authenticate()
        self.store.grant("fixture-admin",self.mid,self.actor,True,False,True)
        self.dispatch.step();self.assertIsNone(self.row());self.assertEqual(0,self.smtp.data_calls)

    def test_recovered_sending_is_not_replayed(self):
        self.authenticate();j=self.canary.request(self.mid)
        with self.store.tx() as c:c.execute("UPDATE self_canary_job SET state='sending' WHERE id=?",(j,))
        self.canary.recover_after_exclusive_stop()
        self.receipt_available=False;self.dispatch.step()
        self.assertEqual(("uncertain","pending"),self.row()[1:]);self.assertEqual(0,self.smtp.data_calls)

    def test_rotated_credential_cannot_reuse_canary(self):
        self.authenticate();self.dispatch.step()
        self.store.update_disabled_settings(self.actor,self.mid,"new-fixture",30)
        self.now+=61;self.authenticate()
        self.dispatch.step()
        self.assertEqual(1,self.smtp.data_calls);self.assertEqual(1,self.read_count)
