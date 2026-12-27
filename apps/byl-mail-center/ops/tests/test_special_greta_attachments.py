"""Exact isolated staged Greta alias routes and encrypted queue; no real network."""
import base64,os,tempfile,time,unittest
from email import policy
from email.message import EmailMessage
from email.parser import BytesParser
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor
from mail_store import Store,canonical
from workspace_runtime import WorkspaceRuntime
from service_api import signature

CID="byl-"+"b"*32+"@inline.local"
PNG="iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+iV1sAAAAASUVORK5CYII="
HTML='<div><b>fixture</b><img src="cid:'+CID+'"></div>'
ITEMS=[{"name":"pixel.png","data":PNG,"cid":CID,"mime":"image/png"},{"name":"fixture.txt","data":"YQ=="}]

class SMTP:
    def __init__(self,timeout=False):self.calls=0;self.raw=None;self.timeout=timeout
    def __call__(self,*a,**k):return self
    def ehlo_or_helo_if_needed(self):pass
    def login(self,account,password):assert account=="andy@beyourlover.com"
    def mail(self,sender):assert sender=="greta@beyourlover.com";return 250,b"ok"
    def rcpt(self,recipient):assert recipient=="fixture@example.test";return 250,b"ok"
    def data(self,raw):
        self.calls+=1;self.raw=raw
        if self.timeout:raise TimeoutError("synthetic")
        return 250,b"accepted"
    def close(self):pass

class SpecialGretaTest(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory();self.key=os.urandom(32);self.mb="a"*32;self.owner="erp-123";self.actor="erp-456"
        self.store=Store(Path(self.tmp.name)/"store",os.urandom(32))
        self.store.grant("admin",self.mb,self.owner,True,True,True)
        self.store.configure(self.owner,self.mb,"andy@beyourlover.com","fixture-only","personal",True,admin=True)
        self.store.observe_epoch(self.mb,"INBOX",1,"2026-11-15")
        parent=EmailMessage();parent["Message-ID"]="<parent@example.test>";parent["From"]="fixture@example.test";parent["Subject"]="Original";parent.set_content("Synthetic")
        self.store.ingest_uid(self.mb,"INBOX",1,1,parent.as_bytes(),advance=True)
        with self.store.tx() as c:self.mid=c.execute("SELECT message_id FROM inbox_uid WHERE mailbox_id=? AND uid=1",(self.mb,)).fetchone()[0]
        self.service=WorkspaceRuntime(self.store,self.key,{"actor":self.owner,"mailbox":self.mb,"approved_address":"andy@beyourlover.com","greta_actor":self.actor,"greta_compose_enabled":True,"greta_send_mode":"internal","greta_test_recipient":"fixture@example.test","greta_attachments_enabled":True},lambda:None)
        self.service.greta.set_manual_share(self.owner,self.mid,True,False)
        self.composer=self.service.greta_send;self.composer.install()
    def tearDown(self):self.tmp.cleanup()
    def request(self,method,suffix,body=None,actor=None):
        actor=actor or self.actor;path="/v1/alias/greta/"+suffix;raw=canonical(body) if body is not None else b"";ts=str(int(time.time()));nonce=os.urandom(16).hex()
        headers={"X-BYL-Actor":actor,"X-BYL-Timestamp":ts,"X-BYL-Nonce":nonce,"X-BYL-Signature":signature(self.key,method,path,actor,ts,nonce,raw)}
        return self.service.request(method,path,headers,raw)
    def payload(self,key="a",reply=True):
        data={"idempotency_key":key*32,"body":"fixture [image]","body_html":HTML,"erp_signature":True,"attachments":ITEMS}
        if reply:data["reply_to"]=self.mid
        else:data.update(to=["fixture@example.test"],subject="Synthetic")
        return data
    def test_exact_alias_signed_route_mime_no_cross_actor(self):
        self.assertEqual({"send":True,"attachment_contract":1},self.request("GET","capabilities")[1])
        self.assertEqual(403,self.request("GET","capabilities",actor=self.owner)[0])
        data=self.payload()
        with ThreadPoolExecutor(max_workers=2) as pool:results=list(pool.map(lambda _:self.request("POST","send",data),range(2)))
        self.assertEqual(202,results[0][0]);self.assertEqual(results[0],results[1]);job=results[0][1]["id"]
        self.assertEqual(404,self.request("GET","sent/"+job+"/attachments/1")[0])
        with self.assertRaises(ValueError):self.composer.enqueue(self.actor,{**data,"attachments":[ITEMS[0],{"name":"fixture.txt","data":"Yg=="}]})
        self.assertEqual(403,self.request("POST","send",data,actor=self.owner)[0])
        smtp=SMTP();self.assertEqual("accepted",self.composer.send_one(factory=smtp));self.assertIsNone(self.composer.send_one(factory=smtp));self.assertEqual(1,smtp.calls)
        msg=BytesParser(policy=policy.default).parsebytes(smtp.raw)
        self.assertEqual("greta@beyourlover.com",msg["From"]);self.assertEqual("greta@beyourlover.com",msg["Reply-To"]);self.assertEqual("<parent@example.test>",msg["In-Reply-To"])
        self.assertEqual(HTML,msg.get_body(("html",)).get_content().rstrip())
        self.assertEqual(["fixture.txt"],[p.get_filename() for p in msg.iter_attachments()])
        self.assertEqual(base64.b64decode(PNG),next(p for p in msg.walk() if p.get("Content-ID")=="<"+CID+">").get_payload(decode=True))
        status,detail=self.request("GET","sent/"+job);self.assertEqual(200,status);self.assertIn("data:image/png;base64,",detail["inline_preview"])
        self.assertEqual(2,len(detail["attachment_parts"]))
        self.assertEqual({"name":"fixture.txt","data":"YQ=="},self.request("GET","sent/"+job+"/attachments/2")[1])
        self.assertEqual(403,self.request("GET","sent/"+job+"/attachments/1",actor=self.owner)[0])
        self.assertNotIn("body_html",self.request("GET","sent")[1]["items"][0])
        self.assertEqual(1,smtp.calls)
    def test_default_disabled_revocation_and_uncertain_never_resend(self):
        self.composer.attachments_enabled=False
        self.assertEqual(0,self.request("GET","capabilities")[1]["attachment_contract"])
        with self.assertRaises(ValueError):self.composer.enqueue(self.actor,self.payload())
        self.composer.attachments_enabled=True
        job=self.composer.enqueue(self.actor,self.payload("c"))["id"]
        self.service.greta.set_manual_share(self.owner,self.mid,False,False)
        smtp=SMTP();self.assertEqual("failed",self.composer.send_one(factory=smtp));self.assertEqual(0,smtp.calls)
        self.assertEqual(404,self.request("GET","sent/"+job+"/attachments/1")[0])
        data=self.payload("d",False);job=self.composer.enqueue(self.actor,data)["id"]
        smtp=SMTP(timeout=True);self.assertEqual("uncertain",self.composer.send_one(factory=smtp));self.assertEqual(job,self.composer.enqueue(self.actor,data)["id"])
        self.assertIsNone(self.composer.send_one(factory=smtp));self.assertEqual(1,smtp.calls)
    def test_disable_drains_and_legacy_summary_fallback_and_cleanup(self):
        job=self.composer.enqueue(self.actor,self.payload("e",False))["id"]
        self.composer.attachments_enabled=False
        with self.assertRaises(ValueError):self.composer.enqueue(self.actor,self.payload("f",False))
        smtp=SMTP();self.assertEqual("accepted",self.composer.send_one(factory=smtp));self.assertEqual(1,smtp.calls)
        self.assertEqual(PNG,self.request("GET","sent/"+job+"/attachments/1")[1]["data"])
        with self.store.tx() as c:
            sealed=c.execute("SELECT sealed FROM workspace_greta_outbox_summary WHERE job=?",(job,)).fetchone()[0]
            c.execute("DELETE FROM workspace_greta_outbox_summary WHERE job=?",(job,))
        with self.assertRaises(ValueError):self.composer.sent(self.actor)
        with self.store.tx() as c:c.execute("INSERT INTO workspace_greta_outbox_summary VALUES(?,?)",(job,sealed))
        legacy=self.composer.enqueue(self.actor,{"idempotency_key":"1"*32,"to":["fixture@example.test"],"subject":"Legacy","body":"plain"})["id"]
        self.assertEqual("accepted",self.composer.send_one(factory=smtp))
        with self.store.tx() as c:c.execute("DELETE FROM workspace_greta_outbox_summary WHERE job=?",(legacy,))
        self.assertTrue(any(x["subject"]=="Legacy" for x in self.composer.sent(self.actor)["items"]))
        with self.store.tx() as c:
            c.execute("DELETE FROM workspace_greta_outbox WHERE job=?",(job,))
            self.assertIsNone(c.execute("SELECT 1 FROM workspace_greta_outbox_summary WHERE job=?",(job,)).fetchone())

    def test_worst_size_list_uses_only_metadata(self):
        raw=base64.b64encode(b"x"*(5*1024*1024)).decode()
        for i in range(50):
            self.composer.enqueue(self.actor,{"idempotency_key":f"{i:032x}","to":["fixture@example.test"],"subject":"Big "+str(i),"body":"","attachments":[{"name":"full.bin","data":raw}]})
        # Test only list behavior with synthetic DB rows; actual acceptance is tested above.
        with self.store.tx() as c:
            c.execute("UPDATE workspace_greta_outbox SET status='accepted',accepted_at=123 WHERE actor=?",(self.actor,))
            count,size=c.execute("SELECT count(*),sum(length(sealed)) FROM workspace_greta_outbox_summary").fetchone()
            self.assertEqual(50,count);self.assertLess(size,40000)
        original=self.store.open
        def only_summary(blob,kind,*args):
            self.assertEqual("greta_outbox_summary",kind);self.assertLess(len(blob),8192);return original(blob,kind,*args)
        self.store.open=only_summary
        start=time.monotonic();rows=self.composer.sent(self.actor)["items"];elapsed=time.monotonic()-start
        self.assertEqual(50,len(rows));self.assertTrue(all(x["attachment_count"]==1 and "attachments" not in x for x in rows))
        print("GRETA_SYNTHETIC_50_METADATA",size,round(elapsed,4))
