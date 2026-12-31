import tempfile,unittest,json
from pathlib import Path
from vita_worker_phase import Phase
class PhaseTest(unittest.TestCase):
    def test_failure_class_no_secret_and_bounded(self):
        with tempfile.TemporaryDirectory() as t:
            p=Path(t);g=lambda path,mode:None;s=Phase()
            for i in range(12):s.set("archive_lease");self.assertTrue(s.record(p,g,"failed",PermissionError("sensitive fixture")))
            rows=json.loads((p/"phase-status.json").read_text())
            self.assertEqual(len(rows),8)
            self.assertTrue(all(x["phase"]=="archive_lease" and x["error"]=="PermissionError" for x in rows))
            self.assertNotIn("sensitive fixture",(p/"phase-status.json").read_text())
            s.set("done");self.assertTrue(s.record(p,g,"ok"))
            self.assertEqual(json.loads((p/"phase-status.json").read_text())[-1]["result"],"ok")
    def test_guard_failure_no_write(self):
        with tempfile.TemporaryDirectory() as t:
            p=Path(t)
            def deny(*a):raise PermissionError("fixture")
            self.assertFalse(Phase().record(p,deny,"failed",RuntimeError("fixture")))
            self.assertEqual(list(p.iterdir()),[])
    def test_phase_and_class_allowlist(self):
        with tempfile.TemporaryDirectory() as t:
            p=Path(t);s=Phase();s.set("private mail body")
            class SecretFixture(Exception):pass
            self.assertTrue(s.record(p,lambda *a:None,"failed",SecretFixture("hide")))
            data=json.loads((p/"phase-status.json").read_text())[-1]
            self.assertEqual(data["phase"],"identity");self.assertEqual(data["error"],"other")

    def test_archive_phase_independent_bounded_no_private_value(self):
        with tempfile.TemporaryDirectory() as t:
            p=Path(t);g=lambda *a:None;s=Phase()
            s.set("done");self.assertTrue(s.record(p,g,"ok"))
            for _ in range(10):self.assertTrue(s.record(p,g,"failed",archive_phase="append_tagged_refusal"))
            self.assertFalse(s.record(p,g,"failed",archive_phase="private text"))
            self.assertEqual(len(json.loads((p/"archive-phase-status.json").read_text())),8)
            self.assertEqual(json.loads((p/"phase-status.json").read_text())[-1]["phase"],"done")
