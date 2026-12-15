"""V1.2 simple storage and API gate regression; no network or disk mutation."""
import os,unittest
from unittest.mock import patch
if os.name!="nt":raise unittest.SkipTest("Windows service gate")
import windows_service_simple as w

class SimpleGateTest(unittest.TestCase):
    def config(self):
        return {"storage":"ordinary_directory","bind":"100.99.21.57","peer":"100.94.52.109","port":18746}
    def test_only_ordinary_directory_and_private_peer(self):
        self.assertEqual(w.validate_config(self.config()),self.config())
        for field,value in (("storage","bitlocker"),("bind","0.0.0.0"),("peer","8.8.8.8"),("peer","100.99.21.57"),("port",443)):
            with self.subTest(field=field),self.assertRaises(ValueError):w.validate_config(dict(self.config(),**{field:value}))
    def test_all_required_paths_under_project(self):
        with patch.object(w,"trusted_read",return_value=self.config()),patch.object(w,"check_data") as check:
            self.assertTrue(w.guard("fixture"))
            paths=[x.args[0] for x in check.call_args_list]
            self.assertEqual(len(paths),8)
            self.assertTrue(all(p.is_relative_to(w.ROOT) for p in paths))
            self.assertEqual(w.DATA_VOLUME,w.ROOT)
    def test_outside_project_rejected(self):
        with self.assertRaises(ValueError):w.check_data(w.ROOT.parent/"not-mail-center")
    def test_private_acl_failure_rejected(self):
        with patch.object(w,"assert_private",side_effect=PermissionError("fixture")):
            with self.assertRaises(PermissionError):w.check_data(w.ROOT/"data")
    def test_no_settings_or_writes_in_health_only(self):
        svc=w.HealthOnly(None,os.urandom(32),"fixture")
        with patch.object(w,"guard"):
            for method,path in (("GET","/v1/settings"),("POST","/v1/settings/provision"),("POST","/v1/health")):
                self.assertEqual(svc.request(method,path,{},b"{}")[0],409)
        with patch.object(w,"guard",side_effect=ValueError("fixture")):
            self.assertEqual(svc.request("GET","/v1/health",{},b"")[0],503)
if __name__=="__main__":unittest.main()