"""Stage-only local Sent hook; require independently audited exact SHA pair.
No reads/writes to installed live sources, no ingress edit or new mail transport.
"""
from pathlib import Path
import argparse,hashlib

def transform(path,expected,pairs):
    raw=path.read_bytes()
    if hashlib.sha256(raw).hexdigest()!=expected:raise ValueError("unexpected audited preimage")
    s=raw.decode().replace("\r\n","\n")
    for old,new in pairs:
        if s.count(old)!=1:raise ValueError("unexpected source shape")
        s=s.replace(old,new)
    compile(s,str(path),"exec")
    return s.replace("\n","\r\n").encode() if b"\r\n" in raw else s.encode()

def apply(stage,send_sha,worker_sha):
    stage=stage.resolve()
    if "stage" not in stage.name.lower():raise ValueError("isolated stage required")
    send=stage/"vita_send.py";worker=stage/"worker"/"vita_worker.py"
    a=transform(send,send_sha,[
      ("import vita_sent_archive","import vita_sent_archive\nimport vita_local_sent"),
      ("            vita_sent_archive.install(c)","            vita_sent_archive.install(c)\n            vita_local_sent.install(c)"),
      ("capture_fixture=None):","capture_fixture=None,capture_local=None):"),
      ('if state == "accepted":\n            if capture_archive is True','if state == "accepted":\n            if capture_local is not None and not capture_archive and capture_fixture is None:\n                vita_local_sent.capture_accepted(self,job,raw,actor=ACTOR,mailbox=MAILBOX,expected_mailbox=MAILBOX,gate=capture_local.gate)\n            if capture_archive is True')
    ])
    b=transform(worker,worker_sha,[
      ("from vita_sent_fixture_scope import FixtureScope","from vita_sent_fixture_scope import FixtureScope\nfrom vita_local_sent import LocalSentMode,purge as purge_local_sent"),
      ("if q.step(allow_network=True,capture_archive=capture_archive,capture_fixture=fixture_scope) is not None:",
       'local_mode=LocalSentMode(private,guarded)\n                try:purge_local_sent(q)\n                except Exception:print("VITA_LOCAL_SENT_RETENTION_PENDING")\n                # Never combine local mode and IMAP APPEND modes.\n                if q.step(allow_network=True,capture_archive=capture_archive,capture_fixture=fixture_scope,capture_local=local_mode if local_mode.enabled() and not capture_archive and fixture_scope is None else None) is not None:')
    ])
    send.write_bytes(a);worker.write_bytes(b)

if __name__=="__main__":
    p=argparse.ArgumentParser();p.add_argument("stage",type=Path);p.add_argument("send_sha");p.add_argument("worker_sha");a=p.parse_args();apply(a.stage,a.send_sha,a.worker_sha)
