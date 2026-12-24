"""Provider read-state primitives. Only invoke under the authorized mailbox writer lease.
No SMTP, delete, move or import. Historical requests may only set Seen.
The caller owns durable intent, provider credentials, ACL and recovery.
"""
from dataclasses import dataclass
import re
from protocols import ok, MAX_MESSAGE

ID = re.compile(r"[a-f0-9]{32}\Z")
UID = re.compile(rb"\bUID\s+(\d+)", re.I)
FLAGS = re.compile(rb"\bFLAGS\s+\(([^()]*)\)", re.I)

class ReadConflict(ValueError):
    pass

@dataclass(frozen=True)
class Original:
    epoch: int
    uid: int
    digest: str

def resolve(store, mailbox, message):
    """Require exactly one current INBOX UID; never infer a message from subject."""
    if not ID.fullmatch(mailbox) or not ID.fullmatch(message):
        raise ReadConflict("invalid_identity")
    with store.tx() as db:
        rows = db.execute("""
          SELECT u.epoch,u.uid,u.digest FROM inbox_uid u
          JOIN folder_cursor f ON f.mailbox_id=u.mailbox_id
            AND f.folder=u.folder AND f.epoch=u.epoch
          JOIN message m ON m.id=u.message_id AND m.mailbox_id=u.mailbox_id
            AND m.fingerprint=u.digest
          WHERE u.mailbox_id=? AND u.folder='INBOX' AND u.message_id=?
          LIMIT 2
        """, (mailbox, message)).fetchall()
    if len(rows) != 1 or not (0 < rows[0][0] <= 4294967295 and 0 < rows[0][1] <= 4294967295):
        raise ReadConflict("original_missing_or_ambiguous")
    return Original(*rows[0])

def select_original(client, original, *, readonly):
    ok(client.select("INBOX", readonly=readonly))
    tag, values = client.response("UIDVALIDITY")
    if tag != "UIDVALIDITY" or not values or not isinstance(values[-1], bytes) or not values[-1].isdigit():
        raise ReadConflict("provider_epoch_missing")
    if int(values[-1]) != original.epoch:
        raise ReadConflict("provider_epoch_changed")

def ensure_epoch(client, original):
    # imaplib consumes UIDVALIDITY responses. A later unsolicited value,
    # if supplied, must agree with the exact selected session.
    _, values = client.response("UIDVALIDITY")
    if values and values[-1] is not None:
        if not isinstance(values[-1], bytes) or not values[-1].isdigit() or int(values[-1]) != original.epoch:
            raise ReadConflict("provider_epoch_changed")

def fetch_seen(client, original):
    data = ok(client.uid("FETCH", str(original.uid), "(UID FLAGS)"))
    records = []
    for record in data or ():
        if not isinstance(record, bytes):
            continue
        ids = UID.findall(record)
        if ids == [str(original.uid).encode()]:
            flags = FLAGS.findall(record)
            if len(flags) == 1:
                records.append(b"\\SEEN" in flags[0].upper().split())
    if len(records) != 1:
        raise ReadConflict("provider_uid_missing_or_ambiguous")
    return records[0]

def verify_body(store, mailbox, client, original):
    data = ok(client.uid("FETCH", str(original.uid), "(UID RFC822.SIZE)"))
    metadata = b" ".join(x for x in data or () if isinstance(x, bytes))
    sizes = re.findall(rb"RFC822\.SIZE\s+(\d+)", metadata, re.I)
    if UID.findall(metadata) != [str(original.uid).encode()] or len(sizes) != 1 or not 0 < int(sizes[0]) <= MAX_MESSAGE:
        raise ReadConflict("unverified_original_size")
    data = ok(client.uid("FETCH", str(original.uid), "(UID BODY.PEEK[])"))
    bodies = [(i, x) for i, x in enumerate(data or ()) if isinstance(x, tuple) and len(x) == 2]
    if len(bodies) != 1:
        raise ReadConflict("unverified_original_body")
    i, (meta, raw) = bodies[0]
    tail = data[i+1] if i+1 < len(data) else None
    if not isinstance(meta, bytes) or not isinstance(raw, bytes) or not isinstance(tail, bytes):
        raise ReadConflict("unverified_original_body")
    literal = re.search(rb"\bBODY\[\]\s+\{(\d+)\}$", meta, re.I)
    if (not literal or not 0 < len(raw) <= MAX_MESSAGE or len(raw) != int(literal[1])
        or not re.fullmatch(rb"\s*(?:UID\s+\d+\s*)?\)", tail, re.I)
        or set(UID.findall(meta + b" " + tail)) != {str(original.uid).encode()}
        or store.fingerprint(raw, "message", mailbox) != original.digest):
        raise ReadConflict("original_fingerprint_mismatch")

def observe_exact(store, mailbox, message, client, guard):
    guard()
    original = resolve(store, mailbox, message)
    select_original(client, original, readonly=True)
    verify_body(store, mailbox, client, original)
    ensure_epoch(client, original)
    seen = fetch_seen(client, original)
    ensure_epoch(client, original)
    return {"seen":seen,"epoch":original.epoch,"uid":original.uid}

def observe(store, mailbox, message, client, guard):
    return observe_exact(store,mailbox,message,client,guard)["seen"]

def apply(store, mailbox, message, client, guard, *, desired, historical=False):
    """One idempotent intent. Confirm by FETCH, never claim success on STORE alone.
    On network ambiguity the durable caller must re-observe before any retry.
    """
    if type(desired) is not bool or (historical and not desired):
        raise ReadConflict("invalid_read_intent")
    guard()
    original = resolve(store, mailbox, message)
    select_original(client, original, readonly=False)
    verify_body(store, mailbox, client, original)
    ensure_epoch(client, original)
    guard()
    if fetch_seen(client, original) != desired:
        ensure_epoch(client, original)
        guard()
        ok(client.uid("STORE", str(original.uid),
                      "+FLAGS.SILENT" if desired else "-FLAGS.SILENT", r"(\Seen)"))
    ensure_epoch(client, original)
    if fetch_seen(client, original) != desired:
        raise ReadConflict("provider_readback_mismatch")
    ensure_epoch(client, original)
    return {"seen": desired, "epoch": original.epoch, "uid": original.uid}

