import os,tempfile,unittest,hashlib
from pathlib import Path
from email import policy
from email.parser import BytesParser
from email.message import EmailMessage
from vita_send import Outbox,SENDER,LOGIN

class Archive:
    def credentials(self,*a):return {"address":LOGIN,"password":"fixture-only"}
    def reply_source(self,*a):
        p=EmailMessage();p["Message-ID"]="<orig@example.test>";p["From"]="fixture@example.test";p["Subject"]="Original";p.set_content("original");return p.as_bytes()

class FakeSMTP:
    data_rows=[];logins=[];envelopes=[]
    def __init__(self,*a,**k):pass
    def ehlo_or_helo_if_needed(self):pass
    def login(self,account,password):self.logins.append(account)
    def mail(self,sender):self.envelopes.append(sender);return 250,b'ok'
    def rcpt(self,recipient):return 250,b'ok'
    def data(self,raw):self.data_rows.append(raw);return 250,b'ok'
    def close(self):pass

class VitaReceiptIdentityTests(unittest.TestCase):
    def test_confirmed_html_reply_exactly_once_and_receipt(self):
        with tempfile.TemporaryDirectory() as t:
            clock=[1797591700]
            service=Outbox(Path(t).resolve()/"outbox.db",os.urandom(32),os.urandom(32),Archive(),lambda:None,enabled=True,recipient="fixture@example.test",clock=lambda:clock[0])
            service.install(exclusive=True)
            html="<div>Reply</div><blockquote><table><tr><td>Original</td></tr></table></blockquote>"
            payload={"idempotency_key":"fixture-one","reply_to":"a"*32,"message":{"to":["fixture@example.test"],"subject":"Re: Original","body":"Reply\nOriginal","body_html":html}}
            result=service.enqueue(payload);self.assertEqual(result,service.enqueue(payload))
            with self.assertRaises(ValueError):service.enqueue({**payload,"message":{**payload["message"],"body_html":"<div>changed</div>"}})
            with self.assertRaises(ValueError):service.enqueue({**payload,"idempotency_key":"unsafe","message":{**payload["message"],"body_html":'<img src="https://tracker.test">'}})
            self.assertEqual("accepted",service.step(factory=FakeSMTP));self.assertIsNone(service.step(factory=FakeSMTP))
            self.assertEqual(1,len(FakeSMTP.data_rows));self.assertEqual([LOGIN],FakeSMTP.logins);self.assertEqual([SENDER],FakeSMTP.envelopes)
            mime=BytesParser(policy=policy.default).parsebytes(FakeSMTP.data_rows[0])
            self.assertEqual(SENDER,mime["From"]);self.assertEqual(SENDER,mime["Reply-To"]);self.assertEqual("<orig@example.test>",mime["In-Reply-To"])
            self.assertEqual(html,mime.get_body(("html",)).get_content().rstrip("\r\n"))
            self.assertEqual([],list(mime.iter_attachments()))
            sent=service.view(result["id"]);self.assertEqual(html,sent["body_html"]);self.assertEqual("html",sent["format"]);self.assertEqual("accepted",sent["status"])
            for evidence in (sent,service.view()["jobs"][0]):
                self.assertEqual(hashlib.sha256(payload["idempotency_key"].encode()).hexdigest(),evidence["request_hash"])
                self.assertEqual(payload["reply_to"],evidence["reply_to"])
                self.assertNotIn("idempotency_key",evidence)
            evidence=service.view()["receipt_evidence"][0]
            self.assertEqual(sent["request_hash"],evidence["request_hash"])
            self.assertEqual(sent["accepted_at"],evidence["accepted_at"])
            self.assertEqual({"id","state","accepted_at","request_hash","reply_to"},set(evidence))
            for i in range(21):
                clock[0]+=1
                service.enqueue({"idempotency_key":"next-"+str(i),"message":{"to":["fixture@example.test"],"subject":"fixture "+str(i),"body":"fixture "+str(i)}})
            window=service.view()
            self.assertNotIn(result["id"],[r["id"] for r in window["jobs"]])
            self.assertIn(result["id"],[r["id"] for r in window["receipt_evidence"]])
            self.assertFalse(window["receipt_evidence_truncated"])
            self.assertEqual(1,len(FakeSMTP.data_rows))
