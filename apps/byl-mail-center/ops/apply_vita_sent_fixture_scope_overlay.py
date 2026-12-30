"""Stage-only overlay pinned to deployed #1382 + #1388 sources."""
from pathlib import Path
import argparse,hashlib
parser=argparse.ArgumentParser();parser.add_argument("stage",type=Path);stage=parser.parse_args().stage.resolve()
if "stage" not in stage.name.lower():raise ValueError("isolated stage required")
def patch(path,expected,pairs):
 raw=path.read_bytes()
 if hashlib.sha256(raw).hexdigest()!=expected:raise ValueError("unexpected installed preimage")
 s=raw.decode().replace("\r\n","\n")
 for old,new in pairs:
  if s.count(old)!=1:raise ValueError("unexpected source shape")
  s=s.replace(old,new)
 compile(s,str(path),"exec")
 return s.replace("\n","\r\n").encode() if b"\r\n" in raw else s.encode()
send=stage/"vita_send.py"
worker=stage/"worker"/"vita_worker.py"
a=patch(send,"a8509eadb479d977fccf51970433f3527878c044a4724ccfe07996fa9a11e055",[('def step(self,*,factory=None,allow_network=False,capture_archive=False):', 'def step(self,*,factory=None,allow_network=False,capture_archive=False,capture_fixture=None):'), ('SELECT id,sealed,parent FROM send WHERE state=', 'SELECT id,sealed,parent,idem,created FROM send WHERE state='), ('job,blob,parent=row', 'job,blob,parent,idem,created=row'), ('if state == "accepted" and capture_archive is True:vita_sent_archive.capture_accepted(self,job,raw)', 'if state == "accepted":\n            if capture_archive is True and capture_fixture is None:vita_sent_archive.capture_accepted(self,job,raw)\n            elif capture_archive is False and capture_fixture is not None and capture_fixture.match_and_bind(job,idem,created,parent,msg):\n                try:capture_fixture.require(job)\n                except PermissionError:pass\n                else:vita_sent_archive.capture_accepted(self,job,raw)')])
b=patch(worker,"b0c942f7e3fc554415995a9c84f5fe4cdc3c323ac85c1ca3031ea903c5cde7f6",[('from vita_archive_lease import vita_guarded_lease', 'from vita_archive_lease import vita_guarded_lease\nfrom vita_sent_fixture_scope import FixtureScope'), ('if q.step(allow_network=True,capture_archive=capture_archive) is not None:', 'fixture_scope=None\n                if (private/"sent-archive-test").exists():\n                    # Never use broad capture while temporary test mode exists.\n                    capture_archive=False\n                    candidate=FixtureScope(private,guarded)\n                    if candidate.lease() is not None:fixture_scope=candidate\n                if q.step(allow_network=True,capture_archive=capture_archive,capture_fixture=fixture_scope) is not None:'), ('if archive_step(q,actor=ACTOR,mailbox=MAILBOX,allow_network=True) is not None:print("one accepted archive reconciled")', 'if archive_step(q,actor=ACTOR,mailbox=MAILBOX,allow_network=True) is not None:print("one accepted archive reconciled")\n                elif fixture_scope is not None:\n                    job=fixture_scope.selected()\n                    if job is not None:\n                        from vita_sent_archive import step as archive_step\n                        if archive_step(q,actor=ACTOR,mailbox=MAILBOX,allow_network=True,only_job=job,scope_guard=lambda:fixture_scope.require(job)) is not None:print("one scoped archive reconciled")')])
send.write_bytes(a);worker.write_bytes(b)
