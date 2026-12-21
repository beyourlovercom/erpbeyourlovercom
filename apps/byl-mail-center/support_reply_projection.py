"""Opt-in V2 opaque reply evidence; no mailbox writes or v1 changes."""
from contextlib import closing
from email import errors, policy
from email.parser import BytesHeaderParser
import json
from pathlib import Path
import re
import sqlite3

from mail_store import exact_mid
from support_incremental_policy import Activation, MAX_UID

_ID = re.compile(r"[a-f0-9]{32}")


def _approved_archive(source, store, mailbox, actor, activation):
    source.execute("BEGIN")  # Resolve child, parent, and ambiguity from one read-only snapshot.
    configs = source.execute("SELECT id,kind,config,enabled FROM mailbox ORDER BY id LIMIT 2").fetchall()
    if len(configs) != 1 or (configs[0][0], configs[0][1], configs[0][3]) != (mailbox, "personal", 1):
        raise PermissionError("not the isolated Support archive")
    if configs[0][2] is None or json.loads(store.open(configs[0][2], "config", mailbox)).get("address") != "support@beyourlover.com":
        raise PermissionError("not the approved Support account")
    if source.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():
        raise PermissionError("Support archive restore quarantine")
    store.require(source, actor, mailbox, "can_read")
    cursor = source.execute("SELECT epoch FROM folder_cursor WHERE mailbox_id=? AND folder='INBOX'", (mailbox,)).fetchone()
    if cursor != (activation.epoch,):
        raise RuntimeError("Support archive epoch changed; reconcile before resume")


def _target(source, store, mailbox, header_id):
    digest = store.fingerprint(header_id.encode("utf-8"), "mid", mailbox)
    rows = source.execute(
        "SELECT id,thread_id FROM message WHERE mailbox_id=? AND header_id=? LIMIT 2", (mailbox, digest)
    ).fetchall()
    return rows


def _parent(source, state, store, mailbox, child, child_thread, cipher):
    """Subject, From and purported provider authentication headers are never trusted."""
    try:
        headers = BytesHeaderParser(policy=policy.default).parsebytes(store.open(cipher, "message", mailbox, child))
        replies = headers.get_all("In-Reply-To", [])
        references = headers.get_all("References", [])
        if len(replies) != 1 or len(references) > 1 or getattr(replies[0], "defects", ()):
            return None
        direct = exact_mid(replies[0])
        if direct is None:
            return None
        matches = _target(source, store, mailbox, direct)
        if len(matches) != 1:
            return None
        parent, thread = matches[0]
        if not _ID.fullmatch(parent) or parent == child or thread != child_thread:
            return None
        eligible_refs = set()
        if references:
            if getattr(references[0], "defects", ()):
                return None
            tokens = str(references[0]).split()
            if len(tokens) > 64:
                return None
            for value in tokens:
                ref = exact_mid(value)
                if ref is None:
                    return None
                related = _target(source, store, mailbox, ref)
                if len(related) > 1 or (related and (related[0][0] == child or related[0][1] != thread)):
                    return None
                if related and state.execute("SELECT 1 FROM support_index_ack WHERE mailbox=? AND id=?",
                                             (mailbox, related[0][0])).fetchone():
                    eligible_refs.add(related[0][0])
        if state.execute("SELECT 1 FROM support_index_ack WHERE mailbox=? AND id=?", (mailbox, parent)).fetchone():
            return parent
        # A customer's direct parent may be a Sent copy not indexed into ERP.
        # Only a unique indexed prior reference in the same verified archive thread
        # can be offered as an advisory candidate. No subject/fuzzy fallback here.
        if len(eligible_refs) == 1:
            return next(iter(eligible_refs))
        return None
    except (ValueError, IndexError, UnicodeError, errors.MessageError):
        return None


def run_reply_batch(store, mailbox, actor, checkpoint, exchange, *, enabled=False, peer_version=None, activation=None):
    """Stage first, then pass a frozen exact batch to an injected V2 peer.

    A positive, measured V2 capability is required from the caller; no negotiation occurs
    here; the runner enables it only after a compatible ERP release. The peer must\n    commit idempotently before returning the exact ordered receipt.
    A timeout or wrong receipt never acknowledges locally and retries the staged bytes.
    """
    if enabled is not True or type(peer_version) is not int or peer_version != 2:
        return 0
    if not _ID.fullmatch(mailbox) or actor != "erp-18":
        raise ValueError("invalid Support binding")
    if (not isinstance(activation, Activation) or type(activation.epoch) is not int or type(activation.floor) is not int
            or not 1 <= activation.epoch <= MAX_UID or not 0 <= activation.floor < MAX_UID):
        raise ValueError("verified Support activation required")
    if not callable(exchange):
        raise ValueError("V2 exchange required")
    if not Path(checkpoint).is_file():
        return 0
    identity = (mailbox, activation.epoch, activation.floor)
    uri = store.db.resolve().as_uri() + "?mode=ro"
    with closing(sqlite3.connect(str(checkpoint), timeout=20)) as state:
        with state, closing(sqlite3.connect(uri, uri=True)) as source:
            state.execute("BEGIN IMMEDIATE")
            _approved_archive(source, store, mailbox, actor, activation)
            if not state.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='support_index_ack'").fetchone():
                return 0
            state.execute("""CREATE TABLE IF NOT EXISTS support_reply_v2 (
                mailbox TEXT NOT NULL, id TEXT NOT NULL, parent_id TEXT,
                epoch INTEGER NOT NULL, floor INTEGER NOT NULL, ordinal INTEGER NOT NULL,
                acked INTEGER NOT NULL DEFAULT 0 CHECK(acked IN (0,1)),
                PRIMARY KEY(mailbox,id))""")
            pending = state.execute("SELECT DISTINCT epoch,floor FROM support_reply_v2 WHERE mailbox=? AND acked=0", (mailbox,)).fetchall()
            if pending and pending != [(activation.epoch, activation.floor)]:
                raise RuntimeError("pending V2 batch belongs to another activation")
            if not pending:
                query = """SELECT u.message_id, MIN(u.uid) FROM inbox_uid u
                    WHERE u.mailbox_id=? AND u.folder='INBOX' AND u.epoch=? AND u.uid>?
                    GROUP BY u.message_id ORDER BY MIN(u.uid),u.message_id"""
                staged = []
                for child, _ in source.execute(query, identity):
                    if not _ID.fullmatch(child):
                        continue
                    if not state.execute("SELECT 1 FROM support_index_ack WHERE mailbox=? AND id=?", (mailbox, child)).fetchone():
                        continue
                    if state.execute("SELECT 1 FROM support_reply_v2 WHERE mailbox=? AND id=?", (mailbox, child)).fetchone():
                        continue
                    row = source.execute("SELECT thread_id,raw FROM message WHERE mailbox_id=? AND id=?", (mailbox, child)).fetchone()
                    if row is None:
                        continue
                    child_thread, cipher = row
                    staged.append((mailbox, child, _parent(source, state, store, mailbox, child, child_thread, cipher),
                                   activation.epoch, activation.floor, len(staged)))
                    if len(staged) == 50:
                        break
                state.executemany("INSERT INTO support_reply_v2 (mailbox,id,parent_id,epoch,floor,ordinal) VALUES (?,?,?,?,?,?)", staged)

        # Separate commit above keeps an uncertain response replayable without reparsing.
        with state, closing(sqlite3.connect(uri, uri=True)) as source:
            state.execute("BEGIN IMMEDIATE")
            _approved_archive(source, store, mailbox, actor, activation)
            batch = state.execute("""SELECT id,parent_id FROM support_reply_v2
                WHERE mailbox=? AND epoch=? AND floor=? AND acked=0 ORDER BY ordinal""", identity).fetchall()
            if not batch:
                return 0
            ids = [child for child, _ in batch]
            payload = {"version": 2, "rows": [
                {"id": child, "parent_id": parent, "sender_verified": False} for child, parent in batch
            ]}
            receipt = exchange(payload)
            if not isinstance(receipt, dict) or type(receipt.get("version")) is not int or receipt != {"version": 2, "accepted": ids}:
                raise RuntimeError("incomplete V2 acknowledgement")
            state.executemany("UPDATE support_reply_v2 SET acked=1 WHERE mailbox=? AND id=?", [(mailbox, child) for child in ids])
            return len(ids)
