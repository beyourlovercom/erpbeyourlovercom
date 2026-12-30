import errno,tempfile,unittest
try:import msvcrt
except ImportError:raise unittest.SkipTest("Windows CRT lease only")
from pathlib import Path
from unittest.mock import patch
from vita_archive_lease import vita_guarded_lease
class LeaseTest(unittest.TestCase):
    def test_actual_contended_lock_and_recovery(self):
        with tempfile.TemporaryDirectory() as t:
            p=Path(t)/"fixture.lock";p.write_bytes(b"x")
            guard=lambda p:None
            with p.open("r+b") as f:
                msvcrt.locking(f.fileno(),msvcrt.LK_NBLCK,1)
                try:
                    with vita_guarded_lease(p,guard) as available:self.assertFalse(available)
                finally:f.seek(0);msvcrt.locking(f.fileno(),msvcrt.LK_UNLCK,1)
            with vita_guarded_lease(p,guard) as available:self.assertTrue(available)
    def test_guard_open_and_body_fail_hard(self):
        with tempfile.TemporaryDirectory() as t:
            p=Path(t)/"fixture.lock";p.write_bytes(b"x")
            def deny(p):raise PermissionError(errno.EACCES,"guard")
            with self.assertRaises(PermissionError):
                with vita_guarded_lease(p,deny):self.fail("guard bypass")
            with self.assertRaises(FileNotFoundError):
                with vita_guarded_lease(p.with_name("missing"),lambda p:None):self.fail("open bypass")
            with self.assertRaises(PermissionError):
                with vita_guarded_lease(p,lambda p:None) as available:
                    self.assertTrue(available);raise PermissionError(errno.EACCES,"body")
            with vita_guarded_lease(p,lambda p:None) as available:self.assertTrue(available)
    def test_non_contention_lock_error_fails(self):
        with tempfile.TemporaryDirectory() as t:
            p=Path(t)/"fixture.lock";p.write_bytes(b"x")
            with patch("vita_archive_lease.msvcrt.locking",side_effect=PermissionError(errno.EPERM,"other")):
                with self.assertRaises(PermissionError):
                    with vita_guarded_lease(p,lambda p:None):self.fail("wrong errno bypass")