"""Future-only, encrypted original MIME from canonical accepted Vita SMTP.
This is not IMAP, an APPEND retry, a sender, or a second outbox.
"""
import hashlib
import re
from protocols import message_preview
from mail_store import parse_message
from mail_html import safe_message_html
from vita_sent_archive import identity

RETENTION=90*86400
MAX_ROWS=500
MAX_BYTES=64*1024*1024
ACTOR="erp-18"
ID=re.compile(r"[a-f0-9]{32}")

def install(c):
    c.execute("""CREATE TABLE IF NOT EXISTS vita_local_sent (
        job TEXT PRIMARY KEY REFERENCES send(id), mailbox TEXT NOT NULL,
        message_id TEXT UNIQUE NOT NULL, sealed_mime BLOB NOT NULL,
        sha256 TEXT NOT NULL, accepted INTEGER NOT NULL)""")

def authorized(box,actor,mailbox,expected_mailbox,gate):
    if not box.enabled or actor!=ACTOR or not ID.fullmatch(mailbox) or mailbox!=expected_mailbox:
        raise PermissionError("local sent unauthorized")
    box.guard()
    since=gate()
    if type(since) is not int or not 0<since<=int(box.clock()):
        raise PermissionError("local sent disabled")
    return since

def purge(box):
    with box.tx() as c:
        c.execute("DELETE FROM vita_local_sent WHERE accepted<=?",(int(box.clock())-RETENTION,))
        # Retain bounded newest originals; never modify send acceptance ledger.
        c.execute("DELETE FROM vita_local_sent WHERE job IN (SELECT job FROM vita_local_sent ORDER BY accepted DESC,job DESC LIMIT -1 OFFSET ?)",(MAX_ROWS,))
        while c.execute("SELECT COALESCE(SUM(length(sealed_mime)),0) FROM vita_local_sent").fetchone()[0]>MAX_BYTES:
            c.execute("DELETE FROM vita_local_sent WHERE job=(SELECT job FROM vita_local_sent ORDER BY accepted,job LIMIT 1)")

def capture_accepted(box,job,raw,*,actor,mailbox,expected_mailbox,gate):
    """Only caller's fresh successful SMTP path may invoke; no historical replay."""
    try:
        since=authorized(box,actor,mailbox,expected_mailbox,gate)
        mid,*_=identity(raw,job)
        digest=hashlib.sha256(raw).hexdigest()
        with box.tx() as c:
            row=c.execute("SELECT state,accepted,created FROM send WHERE id=?",(job,)).fetchone()
            if not row or row[0]!="accepted" or type(row[1]) is not int or row[1]<since or row[2]<since:
                raise PermissionError("not future accepted SMTP")
            if int(box.clock())-row[1]>60:raise PermissionError("not fresh acceptance")
            prior=c.execute("SELECT job,mailbox,message_id,sha256,accepted FROM vita_local_sent WHERE job=? OR message_id=?",(job,mid)).fetchone()
            expected=(job,mailbox,mid,digest,row[1])
            if prior is not None:
                if prior!=expected:raise PermissionError("local sent identity conflict")
                return True
            if authorized(box,actor,mailbox,expected_mailbox,gate)!=since:raise PermissionError("gate changed")
            c.execute("INSERT INTO vita_local_sent VALUES (?,?,?,?,?,?)",(job,mailbox,mid,box.lock_text(job,raw),digest,row[1]))
        purge(box)
        return True
    except Exception:
        # Acceptance remains independent even if local capture is unavailable.
        print("VITA_LOCAL_SENT_CAPTURE_UNAVAILABLE")
        return False

def _rows(box,actor,mailbox,expected_mailbox,gate,job=None):
    since=authorized(box,actor,mailbox,expected_mailbox,gate)
    with box.tx() as c:
        rows=c.execute("""SELECT l.job,l.message_id,l.sealed_mime,l.sha256,l.accepted
        FROM vita_local_sent l JOIN send s ON l.job=s.id
        WHERE l.mailbox=? AND s.state='accepted' AND s.accepted=l.accepted
        AND l.accepted>? AND s.created>=? AND (? IS NULL OR l.job=?)
        ORDER BY l.accepted DESC,l.job DESC LIMIT ?""",(mailbox,max(since-1,int(box.clock())-RETENTION),since,job,job,MAX_ROWS)).fetchall()
    for key,mid,sealed,digest,accepted in rows:
        if authorized(box,actor,mailbox,expected_mailbox,gate)!=since:raise PermissionError("gate changed")
        raw=box.unlock_text(key,sealed)
        if hashlib.sha256(raw).hexdigest()!=digest or identity(raw,key)[0]!=mid:
            raise PermissionError("local original integrity")
        yield key,raw,accepted

def projection(job,raw,accepted,detail=False):
    p=message_preview(raw)
    p.update(id=job,original_source="vita_local_sent",folder="local_sent",sort_at=accepted,accepted_at=accepted,unread=False)
    if detail:
        html=safe_message_html(parse_message(raw),allow_inline_images=True)
        if html:p.update(body_html=html,html_not_rendered=False)
    else:
        p["snippet"]=p.pop("text","")[:400]
        p.pop("attachments",None)
    return p

def list_originals(box,*,actor,mailbox,expected_mailbox,gate,query="",offset=0,limit=20):
    if not isinstance(query,str) or len(query)>200 or type(offset) is not int or not 0<=offset<=MAX_ROWS or type(limit) is not int or not 1<=limit<=50:
        raise ValueError("invalid local list")
    needle=query.strip().casefold()
    items=[];total=0
    for job,raw,accepted in _rows(box,actor,mailbox,expected_mailbox,gate):
        p=message_preview(raw)
        if needle and needle not in " ".join(str(p.get(k,"")) for k in ("subject","from","to","text")).casefold():continue
        if offset<=total<offset+limit:items.append(projection(job,raw,accepted))
        total+=1
    return {"source":"vita_local_sent","items":items,"total":total,"next":offset+limit if offset+limit<total else None}

def detail_original(box,*,actor,mailbox,expected_mailbox,gate,job):
    if not isinstance(job,str) or not ID.fullmatch(job):raise ValueError("invalid local original")
    row=next(_rows(box,actor,mailbox,expected_mailbox,gate,job),None)
    if row is None:raise KeyError("local original not found")
    return projection(*row,detail=True)

class LocalSentMode:
    """Guarded private flag holds immutable activation Unix seconds."""
    def __init__(self,private,guarded):
        self.private,self.guarded=private,guarded
    def gate(self):
        path=self.private/"sent-local-on"
        if not path.is_file() or (self.private/"sent-archive-on").exists() or (self.private/"sent-archive-test").exists():
            raise PermissionError("local sent mode disabled or conflicting")
        self.guarded(path,"private")
        raw=path.read_bytes()
        if len(raw)>16 or not re.fullmatch(rb"[1-9][0-9]{0,11}\r?\n?",raw):raise PermissionError("invalid local mode flag")
        return int(raw)
    def enabled(self):
        try:self.gate();return True
        except (PermissionError,OSError,ValueError):return False

def signed_route(box, *, method, path, actor, expected_mailbox, mode, data):
    """Called only AFTER existing Vita ingress signature/nonce verification.
    Returns None for non-local routes. All local routes are read-only.
    """
    parts=path.split("/")
    if len(parts)<6 or parts[:3]!=["","v1","mailboxes"] or parts[4:6]!=["outbox","local-sent"]:
        return None
    mailbox=parts[3]
    args=dict(actor=actor,mailbox=mailbox,expected_mailbox=expected_mailbox,gate=mode.gate)
    try:
        if method=="POST" and len(parts)==7 and parts[6]=="search" and isinstance(data,dict) and set(data)=={"query","offset","limit"}:
            return 200,list_originals(box,**args,**data)
        if method=="GET" and len(parts)==7 and not data:
            return 200,detail_original(box,**args,job=parts[6])
        return 404,{"error":"not_found"}
    except PermissionError:return 403,{"error":"local_sent_unavailable"}
    except KeyError:return 404,{"error":"not_found"}
    except ValueError:return 422,{"error":"invalid_request"}
    except Exception:return 503,{"error":"service_unavailable"}
