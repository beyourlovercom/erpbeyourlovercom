"""Regression for role-separated volume identity; mocks only."""
import os,time,unittest
from unittest.mock import patch
if os.name!="nt":raise unittest.SkipTest("Windows volume identity gate")
import windows_service as w

class RoleSeparatedVolumeTests(unittest.TestCase):
    def test_exact_canonical_data_volume_only(self):
        def volume(p):
            if p==w.ROOT:return "host-volume"
            if p==w.DATA_VOLUME/"data":return w.VOLUME.lower()
            raise AssertionError("unexpected path")
        with patch.object(w,"actual_volume",side_effect=volume):
            w.check_mount()
    def test_wrong_data_volume_rejected(self):
        with patch.object(w,"actual_volume",return_value="host-volume"):
            with self.assertRaises(ValueError):w.check_mount()
    def test_host_volume_fallback_rejected(self):
        with patch.object(w,"actual_volume",return_value=w.VOLUME.lower()):
            with self.assertRaises(ValueError):w.check_mount()
    def test_stale_privileged_proof_rejected_before_path_access(self):
        proof={"volume":w.VOLUME,"protected":True,"encrypted":True,"method":"XtsAes256","unlocked":True,"checked_at":int(time.time())-121}
        with patch.object(w,"trusted_read",return_value=proof),patch.object(w,"check_mount") as mount:
            with self.assertRaises(w.GuardFailure) as err:w.guard("fixture")
            self.assertEqual(err.exception.point,"proof")
            mount.assert_not_called()
    def test_access_denied_not_a_success(self):
        class Denied(OSError):winerror=5
        with patch.object(w,"actual_volume",side_effect=w.VolumePathError("open",Denied())):
            with self.assertRaises(w.VolumePathError):w.check_mount()
    def test_file_volume_mismatch_rejected(self):
        with patch.object(w,"assert_private"),patch.object(w,"actual_volume",return_value="other"):
            with self.assertRaises(ValueError):w.check_data(w.DATA_VOLUME/"data"/"mail-center.sqlite3")
if __name__=="__main__":unittest.main()