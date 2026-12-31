"""Private bounded worker phase receipt; no mail values or exception strings."""
import json, os, secrets, time
from pathlib import Path
PHASES=frozenset(("identity","queue_guard","pump_lock","mode","sender_flag","support_import","archive_acl","archive_lease","archive_key","configure","install","smtp_step","done"))
ERRORS=frozenset(("PermissionError","FileNotFoundError","FileExistsError","OSError","TimeoutError","OperationalError","DatabaseError","IntegrityError","ValueError","RuntimeError","ImportError","ModuleNotFoundError"))
RESULTS=frozenset(("ok","failed","busy"))
ARCHIVE_PHASES=frozenset(("pre_append_guard_or_deadline","append_transport_unknown","append_tagged_ok","append_tagged_refusal","append_response_unknown","post_append_readback_unknown","post_append_exact_missing"))
class Phase:
    def __init__(self):self.phase="identity"
    def set(self, name):
        if name in PHASES:self.phase=name
    def record(self, private, guard, result, error=None, *, archive_phase=None):
        # Any diagnostic failure is non-fatal and must not change sender behavior.
        tmp=None
        try:
            guard(private,"private")
            if archive_phase is not None and archive_phase not in ARCHIVE_PHASES:return False
            phases=PHASES if archive_phase is None else ARCHIVE_PHASES
            phase=self.phase if archive_phase is None else archive_phase
            path=private/("phase-status.json" if archive_phase is None else "archive-phase-status.json")
            rows=[]
            if path.exists():
                guard(path,"private")
                if path.stat().st_size<=4096:
                    for row in json.loads(path.read_text(encoding="utf-8")):
                        if type(row) is dict and set(row)=={"utc","phase","result","error"} and type(row["utc"]) is int and row["phase"] in phases and row["result"] in RESULTS and row["error"] in ERRORS.union(("none","other")):
                            rows.append(row)
            kind=type(error).__name__ if error is not None else "none"
            if kind not in ERRORS and kind!="none":kind="other"
            rows=rows[-7:]+[{"utc":int(time.time()),"phase":phase,"result":result if result in RESULTS else "failed","error":kind}]
            tmp=private/(".phase-status-"+secrets.token_hex(8)+".tmp")
            fd=os.open(tmp,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
            os.close(fd)
            guard(tmp,"private")
            tmp.write_text(json.dumps(rows,separators=(",",":")),encoding="utf-8")
            os.replace(tmp,path)
            guard(path,"private")
        except Exception:
            return False
        finally:
            if tmp is not None and tmp.exists():
                try:guard(tmp,"private");tmp.unlink()
                except Exception:pass
        return True