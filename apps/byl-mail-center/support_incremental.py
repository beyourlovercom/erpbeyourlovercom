"""Support-only INBOX candidate. Caller owns the existing exclusive archive lease."""
from contextlib import closing
import json
import re
import sqlite3
from protocols import BoundedIMAP, IMAP_HOST, IMAP_PORT, TIMEOUT, ok, sync_folder, tls_context
from support_incremental_policy import Activation
from support_triage_index import run_batch

def check_archive(store, mailbox, actor, guard):
    if actor != "erp-18" or not re.fullmatch("[a-f0-9]{32}", mailbox) or not callable(guard):
        raise PermissionError("invalid Support continuation binding")
    guard()
    uri = store.db.resolve().as_uri() + "?mode=ro"
    with closing(sqlite3.connect(uri, uri=True)) as db:
        rows = db.execute("SELECT id,kind,enabled,config FROM mailbox LIMIT 2").fetchall()
        if len(rows) != 1 or rows[0][:3] != (mailbox, "personal", 1):
            raise PermissionError("not isolated Support archive")
        if db.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():
            raise PermissionError("archive quarantined")
        store.require(db, actor, mailbox, "can_read")
        if json.loads(store.open(rows[0][3], "config", mailbox)).get("address") != "support@beyourlover.com":
            raise PermissionError("not Support address")
        prior = db.execute("SELECT epoch,last_uid FROM folder_cursor WHERE mailbox_id=? AND folder='INBOX'", (mailbox,)).fetchone()
        if not prior:
            raise PermissionError("verify canonical INBOX cursor first")
        return prior

def observe_activation(store, mailbox, actor, guard, factory=None, allow_network=False):
    prior = check_archive(store, mailbox, actor, guard)
    if factory is None and not allow_network:
        raise PermissionError("real IMAP disabled")
    creds = store.worker_credentials(mailbox)
    with (factory or BoundedIMAP)(IMAP_HOST, IMAP_PORT, ssl_context=tls_context(), timeout=TIMEOUT) as conn:
        guard()
        ok(conn.login(creds["address"], creds["password"]))
        ok(conn.select("INBOX", readonly=True))
        def numeric(expected):
            name, values = conn.response(expected)
            if name != expected or not values or not isinstance(values[-1], bytes) or not values[-1].isdigit():
                raise RuntimeError("missing activation metadata")
            return int(values[-1])
        activation = Activation.from_uidnext(numeric("UIDVALIDITY"), numeric("UIDNEXT"))
        if activation.epoch != prior[0] or activation.floor < prior[1]:
            raise RuntimeError("canonical INBOX unavailable for cutover")
        return activation

def activate_once(store, mailbox, actor, state, guard, **transport):
    """Persists once before first import; supplied SQLite path must have private ACL."""
    guard()
    with closing(sqlite3.connect(str(state), timeout=20)) as db, db:
        db.execute("CREATE TABLE IF NOT EXISTS activation(mailbox TEXT PRIMARY KEY, epoch INTEGER NOT NULL, floor INTEGER NOT NULL)")
        db.execute("BEGIN IMMEDIATE")
        if db.execute("SELECT 1 FROM activation").fetchone():
            raise RuntimeError("activation already recorded; never reset implicitly")
        a = observe_activation(store, mailbox, actor, guard, **transport)
        db.execute("INSERT INTO activation VALUES (?,?,?)", (mailbox, a.epoch, a.floor))
        return a

def run_once(store, mailbox, actor, state, guard, send, *, thread_exchange=None, **transport):
    prior = check_archive(store, mailbox, actor, guard)
    with closing(sqlite3.connect(str(state), timeout=20)) as db:
        rows = db.execute("SELECT mailbox,epoch,floor FROM activation LIMIT 2").fetchall()
    if len(rows) != 1 or rows[0][0] != mailbox or rows[0][1] != prior[0]:
        raise RuntimeError("missing or mismatched immutable activation")
    activation = Activation(*rows[0][1:])
    result = sync_folder(store, mailbox, folder="INBOX", guard=guard, activation=activation, **transport)
    guard()
    projected = run_batch(store, mailbox, actor, state, send, activation=activation)
    outcome = {"processed": result["processed"], "more": result["more"], "projected": projected}
    if thread_exchange is not None:
        # Separate ACK state. A V2 error cannot negate an accepted V1 inbox/index batch.
        try:
            from support_reply_projection import run_reply_batch
            guard()
            outcome["thread_projected"] = run_reply_batch(store, mailbox, actor, state, thread_exchange,
                                                            enabled=True, peer_version=2, activation=activation)
        except Exception:
            outcome["thread_projection_failed"] = True
    return outcome
