"""Stage-only exact Vita worker lease busy classification overlay."""
from pathlib import Path
import argparse,hashlib
parser=argparse.ArgumentParser();parser.add_argument("stage",type=Path);stage=parser.parse_args().stage.resolve()
if "stage" not in stage.name.lower():raise ValueError("isolated stage required")
p=stage/"worker"/"vita_worker.py";raw=p.read_bytes()
if hashlib.sha256(raw).hexdigest()!="bf4f713295c0f00c875c010f39e53c3f42f431beff2d0c307a386c767a2dae88":raise ValueError("unexpected installed preimage")
s=raw.decode().replace("\r\n","\n")
pairs=[('from vita_worker_phase import Phase', 'from vita_worker_phase import Phase\nfrom vita_archive_lease import vita_guarded_lease'), ('            with shared_guarded_lease(lock,lambda p:support_guard(p,ADMIN)):', '            with vita_guarded_lease(lock,lambda p:support_guard(p,ADMIN)) as available:\n                if not available:\n                    phase.skip=True\n                    if not sys.argv[1:]:phase.record(private,guarded,"busy")\n                    if sys.argv[1:]:raise PermissionError("archive lease busy")\n                    return'), ('from support_archive_acl import support_guard,shared_guarded_lease', 'from support_archive_acl import support_guard'), ('if not sys.argv[1:] and phase.phase!="pump_lock":', 'if not sys.argv[1:] and phase.phase!="pump_lock" and not getattr(phase,"skip",False):')]
for old,new in pairs:
 if s.count(old)!=1:raise ValueError("unexpected source shape")
 s=s.replace(old,new)
compile(s,str(p),"exec")
p.write_bytes(s.replace("\n","\r\n").encode() if b"\r\n" in raw else s.encode())
