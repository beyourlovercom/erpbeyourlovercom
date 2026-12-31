"""Temporary exact approved M05, M07 or M09 archive lease. No general send or capture authorization."""
import hashlib,json,os,re,time
from pathlib import Path

TRACE="Controlled internal acceptance test. No action required. Trace: ANDY-MAIL-V12-20261229-M05."
SUBJECT="Fwd: [Andy Mail V1.2 UAT] M01 20261229"
RECIPIENT="andy@beyourlover.com"
TRACE_M07="Controlled internal acceptance test. No action required. Trace: ANDY-MAIL-V12-20261231-M07."
SUBJECT_M07="Re: [Andy Mail V1.2 UAT] M01 20261229"
TRACE_M09="Controlled internal acceptance test. No action required. Trace: ANDY-MAIL-V12-20261231-M09."
SUBJECT_M09="Re: [Andy Mail V1.2 UAT] M08 20261231"
HEX=re.compile(r"[a-f0-9]{32}\Z")
IDEM=re.compile(r"[a-f0-9]{64}\Z")

class FixtureScope:
    def __init__(self,private,guard,clock=time.time):
        self.private=Path(private);self.guard=guard;self.clock=clock
        self.path=self.private/"sent-archive-test";self.bound=self.private/"sent-archive-test-bound";self.bound_m07=self.private/"sent-archive-test-bound-m07";self.bound_m09=self.private/"sent-archive-test-bound-m09"

    def lease(self):
        try:
            self.guard(self.private,"private");self.guard(self.path,"private")
            if self.path.stat().st_size>256:return None
            raw=self.path.read_bytes();d=json.loads(raw)
            if not isinstance(d,dict) or set(d)!={"v","issued","expires","source"} or type(d["v"]) is not int or d["v"] not in (1,2,3):return None
            if type(d["issued"]) is not int or type(d["expires"]) is not int:return None
            now=int(self.clock())
            if not d["issued"]<=now<d["expires"] or not 0<d["expires"]-d["issued"]<=1800:return None
            if not isinstance(d["source"],str) or not HEX.fullmatch(d["source"]):return None
            return d,hashlib.sha256(raw).hexdigest()
        except Exception:return None

    def _read_bound(self,lease,bound):
        self.guard(bound,"private")
        if bound.stat().st_size>512:raise ValueError("invalid binding")
        d=json.loads(bound.read_bytes())
        if not isinstance(d,dict) or set(d)!={"lease","job","idem_hash"} or d["lease"]!=lease:return None
        if not isinstance(d["job"],str) or not HEX.fullmatch(d["job"]) or not isinstance(d["idem_hash"],str) or not IDEM.fullmatch(d["idem_hash"]):return None
        return d

    def match_and_bind(self,job,idem,created,parent,msg):
        try:
            live=self.lease()
            if live is None:return False
            d,lease=live
            if not isinstance(job,str) or not HEX.fullmatch(job) or not isinstance(idem,str) or not IDEM.fullmatch(idem):return False
            is_reply=d["v"] in (2,3)
            expected_parent=d["source"] if is_reply else None
            trace,subject,bound={1:(TRACE,SUBJECT,self.bound),2:(TRACE_M07,SUBJECT_M07,self.bound_m07),3:(TRACE_M09,SUBJECT_M09,self.bound_m09)}[d["v"]]
            if type(created) is not int or not d["issued"]<=created<d["expires"] or parent!=expected_parent:return False
            if not isinstance(msg,dict) or msg.get("_quote_source")!=d["source"] or msg.get("to")!=[RECIPIENT] or msg.get("subject")!=subject:return False
            body=msg.get("body")
            if not isinstance(body,str) or not (body==trace or body.startswith(trace+"\n\n")):return False
            if any(msg.get(k) for k in ("cc","bcc","attachments")):return False
            expected={"lease":lease,"job":job,"idem_hash":hashlib.sha256(idem.encode()).hexdigest()}
            if bound.exists():return self._read_bound(lease,bound)==expected
            # Single durable exclusive binding before any raw capture. A partial
            # file after crash is invalid and can never permit a second match.
            fd=os.open(bound,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
            with os.fdopen(fd,"wb") as f:
                self.guard(bound,"private")
                f.write(json.dumps(expected,separators=(",",":")).encode());f.flush();os.fsync(f.fileno())
            return self.lease()==live and self._read_bound(lease,bound)==expected
        except Exception:return False

    def selected(self):
        try:
            live=self.lease()
            if live is None:return None
            d=self._read_bound(live[1],{1:self.bound,2:self.bound_m07,3:self.bound_m09}[live[0]["v"]])
            return d["job"] if d else None
        except Exception:return None

    def require(self,job):
        if self.selected()!=job:raise PermissionError("fixture archive scope expired or denied")
