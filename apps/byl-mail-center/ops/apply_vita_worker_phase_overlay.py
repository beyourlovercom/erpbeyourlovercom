from pathlib import Path
import argparse,hashlib
parser=argparse.ArgumentParser();parser.add_argument("stage",type=Path);stage=parser.parse_args().stage.resolve()
if "stage" not in stage.name.lower():raise ValueError("isolated stage required")
p=stage/"worker"/"vita_worker.py";raw=p.read_bytes()
if hashlib.sha256(raw).hexdigest()!="091b7c6557a0b40cc7e08bdf1025b479cb996a3930a54dd8db80fe7b73234f8e":raise ValueError("unexpected installed preimage")
s=raw.decode().replace("\r\n","\n")
pairs=[
('from vita_ingress import NoArchive','from vita_ingress import NoArchive\nfrom vita_worker_phase import Phase\nphase=Phase()'),
('    if who()!=ADMIN:', '    phase.set("identity")\n    if who()!=ADMIN:'),
('    queue_guard()', '    phase.set("queue_guard")\n    queue_guard()'),
('    with (private/"pump.lock").open', '    phase.set("pump_lock")\n    with (private/"pump.lock").open'),
('        except OSError:return','        except OSError:\n            if not sys.argv[1:]:phase.record(private,guarded,"busy")\n            return'),
('            if sys.argv[1:]==["--install-empty"]:', '            phase.set("mode")\n            if sys.argv[1:]==["--install-empty"]:'),
('            if not (private/"sender-on").is_file()', '            phase.set("sender_flag")\n            if not (private/"sender-on").is_file()'),
('            sys.path.append(str(SUPPORT_RUNTIME))','            phase.set("support_import")\n            sys.path.append(str(SUPPORT_RUNTIME))'),
('            archive_guard()', '            phase.set("archive_acl")\n            archive_guard()'),
('            with shared_guarded_lease(', '            phase.set("archive_lease")\n            with shared_guarded_lease('),
('                key=win32crypt.', '                phase.set("archive_key")\n                key=win32crypt.'),
('                q=Outbox(db,os.urandom(32),seal,adapter,lambda:', '                phase.set("configure")\n                q=Outbox(db,os.urandom(32),seal,adapter,lambda:'),
('                q.install(exclusive=True)\n                if q.step', '                phase.set("install")\n                q.install(exclusive=True)\n                phase.set("smtp_step")\n                if q.step'),
('    try:main()\n    except Exception as err:', '    try:\n        main()\n        if not sys.argv[1:] and phase.phase!="pump_lock":phase.set("done");phase.record(ROOT/"worker",guarded,"ok")\n    except Exception as err:\n        if not sys.argv[1:]:phase.record(ROOT/"worker",guarded,"failed",err)'),
]
for old,new in pairs:
 assert s.count(old)==1,old
 s=s.replace(old,new)
compile(s,str(p),"exec")
p.write_bytes(s.replace("\n","\r\n").encode() if b"\r\n" in raw else s.encode())