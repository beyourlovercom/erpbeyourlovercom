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

if __name__=="__main__":unittest.main()
