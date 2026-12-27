"""Runs against exact staged C5 overlay, not deployed data or SMTP."""
import base64,hashlib,json,os,tempfile,time,unittest
from concurrent.futures import ThreadPoolExecutor
from email import policy
from email.message import EmailMessage
from email.parser import BytesParser
from pathlib import Path
from vita_send import Outbox,SENDER,LOGIN,ACTOR,PATH
from service_api import signature
from mail_store import canonical

CID="byl-"+"a"*32+"@inline.local"
PNG="iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+iV1sAAAAASUVORK5CYII="
HTML='<div><b>fixture</b><img src="cid:'+CID+'"></div>'
ITEMS=[{"name":"pixel.png","data":PNG,"cid":CID,"mime":"image/png"},{"name":"fixture.txt","data":"YQ=="}]

class Archive:
    allowed=True
    def credentials(self,*args):return {"address":LOGIN,"password":"fixture-only"}
    def reply_source(self,*args):
        if not self.allowed:raise PermissionError("revoked")
        m=EmailMessage();m["Message-ID"]="<parent@example.test>";m["From"]="fixture@example.test";m["Subject"]="Original";m.set_content("Synthetic");return m.as_bytes()

class SMTP:
    def __init__(self,timeout=False):self.calls=0;self.raw=None;self.timeout=timeout
    def __call__(self,*a,**k):return self
    def ehlo_or_helo_if_needed(self):pass
    def login(self,account,password):assert account==LOGIN
    def mail(self,sender):assert sender==SENDER;return 250,b"ok"
    def rcpt(self,recipient):assert recipient=="fixture@example.test";return 250,b"ok"
    def data(self,raw):
        self.calls+=1;self.raw=raw
        if self.timeout:raise TimeoutError("synthetic")
        return 250,b"accepted"
    def close(self):pass

class SpecialVitaTest(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory();self.key=os.urandom(32);self.seal=os.urandom(32);self.archive=Archive();self.now=1800000000
        self.service=Outbox(Path(self.tmp.name).resolve()/"db",self.key,self.seal,self.archive,lambda:None,enabled=True,recipient="fixture@example.test",attachments_enabled=True,clock=lambda:self.now)
        self.service.install(exclusive=True)
    def tearDown(self):self.tmp.cleanup()
    def request(self,method,path,body=None,actor=ACTOR):
        raw=canonical(body) if body is not None else b"";ts=str(self.now);nonce=os.urandom(16).hex()
        headers={"X-BYL-Actor":actor,"X-BYL-Timestamp":ts,"X-BYL-Nonce":nonce,"X-BYL-Signature":signature(self.key,method,path,actor,ts,nonce,raw)}
        return self.service.request(method,path,headers,raw)
    def payload(self,key="fixture",reply=True):
        data={"idempotency_key":key,"message":{"to":["fixture@example.test"],"subject":"Re: Original","body":"fixture [image]","body_html":HTML,"attachments":ITEMS}}
        if reply:data["reply_to"]="a"*32
        return data
    def test_real_request_mime_exact_ack_attachment_and_permission(self):
        data=self.payload()
        with ThreadPoolExecutor(max_workers=2) as pool:
            results=list(pool.map(lambda _:self.request("POST",PATH,data),range(2)))
        self.assertEqual(202,results[0][0]);self.assertEqual(results[0],results[1])
        job=results[0][1]["id"]
        self.assertEqual(404,self.request("GET",PATH+"/"+job+"/attachments/1")[0])
        changed={**data,"message":{**data["message"],"attachments":[ITEMS[0],{"name":"fixture.txt","data":"Yg=="}]}}
        self.assertEqual(422,self.request("POST",PATH,changed)[0])
        self.assertEqual(401,self.request("POST",PATH,data,actor="erp-999")[0])
        smtp=SMTP();self.assertEqual("accepted",self.service.step(factory=smtp));self.assertIsNone(self.service.step(factory=smtp));self.assertEqual(1,smtp.calls)
        msg=BytesParser(policy=policy.default).parsebytes(smtp.raw)
        self.assertEqual(SENDER,msg["From"]);self.assertEqual(SENDER,msg["Reply-To"]);self.assertEqual("<parent@example.test>",msg["In-Reply-To"])
        self.assertEqual(HTML,msg.get_body(("html",)).get_content().rstrip())
        self.assertEqual(["fixture.txt"],[p.get_filename() for p in msg.iter_attachments()])
        self.assertEqual(base64.b64decode(PNG),next(p for p in msg.walk() if p.get("Content-ID")=="<"+CID+">").get_payload(decode=True))
        status,detail=self.request("GET",PATH+"/"+job);self.assertEqual(200,status);self.assertIn("data:image/png;base64,",detail["inline_preview"])
        self.assertEqual(2,len(detail["attachment_parts"]));self.assertNotIn("attachments",detail)
        self.assertEqual({"name":"fixture.txt","data":"YQ=="},self.request("GET",PATH+"/"+job+"/attachments/2")[1])
        self.assertEqual(401,self.request("GET",PATH+"/"+job+"/attachments/1",actor="erp-999")[0])
        self.assertEqual(404,self.request("GET",PATH+"/"+job+"/attachments/9")[0])
        self.assertEqual(1,smtp.calls)
        summary=self.request("GET",PATH)[1]
        self.assertEqual(1,summary["capabilities"]["attachment_contract"])
        self.assertEqual(2,summary["jobs"][0]["attachment_count"])
        self.assertNotIn("attachment_parts",summary["jobs"][0])
        self.assertNotIn("body_html",summary["jobs"][0])
        self.assertEqual({"id","state","accepted_at","request_hash","reply_to"},set(summary["receipt_evidence"][0]))
    def test_default_disabled_revocation_and_uncertain_never_resend(self):
        self.service.attachments_enabled=False
        self.assertEqual(422,self.request("POST",PATH,self.payload())[0])
        self.assertNotIn("attachment_contract",self.service.view()["capabilities"])
        self.service.attachments_enabled=True
        job=self.service.enqueue(self.payload("revoked"))["id"];self.archive.allowed=False
        smtp=SMTP();self.assertEqual("failed",self.service.step(factory=smtp));self.assertEqual(0,smtp.calls)
        self.assertEqual(404,self.request("GET",PATH+"/"+job+"/attachments/1")[0])
        self.archive.allowed=True
        data=self.payload("timeout",False);job=self.service.enqueue(data)["id"]
        smtp=SMTP(timeout=True);self.assertEqual("uncertain",self.service.step(factory=smtp))
        self.assertEqual(job,self.service.enqueue(data)["id"]);self.assertIsNone(self.service.step(factory=smtp));self.assertEqual(1,smtp.calls)
    def test_disable_drains_without_downgrading_and_metadata_integrity(self):
        job=self.service.enqueue(self.payload("drain",False))["id"]
        with self.service.tx() as c:
            sealed=c.execute("SELECT sealed FROM send_summary WHERE job=?",(job,)).fetchone()[0]
            c.execute("DELETE FROM send_summary WHERE job=?",(job,))
        with self.assertRaises(ValueError):self.service.view()
        with self.service.tx() as c:c.execute("INSERT INTO send_summary VALUES(?,?)",(job,sealed))
        self.service.attachments_enabled=False
        self.assertEqual(422,self.request("POST",PATH,self.payload("disabled"))[0])
        smtp=SMTP();self.assertEqual("accepted",self.service.step(factory=smtp));self.assertEqual(1,smtp.calls)
        self.assertEqual(PNG,self.request("GET",PATH+"/"+job+"/attachments/1")[1]["data"])
        self.assertEqual("accepted",self.service.view(job)["status"])
        with self.service.tx() as c:
            c.execute("DELETE FROM send WHERE id=?",(job,))
            self.assertIsNone(c.execute("SELECT 1 FROM send_summary WHERE job=?",(job,)).fetchone())

    def test_worst_size_list_reads_only_same_transaction_metadata(self):
        raw=base64.b64encode(b"x"*(5*1024*1024)).decode()
        for i in range(20):
            self.now+=1
            self.service.enqueue({"idempotency_key":"big-"+str(i),"message":{"to":["fixture@example.test"],"subject":"Synthetic "+str(i),"body":"","attachments":[{"name":"full.bin","data":raw}]}})
        with self.service.tx() as c:
            count,size=c.execute("SELECT count(*),sum(length(sealed)) FROM send_summary").fetchone()
            self.assertEqual(20,count);self.assertLess(size,16000)
        original=self.service.unlock_text
        def only_summary(job,blob):
            self.assertTrue(job.endswith(":summary-v1"));self.assertLess(len(blob),8192);return original(job,blob)
        self.service.unlock_text=only_summary
        start=time.monotonic();rows=self.service.view()["jobs"];elapsed=time.monotonic()-start
        self.assertEqual(20,len(rows));self.assertTrue(all(x["attachment_count"]==1 and "attachments" not in x for x in rows))
        print("VITA_SYNTHETIC_20_METADATA",size,round(elapsed,4))
        self.service.unlock_text=original
        self.now+=1
        legacy=self.service.enqueue({"idempotency_key":"legacy","message":{"to":["fixture@example.test"],"subject":"Legacy","body":"plain"}})["id"]
        with self.service.tx() as c:c.execute("DELETE FROM send_summary WHERE job=?",(legacy,))
        self.assertEqual("Legacy",self.service.view()["jobs"][0]["subject"])
