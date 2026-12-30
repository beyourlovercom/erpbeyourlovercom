"""Run only against isolated exact staged Vita source, never provisioned credentials."""
import os,tempfile,unittest,hashlib
from pathlib import Path
from email import policy
from email.parser import BytesParser
from vita_send import Outbox,SENDER,LOGIN,ACTOR,MAILBOX
from vita_sent_archive import step
from test_vita_receipt_identity import Archive, FakeSMTP

class NativeAcceptedMIME(unittest.TestCase):
    def test_same_transaction_preserves_actual_raw_and_no_replay(self):
        FakeSMTP.data_rows=[];FakeSMTP.logins=[];FakeSMTP.envelopes=[]
        with tempfile.TemporaryDirectory() as t:
            clock=[1797591700]
            box=Outbox(Path(t).resolve()/"outbox.db",os.urandom(32),os.urandom(32),Archive(),lambda:None,enabled=True,recipient="fixture@example.test",clock=lambda:clock[0])
            box.install(exclusive=True)
            payload={"idempotency_key":"fixture-one","message":{"to":["fixture@example.test"],"subject":"Synthetic","body":"fixture","body_html":"<div>Synthetic</div>"}}
            result=box.enqueue(payload);job=result["id"]
            self.assertEqual("accepted",box.step(factory=FakeSMTP))
            self.assertEqual(1,len(FakeSMTP.data_rows));self.assertIsNone(box.step(factory=FakeSMTP))
            with box.tx() as c:
                sealed,digest,state=c.execute("SELECT sealed_mime,sha256,state FROM sent_archive WHERE job=?",(job,)).fetchone()
                accepted=c.execute("SELECT state FROM send WHERE id=?",(job,)).fetchone()
            self.assertEqual(accepted,("accepted",));self.assertEqual(state,"pending")
            raw=FakeSMTP.data_rows[0]
            self.assertEqual(box.unlock_text(job,sealed),raw);self.assertEqual(digest,hashlib.sha256(raw).hexdigest())
            self.assertEqual(box.view(job)["status"],"accepted")
            msg=BytesParser(policy=policy.default).parsebytes(raw)
            self.assertEqual(str(msg["Message-ID"]),"<"+job+"@beyourlover.com>")
            self.assertEqual(str(msg["From"]),SENDER)
            self.assertEqual(str(msg["Reply-To"]),SENDER)
            self.assertIsNone(step(box,actor=ACTOR,mailbox=MAILBOX,factory=FakeSMTP))
            self.assertEqual(1,len(FakeSMTP.data_rows))
