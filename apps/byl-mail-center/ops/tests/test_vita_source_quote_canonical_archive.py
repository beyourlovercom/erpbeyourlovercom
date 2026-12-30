"""Actual installed CanonicalSupport and read-only archive adapter, synthetic archive only."""
from pathlib import Path
from tempfile import TemporaryDirectory
from contextlib import closing
from hashlib import sha256
import os,sqlite3,unittest
from email import policy
from email.parser import BytesParser
from vita_send import Outbox,ACTOR,MAILBOX,LOGIN
from vita_archive import CanonicalSupport
from support_archive_readonly import ReadOnlySupportStore
from mail_store import Store
from test_vita_source_quote_overlay import Archive,request,PNG,HASH,SOURCE
from test_vita_receipt_identity import FakeSMTP

class CanonicalSourceQuote(unittest.TestCase):
    def test_exact_inbox_source_readonly_acl_and_native_worker(self):
        FakeSMTP.data_rows=[];FakeSMTP.logins=[];FakeSMTP.envelopes=[]
        with TemporaryDirectory() as t:
            root=Path(t).resolve();key=os.urandom(32)
            writer=Store(root/"archive",key)
            writer.configure("owner",MAILBOX,LOGIN,"fixture","personal",True,admin=True)
            writer.grant("owner",MAILBOX,ACTOR,True,False,False)
            writer.observe_epoch(MAILBOX,"INBOX",10,"2026-12-29")
            raw=Archive().reply_source(ACTOR,MAILBOX,SOURCE)
            writer.ingest_uid(MAILBOX,"INBOX",10,1,raw,advance=True)
            with closing(sqlite3.connect(writer.db)) as c:
                source=c.execute("SELECT id FROM message WHERE mailbox_id=?",(MAILBOX,)).fetchone()[0]
            nonce=root/"nonce";nonce.mkdir(mode=0o700)
            before=sha256(writer.db.read_bytes()).hexdigest()
            ro=ReadOnlySupportStore(writer.root,key,nonce)
            adapter=CanonicalSupport(ro,lambda:{"address":LOGIN,"password":"fixture"})
            self.assertEqual(adapter.reply_source(ACTOR,MAILBOX,source),raw)
            with self.assertRaises(PermissionError):adapter.reply_source("erp-1",MAILBOX,source)
            with self.assertRaises(PermissionError):adapter.reply_source(ACTOR,"0"*32,source)
            o=Outbox(root/"outbox.db",os.urandom(32),os.urandom(32),adapter,lambda:None,enabled=True,recipient="fixture@example.test",source_quote_enabled=True)
            o.install(exclusive=True)
            job=o.enqueue(request(source=source))["id"]
            self.assertEqual(o.step(factory=FakeSMTP),"accepted")
            mime=BytesParser(policy=policy.default).parsebytes(FakeSMTP.data_rows[0])
            images=[p for p in mime.walk() if p.get_content_type()=="image/png"]
            self.assertEqual(len(images),1);self.assertEqual(images[0].get_payload(decode=True),PNG)
            self.assertEqual(sha256(writer.db.read_bytes()).hexdigest(),before)
            self.assertEqual(o.view(job)["status"],"accepted")
