"""Exact isolated stage-only patch for the pinned canonical Vita worker; no account access."""
from pathlib import Path
import argparse,hashlib

def patch(path, changes, expected=None):
    raw=path.read_bytes()
    if expected and hashlib.sha256(raw).hexdigest()!=expected:raise ValueError("unexpected installed preimage")
    crlf=b"\r\n" in raw;source=raw.decode("utf8").replace("\r\n","\n")
    for old,new in changes:
        if source.count(old)!=1:raise ValueError("unexpected installed source shape")
        source=source.replace(old,new)
    compile(source,str(path),"exec")
    path.write_bytes(source.replace("\n","\r\n").encode() if crlf else source.encode())

def apply(stage):
    stage=stage.resolve()
    if "stage" not in stage.name.lower():raise ValueError("isolated stage required")
    # Validate both actual preimages before writing either staged source.
    originals=(
        ("be886064c452ee63b8f4f127959094b2f790d1b3302ab31912306a7c73f2e3be","62ac4fe2c842ec4991f5f522c4c5571ba663ffe171baaeF4F2A93498BEA8B90E".lower()),
        ("8e24868d89fc5d73452fd665024d07002356fda88ba4181826f5bc15e34cc2c9","091b7c6557a0b40cc7e08bdf1025b479cb996a3930a54dd8db80fe7b73234f8e"),
    )
    names=("vita_send.py","worker/vita_worker.py")
    pair=tuple(hashlib.sha256((stage/name).read_bytes()).hexdigest() for name in names)
    if pair not in originals:raise ValueError("unexpected installed preimage")
    expected=dict(zip(names,pair))
    patch(stage/'vita_send.py',[
        ('from vita_send_failure import SendFailure, safe_outcome, smtp_outcome',
         'from vita_send_failure import SendFailure, safe_outcome, smtp_outcome\nimport vita_sent_archive'),
        ('            c.execute("CREATE TABLE IF NOT EXISTS send_failure (job TEXT PRIMARY KEY, reason TEXT NOT NULL, smtp_code INTEGER)")',
         '            c.execute("CREATE TABLE IF NOT EXISTS send_failure (job TEXT PRIMARY KEY, reason TEXT NOT NULL, smtp_code INTEGER)")\n            vita_sent_archive.install(c)'),
        ('            state,reason,smtp_code=self.relay(credentials,recipients,raw,factory=factory)',
         '            vita_sent_archive.identity(raw,job)\n            state,reason,smtp_code=self.relay(credentials,recipients,raw,factory=factory)'),
        ('            if state != "accepted":c.execute("INSERT OR REPLACE INTO send_failure(job,reason,smtp_code) VALUES(?,?,?)",(job,reason,smtp_code))',
         '            if state == "accepted":vita_sent_archive.record_accepted(self,c,job,raw)\n            else:c.execute("INSERT OR REPLACE INTO send_failure(job,reason,smtp_code) VALUES(?,?,?)",(job,reason,smtp_code))'),
    ],expected['vita_send.py'])
    patch(stage/'worker'/'vita_worker.py',[
        ('                if q.step(allow_network=True) is not None: print("one C5 job reconciled")',
         '                if q.step(allow_network=True) is not None: print("one C5 job reconciled")\n                elif (private/"sent-archive-on").is_file():\n                    guarded(private/"sent-archive-on","private")\n                    from vita_sent_archive import step as archive_step\n                    if archive_step(q,actor=ACTOR,mailbox=MAILBOX,allow_network=True) is not None:print("one accepted archive reconciled")'),
    ],expected['worker/vita_worker.py'])
if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('stage',type=Path);apply(p.parse_args().stage)
