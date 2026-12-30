"""Apply exact Sent-only additions to isolated copies of the installed writer."""
from pathlib import Path
import argparse
from apply_vita_source_quote_overlay import patch,sha
EXPECTED={'protocols.py':'77c79651957f4b17de2cde5faacec9140ff2be772eb881fa94d318877486a61a','support_incremental_windows.py':'b6e10d54e723861fa612364fc7b3a433a5aba8bf7908b3847a2d15044395e8c6'}
def apply(stage):
    stage=stage.resolve()
    if 'stage' not in stage.name.lower():raise ValueError('isolated stage required')
    files={n:stage/n for n in EXPECTED}
    if any(sha(files[n])!=h for n,h in EXPECTED.items()):raise ValueError('unexpected exact Support writer preimage')
    out={}
    out['protocols.py']=patch(files['protocols.py'],[
        ('guard=None, activation=None):','guard=None, activation=None, sent_identity=None):'),
        ('        if folder == "Sent" and hasattr(client, "list"):',
         '        if sent_identity is not None:\n            if folder != "Sent" or activation is None:raise ValueError("strict Sent identity requires immutable activation")\n            from sent_folder_identity import verified_sent_folder\n            remote=verified_sent_folder(ok(client.list()))\n            if remote!=sent_identity:raise SyncFailure("imap_sent_identity_changed")\n            guard()\n        elif folder == "Sent" and hasattr(client, "list"):'),
    ])
    out['support_incremental_windows.py']=patch(files['support_incremental_windows.py'],[
        ('if action not in ("activate", "cycle"):','if action not in ("activate", "cycle", "sent-activate"):'),
        ('            # Prove ERP handoff exists before recording the irreversible cutoff.',
         '            if action == "sent-activate":\n                flag=work/"sent-sync-on"\n                assert_private(flag)\n                from support_sent_sync import activate_sent_once\n                key=win32crypt.CryptUnprotectData(archive_key.read_bytes(), ENTROPY, None, None, 1)[1]\n                store=Store(dbdir,key)\n                activate_sent_once(store, MAILBOX, "erp-18", state, guard, allow_network=True)\n                print("SUPPORT_SENT_ACTIVATED_FUTURE_ONLY")\n                return\n            # Prove ERP handoff exists before recording the irreversible cutoff.'),
        ('            guard()\n            print("SUPPORT_R2_OK processed=%d projected=%d more=%d elapsed_ms=%d" %',
         '            # Bounded independent Sent poll only on an otherwise idle Inbox cycle.\n            # A Sent failure must never fail the existing completed Inbox cycle.\n            if action=="cycle" and not outcome.get("more") and outcome.get("processed")==0 and outcome.get("projected")==0:\n                flag=work/"sent-sync-on"\n                if flag.is_file():\n                    try:\n                        assert_private(flag)\n                        from support_sent_sync import run_sent_once\n                        sent=run_sent_once(store,MAILBOX,"erp-18",state,guard,allow_network=True,limit=10)\n                        print("SUPPORT_SENT_SYNC_OK count=%d"%sent["processed"])\n                    except Exception:\n                        print("SUPPORT_SENT_SYNC_PENDING")\n            guard()\n            print("SUPPORT_R2_OK processed=%d projected=%d more=%d elapsed_ms=%d" %'),
    ])
    for n,data in out.items():files[n].write_bytes(data)
if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('stage',type=Path);apply(p.parse_args().stage)
