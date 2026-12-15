"""Windows permanent preactivation gate tests; no real service or mail."""
import os,time,unittest
from unittest.mock import patch
if os.name!="nt":raise unittest.SkipTest("Windows service activation gate")
from windows_service import VOLUME,verify_proof,validate_config,HealthOnly

class ActivationGateTest(unittest.TestCase):
    def proof(self):
        return {"volume":VOLUME,"protected":True,"encrypted":True,"method":"XtsAes256","unlocked":True,"checked_at":1000}
    def config(self):
        return {"volume":VOLUME,"bind":"100.99.21.57","peer":"100.94.52.109","port":18746,"recovery_custody_confirmed":True}
    def test_exact_fresh_protected_proof(self):
        verify_proof(self.proof(),1001)
        for k,v in (("protected",False),("encrypted",False),("unlocked",False),("method","XtsAes128"),("volume","OTHER"),("checked_at",879),("checked_at",1002)):
            with self.subTest(field=k),self.assertRaises(ValueError):
                verify_proof(dict(self.proof(),**{k:v}),1001)
    def test_recovery_custody_and_private_peer(self):
        self.assertEqual(validate_config(self.config()),self.config())
        for k,v in (("recovery_custody_confirmed",False),("bind","0.0.0.0"),("peer","8.8.8.8"),("peer","100.99.21.57"),("port",443),("volume","OTHER")):
            with self.subTest(field=k),self.assertRaises(ValueError):
                validate_config(dict(self.config(),**{k:v}))
    def test_health_only_rejects_all_writes_and_settings(self):
        svc=HealthOnly(None,os.urandom(32),"fixture")
        with patch("windows_service.guard"):
            for method,path in (("POST","/v1/settings/provision"),("GET","/v1/settings"),("POST","/v1/health")):
                self.assertEqual(svc.request(method,path,{},b"{}")[0],409)
        with patch("windows_service.guard",side_effect=ValueError("locked")):
            self.assertEqual(svc.request("GET","/v1/health",{},b"")[0],503)

if __name__=="__main__":unittest.main()