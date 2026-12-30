"""Independent future-only Support Sent continuation; caller owns existing archive lease."""
from contextlib import closing
import re
import sqlite3
from protocols import BoundedIMAP, IMAP_HOST, IMAP_PORT, TIMEOUT, ok, sync_folder, tls_context
from support_incremental import check_archive
from support_incremental_policy import Activation

from sent_folder_identity import verified_sent_folder

def check_sent(store, mailbox, actor, guard):
    check_archive(store, mailbox, actor, guard)
    with closing(sqlite3.connect(store.db.resolve().as_uri()+"?mode=ro", uri=True)) as db:
        prior = db.execute("SELECT epoch,last_uid FROM folder_cursor WHERE mailbox_id=? AND folder='Sent'", (mailbox,)).fetchone()
    if not prior: raise PermissionError("verify existing canonical Sent cursor first")
    return prior

def activate_sent_once(store, mailbox, actor, state, guard, *, factory=None, allow_network=False):
    prior = check_sent(store, mailbox, actor, guard)
    if factory is None and not allow_network: raise PermissionError("live IMAP disabled")
    creds = store.worker_credentials(mailbox)
    if creds.get("address") != "support@beyourlover.com": raise PermissionError("wrong Sent account")
    guard()
    with (factory or BoundedIMAP)(IMAP_HOST, IMAP_PORT, ssl_context=tls_context(),timeout=TIMEOUT) as conn:
        ok(conn.login(creds["address"], creds["password"]))
        folder = verified_sent_folder(ok(conn.list()))
        ok(conn.select('"'+folder+'"',readonly=True))
        def numeric(tag):
            name,values=conn.response(tag)
            if name!=tag or not values or not isinstance(values[-1],bytes) or not values[-1].isdigit():
                raise RuntimeError("missing Sent metadata")
            return int(values[-1])
        act=Activation.from_uidnext(numeric("UIDVALIDITY"),numeric("UIDNEXT"))
    if act.epoch != prior[0] or act.floor < prior[1]:
        raise RuntimeError("Sent cursor identity changed")
    guard()
    with closing(sqlite3.connect(str(state), timeout=20)) as db, db:
        db.execute("CREATE TABLE IF NOT EXISTS sent_activation(mailbox TEXT PRIMARY KEY,epoch INTEGER NOT NULL,floor INTEGER NOT NULL,remote TEXT NOT NULL)")
        db.execute("BEGIN IMMEDIATE")
        if db.execute("SELECT 1 FROM sent_activation").fetchone(): raise RuntimeError("Sent already activated")
        db.execute("INSERT INTO sent_activation VALUES (?,?,?,?)",(mailbox,act.epoch,act.floor,folder))
    return act

def run_sent_once(store, mailbox, actor, state, guard, **transport):
    prior=check_sent(store,mailbox,actor,guard)
    with closing(sqlite3.connect(str(state),timeout=20)) as db:
        rows=db.execute("SELECT mailbox,epoch,floor,remote FROM sent_activation LIMIT 2").fetchall()
    if len(rows)!=1 or rows[0][0]!=mailbox or rows[0][1]!=prior[0]:
        raise RuntimeError("missing or changed Sent activation")
    act=Activation(*rows[0][1:3])
    return sync_folder(store,mailbox,folder="Sent",activation=act,guard=guard,
                       sent_identity=rows[0][3], **transport)
