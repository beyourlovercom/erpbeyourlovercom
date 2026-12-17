"""One-time enrolled Support inbox canary. Never advances the normal IMAP cursor."""
from contextlib import closing
from email.utils import getaddresses
import re
import sqlite3
from protocols import BoundedIMAP, IMAP_HOST, IMAP_PORT, TIMEOUT, MAX_MESSAGE, ok, parse_message, tls_context
from support_triage_index import run_batch

def ingest_one(store, mailbox, actor, marker, guard, factory=BoundedIMAP):
    if not re.fullmatch(r"[a-f0-9]{32}", mailbox) or actor != "erp-18" or not re.fullmatch(r"BYL-SUPPORT-UAT-[A-Z0-9]{24}", marker):
        raise ValueError("invalid canary binding")
    guard()
    uri = store.db.resolve().as_uri() + "?mode=ro"
    with closing(sqlite3.connect(uri, uri=True)) as db:
        rows = db.execute("SELECT id,kind,enabled FROM mailbox ORDER BY id LIMIT 2").fetchall()
        if rows != [(mailbox, "personal", 1)] or db.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():
            raise PermissionError("not approved Support archive")
        store.require(db, actor, mailbox, "can_read")
        previous = db.execute("SELECT epoch, last_uid FROM folder_cursor WHERE mailbox_id=? AND folder='INBOX'", (mailbox,)).fetchone()
    if not previous:
        raise RuntimeError("missing configured cursor")
    credentials = store.worker_credentials(mailbox)
    if credentials["address"] != "support@beyourlover.com":
        raise PermissionError("not approved Support inbox")
    with factory(IMAP_HOST, IMAP_PORT, ssl_context=tls_context(), timeout=TIMEOUT) as conn:
        guard()
        ok(conn.login(credentials["address"], credentials["password"]))
        ok(conn.select("INBOX", readonly=True))
        tag, values = conn.response("UIDVALIDITY")
        if tag != "UIDVALIDITY" or not values or not isinstance(values[-1], bytes) or not values[-1].isdigit() or int(values[-1]) != previous[0]:
            raise RuntimeError("unexpected inbox epoch")
        epoch = previous[0]
        guard()
        data = ok(conn.uid("SEARCH", None, "HEADER", "SUBJECT", '"' + marker + '"'))
        if not data or not isinstance(data[0], bytes):
            raise RuntimeError("unexpected inbox search response")
        uids = data[0].split()
        if len(uids) != 1 or not uids[0].isdigit() or int(uids[0]) <= previous[1]:
            raise RuntimeError("canary not unique and fresh")
        uid = int(uids[0])
        guard()
        lines = ok(conn.uid("FETCH", str(uid), "(UID RFC822.SIZE)"))
        metadata = b" ".join(x for x in lines if isinstance(x, bytes))
        sizes = re.findall(rb"\bRFC822\.SIZE\s+(\d+)", metadata, re.I)
        if len(sizes) != 1 or not 0 < int(sizes[0]) <= 65536 or {int(x) for x in re.findall(rb"\bUID\s+(\d+)", metadata, re.I)} != {uid}:
            raise RuntimeError("unexpected canary size or identity")
        guard()
        values = ok(conn.uid("FETCH", str(uid), "(UID BODY.PEEK[])"))
        body = [(i, x) for i, x in enumerate(values or ()) if isinstance(x, tuple)
                and len(x) == 2 and isinstance(x[0], bytes) and isinstance(x[1], bytes)]
        if len(body) != 1:
            raise RuntimeError("incomplete canary")
        i, (meta, raw) = body[0]
        tail = values[i+1] if i+1 < len(values) else None
        cap = re.search(rb"\bBODY\[\]\s+\{(\d+)\}$", meta, re.I)
        if (not cap or not 0 < len(raw) <= min(65536, MAX_MESSAGE) or int(cap[1]) != len(raw)
            or not isinstance(tail, bytes) or not re.fullmatch(rb"\s*(?:UID\s+\d+\s*)?\)", tail, re.I)
            or {int(x) for x in re.findall(rb"\bUID\s+(\d+)", meta+b" "+tail, re.I)} != {uid}):
            raise RuntimeError("invalid canary body")
        parsed = parse_message(raw)
        if [str(x) for x in parsed.get_all("Subject", [])] != [marker] or parsed.get("In-Reply-To") or parsed.get("References") or len(list(parsed.iter_attachments())):
            raise RuntimeError("canary headers must match and have no attachments")
        for field, expected in (("From", "svakomandy@gmail.com"), ("To", "support@beyourlover.com")):
            headers = parsed.get_all(field, [])
            addresses = getaddresses([str(x) for x in headers])
            if len(headers) != 1 or [address.lower() for _, address in addresses] != [expected]:
                raise RuntimeError("canary envelope header mismatch")
        if parsed.get("Cc") or parsed.get("Bcc"):
            raise RuntimeError("canary must have sole recipient")
        guard()
        store.ingest_uid(mailbox, "INBOX", epoch, uid, raw, advance=False, size_mismatch=int(sizes[0]) != len(raw))
    with closing(sqlite3.connect(uri, uri=True)) as db:
        return db.execute("SELECT message_id FROM inbox_uid WHERE mailbox_id=? AND folder='INBOX' AND epoch=? AND uid=?", (mailbox, epoch, uid)).fetchone()[0]

def run_one(store, mailbox, actor, marker, guard, checkpoint, send, factory=BoundedIMAP):
    ident = ingest_one(store, mailbox, actor, marker, guard, factory)
    guard()
    return run_batch(store, mailbox, actor, checkpoint, send, only_id=ident)
