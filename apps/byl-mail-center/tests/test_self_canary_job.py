import os,tempfile,unittest
from pathlib import Path
from mail_store import Store
from auth_job import AuthJob
from self_canary_job import SelfCanaryJob
from test_first_mailbox_worker import AuthIMAP,AuthSMTP
from test_protocols import FakeSMTP,FakeIMAP
from email import policy
from email.parser import BytesParser

class ReceiptIMAP(FakeIMAP):
    def uid(self,command,*args):
        if command=="SEARCH":
            self.calls.append((command,args))
            return "OK",[b" ".join(str(x).encode() for x in self.messages)]
        return super().uid(command,*args)

class SelfCanaryTest(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.store=Store(Path(self.temp.name)/"store",os.urandom(32))
        self.actor="erp-4"
        self.address="mailbox@example.test"
        self.mid=self.store.provision(self.actor,self.address,"synthetic-only","personal",30)
        self.now=1800000000
        self.auth=AuthJob(self.store,self.actor,self.address,clock=lambda:self.now)
        self.jobs=SelfCanaryJob(self.auth,clock=lambda:self.now)
    def tearDown(self):
        self.temp.cleanup()
    def authenticate(self):
        job=self.auth.request(self.mid)
        self.assertEqual("passed",self.auth.run(self.mid,job,imap_factory=AuthIMAP(),smtp_factory=AuthSMTP()))
    def test_exact_self_only_and_readback(self):
        self.authenticate()
        j=self.jobs.request(self.mid)
        self.assertEqual(j,self.jobs.request(self.mid))
        s=FakeSMTP("ok")
        self.assertEqual("accepted",self.jobs.send(self.mid,j,factory=s))
        self.assertEqual([self.address],s.recipients)
        msg=BytesParser(policy=policy.default).parsebytes(s.raw)
        self.assertEqual(self.address,str(msg["From"]))
        self.assertEqual(self.address,str(msg["To"]))
        self.assertFalse(msg.get("Cc"))
        self.assertFalse(msg.get("Bcc"))
        self.assertEqual("<"+j+"@example.test>",str(msg["Message-ID"]))
        self.assertIsNone(self.jobs.send(self.mid,j,factory=s))
        self.assertEqual(1,s.data_calls)
        self.assertEqual({"status":"pending","verified":False},self.jobs.receipt(self.mid,j,factory=ReceiptIMAP({})))
        i=ReceiptIMAP({1:s.raw})
        self.assertEqual({"status":"verified","verified":True},self.jobs.receipt(self.mid,j,factory=i))
        self.assertEqual(["SEARCH","FETCH","FETCH"],[x[0] for x in i.calls])
        self.assertEqual({"state":"accepted","receipt":"verified","current_credentials":True},self.jobs.status(self.mid,j))
        self.assertFalse(self.store.settings(self.actor)["mailboxes"][0]["enabled"])
        with self.store.tx() as c:
            self.assertEqual(0,c.execute("SELECT COUNT(*) FROM message").fetchone()[0])
            self.assertEqual(0,c.execute("SELECT COUNT(*) FROM outbox").fetchone()[0])
    def test_uncertain_never_resends_and_receipt_can_confirm(self):
        self.authenticate();j=self.jobs.request(self.mid);s=FakeSMTP("timeout")
        self.assertEqual("uncertain",self.jobs.send(self.mid,j,factory=s))
        self.assertIsNone(self.jobs.send(self.mid,j,factory=s))
        self.assertEqual(1,s.data_calls)
        self.assertEqual({"status":"ambiguous","verified":False},self.jobs.receipt(self.mid,j,factory=ReceiptIMAP({1:s.raw,2:s.raw})))
        self.assertTrue(self.jobs.receipt(self.mid,j,factory=ReceiptIMAP({1:s.raw}))["verified"])
    def test_auth_scope_rotation_and_no_live_default(self):
        with self.assertRaises(PermissionError):self.jobs.request(self.mid)
        self.authenticate();j=self.jobs.request(self.mid)
        with self.assertRaises(PermissionError):self.jobs.send(self.mid,j)
        with self.assertRaises(PermissionError):self.jobs.send(self.mid,j,allow_network=True)
        self.store.update_disabled_settings(self.actor,self.mid,"new-fixture",30)
        s=FakeSMTP("ok")
        self.assertEqual("interrupted",self.jobs.send(self.mid,j,factory=s))
        self.assertEqual(0,s.data_calls)
        self.assertFalse(self.jobs.status(self.mid,j)["current_credentials"])
        with self.assertRaises(PermissionError):self.jobs.receipt(self.mid,j,factory=ReceiptIMAP({}))
    def test_crash_recovery_does_not_resend(self):
        self.authenticate();j=self.jobs.request(self.mid)
        with self.store.tx() as c:c.execute("UPDATE self_canary_job SET state='sending' WHERE id=?",(j,))
        self.assertEqual((0,1),self.jobs.recover_after_exclusive_stop())
        self.assertEqual("uncertain",self.jobs.status(self.mid,j)["state"])
        self.assertIsNone(self.jobs.send(self.mid,j,factory=FakeSMTP("ok")))
    def test_guard_closes_before_data(self):
        self.authenticate();j=self.jobs.request(self.mid)
        s=FakeSMTP("ok")
        original=s.rcpt
        allowed=True
        def rcpt(recipient):
            nonlocal allowed
            result=original(recipient);allowed=False
            return result
        s.rcpt=rcpt
        def guard():
            if not allowed:raise PermissionError("test gate closed")
        self.assertEqual("failed",self.jobs.send(self.mid,j,factory=s,guard=guard))
        self.assertEqual(0,s.data_calls)
