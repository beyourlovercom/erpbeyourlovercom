import os
from pathlib import Path
import tempfile
import unittest
from mail_store import Store
from service_api import Service,signature
from mail_store import canonical

class TestSettings(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.store=Store(Path(self.temp.name)/"store",os.urandom(32))
        self.key=os.urandom(32)
        self.service=Service(self.store,self.key,admins=("erp-1",),clock=lambda:1800000000)
    def tearDown(self):
        self.temp.cleanup()
    def call(self,method,path,actor,data=None):
        body=canonical(data) if data is not None else b""
        ts="1800000000";nonce=os.urandom(16).hex()
        h={"X-BYL-Actor":actor,"X-BYL-Timestamp":ts,"X-BYL-Nonce":nonce,
           "X-BYL-Signature":signature(self.key,method,path,actor,ts,nonce,body)}
        return self.service.request(method,path,h,body)
    def provision(self,actor,kind="personal",address="user@example.test"):
        return self.call("POST","/v1/settings/provision",actor,{"address":address,"password":"fixture","kind":kind,"sync_days":30})
    def test_self_provision_is_disabled_and_scoped(self):
        status,body=self.provision("erp-2")
        self.assertEqual(201,status);self.assertFalse(body["enabled"])
        mid=body["id"]
        self.assertEqual([],self.call("GET","/v1/settings","erp-3")[1]["mailboxes"])
        self.assertEqual(400,self.provision("erp-3")[0])
        self.assertEqual(403,self.call("POST",f"/v1/mailboxes/{mid}/settings","erp-3",{"password":"fixture2","days":90})[0])
        self.assertEqual(200,self.call("POST",f"/v1/mailboxes/{mid}/settings","erp-2",{"password":"fixture2","days":90})[0])
        self.assertEqual(90,self.call("GET","/v1/settings","erp-2")[1]["mailboxes"][0]["sync_days"])
        self.assertEqual(403,self.call("POST",f"/v1/mailboxes/{mid}/default","erp-2",{})[0])
        self.assertEqual(403,self.provision("erp-2","shared","shared@example.test")[0])
    def test_shared_metadata_and_grants_no_implicit_read(self):
        status,body=self.provision("erp-1","shared","team@example.test")
        self.assertEqual(201,status);mid=body["id"]
        admin=self.call("GET","/v1/settings","erp-1")[1]
        self.assertEqual([],admin["mailboxes"])
        self.assertEqual(mid,admin["shared"][0]["id"])
        self.assertEqual(403,self.call("GET",f"/v1/mailboxes/{mid}/messages","erp-1")[0])
        grant={"actor":"erp-2","read":True,"send":True,"manage":False}
        self.assertEqual(403,self.call("POST",f"/v1/mailboxes/{mid}/grants","erp-2",grant)[0])
        self.assertEqual(200,self.call("POST",f"/v1/mailboxes/{mid}/grants","erp-1",grant)[0])
        self.assertEqual(mid,self.call("GET","/v1/settings","erp-2")[1]["mailboxes"][0]["id"])
        self.assertEqual(200,self.call("POST",f"/v1/mailboxes/{mid}/grants","erp-1",dict(grant,read=False,send=False))[0])
        self.assertEqual([],self.call("GET","/v1/settings","erp-2")[1]["mailboxes"])
