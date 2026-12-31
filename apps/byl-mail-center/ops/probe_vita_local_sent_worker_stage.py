from tempfile import TemporaryDirectory
from pathlib import Path
from time import time
from vita_send import Outbox,ACTOR,MAILBOX
from test_vita_receipt_identity import Archive,FakeSMTP
import vita_local_sent as local,hashlib
with TemporaryDirectory() as t:
    root=Path(t).resolve();now=int(time());mode=local.LocalSentMode(root,lambda *a:None)
    q=Outbox(root/'synthetic-worker.sqlite',b'a'*32,b'b'*32,Archive(),lambda:None,enabled=True,recipient='fixture@example.test',clock=lambda:now)
    q.install(exclusive=True)
    def enqueue(i):
        return q.enqueue({'idempotency_key':'synthetic-local-'+str(i),'message':{'to':['fixture@example.test'],'subject':'Synthetic worker '+str(i),'body':'Only synthetic'}})['id']
    off=enqueue(1);assert q.step(factory=FakeSMTP)=='accepted'
    with q.tx() as c:assert c.execute('SELECT COUNT(*) FROM vita_local_sent').fetchone()[0]==0
    (root/'sent-local-on').write_text(str(now))
    job=enqueue(2);assert q.step(factory=FakeSMTP,capture_local=mode)=='accepted'
    with q.tx() as c:
        row=c.execute('SELECT job,sealed_mime,sha256 FROM vita_local_sent').fetchone()
        assert row[0]==job and q.unlock_text(job,row[1])==FakeSMTP.data_rows[-1] and row[2]==hashlib.sha256(FakeSMTP.data_rows[-1]).hexdigest()
        assert c.execute('SELECT COUNT(*) FROM sent_archive').fetchone()[0]==0
    assert q.step(factory=FakeSMTP,capture_local=mode) is None
    assert len(FakeSMTP.data_rows)==2
    print('actual accepted canonical fake SMTP hook PASS; capture exact MIME; ordinary OFF unchanged; no IMAP APPEND, no real SMTP')
