import os, sqlite3, tempfile, unittest
from unittest.mock import patch
from contextlib import redirect_stdout
from io import StringIO
from pathlib import Path
from contextlib import contextmanager, closing
from email.message import EmailMessage
from email import policy
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from vita_sent_archive import install, record_accepted, capture_accepted, purge_expired, RAW_RETENTION, step, identity, probe_accepted, SENDER, LOGIN

JOB="a"*32; BOX="b"*32; TO="fixture@example.test"
SUBJECT="Synthetic only"
def original(job=JOB):
    msg=EmailMessage(policy=policy.SMTP);msg["From"]=SENDER;msg["Reply-To"]=SENDER
    msg["To"]=TO;msg["Subject"]=SUBJECT;msg["Message-ID"]="<"+job+"@beyourlover.com>"
    msg["Date"]="Tue, 29 Dec 2026 00:00:00 +0000";msg.set_content("Synthetic only")
    msg.add_alternative("<p>Synthetic only</p>",subtype="html")
    return msg.as_bytes()
class Archive:
    def credentials(self,a,b):
        assert a=="erp-18" and b==BOX
        return {"address":LOGIN,"password":"fixture-only"}
class Box:
    enabled=True
    archive=Archive()
    now=10000
    def __init__(self,path):self.path=path;self.aead=AESGCM(os.urandom(32))
    def clock(self):return self.now
    def guard(self): pass
    def view(self,job):return {"id":job,"status":"accepted","to":[TO],"subject":SUBJECT}
    def lock_text(self,job,raw):
        nonce=os.urandom(12);return nonce+self.aead.encrypt(nonce,raw,job.encode())
    def unlock_text(self,job,data):return self.aead.decrypt(data[:12],data[12:],job.encode())
    @contextmanager
    def tx(self):
        db=sqlite3.connect(self.path)
        try:
            db.execute("BEGIN IMMEDIATE");yield db;db.commit()
        finally:db.close()
class Provider:
    rows={};appends=[];mode="ok";epoch=10;listing=[b'(\\Sent) "/" "Sent"'];calls=0
    def __init__(self,*a,**k):type(self).calls+=1
    def __enter__(self):return self
    def __exit__(self,*args):pass
    def login(self,a,p):
        assert a==LOGIN and p=="fixture-only"
        return "OK",[]
    def list(self):return "OK",self.listing
    def select(self,f,readonly):
        assert f=='"Sent"' and readonly
        return "OK",[]
    def response(self,k):return k,[str(self.epoch).encode()]
    def uid(self,cmd,*args):
        if cmd=="SEARCH":return "OK",[" ".join(self.rows).encode()]
        assert cmd=="FETCH" and args[1]=="(UID BODY.PEEK[HEADER.FIELDS (MESSAGE-ID FROM TO SUBJECT)])"
        return "OK",[(f"1 (UID {args[0]} BODY[HEADER.FIELDS]".encode(),self.rows[args[0]]),b")"]
    def append(self,f,flags,date,raw):
        assert f=='"Sent"' and flags=="\\Seen"
        self.appends.append(raw)
        if self.mode=="timeout_after_commit":
            self.rows["8"]=raw;raise TimeoutError()
        if self.mode=="timeout_without_commit":raise TimeoutError()
        if self.mode=="refused":return "NO",[b"private provider text"]
        if self.mode=="ok_missing":return "OK",[]
        self.rows["8"]=raw;return "OK",[]
class SentArchive(unittest.TestCase):
    def setUp(self):
        Provider.rows={};Provider.appends=[];Provider.mode="ok";Provider.epoch=10;Provider.calls=0;Provider.listing=[b'(\\Sent) "/" "Sent"']
        self.tmp=tempfile.TemporaryDirectory();self.addCleanup(self.tmp.cleanup)
        self.box=Box(Path(self.tmp.name)/"fixture.sqlite")
        self.raw=original()
        with self.box.tx() as c:
            c.execute("CREATE TABLE send(id TEXT PRIMARY KEY,state TEXT,accepted INT)")
            install(c)
            c.execute("INSERT INTO send VALUES (?,?,?)",(JOB,"accepted",self.box.now-601))
            record_accepted(self.box,c,JOB,self.raw)
    def runstep(self):return step(self.box,actor="erp-18",mailbox=BOX,factory=Provider)
    def state(self):
        with self.box.tx() as c:return c.execute("SELECT state FROM sent_archive WHERE job=?",(JOB,)).fetchone()[0]
    def test_existing_and_no_repeat(self):
        Provider.rows={"7":self.raw}
        self.assertEqual(self.runstep(),"verified");self.assertEqual(self.state(),"verified")
        self.assertIsNone(self.runstep());self.assertEqual(Provider.appends,[])
    def test_exact_new_append(self):
        self.assertEqual(self.runstep(),"verified");self.assertEqual(Provider.appends,[self.raw]);self.assertIsNone(self.runstep())
        with self.box.tx() as c:
            self.assertEqual(c.execute("SELECT state FROM send").fetchone(),("accepted",))
            sealed=c.execute("SELECT sealed_mime FROM sent_archive").fetchone()[0]
            self.assertEqual(sealed,b"")
    def test_timeout_after_commit_readback_only(self):
        Provider.mode="timeout_after_commit"
        self.assertEqual(self.runstep(),"archive_unknown");self.assertEqual(self.state(),"attempted")
        self.assertIsNone(self.runstep());self.box.now+=61
        self.assertEqual(self.runstep(),"verified");self.assertEqual(Provider.appends,[self.raw])
    def test_timeout_missing_never_reappend_and_epoch(self):
        Provider.mode="timeout_without_commit"
        self.assertEqual(self.runstep(),"archive_unknown")
        self.box.now+=61;self.assertEqual(self.runstep(),"archive_unknown")
        self.box.now+=61;Provider.epoch=11;self.assertEqual(self.runstep(),"conflict")
        self.assertEqual(Provider.appends,[self.raw])
    def test_append_refusal_classified_without_provider_text_or_replay(self):
        Provider.mode="refused"
        log=StringIO()
        diagnostic=[]
        with redirect_stdout(log):self.assertEqual(step(self.box,actor="erp-18",mailbox=BOX,factory=Provider,diagnostic=diagnostic.append),"archive_unknown")
        self.assertEqual(diagnostic,["append_tagged_refusal"])
        self.assertIn("VITA_SENT_ARCHIVE_APPEND_TAGGED_REFUSAL",log.getvalue())
        self.assertNotIn("private provider text",log.getvalue())
        self.box.now+=61;self.assertEqual(self.runstep(),"archive_unknown")
        self.assertEqual(len(Provider.appends),1)
    def test_tagged_ok_missing_classified_without_replay(self):
        Provider.mode="ok_missing"
        log=StringIO()
        with redirect_stdout(log):self.assertEqual(self.runstep(),"archive_unknown")
        self.assertIn("VITA_SENT_ARCHIVE_APPEND_TAGGED_OK",log.getvalue())
        self.assertIn("VITA_SENT_ARCHIVE_POST_APPEND_EXACT_MISSING",log.getvalue())
        self.box.now+=61;self.assertEqual(self.runstep(),"archive_unknown")
        self.assertEqual(len(Provider.appends),1)
    def test_duplicate_exact_conflict(self):
        Provider.rows={"7":self.raw,"8":self.raw}
        self.assertEqual(self.runstep(),"conflict");self.assertEqual(Provider.appends,[])
    def test_authority_and_old_accepted(self):
        with self.assertRaises(PermissionError):step(self.box,actor="erp-1",mailbox=BOX,factory=Provider)
        with self.assertRaises(PermissionError):step(self.box,actor="erp-18",mailbox=BOX)
        with self.box.tx() as c:
            c.execute("DELETE FROM sent_archive")
        self.assertIsNone(self.runstep());self.assertEqual(Provider.calls,0)
    def test_grace_and_ambiguous_folder(self):
        self.box.now-=2;self.assertIsNone(self.runstep());self.assertEqual(Provider.calls,0)
        self.box.now+=3
        Provider.listing=[b'(\\Sent) "/" "Sent"',b'(\\Sent) "/" "Sent Messages"']
        with self.assertRaises(RuntimeError):self.runstep()
        self.assertEqual(self.state(),"pending");self.assertEqual(Provider.appends,[])
    def test_identity_and_nonaccepted_block(self):
        with self.assertRaises(ValueError):identity(self.raw,"b"*32)
        with self.box.tx() as c:
            job="b"*32;c.execute("INSERT INTO send VALUES (?,?,?)",(job,"uncertain",None))
            with self.assertRaises(PermissionError):record_accepted(self.box,c,job,original(job))

    def test_old_receipt_metadata_only_probe(self):
        with self.box.tx() as c:c.execute("DELETE FROM sent_archive")
        args=dict(actor="erp-18",mailbox=BOX,job=JOB,factory=Provider)
        self.assertEqual(probe_accepted(self.box,**args),"missing")
        Provider.rows={"7":self.raw}
        self.assertEqual(probe_accepted(self.box,**args),"verified")
        self.assertEqual(Provider.appends,[])
        with self.box.tx() as c:self.assertEqual(c.execute("SELECT COUNT(*) FROM sent_archive").fetchone(),(0,))

    def test_retention_while_network_disabled(self):
        self.box.now+=RAW_RETENTION
        purge_expired(self.box)
        with self.box.tx() as c:
            self.assertEqual(c.execute("SELECT state,sealed_mime FROM sent_archive").fetchone(),("expired",b""))
            self.assertEqual(c.execute("SELECT state FROM send").fetchone(),("accepted",))
        self.assertIsNone(self.runstep());self.assertEqual(Provider.calls,0)

    def test_capture_failure_preserves_canonical_acceptance(self):
        with self.box.tx() as c:c.execute("DELETE FROM sent_archive")
        with patch.object(self.box,"lock_text",side_effect=ValueError("private synthetic text")):
            self.assertFalse(capture_accepted(self.box,JOB,self.raw))
        with self.box.tx() as c:
            self.assertEqual(c.execute("SELECT state,sealed_mime FROM sent_archive").fetchone(),("capture_unavailable",b""))
            self.assertEqual(c.execute("SELECT state FROM send").fetchone(),("accepted",))
        self.assertIsNone(self.runstep());self.assertEqual(Provider.calls,0)

    def test_additive_schema_clone_no_history(self):
        old=Path(self.tmp.name)/"old.sqlite";clone=Path(self.tmp.name)/"clone.sqlite"
        with closing(sqlite3.connect(old)) as source:
            source.execute("CREATE TABLE send(id TEXT PRIMARY KEY,state TEXT,accepted INT)")
            source.execute("INSERT INTO send VALUES (?,?,?)",(JOB,"accepted",100))
            source.commit()
            with closing(sqlite3.connect(clone)) as target:source.backup(target)
        with closing(sqlite3.connect(clone)) as target:
            before=target.execute("SELECT * FROM send").fetchall()
            install(target);install(target)
            self.assertEqual(target.execute("SELECT * FROM send").fetchall(),before)
            self.assertEqual(target.execute("SELECT COUNT(*) FROM sent_archive").fetchone(),(0,))

    def test_scope_exact_only_and_expiry(self):
        with self.assertRaises(PermissionError):
            step(self.box,actor="erp-18",mailbox=BOX,factory=Provider,only_job=JOB)
        self.assertIsNone(step(self.box,actor="erp-18",mailbox=BOX,factory=Provider,only_job="b"*32,scope_guard=lambda:None))
        self.assertEqual(Provider.calls,0)
        with self.assertRaises(PermissionError):
            step(self.box,actor="erp-18",mailbox=BOX,factory=Provider,only_job=JOB,scope_guard=lambda:(_ for _ in ()).throw(PermissionError("expired")))
        self.assertEqual(Provider.calls,0)
        calls=[0]
        def guard():
            calls[0]+=1
            if calls[0]>=8:raise PermissionError("expired")
        self.assertEqual(step(self.box,actor="erp-18",mailbox=BOX,factory=Provider,only_job=JOB,scope_guard=guard),"archive_unknown")
        self.assertEqual(Provider.appends,[])
