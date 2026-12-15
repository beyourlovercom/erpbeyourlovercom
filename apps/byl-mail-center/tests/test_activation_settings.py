import os,tempfile,unittest
from pathlib import Path
from mail_store import Store,canonical
from service_api import signature
from activation_settings import ActivationSettings

class ActivationSettingsTest(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.store=Store(Path(self.tmp.name)/"store",os.urandom(32))
        self.key=os.urandom(32)
        self.s=ActivationSettings(self.store,self.key,"erp-7","pilot@example.test",clock=lambda:1800000000)
    def tearDown(self):self.tmp.cleanup()
    def call(self,method,path,actor="erp-7",data=None):
        body=b"" if data is None else canonical(data)
        ts="1800000000";nonce=os.urandom(16).hex()
        h={"X-BYL-Actor":actor,"X-BYL-Timestamp":ts,"X-BYL-Nonce":nonce,
           "X-BYL-Signature":signature(self.key,method,path,actor,ts,nonce,body)}
        return self.s.request(method,path,h,body)
    def data(self,**kw):
        return dict({"address":"pilot@example.test","password":"fixture-only","kind":"personal","sync_days":30},**kw)
    def test_exact_operator_and_address(self):
        for actor,data in (("erp-8",self.data()),("erp-7",self.data(address="other@example.test")),("erp-7",self.data(kind="shared")),("erp-7",self.data(sync_days=0))):
            self.assertEqual(self.call("POST","/v1/settings/provision",actor,data)[0],401)
        self.assertEqual(self.call("GET","/v1/settings","erp-8")[0],401)
        self.assertEqual(self.call("GET","/v1/health","erp-health-uat")[0],200)
    def test_disabled_settings_and_no_mail_operations(self):
        code,data=self.call("POST","/v1/settings/provision",data=self.data())
        self.assertEqual(code,201);self.assertFalse(data["enabled"])
        mid=data["id"];base="/v1/mailboxes/"+mid
        self.assertEqual(self.call("POST",base+"/test",data={})[0],409)
        self.assertEqual(self.call("POST",base+"/settings",data={"password":"fixture-rotated","days":30})[0],200)
        self.assertEqual(self.call("POST",base+"/settings",data={"password":"fixture-rotated","days":90})[0],401)
        for method,path in (("POST",base+"/configure"),("POST",base+"/outbox"),("GET",base+"/messages"),("POST",base+"/grants")):
            self.assertEqual(self.call(method,path,data={} if method=="POST" else None)[0],401)
        code,settings=self.call("GET","/v1/settings")
        self.assertEqual(code,200);self.assertEqual(len(settings["mailboxes"]),1);self.assertFalse(settings["mailboxes"][0]["enabled"])
        self.assertFalse(settings["admin"]);self.assertEqual(settings["shared"],[])
    def test_other_owned_mailbox_not_visible_or_mutable(self):
        mid=self.store.provision("erp-7",admin=False,address="other@example.test",password="fixture",kind="personal",sync_days=30)
        self.assertEqual(self.call("GET","/v1/settings")[1]["mailboxes"],[])
        self.assertEqual(self.call("POST","/v1/mailboxes/"+mid+"/settings",data={"password":"fixture","days":30})[0],401)
