import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time
import unittest
from http.client import HTTPConnection
from cryptography.exceptions import InvalidTag
from mail_store import Store, canonical
from runtime_pilot import backup, restore_quarantined, exclusive, key_file, exclusive_write, serve_bounded
from connection_probe import scoped_probe
from service_api import Service, signature

class TestRuntime(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.base=Path(self.temp.name)
        self.root=self.base/"data";self.root.mkdir(mode=0o700)
        self.keys=self.base/"keys";self.keys.mkdir(mode=0o700)
        self.key=os.urandom(32);self.sign=os.urandom(32);self.backup_key=os.urandom(32)
        exclusive_write(self.keys/"store",self.key)
        exclusive_write(self.keys/"sign",self.sign)
        self.store=Store(self.root,self.key)
        self.mailbox=self.store.provision("erp-2","staff@example.test","synthetic-value","personal",30)
    def tearDown(self):
        self.temp.cleanup()
    def signed(self,method,path,actor="erp-2",body=b""):
        ts=str(int(time.time()));nonce=os.urandom(16).hex()
        return {"X-BYL-Actor":actor,"X-BYL-Timestamp":ts,"X-BYL-Nonce":nonce,
                "X-BYL-Signature":signature(self.sign,method,path,actor,ts,nonce,body)}
    def test_key_permissions_and_exclusive_lock(self):
        self.assertEqual(self.key,key_file(self.keys/"store"))
        (self.keys/"store").chmod(0o644)
        with self.assertRaises(ValueError):key_file(self.keys/"store")
        with exclusive(self.root):
            with self.assertRaises(BlockingIOError):
                with exclusive(self.root): pass
            with self.assertRaises(BlockingIOError):
                backup(self.root,self.key,self.backup_key,self.base/"snapshot")
    def test_encrypted_restore_quarantine(self):
        job=self.store.enqueue("erp-2",self.mailbox,"one",b"fixture-message")
        self.assertTrue(self.store.claim(job))
        attachment=self.store.put_attachment("erp-2",self.mailbox,b"fixture-file")
        out=self.base/"snapshot"
        self.assertEqual(2,backup(self.root,self.key,self.backup_key,out))
        self.assertNotIn(b"SQLite format",out.read_bytes())
        self.assertNotIn(b"fixture-file",out.read_bytes())
        target=self.base/"restore";target.mkdir(mode=0o700)
        with self.assertRaises(InvalidTag):
            restore_quarantined(target,self.key,os.urandom(32),out)
        self.assertTrue(restore_quarantined(target,self.key,self.backup_key,out))
        restored=Store(target,self.key)
        with restored.tx() as c:
            self.assertEqual("uncertain",c.execute("SELECT state FROM outbox WHERE id=?",(job,)).fetchone()[0])
            self.assertEqual((0,0,0),c.execute("SELECT can_read,can_send,can_manage FROM mailbox_grant WHERE mailbox_id=?",(self.mailbox,)).fetchone())
            self.assertEqual(0,c.execute("SELECT enabled FROM mailbox WHERE id=?",(self.mailbox,)).fetchone()[0])
        self.assertEqual((self.root/"attachments"/attachment).read_bytes(),(target/"attachments"/attachment).read_bytes())
        with self.assertRaises(ValueError):
            serve_bounded(target,self.key,self.sign,"erp-1",0,1)
    def test_settings_only_no_admin_personal_grant_or_enable(self):
        service=Service(self.store,self.sign,admins=("erp-1",),settings_only=True)
        for action,data,expected in (
            ("grants",{"actor":"erp-1","read":True,"send":True,"manage":True},403),
            ("configure",{"address":"staff@example.test","password":"fixture","kind":"personal","enabled":True},409),
            ("scope",{"days":0},409),
        ):
            path="/v1/mailboxes/"+self.mailbox+"/"+action
            body=canonical(data)
            self.assertEqual(expected,service.request("POST",path,self.signed("POST",path,"erp-1",body),body)[0])
        self.assertEqual([],self.store.settings("erp-1")["mailboxes"])
        self.assertFalse(self.store.settings("erp-2")["mailboxes"][0]["enabled"])

    def test_tampered_backup_rejected_before_restore(self):
        out=self.base/"snapshot"
        backup(self.root,self.key,self.backup_key,out)
        raw=bytearray(out.read_bytes());raw[-1]^=1
        bad=self.base/"bad";exclusive_write(bad,bytes(raw))
        target=self.base/"restore";target.mkdir(mode=0o700)
        with self.assertRaises(InvalidTag):
            restore_quarantined(target,self.key,self.backup_key,bad)
        self.assertEqual([],list(target.iterdir()))
    def test_real_bounded_service_restart(self):
        job=self.store.enqueue("erp-2",self.mailbox,"one",b"fixture-message")
        self.assertTrue(self.store.claim(job))
        path=Path(__file__).resolve().parents[1]/"runtime_pilot.py"
        args=[sys.executable,str(path),"--root",str(self.root),"--store-key",str(self.keys/"store"),
              "--signing-key",str(self.keys/"sign"),"--admin","erp-1","--seconds","10"]
        for recovered in (1,0):
            proc=subprocess.Popen(args,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
            try:
                line=proc.stdout.readline().strip()
                self.assertIn("recovered="+str(recovered),line)
                port=int(line.split()[1].split("=")[1])
                c=HTTPConnection("127.0.0.1",port,timeout=4)
                c.request("GET","/v1/settings",headers=self.signed("GET","/v1/settings"))
                response=c.getresponse()
                self.assertEqual(200,response.status)
                self.assertEqual(self.mailbox,json.loads(response.read())["mailboxes"][0]["id"])
                c.close()
                with self.assertRaises(BlockingIOError):
                    with exclusive(self.root):pass
                c=HTTPConnection("127.0.0.1",port,timeout=4)
                route="/v1/mailboxes/"+self.mailbox+"/outbox"
                body=b"{}"
                c.request("POST",route,body=body,headers=self.signed("POST",route,body=body))
                self.assertEqual(409,c.getresponse().status);c.close()
            finally:
                proc.terminate()
                out,err=proc.communicate(timeout=10)
            self.assertEqual(0,proc.returncode)
            self.assertIn("STOPPED",out)
        self.assertEqual("uncertain",self.store.state("erp-2",self.mailbox,job))

class FakeImap:
    def __init__(self,*args,**kw):
        assert kw["ssl_context"].check_hostname
    def login(self,*_):return "OK",[b"fixture"]
    def logout(self):return "BYE",[b"fixture"]

class FakeSmtp:
    def __init__(self,*args,**kw):
        assert kw["context"].check_hostname
    def ehlo_or_helo_if_needed(self):pass
    def login(self,*_):return 235,b"fixture"
    def close(self):pass

class TestProbe(unittest.TestCase):
    def test_scope_and_no_activation(self):
        with tempfile.TemporaryDirectory() as tmp:
            store=Store(Path(tmp)/"data",os.urandom(32))
            mid=store.provision("erp-2","staff@example.test","fixture","personal",30)
            another=store.provision("erp-2","other@example.test","fixture","personal",30)
            with self.assertRaises(PermissionError):scoped_probe(store,"staff@example.test")
            probe=scoped_probe(store,"staff@example.test",FakeImap,FakeSmtp)
            with self.assertRaises(PermissionError):probe("erp-3",mid,False)
            with self.assertRaises(PermissionError):probe("erp-2",another,False)
            key=os.urandom(32)
            service=Service(store,key,settings_only=True,connection_probe=probe)
            path="/v1/mailboxes/"+mid+"/test";body=b"{}"
            stamp=str(int(time.time()));nonce=os.urandom(16).hex()
            headers={"X-BYL-Actor":"erp-2","X-BYL-Timestamp":stamp,"X-BYL-Nonce":nonce,
                     "X-BYL-Signature":signature(key,"POST",path,"erp-2",stamp,nonce,body)}
            code,result=service.request("POST",path,headers,body)
            self.assertEqual(200,code)
            self.assertEqual({"ok":True,"imap":"authenticated","smtp":"authenticated"},result)
            self.assertFalse(store.settings("erp-2")["mailboxes"][0]["enabled"])
            with store.tx() as c:
                self.assertEqual(0,c.execute("SELECT count(*) FROM outbox").fetchone()[0])
                self.assertEqual(0,c.execute("SELECT count(*) FROM message").fetchone()[0])
