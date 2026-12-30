"""Actual installed isolated Vita Outbox/source overlay; synthetic only."""
import os,tempfile,unittest,base64,json,secrets
from pathlib import Path
from hashlib import sha256
from email import policy
from email.message import EmailMessage
from email.parser import BytesParser
from vita_send import Outbox,ACTOR,MAILBOX,SENDER,LOGIN,PATH
from service_api import signature
from test_vita_receipt_identity import FakeSMTP
PNG=base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j0u0AAAAASUVORK5CYII=")
HASH=sha256(PNG).hexdigest()
SOURCE="a"*32
MARKER="cid:byl-quote-"+HASH+"@inline.local"
class Archive:
    def credentials(self,*a):
        assert a==(ACTOR,MAILBOX)
        return {"address":LOGIN,"password":"fixture"}
    def reply_source(self,*a):
        assert a[:2]==(ACTOR,MAILBOX)
        if a[2]!=SOURCE:raise PermissionError()
        p=EmailMessage(policy=policy.SMTP);p["From"]="fixture@example.test";p["Subject"]="Original";p["Message-ID"]="<original@example.test>";p.set_content("Original")
        p.add_alternative('<table><tr><td><img src="cid:fixture@inline.local"></td></tr></table>',subtype="html")
        p.get_body(("html",)).add_related(PNG,maintype="image",subtype="png",cid="<fixture@inline.local>",disposition="inline")
        return p.as_bytes()
def request(*,reply=True,source=SOURCE,marker=MARKER,idem="fixture"):
    msg={"to":["fixture@example.test"],"subject":"Re: Original" if reply else "Fwd: Original","body":"Controlled synthetic","body_html":'<div>Reply</div><blockquote><table><tr><td><img src="'+marker+'"></td></tr></table></blockquote>'}
    r={"idempotency_key":idem,"quote_source":source,"message":msg}
    if reply:r["reply_to"]=source
    return r
class NativeSourceQuote(unittest.TestCase):
    def setUp(self):
        FakeSMTP.data_rows=[];FakeSMTP.logins=[];FakeSMTP.envelopes=[]
        self.tmp=tempfile.TemporaryDirectory();self.addCleanup(self.tmp.cleanup)
    def box(self,enabled=True):
        o=Outbox(Path(self.tmp.name).resolve()/"test.db",os.urandom(32),os.urandom(32),Archive(),lambda:None,enabled=True,recipient="fixture@example.test",source_quote_enabled=enabled)
        o.install(exclusive=True);return o
    def test_capability_off_denies_before_queue(self):
        o=self.box(False)
        self.assertFalse(o.view()["capabilities"]["source_quote_images"])
        with self.assertRaises(ValueError):o.enqueue(request())
        with o.tx() as c:self.assertEqual(c.execute("SELECT COUNT(*) FROM send").fetchone(),(0,))
    def test_exact_reply_and_forward(self):
        o=self.box();self.assertTrue(o.view()["capabilities"]["source_quote_images"])
        for reply in (True,False):
            req=request(reply=reply,idem="reply" if reply else "forward")
            result=o.enqueue(req);job=result["id"];self.assertEqual(result,o.enqueue(req))
            with o.tx() as c:
                raw=o.unlock_text(job,c.execute("SELECT sealed FROM send WHERE id=?",(job,)).fetchone()[0])
                self.assertNotIn(base64.b64encode(PNG),raw)
                self.assertIn(MARKER.encode(),raw)
            from inspect import signature
            capture={"capture_archive":True} if "capture_archive" in signature(o.step).parameters else {}
            self.assertEqual(o.step(factory=FakeSMTP,**capture),"accepted");self.assertIsNone(o.step(factory=FakeSMTP))
            mime=BytesParser(policy=policy.default).parsebytes(FakeSMTP.data_rows[-1])
            self.assertEqual(str(mime["From"]),SENDER);self.assertEqual(str(mime["Reply-To"]),SENDER)
            self.assertEqual(str(mime["In-Reply-To"]) if mime["In-Reply-To"] else None,"<original@example.test>" if reply else None)
            self.assertIn("<table>",mime.get_body(("html",)).get_content())
            assets=[p for p in mime.walk() if p.get_content_type()=="image/png"]
            self.assertEqual(len(assets),1);self.assertEqual(assets[0].get_payload(decode=True),PNG)
            self.assertEqual(str(assets[0]["Content-ID"]),"<byl-"+HASH[:32]+"@inline.local>")
            receipt=o.view(job);self.assertEqual(receipt["status"],"accepted")
            self.assertIn(base64.b64encode(PNG).decode(),receipt["body_html"])
            self.assertNotIn("_quote_source",receipt)
            with o.tx() as c:
                if c.execute("SELECT 1 FROM sqlite_master WHERE name='sent_archive'").fetchone():
                    sealed=c.execute("SELECT sealed_mime FROM sent_archive WHERE job=?",(job,)).fetchone()[0]
                    self.assertEqual(o.unlock_text(job,sealed),FakeSMTP.data_rows[-1])
        self.assertEqual(len(FakeSMTP.data_rows),2)
    def test_wrong_source_and_untrusted_bytes_fails_before_smtp(self):
        o=self.box()
        for n,r in enumerate((request(source="b"*32,idem="source"),request(marker="cid:byl-quote-"+"f"*64+"@inline.local",idem="hash"))):
            job=o.enqueue(r)["id"];self.assertEqual(o.step(factory=FakeSMTP),"failed");self.assertEqual(o.view(job)["status"],"failed")
        for r in (request(marker="data:image/png;base64,iVBORw0KGgo=",idem="data"),request(marker="https://tracker.example.test/pixel",idem="remote"),
                  dict(request(idem="mismatch"),quote_source="b"*32),dict(request(idem="null"),quote_source=None)):
            with self.assertRaises(ValueError):o.enqueue(r)
        r=request(idem="attachment");r["message"]["attachments"]=[{"name":"arbitrary","data":"eA=="}]
        with self.assertRaises(ValueError):o.enqueue(r)
        self.assertEqual(FakeSMTP.data_rows,[])

    def test_signed_ingress_and_nonce_exact(self):
        o=self.box()
        def headers(method,raw,actor=ACTOR):
            ts=str(int(o.clock()));nonce=secrets.token_hex(16)
            return {"X-BYL-Actor":actor,"X-BYL-Timestamp":ts,"X-BYL-Nonce":nonce,
                    "X-BYL-Signature":signature(o.key,method,PATH,actor,ts,nonce,raw)}
        status,data=o.request("GET",PATH,headers("GET",b""),b"")
        self.assertEqual(status,200);self.assertTrue(data["capabilities"]["source_quote_images"])
        raw=json.dumps(request()).encode();bad=headers("POST",raw,"erp-1")
        self.assertEqual(o.request("POST",PATH,bad,raw)[0],401)
        good=headers("POST",raw);status,data=o.request("POST",PATH,good,raw)
        self.assertEqual(status,202);self.assertEqual(data["status"],"queued")
        self.assertEqual(o.request("POST",PATH,good,raw)[0],401)
        with o.tx() as c:self.assertEqual(c.execute("SELECT COUNT(*) FROM send").fetchone(),(1,))
        self.assertEqual(o.step(factory=FakeSMTP),"accepted");self.assertEqual(len(FakeSMTP.data_rows),1)
