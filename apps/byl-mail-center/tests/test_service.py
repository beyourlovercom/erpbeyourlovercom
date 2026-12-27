import json
import os
from pathlib import Path
import tempfile
import threading
import unittest
from http.client import HTTPConnection
from mail_store import Store, canonical
from service_api import Service, make_server, signature

class TestService(unittest.TestCase):
    def test_tag_scope_and_persistence(self):
        from test_protocols import mail
        path='/v1/mailboxes/m1/tags'
        def post(**data):
            return self.call('POST',path,data=data)
        self.store.observe_epoch('m1','INBOX',1,'2026-11-15')
        self.store.ingest_uid('m1','INBOX',1,1,mail('<tags@example.test>'),advance=True)
        mid=self.call('GET','/v1/mailboxes/m1/folders/inbox')[1]['items'][0]['id']
        self.assertEqual(200,post(op='save',name=' Case ',color='blue')[0])
        self.assertEqual(400,post(op='save',name='case',color='red')[0])
        ids=[x['id'] for x in post(op='save',name='二',color='red')[1]['tags']]
        self.assertEqual(1,post(op='assign',mid=mid,ids=ids+ids)[1]['total'])
        self.assertEqual(403,self.call('GET',path,'bob')[0])
        self.assertEqual(1,len(post(op='view',tag='all',page=0)[1]['items']))
        self.assertEqual(1,post(op='delete',id=ids[0])[1]['total'])
        self.assertEqual(0,post(op='delete',id=ids[1])[1]['total'])
        self.assertEqual(200,self.call('GET','/v1/mailboxes/m1/messages/'+mid)[0])
    def test_html_detail_is_shared_across_authorized_mailboxes(self):
        from email.message import EmailMessage
        # These are synthetic roles, not production accounts or grants.
        scopes = ("andy", "support", "hiko", "pr", "newsletter")
        for mailbox in scopes:
            actor = "staff-" + mailbox
            self.store.grant("admin", mailbox, actor, True, False, False)
            self.store.observe_epoch(mailbox, "INBOX", 1, "2026-11-15")
            message = EmailMessage()
            message["Message-ID"] = "<html-" + mailbox + "@example.test>"
            message.set_content("Plain fallback")
            message.add_alternative('<table><tr><td>Shared format</td></tr></table><img src="https://tracker.invalid/x"><script>bad()</script>', subtype="html")
            self.store.ingest_uid(mailbox,"INBOX",1,1,message.as_bytes(),advance=True)
            plain = EmailMessage()
            plain["Message-ID"] = "<plain-" + mailbox + "@example.test>"
            plain.set_content("Only plain")
            self.store.ingest_uid(mailbox,"INBOX",1,2,plain.as_bytes(),advance=True)
            path = "/v1/mailboxes/" + mailbox
            status, rows = self.call("GET",path+"/folders/inbox",actor)
            self.assertEqual(200,status)
            self.assertEqual(2,len(rows["items"]))
            self.assertTrue(all("body_html" not in item for item in rows["items"]))
            mids = {r["uid"]:r["id"] for r in rows["items"]}
            status, rich = self.call("GET",path+"/messages/"+mids[1],actor)
            self.assertEqual(200,status)
            self.assertIn("<table",rich["body_html"])
            self.assertNotIn("tracker.invalid",rich["body_html"])
            self.assertNotIn("<script",rich["body_html"])
            self.assertEqual("Plain fallback",rich["text"].strip())
            self.assertFalse(rich["html_not_rendered"])
            status, simple = self.call("GET",path+"/messages/"+mids[2],actor)
            self.assertEqual(200,status)
            self.assertNotIn("body_html",simple)
            self.assertEqual("Only plain",simple["text"].strip())
            self.assertEqual(403,self.call("GET",path+"/messages/"+mids[1],"bob")[0])
            self.store.grant("admin",mailbox,actor,False,False,False)
            self.assertEqual(403,self.call("GET",path+"/messages/"+mids[1],actor)[0])
        self.assertEqual(403,self.call("GET","/v1/mailboxes/unconfigured/folders/inbox","bob")[0])

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)/"store"
        self.key = os.urandom(32)
        self.store = Store(self.root,self.key)
        self.api_key = os.urandom(32)
        self.now = 1800000000
        self.service = Service(self.store,self.api_key,admins=("admin",),clock=lambda:self.now)
        self.store.grant("admin","m1","alice",True,True,True)
        self.store.grant("admin","m2","bob",True,True,False)
        self.store.configure("admin","m1","mailbox@example.test","test-only-value","personal",True,admin=True)
    def tearDown(self):
        self.tmp.cleanup()
    def signed(self,method,path,actor="alice",data=None,ts=None):
        body=canonical(data) if data is not None else b""
        stamp=str(self.now if ts is None else ts)
        nonce=os.urandom(16).hex()
        headers={"X-BYL-Actor":actor,"X-BYL-Timestamp":stamp,"X-BYL-Nonce":nonce,
                 "X-BYL-Signature":signature(self.api_key,method,path,actor,stamp,nonce,body)}
        return headers,body
    def call(self,method,path,actor="alice",data=None):
        h,b=self.signed(method,path,actor,data)
        return self.service.request(method,path,h,b)
    def test_folder_search_before_pagination_and_acl(self):
        from test_protocols import mail
        self.store.observe_epoch("m1","INBOX",1,"2026-11-15")
        self.store.observe_epoch("m1","Sent",1,"2026-11-15")
        for i in range(1,206):
            raw=mail("<search-"+str(i)+"@example.test>")
            if i==1:raw=raw.replace(b"Subject:",b"Subject: 43503 ")
            self.store.ingest_uid("m1","INBOX",1,i,raw,advance=True)
        self.store.ingest_uid("m1","Sent",1,1,mail("<sent-only-43503@example.test>"),advance=True)
        self.store.ingest_uid("m1","Sent",1,2,mail("<search-1@example.test>").replace(b"Subject:",b"Subject: 43503 "),advance=True)
        path="/v1/mailboxes/m1/folders/inbox/search"
        def req(query="",page=0,limit=20,sort="desc",actor="alice",url=path):
            return self.call("POST",url,actor,data=dict(query=query,page=page,limit=limit,sort=sort))
        status,result=req()
        self.assertEqual(200,status)
        self.assertEqual(205,result["total"])
        self.assertEqual(20,len(result["items"]))
        self.assertFalse(any("43503" in row["subject"] for row in result["items"]))
        status,result=req("43503")
        self.assertEqual(200,status)
        self.assertEqual(1,result["total"])
        self.assertIn("43503",result["items"][0]["subject"])
        self.assertEqual(200,len(req(limit=200)[1]["items"]))
        self.assertEqual(5,len(req(page=1,limit=200)[1]["items"]))
        self.assertEqual(400,req(limit=201)[0])
        self.assertEqual(403,req(actor="bob")[0])
        self.assertEqual(2,req("43503",url="/v1/mailboxes/m1/folders/sent/search")[1]["total"])
        result=req("43503",url="/v1/mailboxes/m1/folders/all_mail/search")[1]
        self.assertEqual(2,result["total"])
        self.assertEqual({"inbox","sent"},{row["folder"] for row in result["items"]})
        url="/v1/mailboxes/m1/folders/all_mail/search"
        all_rows=req(limit=200,url=url)[1]["items"]
        read_ids=[row["id"] for row in all_rows if row["folder"]=="inbox"]
        payload=dict(query="",page=0,limit=20,sort="desc",read_ids=read_ids)
        status,unread=self.call("POST",url,data=payload)
        self.assertEqual(200,status)
        self.assertEqual(205-len(read_ids),unread["total"])
        self.assertTrue(all(r["folder"]=="inbox" and r["id"] not in read_ids for r in unread["items"]))
        self.assertEqual(403,self.call("POST",url,"bob",data=payload)[0])
        self.assertEqual(400,self.call("POST",path,data=payload)[0])
        self.assertEqual(400,self.call("POST",url,data=dict(payload,read_ids=["bad"]))[0])
    def test_status_filters_are_authorized_before_pagination(self):
        from test_protocols import mail
        self.store.observe_epoch("m1","INBOX",1,"2026-11-15")
        for i in range(1,24):
            self.store.ingest_uid("m1","INBOX",1,i,mail("<status-"+str(i)+"@example.test>",attach=(i==1)),advance=True)
        url="/v1/mailboxes/m1/folders/inbox/search"
        base=dict(query="",page=0,limit=20,sort="desc")
        status,found=self.call("POST",url,data=dict(base,has_attachments=True))
        self.assertEqual(200,status)
        self.assertEqual(1,found["total"])
        self.assertEqual(1,found["items"][0]["files"])
        mid=found["items"][0]["id"]
        status,selected=self.call("POST",url,data=dict(base,include_ids=[mid]))
        self.assertEqual(200,status)
        self.assertEqual([mid],[r["id"] for r in selected["items"]])
        self.assertEqual(0,self.call("POST",url,data=dict(base,include_ids=[]))[1]["total"])
        self.assertEqual(403,self.call("POST",url,"bob",data=dict(base,include_ids=[mid]))[0])
        self.assertEqual(400,self.call("POST",url,data=dict(base,include_ids=["bad"]))[0])
        self.assertEqual(400,self.call("POST",url,data=dict(base,has_attachments="true"))[0])
    def test_encrypted_storage(self):
        job=self.store.enqueue("alice","m1","one",b"fixture-message-body")
        aid=self.store.put_attachment("alice","m1",b"fixture-attachment-body")
        self.assertNotIn(b"fixture-message-body",self.store.db.read_bytes())
        self.assertNotIn(b"test-only-value",self.store.db.read_bytes())
        self.assertNotIn(b"mailbox@example.test",self.store.db.read_bytes())
        self.assertNotIn(b"fixture-attachment-body",(self.store.files/aid).read_bytes())
        self.assertEqual("queued",Store(self.root,self.key).state("alice","m1",job))
        with self.assertRaises(ValueError):
            Store(self.root,os.urandom(32))
    def test_authentication_and_replay(self):
        path="/v1/health"
        h,b=self.signed("GET",path)
        self.assertEqual(200,self.service.request("GET",path,h,b)[0])
        self.assertEqual(401,self.service.request("GET",path,h,b)[0])
        h,b=self.signed("GET",path,ts=self.now-61)
        self.assertEqual(401,self.service.request("GET",path,h,b)[0])
        h,b=self.signed("GET",path)
        self.assertEqual(401,self.service.request("GET",path,h,b"changed")[0])
    def test_replay_survives_reopen(self):
        h,b=self.signed("GET","/v1/health")
        self.assertEqual(200,self.service.request("GET","/v1/health",h,b)[0])
        other=Service(Store(self.root,self.key),self.api_key,clock=lambda:self.now)
        self.assertEqual(401,other.request("GET","/v1/health",h,b)[0])
    def test_mailbox_acl_and_config(self):
        status,res=self.call("GET","/v1/mailboxes")
        self.assertEqual(200,status)
        self.assertEqual(["m1"],[x["id"] for x in res["mailboxes"]])
        self.assertNotIn("test-only-value",json.dumps(res))
        self.assertEqual(403,self.call("GET","/v1/mailboxes/m2/messages")[0])
        self.assertEqual(403,self.call("GET","/v1/mailboxes/m1/messages","admin")[0])
        self.assertEqual(403,self.call("POST","/v1/mailboxes/m2/grants",data={"actor":"alice","read":True,"send":True,"manage":True})[0])
        cfg={"address":"mailbox@example.test","password":"test-rotation","kind":"personal","enabled":True}
        self.assertEqual(200,self.call("POST","/v1/mailboxes/m1/configure",data=cfg)[0])
        cfg["address"]="different@example.test"
        self.assertEqual(403,self.call("POST","/v1/mailboxes/m1/configure",data=cfg)[0])
    def test_outbox_api_idempotency_revocation(self):
        path="/v1/mailboxes/m1/outbox"
        data={"idempotency_key":"one","message":{"to":["recipient@example.test"],"subject":"test","body":"fixture"}}
        status,res=self.call("POST",path,data=data)
        self.assertEqual(202,status)
        self.assertEqual("queued",res["status"])
        self.assertEqual(res["id"],self.call("POST",path,data=data)[1]["id"])
        self.assertEqual(403,self.call("POST",path,"bob",data)[0])
        self.store.grant("admin","m1","alice",True,False,True)
        self.assertFalse(self.store.claim(res["id"]))
        self.assertEqual(403,self.call("POST",path,data=data)[0])
    def test_inline_image_exact_queue_receipt_no_duplicate_mime(self):
        from test_protocols import FakeSMTP
        from protocols import send_one
        from email import policy
        from email.parser import BytesParser
        cid="byl-"+"b"*32+"@inline.local"
        item={"name":"pixel.png","data":"iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+iV1sAAAAASUVORK5CYII=","cid":cid,"mime":"image/png"}
        data={"idempotency_key":"inline-fixture","message":{"to":["recipient@example.test"],"subject":"Fixture","body":"[图片：pixel.png]","body_html":'<div><img src="cid:'+cid+'"></div>',"attachments":[item]}}
        path="/v1/mailboxes/m1/outbox"
        status,res=self.call("POST",path,data=data)
        self.assertEqual(202,status)
        self.assertEqual(res["id"],self.call("POST",path,data=data)[1]["id"])
        self.assertEqual(403,self.call("POST",path,"bob",data)[0])
        fake=FakeSMTP("ok")
        self.assertEqual("accepted",send_one(self.store,res["id"],factory=fake))
        self.assertEqual("accepted",self.call("GET",path+"/"+res["id"])[1]["status"])
        self.assertIsNone(send_one(self.store,res["id"],factory=fake))
        self.assertEqual(1,fake.data_calls)
        msg=BytesParser(policy=policy.default).parsebytes(fake.raw)
        self.assertEqual(1,len([part for part in msg.walk() if part.get("Content-ID")=="<"+cid+">"]))
        self.assertEqual(res["id"],self.call("POST",path,data=data)[1]["id"])
        self.assertEqual(1,fake.data_calls)

    def test_actual_loopback_http(self):
        server=make_server(self.service)
        t=threading.Thread(target=server.serve_forever,daemon=True)
        t.start()
        try:
            self.assertEqual("127.0.0.1",server.server_address[0])
            c=HTTPConnection("127.0.0.1",server.server_port,timeout=5)
            h,b=self.signed("GET","/v1/mailboxes")
            c.request("GET","/v1/mailboxes",body=b,headers=h)
            resp=c.getresponse()
            res=json.loads(resp.read())
            self.assertEqual(200,resp.status)
            self.assertEqual("no-store",resp.getheader("Cache-Control"))
            self.assertEqual(["m1"],[x["id"] for x in res["mailboxes"]])
            c.close()
        finally:
            server.shutdown()
            server.server_close()
            t.join(5)

    def test_workspace_folder_pages_and_scoped_outbox(self):
        from test_protocols import mail
        from protocols import prepare
        path="/v1/mailboxes/m1/folders/inbox"
        self.assertEqual("not_started",self.call("GET",path)[1]["sync"]["state"])
        self.store.observe_epoch("m1","INBOX",1,"2026-11-15")
        for i in range(1,23):
            self.store.ingest_uid("m1","INBOX",1,i,mail("<fixture-"+str(i)+"@example.test>"),advance=True)
        self.store.ingest_uid("m1","INBOX",1,23,mail("<fixture-1@example.test>"),advance=True)
        code,first=self.call("GET",path)
        self.assertEqual(200,code)
        self.assertEqual(20,len(first["items"]))
        self.assertEqual(23,first["items"][0]["uid"])
        self.assertEqual("Fixture",first["items"][0]["subject"])
        self.assertEqual("fixture text",first["items"][0]["snippet"].strip())
        self.assertNotIn("text",first["items"][0])
        n=first["next"]
        code,second=self.call("GET",path+"/"+str(n["epoch"])+"/"+str(n["before"]))
        self.assertEqual(200,code);self.assertEqual(2,len(second["items"]))
        self.assertFalse(set(x["id"] for x in first["items"])&set(x["id"] for x in second["items"]))
        self.assertEqual(403,self.call("GET",path,"bob")[0])
        self.store.observe_epoch("m1","INBOX",2,None)
        self.assertEqual(400,self.call("GET",path+"/1/3")[0])
        self.assertEqual([],self.call("GET",path)[1]["items"])
        payload=prepare({"to":["recipient@example.test"],"subject":"fixture","body":"fixture"})
        job=self.store.enqueue("alice","m1","one",payload,configured_only=True)
        self.assertEqual({"items":[{"id":job,"state":"queued"}]},self.call("GET","/v1/mailboxes/m1/outbox")[1])
        self.assertEqual(403,self.call("GET","/v1/mailboxes/m1/outbox","bob")[0])
        self.assertEqual(409,self.call("POST","/v1/mailboxes/m1/sync/inbox",data={})[0])

    def test_settings_mode_never_exposes_workspace(self):
        self.service=Service(self.store,self.api_key,settings_only=True,clock=lambda:self.now)
        for method,path,data in (("GET","folders/inbox",None),("GET","outbox",None),
                                 ("POST","sync/inbox",{}),("GET","messages",None)):
            self.assertEqual(409,self.call(method,"/v1/mailboxes/m1/"+path,data=data)[0])
