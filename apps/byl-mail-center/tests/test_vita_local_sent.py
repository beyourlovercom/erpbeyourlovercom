import unittest,tempfile
from pathlib import Path
from test_vita_sent_archive import Box, original, BOX, JOB
import vita_local_sent as local

class VitaLocalSent(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory();self.addCleanup(self.tmp.cleanup)
        self.box=Box(Path(self.tmp.name).resolve()/"fixture.sqlite")
        self.start=self.box.now-10
        self.args=dict(actor="erp-18",mailbox=BOX,expected_mailbox=BOX,gate=lambda:self.start)
        with self.box.tx() as c:
            c.execute("CREATE TABLE send(id TEXT PRIMARY KEY,state TEXT,accepted INT,created INT)")
            local.install(c)
            c.execute("INSERT INTO send VALUES (?,?,?,?)",(JOB,"accepted",self.box.now,self.start))
    def test_exact_encrypted_original_and_dedup(self):
        raw=original()
        self.assertTrue(local.capture_accepted(self.box,JOB,raw,**self.args))
        self.assertTrue(local.capture_accepted(self.box,JOB,raw,**self.args))
        with self.box.tx() as c:
            row=c.execute("SELECT sealed_mime FROM vita_local_sent").fetchall()
            self.assertEqual(len(row),1);self.assertNotIn(b"Synthetic only",row[0][0])
            self.assertEqual(c.execute("SELECT state FROM send").fetchone(),("accepted",))
        page=local.list_originals(self.box,query="synthetic",**self.args)
        self.assertEqual(page["total"],1);self.assertEqual(page["items"][0]["folder"],"local_sent")
        self.assertNotIn("text",page["items"][0]);self.assertNotIn("uid",page["items"][0])
        detail=local.detail_original(self.box,job=JOB,**self.args)
        self.assertEqual(detail["message_id"],"<"+JOB+"@beyourlover.com>")
        self.assertIn("Synthetic only",detail["body_html"])
        self.assertNotIn("uid",detail)
        self.assertEqual(local.list_originals(self.box,query="nonexistent",**self.args)["total"],0)
    def test_not_historical_wrong_identity_or_uncertain(self):
        for j,state,created in [("b"*32,"uncertain",self.start),("c"*32,"accepted",self.start-1)]:
            with self.box.tx() as c:c.execute("INSERT INTO send VALUES (?,?,?,?)",(j,state,self.box.now,created))
            self.assertFalse(local.capture_accepted(self.box,j,original(j),**self.args))
        self.assertFalse(local.capture_accepted(self.box,JOB,original(),**dict(self.args,actor="erp-1")))
        self.assertFalse(local.capture_accepted(self.box,JOB,original(),**dict(self.args,expected_mailbox="c"*32)))
        self.assertEqual(local.list_originals(self.box,**self.args)["total"],0)
    def test_revoked_and_expired(self):
        self.assertTrue(local.capture_accepted(self.box,JOB,original(),**self.args))
        with self.assertRaises(PermissionError):local.detail_original(self.box,job=JOB,**dict(self.args,gate=lambda:None))
        self.box.now+=local.RETENTION+1
        with self.assertRaises(KeyError):local.detail_original(self.box,job=JOB,**self.args)
        local.purge(self.box)
        with self.box.tx() as c:
            self.assertEqual(c.execute("SELECT COUNT(*) FROM vita_local_sent").fetchone(),(0,))
            self.assertEqual(c.execute("SELECT state FROM send").fetchone(),("accepted",))
    def test_tamper_fails_closed(self):
        self.assertTrue(local.capture_accepted(self.box,JOB,original(),**self.args))
        with self.box.tx() as c:c.execute("UPDATE vita_local_sent SET sha256='wrong'")
        with self.assertRaises(PermissionError):local.detail_original(self.box,job=JOB,**self.args)
    def test_signed_route_exact_gate_and_no_archive_mode_collision(self):
        root=Path(self.tmp.name)
        flag=root/"sent-local-on";flag.write_text(str(self.start))
        mode=local.LocalSentMode(root,lambda p,k:None)
        self.assertTrue(mode.enabled())
        self.assertTrue(local.capture_accepted(self.box,JOB,original(),**dict(self.args,gate=mode.gate)))
        path="/v1/mailboxes/"+BOX+"/outbox/local-sent/"
        args=dict(box=self.box,actor="erp-18",expected_mailbox=BOX,mode=mode)
        code,result=local.signed_route(**args,method="POST",path=path+"search",data={"query":"Synthetic","offset":0,"limit":20})
        self.assertEqual((code,result["total"]),(200,1))
        code,result=local.signed_route(**args,method="GET",path=path+JOB,data={})
        self.assertEqual((code,result["id"]),(200,JOB))
        self.assertEqual(local.signed_route(**dict(args,actor="erp-17"),method="GET",path=path+JOB,data={})[0],403)
        self.assertEqual(local.signed_route(**args,method="POST",path=path+JOB,data={})[0],404)
        (root/"sent-archive-on").touch()
        self.assertFalse(mode.enabled())
        self.assertEqual(local.signed_route(**args,method="GET",path=path+JOB,data={})[0],403)
        (root/"sent-archive-on").unlink();flag.unlink()
        self.assertEqual(local.signed_route(**args,method="GET",path=path+JOB,data={})[0],403)
    def test_read_only_connection_and_no_defaultoff_write_lock(self):
        import sqlite3
        from unittest.mock import patch
        with patch.object(self.box,"tx",side_effect=AssertionError("unexpected write transaction")):
            local.purge(self.box)
        self.assertTrue(local.capture_accepted(self.box,JOB,original(),**self.args))
        # A writer holds RESERVED lock; an independent read-only reader can still read.
        writer=sqlite3.connect(self.box.path)
        writer.execute("BEGIN IMMEDIATE")
        try:
            with patch.object(self.box,"tx",side_effect=AssertionError("unexpected write transaction")):
                self.assertEqual(local.list_originals(self.box,**self.args)["total"],1)
                local.purge(self.box)
            with local.read_tx(self.box) as c:
                with self.assertRaises(sqlite3.OperationalError):c.execute("DELETE FROM vita_local_sent")
        finally:writer.rollback();writer.close()
