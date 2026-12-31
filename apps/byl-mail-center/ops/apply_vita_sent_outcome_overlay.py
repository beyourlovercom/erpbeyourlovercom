from pathlib import Path
import argparse,hashlib
parser=argparse.ArgumentParser();parser.add_argument("stage",type=Path);stage=parser.parse_args().stage.resolve()
if "stage" not in stage.name.lower():raise ValueError("isolated stage required")
p=stage/"worker"/"vita_worker.py";raw=p.read_bytes()
if hashlib.sha256(raw).hexdigest()!="86a5b1afc842eeefc92d97b7e2104a555a9d45162933887ecddb24746070aae0":raise ValueError("unexpected exact deployed worker preimage")
s=raw.decode().replace("\r\n","\n")
pairs=[
('if archive_step(q,actor=ACTOR,mailbox=MAILBOX,allow_network=True) is not None:', 'if archive_step(q,actor=ACTOR,mailbox=MAILBOX,allow_network=True,diagnostic=lambda name:phase.record(private,guarded,"ok" if name=="append_tagged_ok" else "failed",archive_phase=name)) is not None:'),
('scope_guard=lambda:fixture_scope.require(job)) is not None:', 'scope_guard=lambda:fixture_scope.require(job),diagnostic=lambda name:phase.record(private,guarded,"ok" if name=="append_tagged_ok" else "failed",archive_phase=name)) is not None:')]
for old,new in pairs:
 if s.count(old)!=1:raise ValueError("unexpected exact worker source")
 s=s.replace(old,new)
compile(s,str(p),"exec")
p.write_bytes(s.replace("\n","\r\n").encode() if b"\r\n" in raw else s.encode())
