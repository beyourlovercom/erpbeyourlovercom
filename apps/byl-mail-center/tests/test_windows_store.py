"""Run only in the isolated private Windows candidate directory."""
import os
from pathlib import Path
import tempfile
import unittest
if os.name!="nt":
    raise unittest.SkipTest("Windows ACL fixture")
import win32api,win32security
from storage_security import assert_private
from mail_store import Store
from service_api import Service,signature
import time,uuid

class WindowsStoreTest(unittest.TestCase):
    def test_synthetic_private_store_and_real_signed_settings(self):
        with tempfile.TemporaryDirectory(dir=Path(__file__).parent) as d:
            root=Path(d)/"store";root.mkdir()
            assert_private(root)
            key,sign=os.urandom(32),os.urandom(32)
            store=Store(root,key)
            mid=store.provision("erp-1","fixture@example.test","synthetic-only","personal",30)
            store=Store(root,key)
            service=Service(store,sign,admins=("erp-1",),settings_only=True)
            ts=str(int(time.time()));nonce=uuid.uuid4().hex;path="/v1/settings"
            h={"X-BYL-Actor":"erp-1","X-BYL-Timestamp":ts,"X-BYL-Nonce":nonce,
               "X-BYL-Signature":signature(sign,"GET",path,"erp-1",ts,nonce,b"")}
            status,result=service.request("GET",path,h,b"")
            self.assertEqual(status,200)
            self.assertEqual(result["mailboxes"][0]["id"],mid)
            self.assertFalse(result["mailboxes"][0]["enabled"])
            self.assertNotIn(b"synthetic-only",(root/"mail-center.sqlite3").read_bytes())
            assert_private(root/"mail-center.sqlite3")
    def test_broad_acl_rejected(self):
        with tempfile.TemporaryDirectory(dir=Path(__file__).parent) as d:
            sd=win32security.GetNamedSecurityInfo(d,win32security.SE_FILE_OBJECT,win32security.DACL_SECURITY_INFORMATION)
            acl=sd.GetSecurityDescriptorDacl()
            acl.AddAccessAllowedAce(win32security.ACL_REVISION,0x1f01ff,win32security.ConvertStringSidToSid("S-1-1-0"))
            win32security.SetNamedSecurityInfo(d,win32security.SE_FILE_OBJECT,win32security.DACL_SECURITY_INFORMATION,None,None,acl,None)
            with self.assertRaises(ValueError):assert_private(d)



class WorkspaceRestoreTest(unittest.TestCase):
    def test_populated_workspace_restore_is_quarantined(self):
        from backup_simple import backup, restore_quarantined
        from workspace_tags import tags
        from test_protocols import mail
        with tempfile.TemporaryDirectory(dir=Path(__file__).parent) as d:
            stage = Path(d)
            key, bkey = os.urandom(32), os.urandom(32)
            s = Store(stage/'source',key)
            actor = 'erp-1'
            mailbox = s.provision(actor,'fixture@example.test','synthetic','personal',30)
            s.configure('fixture-admin',mailbox,'fixture@example.test','synthetic','personal',True,admin=True)
            s.observe_epoch(mailbox,'INBOX',1,'2026-12-01')
            s.ingest_uid(mailbox,'INBOX',1,1,mail(attach=True),advance=True)
            with s.tx() as db:
                mid = db.execute('SELECT id FROM message').fetchone()[0]
            tag = tags(s,actor,mailbox,dict(op='save',name='test',color='blue'))['tags'][0]['id']
            tags(s,actor,mailbox,dict(op='assign',mid=mid,ids=[tag]))
            s.enqueue(actor,mailbox,'fixture',b'synthetic')
            s.put_attachment(actor,mailbox,b'bytes')
            target = stage/'restored'
            target.mkdir()
            archive = stage/'archive.enc'
            self.assertEqual(2,backup(s.root,key,bkey,archive))
            self.assertTrue(restore_quarantined(target,key,bkey,archive))
            restored = Store(target,key)
            with restored.tx() as db:
                self.assertEqual((0,),db.execute('SELECT enabled FROM mailbox').fetchone())
                self.assertEqual(('uncertain',),db.execute('SELECT state FROM outbox').fetchone())
                self.assertEqual((mid,tag),db.execute('SELECT mid,tag FROM workspace_mark').fetchone())
                self.assertEqual((1,),db.execute('SELECT last_uid FROM folder_cursor').fetchone())
                self.assertIsNotNone(db.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone())
            self.assertEqual([],restored.mailboxes(actor))
            with self.assertRaises(PermissionError):
                tags(restored,actor,mailbox)

if __name__=="__main__":unittest.main()
