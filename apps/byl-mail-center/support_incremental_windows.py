"""Staged exact Support INBOX Windows invocation; no scheduler installation."""
import msvcrt
import os
from pathlib import Path
import sys
from time import monotonic
import win32crypt

from mail_store import Store
from storage_security import assert_private
from support_incremental_identity import load_identity
from support_incremental import activate_once, run_once
from support_sent_sync import activate_sent_once, run_sent_once
from support_triage_index import https_sender, https_thread_sender

LABEL = b"BYL-SUPPORT-INCREMENTAL-V1"
ERP_ORIGIN = "https://erp.beyourlover.com"
ARCHIVE, ENTROPY, MAILBOX = load_identity()

def main(action):
    if action not in ("activate", "activate-sent", "cycle"):
        raise RuntimeError("bad action")
    archive = Path(ARCHIVE)
    work = archive / "triage-incremental-v1"
    state = work / "index.sqlite3"
    secret = work / "push-key.dpapi"
    dbdir = archive / "store"
    database = dbdir / "mail-center.sqlite3"
    archive_key = archive / "store-key.dpapi"
    lease = archive / "single-owner.lock"
    def guard():
        for entry in (archive, work, dbdir, database, archive_key, lease):
            assert_private(entry)
        if (dbdir / ".restore-quarantine").exists():
            raise PermissionError("restore quarantine")
        for item in (state, state.with_name(state.name+"-journal"), state.with_name(state.name+"-wal"), state.with_name(state.name+"-shm")):
            if item.exists():
                assert_private(item)
    guard()
    started = monotonic()
    with lease.open("r+b") as handle:
        handle.seek(0)
        msvcrt.locking(handle.fileno(), msvcrt.LK_NBLCK, 1)
        try:
            guard()
            # Prove ERP handoff exists before recording the irreversible cutoff.
            assert_private(secret)
            bearer = win32crypt.CryptUnprotectData(secret.read_bytes(), LABEL, None, None, 1)[1].decode("ascii")
            sender = https_sender(ERP_ORIGIN, bearer)
            key = win32crypt.CryptUnprotectData(archive_key.read_bytes(), ENTROPY, None, None, 1)[1]
            store = Store(dbdir, key)
            if action == "activate":
                activate_once(store, MAILBOX, "erp-18", state, guard, allow_network=True)
                outcome = {"processed": 0, "projected": 0, "more": False}
            elif action == "activate-sent":
                # Separate explicit, future-only activation; never run as a side effect of cycle.
                activate_sent_once(store, MAILBOX, "erp-18", state, guard, allow_network=True)
                print("SUPPORT_SENT_ACTIVATED")
                return
            else:
                # Turn on only after ERP's compatible V2 endpoint is enabled and verified.
                thread_exchange = https_thread_sender(ERP_ORIGIN, bearer) if os.environ.get("BYL_SUPPORT_THREAD_SUGGESTIONS") == "1" else None
                sent_enabled = os.environ.get("BYL_SUPPORT_SENT_SYNC") == "1"
                inbox_error = None
                try:
                    outcome = run_once(store, MAILBOX, "erp-18", state, guard, sender,
                                       thread_exchange=thread_exchange, allow_network=True)
                except Exception as exc:
                    if not sent_enabled: raise
                    inbox_error = exc
                if sent_enabled:
                    # Same existing exclusive archive lease; separate cursor, result,
                    # and failure. Neither direction may claim the other's success.
                    try:
                        sent = run_sent_once(store, MAILBOX, "erp-18", state, guard, allow_network=True, limit=5)
                        print("SUPPORT_SENT_OK processed=%d more=%d" % (sent["processed"],sent["more"]))
                    except Exception:
                        print("SUPPORT_SENT_PENDING")
                if inbox_error is not None: raise inbox_error
                if outcome.get("thread_projection_failed"):
                    print("SUPPORT_THREAD_PROJECTION_PENDING")
                elif thread_exchange is not None:
                    print("SUPPORT_THREAD_PROJECTION_OK count=%d" % outcome.get("thread_projected", 0))
            if action=="cycle" and os.environ.get("BYL_SUPPORT_READ_SYNC")=="1":
                # Independent DPAPI scope; never reuse the index/projection bearer.
                try:
                    from read_sync_worker import https_exchange, run_read_intents
                    read_key=work/"read-sync-key.dpapi"
                    assert_private(read_key)
                    dedicated=win32crypt.CryptUnprotectData(read_key.read_bytes(),b"BYL-SUPPORT-READ-SYNC-V14",None,None,1)[1].decode("ascii")
                    if dedicated==bearer:raise PermissionError("read scope must be separate")
                    exchange=https_exchange(ERP_ORIGIN,dedicated)
                    count=run_read_intents(store,MAILBOX,"erp-18",guard,exchange,allow_network=True)
                    print("SUPPORT_READ_SYNC_OK count=%d"%count)
                except Exception:
                    # No effect on the already-completed independent inbound sync.
                    print("SUPPORT_READ_SYNC_PENDING")
            guard()
            print("SUPPORT_R2_OK processed=%d projected=%d more=%d elapsed_ms=%d" %
                  (outcome["processed"], outcome["projected"], outcome["more"], int((monotonic()-started)*1000)))
        finally:
            handle.seek(0)
            msvcrt.locking(handle.fileno(), msvcrt.LK_UNLCK, 1)

if __name__ == "__main__":
    try:
        main(*sys.argv[1:])
    except Exception:
        print("SUPPORT_R2_BLOCKED")
        raise SystemExit(1)
