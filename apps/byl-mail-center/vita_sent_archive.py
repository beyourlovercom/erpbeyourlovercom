"""Canonical Vita accepted-SMTP archive-only state. Never sends SMTP or reconstructs old MIME."""
from email import policy
from email.parser import BytesParser
from email.utils import getaddresses
from datetime import datetime, timezone
import hashlib
import re
from time import monotonic
from protocols import BoundedIMAP, IMAP_HOST, IMAP_PORT, MAX_MESSAGE, ok, tls_context
from sent_folder_identity import verified_sent_folder

SENDER="vita@beyourlover.com"
LOGIN="support@beyourlover.com"
MAX_RAW=MAX_MESSAGE
GRACE=600
RAW_RETENTION=7*24*60*60
NETWORK_BUDGET=15

class Budget:
    def __init__(self,guard):
        self.deadline=monotonic()+NETWORK_BUDGET
        self.guard=guard
    def check(self,conn=None):
        self.guard()
        remaining=self.deadline-monotonic()
        if remaining<=0:raise TimeoutError("archive-only deadline")
        sock=getattr(conn,"sock",None)
        if sock is not None:sock.settimeout(min(8,remaining))

def install(c):
    c.execute("""CREATE TABLE IF NOT EXISTS sent_archive (
        job TEXT PRIMARY KEY REFERENCES send(id), sealed_mime BLOB NOT NULL,
        sha256 TEXT NOT NULL, state TEXT NOT NULL
        CHECK(state IN ('pending','attempted','verified','conflict','expired','capture_unavailable')),
        remote TEXT, epoch INTEGER, attempted_at INTEGER, checked_at INTEGER)""")

def identity(raw, job):
    if not isinstance(raw,bytes) or not 0<len(raw)<=MAX_RAW or not re.fullmatch(r"[a-f0-9]{32}",job):
        raise ValueError("invalid original MIME")
    msg=BytesParser(policy=policy.default).parsebytes(raw)
    values=lambda key: [str(v) for v in msg.get_all(key,[])]
    mid="<"+job+"@beyourlover.com>"
    if values("Message-ID")!=[mid] or values("From")!=[SENDER] or values("Reply-To")!=[SENDER]:
        raise ValueError("wrong canonical MIME identity")
    recipients=getaddresses(values("To"))
    if len(recipients)!=1 or not recipients[0][1] or values("Cc") or values("Bcc") or len(values("Subject"))!=1:
        raise ValueError("wrong canonical recipient envelope")
    return mid,SENDER,recipients[0][1],values("Subject")[0]

def record_accepted(box,c,job,raw):
    """Capture only an independently committed accepted SMTP outcome."""
    identity(raw,job)
    if c.execute("SELECT state FROM send WHERE id=?",(job,)).fetchone()!=("accepted",):
        raise PermissionError("archive requires accepted SMTP")
    c.execute("INSERT INTO sent_archive(job,sealed_mime,sha256,state) VALUES (?,?,?,'pending')",
              (job,box.lock_text(job,raw),hashlib.sha256(raw).hexdigest()))

def capture_accepted(box, job, raw):
    # Canonical SMTP acceptance was committed before this optional archive write.
    try:
        with box.tx() as c:
            record_accepted(box,c,job,raw)
        return True
    except Exception:
        # Never log private message text, exceptions, credentials or identifiers.
        # An absent row after a process crash/DB failure likewise cannot authorize APPEND.
        try:
            with box.tx() as c:
                if c.execute("SELECT state FROM send WHERE id=?", (job,)).fetchone()==("accepted",):
                    c.execute("INSERT OR IGNORE INTO sent_archive(job,sealed_mime,sha256,state) VALUES (?,?,?,'capture_unavailable')",(job,b"",hashlib.sha256(raw).hexdigest()))
        except Exception:
            pass
        print("VITA_SENT_ARCHIVE_CAPTURE_UNAVAILABLE")
        return False

def purge_expired(box):
    # Metadata remains; ciphertext is logically removed. Never inspect historical send rows.
    now=int(box.clock())
    with box.tx() as c:
        c.execute("""UPDATE sent_archive SET sealed_mime=X'',state='expired'
            WHERE state IN ('pending','attempted') AND job IN
                (SELECT id FROM send WHERE state='accepted' AND accepted<=?)""",
            (now-RAW_RETENTION,))

def _remote_status(conn,mid,sender,to,subject,before=lambda:None):
    before()
    result=ok(conn.uid("SEARCH",None,"HEADER","Message-ID",'"'+mid+'"'))
    if len(result)!=1 or not isinstance(result[0],bytes):
        raise RuntimeError("Sent search metadata invalid")
    tokens=result[0].split()
    if any(not re.fullmatch(rb"[1-9][0-9]{0,9}",v) or int(v)>2**32-1 for v in tokens):
        raise RuntimeError("Sent UID invalid")
    uids=set(tokens)
    if len(uids)>4:return "conflict"
    exact=0
    for uid in sorted(uids):
        before()
        data=ok(conn.uid("FETCH",uid.decode(),"(UID BODY.PEEK[HEADER.FIELDS (MESSAGE-ID FROM TO SUBJECT)])"))
        rows=[x for x in data if isinstance(x,tuple)]
        if len(rows)!=1 or len(rows[0])!=2 or not isinstance(rows[0][0],bytes) or not isinstance(rows[0][1],bytes):
            raise RuntimeError("Sent exact header unavailable")
        meta,raw=rows[0]
        bound=re.findall(rb"\bUID\s+(\d+)\b",meta,re.I)
        if bound!=[uid] or len(raw)>65536:raise RuntimeError("Sent UID evidence unavailable")
        msg=BytesParser(policy=policy.default).parsebytes(raw)
        mids=[str(v) for v in msg.get_all("Message-ID",[])]
        if mid not in mids:continue # provider HEADER search is substring-based
        if mids!=[mid] or [a for _,a in getaddresses(msg.get_all("From",[]))]!=[sender] or                 [a for _,a in getaddresses(msg.get_all("To",[]))]!=[to] or                 [str(v) for v in msg.get_all("Subject",[])]!=[subject]:
            return "conflict"
        exact+=1
    return "verified" if exact==1 else "conflict" if exact>1 else "missing"

def step(box, *, actor, mailbox, factory=None, allow_network=False, only_job=None, scope_guard=None, diagnostic=None):
    """Run at most one archive-only operation; prior APPEND intent permits readback only."""
    if factory is None and not allow_network:raise PermissionError("live IMAP disabled")
    if not box.enabled or actor!="erp-18" or not re.fullmatch(r"[a-f0-9]{32}", mailbox):raise PermissionError("sender disabled or wrong authorization")
    if only_job is not None:
        if not re.fullmatch(r"[a-f0-9]{32}",only_job) or scope_guard is None:raise PermissionError("exact scoped archive required")
        scope_guard()
    elif scope_guard is not None:raise PermissionError("exact scoped archive required")
    def emit(phase):
        # Fixed diagnostic categories only. Failure cannot affect archive or SMTP.
        print("VITA_SENT_ARCHIVE_"+phase.upper())
        if diagnostic is not None:
            try:diagnostic(phase)
            except Exception:pass
    purge_expired(box)
    now=int(box.clock())
    with box.tx() as c:
        row=c.execute("""SELECT a.job,a.sealed_mime,a.sha256,a.state,a.remote,a.epoch,s.accepted
            FROM sent_archive a JOIN send s ON s.id=a.job
            WHERE s.state='accepted' AND a.state IN ('pending','attempted')
              AND s.accepted>0 AND s.accepted<=? AND (a.checked_at IS NULL OR a.checked_at<=?)
              AND (? IS NULL OR a.job=?)
            ORDER BY COALESCE(a.checked_at,0),s.accepted,a.job LIMIT 1""",(now-GRACE,now-60,only_job,only_job)).fetchone()
    if row is None:return None
    job,sealed,digest,state,prior_remote,prior_epoch,accepted=row
    raw=box.unlock_text(job,sealed)
    if hashlib.sha256(raw).hexdigest()!=digest:raise PermissionError("original MIME changed")
    mid,sender,to,subject=identity(raw,job)
    creds=box.archive.credentials(actor,mailbox)
    if creds.get("address")!=LOGIN:raise PermissionError("wrong existing IMAP identity")
    result=None
    def update(new_state):
        with box.tx() as c:
            if c.execute("UPDATE sent_archive SET state=?,checked_at=?,sealed_mime=CASE WHEN ? IN ('verified','conflict') THEN X'' ELSE sealed_mime END WHERE job=? AND state=?",
                         (new_state,now,new_state,job,state)).rowcount!=1:raise RuntimeError("archive state changed")
    def scoped_guard():
        box.guard()
        if scope_guard is not None:scope_guard()
    budget=Budget(scoped_guard)
    budget.check()
    with (factory or BoundedIMAP)(IMAP_HOST,IMAP_PORT,ssl_context=tls_context(),timeout=8) as conn:
        budget.check(conn);ok(conn.login(creds["address"],creds["password"]))
        budget.check(conn);folder=verified_sent_folder(ok(conn.list()))
        budget.check(conn);ok(conn.select('"'+folder+'"',readonly=True))
        name,vals=conn.response("UIDVALIDITY")
        if name!="UIDVALIDITY" or not vals or not isinstance(vals[-1],bytes) or not vals[-1].isdigit():raise RuntimeError("Sent epoch unknown")
        epoch=int(vals[-1])
        if not 0<epoch<=2**32-1:raise RuntimeError("Sent epoch invalid")
        if state=="attempted" and (folder!=prior_remote or epoch!=prior_epoch):
            # Previous APPEND may have committed in a different provider generation.
            update("conflict");return "conflict"
        result=_remote_status(conn,mid,sender,to,subject,lambda:budget.check(conn))
        if result in ("verified","conflict"):
            update(result);return result
        if state=="attempted":
            update("attempted");return "archive_unknown"
        # A pre-command failure must not fabricate an APPEND attempt. Once the
        # durable intent exists, even guard/deadline failures forbid any replay.
        budget.check(conn)
        # Intent is durable BEFORE any possible APPEND. A crash cannot replay it.
        with box.tx() as c:
            if c.execute("UPDATE sent_archive SET state='attempted',remote=?,epoch=?,attempted_at=?,checked_at=? WHERE job=? AND state='pending'",
                         (folder,epoch,now,now,job)).rowcount!=1:raise RuntimeError("archive intent changed")
        try:
            budget.check(conn)
        except Exception:
            emit("pre_append_guard_or_deadline")
            return "archive_unknown"
        try:
            reply=conn.append('"'+folder+'"',"\\Seen",datetime.fromtimestamp(accepted,timezone.utc),raw)
        except Exception:
            emit("append_transport_unknown")
            return "archive_unknown"
        # Never log provider text, identifiers, credentials or MIME. Even an
        # explicit refusal has no replay authority after durable intent.
        if not isinstance(reply,tuple) or len(reply)!=2 or reply[0]!="OK":
            emit("append_tagged_refusal" if isinstance(reply,tuple) and len(reply)==2 and reply[0] in ("NO","BAD") else "append_response_unknown")
            return "archive_unknown"
        emit("append_tagged_ok")
        # Do not call APPEND again, even when exact readback is delayed or unavailable.
        try:
            result=_remote_status(conn,mid,sender,to,subject,lambda:budget.check(conn))
        except Exception:
            emit("post_append_readback_unknown")
            return "archive_unknown"
        if result in ("verified","conflict"):
            state="attempted";update(result);return result
        emit("post_append_exact_missing")
        return "archive_unknown"

def probe_accepted(box, *, actor, mailbox, job, factory=None, allow_network=False):
    """Exact existing accepted receipt readback only; old MIME is never reconstructed."""
    if factory is None and not allow_network:raise PermissionError("live IMAP disabled")
    if not box.enabled or actor!="erp-18" or not re.fullmatch(r"[a-f0-9]{32}",mailbox) or not re.fullmatch(r"[a-f0-9]{32}",job):
        raise PermissionError("wrong authorization")
    box.guard()
    receipt=box.view(job)
    if not isinstance(receipt,dict) or receipt.get("id")!=job or receipt.get("status")!="accepted":
        raise PermissionError("exact accepted receipt required")
    to=receipt.get("to");subject=receipt.get("subject")
    if not isinstance(to,list) or len(to)!=1 or not isinstance(to[0],str) or not isinstance(subject,str):
        raise ValueError("exact accepted recipient missing")
    creds=box.archive.credentials(actor,mailbox)
    if creds.get("address")!=LOGIN:raise PermissionError("wrong existing IMAP identity")
    budget=Budget(box.guard)
    budget.check()
    with (factory or BoundedIMAP)(IMAP_HOST,IMAP_PORT,ssl_context=tls_context(),timeout=8) as conn:
        budget.check(conn);ok(conn.login(creds["address"],creds["password"]))
        budget.check(conn);folder=verified_sent_folder(ok(conn.list()))
        budget.check(conn);ok(conn.select('"'+folder+'"',readonly=True))
        name,vals=conn.response("UIDVALIDITY")
        if name!="UIDVALIDITY" or not vals or not isinstance(vals[-1],bytes) or not vals[-1].isdigit() or not 0<int(vals[-1])<=2**32-1:
            raise RuntimeError("Sent epoch unknown")
        return _remote_status(conn,"<"+job+"@beyourlover.com>",SENDER,to[0],subject,lambda:budget.check(conn))
