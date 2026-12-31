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

def apply(stage,send_sha,worker_sha,scm_sha):
    audited=("ba5dfeba464c5dc88ee9f7470c5d490077c5eb713b55cc0ff00958a4799470bc","52427a2cdd07929848ecfe4a728f6a33d794ad1873eee0f9e6f7c0ad5f0076a5","2cd2af10571c5062dddfa91d0d97b58eb02843f71dca84ccaa2dc75b8c536f4a")
    if (send_sha,worker_sha,scm_sha)!=audited:raise ValueError("unreviewed composed source")
    stage=stage.resolve()
    if "stage" not in stage.name.lower():raise ValueError("isolated stage required")
    send=stage/"vita_send.py";worker=stage/"worker"/"vita_worker.py";scm=stage/"vita_scm.py"
    a=transform(send,send_sha,[
      ("import vita_sent_archive","import vita_sent_archive\nimport vita_local_sent"),
      ("source_quote_enabled=False):","source_quote_enabled=False,local_sent_mode=None):"),
      ("        self._source_quote_gate=source_quote_enabled","        self._source_quote_gate=source_quote_enabled\n        self._local_sent_mode=local_sent_mode"),
      ('if path!=PATH and not (method=="GET" and path.startswith(PATH+"/") and HEX.fullmatch(path[len(PATH)+1:])):',
       'local_path=path.startswith(PATH+"/local-sent/")\n        if not local_path and path!=PATH and not (method=="GET" and path.startswith(PATH+"/") and HEX.fullmatch(path[len(PATH)+1:])):'),
      ('        try:\n            if method=="GET":\n                return 200,self.view(None if path==PATH else path[len(PATH)+1:])',
       '        try:\n            if local_path:\n                if self._local_sent_mode is None:return 403,{"error":"local_sent_unavailable"}\n                return vita_local_sent.signed_route(self,method=method,path=path,actor=ACTOR,expected_mailbox=MAILBOX,mode=self._local_sent_mode,data=json.loads(body) if method=="POST" else {})\n            if method=="GET":\n                return 200,self.view(None if path==PATH else path[len(PATH)+1:])'),
      ("            vita_sent_archive.install(c)","            vita_sent_archive.install(c)\n            vita_local_sent.install(c)"),
      ("capture_fixture=None):","capture_fixture=None,capture_local=None):"),
      ('if state == "accepted":\n            if capture_archive is True','if state == "accepted":\n            if capture_local is not None and not capture_archive and capture_fixture is None:\n                vita_local_sent.capture_accepted(self,job,raw,actor=ACTOR,mailbox=MAILBOX,expected_mailbox=MAILBOX,gate=capture_local.gate)\n            if capture_archive is True')
    ])
    b=transform(worker,worker_sha,[
      ("from vita_sent_fixture_scope import FixtureScope","from vita_sent_fixture_scope import FixtureScope\nfrom vita_local_sent import LocalSentMode,purge as purge_local_sent"),
      ("if q.step(allow_network=True,capture_archive=capture_archive,capture_fixture=fixture_scope) is not None:",
       'local_mode=LocalSentMode(ROOT,guarded,kind="readonly",conflict_private=private)\n                try:purge_local_sent(q)\n                except Exception:print("VITA_LOCAL_SENT_RETENTION_PENDING")\n                # Never combine local mode and IMAP APPEND modes.\n                if q.step(allow_network=True,capture_archive=capture_archive,capture_fixture=fixture_scope,capture_local=local_mode if local_mode.enabled() and not capture_archive and fixture_scope is None else None) is not None:')
    ])
    c=transform(scm,scm_sha,[
      ("    quote_enabled=lambda:","    from vita_local_sent import LocalSentMode\n    quote_enabled=lambda:"),
      ("source_quote_enabled=quote_enabled)","source_quote_enabled=quote_enabled,local_sent_mode=LocalSentMode(ROOT,guarded,kind=\"readonly\"))")
    ])
    send.write_bytes(a);worker.write_bytes(b);scm.write_bytes(c)

if __name__=="__main__":
    p=argparse.ArgumentParser();p.add_argument("stage",type=Path);p.add_argument("send_sha");p.add_argument("worker_sha");p.add_argument("scm_sha");a=p.parse_args();apply(a.stage,a.send_sha,a.worker_sha,a.scm_sha)
