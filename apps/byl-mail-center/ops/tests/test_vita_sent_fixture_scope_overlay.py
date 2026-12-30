"""Exact installed Vita worker/source-only fixture; no actual SMTP or provider."""
import tempfile,unittest,os,json
from pathlib import Path
from vita_send import Outbox
from vita_sent_fixture_scope import FixtureScope,TRACE,SUBJECT,RECIPIENT
from test_vita_source_quote_overlay import Archive,request,SOURCE,FakeSMTP
class ScopedNativeCapture(unittest.TestCase):
    def test_real_canonical_fake_smtp_exact_scope(self):
        FakeSMTP.data_rows=[];FakeSMTP.logins=[];FakeSMTP.envelopes=[]
        with tempfile.TemporaryDirectory() as t:
            root=Path(t).resolve();now=1797591700
            scope=FixtureScope(root,lambda *a:None,lambda:now)
            scope.path.write_text(json.dumps({"v":1,"issued":now-1,"expires":now+120,"source":SOURCE}))
            box=Outbox(root/"outbox.db",os.urandom(32),os.urandom(32),Archive(),lambda:None,enabled=True,recipient=RECIPIENT,source_quote_enabled=True,clock=lambda:now)
            box.install(exclusive=True)
            unrelated={"idempotency_key":"b"*64,"message":{"to":[RECIPIENT],"subject":"Unrelated","body":"Synthetic unrelated"}}
            unrelated_id=box.enqueue(unrelated)["id"]
            self.assertEqual(box.step(factory=FakeSMTP,capture_fixture=scope),"accepted")
            self.assertIsNone(scope.selected())
            exact=request(reply=False,idem="c"*64);exact["message"].update(to=[RECIPIENT],subject=SUBJECT,body=TRACE+"\n\nOriginal")
            job=box.enqueue(exact)["id"]
            self.assertEqual(box.step(factory=FakeSMTP,capture_fixture=scope),"accepted")
            self.assertEqual(scope.selected(),job)
            with box.tx() as c:
                self.assertEqual(c.execute("SELECT job FROM sent_archive").fetchall(),[(job,)])
                self.assertEqual(c.execute("SELECT id,state FROM send ORDER BY id").fetchall(),sorted([(job,"accepted"),(unrelated_id,"accepted")]))
            self.assertEqual(len(FakeSMTP.data_rows),2)
            self.assertEqual(box.enqueue(exact)["id"],job);self.assertIsNone(box.step(factory=FakeSMTP,capture_fixture=scope))
            self.assertEqual(len(FakeSMTP.data_rows),2)
