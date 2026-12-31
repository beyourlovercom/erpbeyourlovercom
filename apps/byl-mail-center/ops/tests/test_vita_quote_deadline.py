"""Synthetic deadline/normal-send regression against exact installed overlay."""
import os,tempfile,unittest
from pathlib import Path
from vita_quote_deadline import enabled,PRODUCTION_MARKER
from vita_send import Outbox
from test_vita_source_quote_overlay import Archive,request
from test_vita_receipt_identity import FakeSMTP

class Deadline(unittest.TestCase):
    def test_expiry_changes_running_outbox_without_restart(self):
        with tempfile.TemporaryDirectory() as tmp:
            d=Path(tmp).resolve(); flag=d/"source-quote-on"; now=[1900000000]
            allowed=[True]
            def guard(path,kind):
                if not allowed[0] or not path.is_file() or kind!="readonly":raise PermissionError()
            gate=lambda:enabled(flag,guard,lambda:now[0])
            box=Outbox(d/"test.db",os.urandom(32),os.urandom(32),Archive(),lambda:None,enabled=True,recipient="fixture@example.test",source_quote_enabled=gate)
            box.install(exclusive=True)
            self.assertFalse(box.view()["capabilities"]["source_quote_images"])
            for value in (b"",b"1900001801\n",b"1900000000\n",b"1900000700\r\n",b"1900000700\nextra"):
                flag.write_bytes(value);self.assertFalse(gate())
            flag.write_bytes(b"1900000700\n");self.assertTrue(gate())
            allowed[0]=False;self.assertFalse(gate());allowed[0]=True
            self.assertTrue(box.view()["capabilities"]["source_quote_images"])
            job=box.enqueue(request(idem="expiring"))["id"]
            now[0]=1900000700
            self.assertFalse(box.view()["capabilities"]["source_quote_images"])
            with self.assertRaises(ValueError):box.enqueue(request(idem="late"))
            FakeSMTP.data_rows=[];FakeSMTP.logins=[];FakeSMTP.envelopes=[]
            self.assertEqual(box.step(factory=FakeSMTP),"failed")
            self.assertEqual(box.view(job)["status"],"failed")
            self.assertEqual(FakeSMTP.data_rows,[])
            ordinary={"idempotency_key":"ordinary","message":{"to":["fixture@example.test"],"subject":"Normal","body":"routine","body_html":"<p>routine</p>"}}
            box.enqueue(ordinary)
            self.assertEqual(box.step(factory=FakeSMTP),"accepted")
            self.assertEqual(len(FakeSMTP.data_rows),1)
            flag.unlink();self.assertFalse(gate())
    def test_production_marker_current_outbox_and_revocation(self):
        for mode in ('accepted','revoked'):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as tmp:
                d=Path(tmp).resolve(); flag=d/"source-quote-on"; prod=d/"source-quote-production-on"
                def guard(p,k):
                    if not p.is_file() or p.is_symlink() or k!="readonly":raise PermissionError()
                gate=lambda:enabled(flag,guard)
                box=Outbox(d/"test.db",os.urandom(32),os.urandom(32),Archive(),lambda:None,enabled=True,recipient="fixture@example.test",source_quote_enabled=gate)
                box.install(exclusive=True)
                self.assertFalse(box.view()["capabilities"]["source_quote_images"])
                prod.write_bytes(PRODUCTION_MARKER)
                self.assertTrue(box.view()["capabilities"]["source_quote_images"])
                job=box.enqueue(request(idem="prod-"+mode))["id"]
                if mode=='revoked':prod.unlink()
                FakeSMTP.data_rows=[];FakeSMTP.logins=[];FakeSMTP.envelopes=[]
                expected='accepted' if mode=='accepted' else 'failed'
                self.assertEqual(box.step(factory=FakeSMTP),expected)
                self.assertEqual(box.view(job)["status"],expected)
                self.assertEqual(len(FakeSMTP.data_rows),1 if mode=='accepted' else 0)
                if mode=='accepted':prod.unlink()
                self.assertFalse(box.view()["capabilities"]["source_quote_images"])
                ordinary={"idempotency_key":"ordinary","message":{"to":["fixture@example.test"],"subject":"Normal","body":"routine","body_html":"<p>routine</p>"}}
                box.enqueue(ordinary)
                self.assertEqual(box.step(factory=FakeSMTP),"accepted")
                self.assertEqual(len(FakeSMTP.data_rows),2 if mode=='accepted' else 1)
if __name__=="__main__":unittest.main()
