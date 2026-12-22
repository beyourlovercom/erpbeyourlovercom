import os,tempfile,unittest,smtplib
from pathlib import Path
from email import policy
from email.parser import BytesParser
from email.message import EmailMessage
from vita_send import Outbox,SENDER,LOGIN
from mail_reply_target import detail_reply_target
from protocols import address

class Archive:
    raw=b"From: robot@example.test\r\nReply-To: Customer <customer@example.test>\r\nMessage-ID: <orig@example.test>\r\nSubject: Original\r\n\r\nfixture"
    def credentials(self,*a):return {"address":LOGIN,"password":"fixture-not-real"}
    def reply_source(self,*a):return self.raw

class Relay:
    def __init__(self,*a,**k):self.sent=[]
    def ehlo_or_helo_if_needed(self):pass
    def login(self,account,password):assert account==LOGIN
    def mail(self,sender):assert sender==SENDER;return 250,b'ok'
    def rcpt(self,recipient):return 250,b'ok'
    def data(self,raw):self.sent.append(raw);return 250,b'ok'
    def close(self):pass

class VitaManualTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.archive=Archive()
        self.q=Outbox(Path(self.temp.name).resolve()/"outbox.db",os.urandom(32),os.urandom(32),self.archive,lambda:None,enabled=True,manual_recipients=True)
        self.q.install(exclusive=True)
    def tearDown(self):self.temp.cleanup()
    def queue(self,recipient="customer@example.test",reply=True,**extra):
        payload={"idempotency_key":os.urandom(12).hex(),"message":{"to":[recipient],"subject":"Re: Original","body":"fixture","body_html":"<div>fixture</div>",**extra}}
        if reply:payload["reply_to"]="a"*32
        return self.q.enqueue(payload)["id"]
    def test_manual_new_and_canonical_reply(self):
        for reply in (True,False):
            job=self.queue(reply=reply)
            relay=Relay()
            self.assertEqual("accepted",self.q.step(factory=lambda *a,**k:relay))
            self.assertEqual(1,len(relay.sent))
            msg=BytesParser(policy=policy.default).parsebytes(relay.sent[0])
            self.assertEqual(SENDER,msg["From"])
            self.assertEqual(SENDER,msg["Reply-To"])
            self.assertEqual("customer@example.test",msg["To"])
            self.assertEqual("<orig@example.test>" if reply else None,msg["In-Reply-To"])
            self.assertEqual([],list(msg.iter_attachments()))
            self.assertEqual("accepted",self.q.view(job)["status"])
            self.assertIsNone(self.q.step(factory=lambda *a,**k:relay))
    def test_wrong_recipient_never_relay(self):
        job=self.queue("robot@example.test")
        self.assertEqual("failed",self.q.step(factory=lambda *a,**k:self.fail("SMTP invoked")))
        self.assertEqual("reply_target_changed",self.q.view(job)["failure_reason"])
    def test_missing_ambiguous_and_denied(self):
        for header,reason in [(b"From: robot@example.test\r\nReply-To: a@example.test,b@example.test","reply_target_ambiguous"),(b"Subject: no from","reply_target_missing"),(b"From: robot@example.test\r\nReply-To: broken","reply_target_ambiguous")]:
            self.archive.raw=header+b"\r\nMessage-ID: <orig@example.test>\r\n\r\nfixture"
            job=self.queue()
            self.assertEqual("failed",self.q.step(factory=lambda *a,**k:self.fail("SMTP invoked")))
            self.assertEqual(reason,self.q.view(job)["failure_reason"])
        self.archive.reply_source=lambda *a: (_ for _ in ()).throw(PermissionError("private details"))
        job=self.queue()
        self.assertEqual("failed",self.q.step(factory=lambda *a,**k:self.fail("SMTP invoked")))
        self.assertEqual("reply_source_denied",self.q.view(job)["failure_reason"])
    def test_smtp_code_and_uncertain_no_retry(self):
        for stage,status,code in (("login","failed",535),("mail","failed",550),("rcpt","failed",450),("data","failed",554),("data","uncertain",None)):
            relay=Relay()
            if stage=="login":
                def fail(*a):raise smtplib.SMTPAuthenticationError(code,b"PRIVATE PROVIDER STRING")
            elif code:
                def fail(*a):return code,b"PRIVATE PROVIDER STRING"
            else:
                def fail(*a):raise OSError("PRIVATE PROVIDER STRING")
            setattr(relay,stage,fail)
            job=self.queue(reply=False)
            self.assertEqual(status,self.q.step(factory=lambda *a,**k:relay))
            row=self.q.view(job)
            self.assertEqual("smtp_"+stage,row["failure_reason"])
            self.assertEqual(code,row["smtp_code"])
            self.assertNotIn("PRIVATE",str(row))
            self.assertIsNone(self.q.step(factory=lambda *a,**k:self.fail("automatic retry")))
    def test_attachments_and_cc_still_rejected(self):
        for x in ({"attachments":[{"name":"x","data":"AA=="}]},{"cc":["other@example.test"]},{"bcc":["other@example.test"]},{"from":"support@example.test"}):
            with self.assertRaises(ValueError):self.queue(reply=False,**x)

if __name__=="__main__":unittest.main()
