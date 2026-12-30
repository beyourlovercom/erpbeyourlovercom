"""Synthetic deadline/normal-send regression against exact installed overlay."""
import os,tempfile,unittest
from pathlib import Path
from vita_quote_deadline import enabled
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
if __name__=="__main__":unittest.main()
