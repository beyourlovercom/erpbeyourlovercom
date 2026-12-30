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
    def test_exact_worker_failure_phases(self):
        import importlib.util
        from unittest.mock import patch
        spec=importlib.util.spec_from_file_location("fixture_worker",Path(__file__).resolve().parents[1]/"worker"/"vita_worker.py")
        w=importlib.util.module_from_spec(spec);spec.loader.exec_module(w)
        with patch.object(w,"who",return_value="wrong"):
            with self.assertRaises(PermissionError):w.main()
        self.assertEqual(w.phase.phase,"identity")
        with patch.object(w,"who",return_value=w.ADMIN),patch.object(w,"guarded"),patch.object(w,"queue_guard",side_effect=PermissionError("fixture")):
            with self.assertRaises(PermissionError):w.main()
        self.assertEqual(w.phase.phase,"queue_guard")
        # Existing function bodies retained: only classification and bounded diagnostics added.
        with tempfile.TemporaryDirectory() as t:
            root=Path(t).resolve();(root/"worker").mkdir();(root/"queue-seal.bin").write_bytes(b"x"*32)
            with patch.object(w,"ROOT",root),patch.object(w,"QUEUE",root),patch.object(w,"who",return_value=w.ADMIN),patch.object(w,"guarded"),patch.object(w,"queue_guard"),patch.object(w.sys,"argv",["fixture"]):
                w.main()
                self.assertEqual(w.phase.phase,"sender_flag")
                self.assertFalse((root/"worker"/"phase-status.json").exists())
    def test_exact_worker_archive_lease_install_and_step(self):
        import importlib.util,sys,types
        from contextlib import nullcontext
        from unittest.mock import patch,Mock
        spec=importlib.util.spec_from_file_location("fixture_worker",Path(__file__).resolve().parents[1]/"worker"/"vita_worker.py")
        w=importlib.util.module_from_spec(spec);spec.loader.exec_module(w)
        with tempfile.TemporaryDirectory() as t:
            root=Path(t).resolve();(root/"worker").mkdir();(root/"worker"/"sender-on").touch();(root/"queue-seal.bin").write_bytes(b"x"*32)
            archive=root/"archive";sr=archive/"store";sr.mkdir(parents=True);(sr/"attachments").mkdir();(sr/"mail-center.sqlite3").touch();(archive/"single-owner.lock").touch();(archive/"store-key.dpapi").touch()
            side=types.SimpleNamespace(ARCHIVE=archive,ENTROPY=b"fake",ACTOR=w.ACTOR,MAILBOX=w.MAILBOX)
            acl=types.SimpleNamespace(support_guard=lambda *a:None,shared_guarded_lease=Mock(side_effect=PermissionError("synthetic busy")))
            store=types.SimpleNamespace(ReadOnlySupportStore=Mock(return_value=Mock()))
            q=Mock();q.step.return_value=None
            with patch.object(w,"ROOT",root),patch.object(w,"QUEUE",root),patch.object(w,"ARCHIVE",archive),patch.object(w,"who",return_value=w.ADMIN),patch.object(w,"guarded"),patch.object(w,"queue_guard"),patch.object(w.sys,"argv",["fixture"]),patch.dict(sys.modules,{"support_read_sidecar":side,"support_archive_acl":acl,"support_archive_readonly":store}),patch.object(w.win32crypt,"CryptUnprotectData",return_value=(None,b"y"*32)),patch.object(w,"CanonicalSupport"),patch.object(w,"Outbox",return_value=q),patch.object(w,"vita_guarded_lease",side_effect=PermissionError("synthetic ACL failure")) as nativeLease:
                with self.assertRaises(PermissionError):w.main()
                self.assertEqual(w.phase.phase,"archive_lease");q.install.assert_not_called()
                nativeLease.side_effect=None;nativeLease.return_value=nullcontext(False)
                w.main();self.assertEqual(w.phase.phase,"archive_lease");self.assertTrue(w.phase.skip);q.install.assert_not_called()
                nativeLease.return_value=nullcontext(True)
                q.install.side_effect=RuntimeError("synthetic")
                with self.assertRaises(RuntimeError):w.main()
                self.assertEqual(w.phase.phase,"install");q.step.assert_not_called()
                q.install.side_effect=None;q.step.side_effect=TimeoutError("synthetic")
                with self.assertRaises(TimeoutError):w.main()
                self.assertEqual(w.phase.phase,"smtp_step")
                q.step.side_effect=None;w.main()
                self.assertEqual(w.phase.phase,"smtp_step")
                self.assertEqual(q.step.call_count,2)