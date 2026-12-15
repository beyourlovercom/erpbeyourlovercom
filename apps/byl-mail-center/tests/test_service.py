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
    def test_thread_access_default_off_and_scoped_reauthorization(self):
        raw=b"From: sender@example.test\r\nTo: mailbox@example.test\r\nSubject: fixture\r\nMessage-ID: <fixture@example.test>\r\n\r\nfixture thread"
        self.store.ingest_uid("m1","INBOX",1,1,raw)
        row=self.store.list_messages("alice","m1")[0]
        thread=row["thread_id"]
        path="/v1/mailboxes/m1/threads/"+thread
        self.assertEqual(409,self.call("POST",path+"/authorize",data={})[0])
        self.service.thread_access=True
        self.assertEqual((200,{"allowed":True,"version":1}),self.call("POST",path+"/authorize",data={}))
        self.assertEqual(403,self.call("POST",path+"/authorize","bob",{})[0])
        self.assertEqual(404,self.call("POST","/v1/mailboxes/m1/threads/unknown/authorize",data={})[0])
        self.assertEqual(200,self.call("GET",path+"/messages")[0])
        self.assertEqual("fixture thread",self.call("GET",path+"/messages/"+row["id"])[1]["text"])
        self.assertEqual(404,self.call("GET",path+"/messages/unknown")[0])
        self.service.settings_only=True
        self.assertEqual(409,self.call("POST",path+"/authorize",data={})[0])
        self.service.settings_only=False
        self.store.grant("admin","m1","alice",False,False,True)
        self.assertEqual(403,self.call("POST",path+"/authorize",data={})[0])
        self.assertEqual(403,self.call("GET",path+"/messages/"+row["id"])[0])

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
