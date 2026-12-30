"""Independent encrypted Mail Center store. No ERP DB connection or network I/O."""
import hashlib
import hmac
import json
import os
from pathlib import Path
import re
import sqlite3
import time
import uuid
from contextlib import contextmanager, closing
from email import policy
from email.parser import BytesParser, BytesHeaderParser
from email.utils import parsedate_to_datetime
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from cryptography.hazmat.primitives.kdf.hkdf import HKDF
from cryptography.hazmat.primitives import hashes
from cryptography.exceptions import InvalidTag
from storage_security import assert_private

UNKNOWN_ORDER_TIME = -62135596801
MAX_MESSAGE = 10 * 1024 * 1024
MAX_ATTACHMENT = 5 * 1024 * 1024
IDENT = re.compile(r"^[A-Za-z0-9_-]{1,128}$")
MID = re.compile(r"<[^<>\s]+@[^<>\s]+>")
SCHEMA = """
CREATE TABLE IF NOT EXISTS meta (name TEXT PRIMARY KEY, value BLOB NOT NULL);
CREATE TABLE IF NOT EXISTS mailbox (id TEXT PRIMARY KEY, kind TEXT NOT NULL DEFAULT 'personal',
 config BLOB, enabled INTEGER NOT NULL DEFAULT 0 CHECK(enabled IN (0,1)));
CREATE TABLE IF NOT EXISTS mailbox_grant (
 mailbox_id TEXT NOT NULL REFERENCES mailbox(id), actor TEXT NOT NULL,
 can_read INTEGER NOT NULL CHECK(can_read IN (0,1)),
 can_send INTEGER NOT NULL CHECK(can_send IN (0,1)),
 can_manage INTEGER NOT NULL DEFAULT 0 CHECK(can_manage IN (0,1)),
 PRIMARY KEY (mailbox_id,actor)
);
CREATE TABLE IF NOT EXISTS outbox (
 id TEXT PRIMARY KEY, mailbox_id TEXT NOT NULL REFERENCES mailbox(id),
 actor TEXT NOT NULL, idem TEXT NOT NULL, payload_hash TEXT NOT NULL, payload BLOB NOT NULL,
 state TEXT NOT NULL CHECK(state IN ('queued','sending','accepted','failed','uncertain')),
 UNIQUE(mailbox_id,idem)
);
CREATE TABLE IF NOT EXISTS message (
 id TEXT PRIMARY KEY, mailbox_id TEXT NOT NULL REFERENCES mailbox(id),
 fingerprint TEXT NOT NULL, header_id TEXT, thread_id TEXT NOT NULL, raw BLOB NOT NULL,
 UNIQUE(mailbox_id,fingerprint)
);
CREATE INDEX IF NOT EXISTS message_header_idx ON message(mailbox_id,header_id);
CREATE TABLE IF NOT EXISTS message_order_time (
 message_id TEXT PRIMARY KEY REFERENCES message(id), sort_at INTEGER NOT NULL
);
-- Only records provider-proven fallbacks. Existing valid Date indexes retain their value.
CREATE TABLE IF NOT EXISTS message_order_evidence (
 message_id TEXT PRIMARY KEY REFERENCES message(id), folder TEXT NOT NULL,
 epoch INTEGER NOT NULL, uid INTEGER NOT NULL, arrival_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS inbox_uid (
 mailbox_id TEXT NOT NULL REFERENCES mailbox(id), folder TEXT NOT NULL,
 epoch INTEGER NOT NULL, uid INTEGER NOT NULL, digest TEXT NOT NULL,
 message_id TEXT NOT NULL REFERENCES message(id),
 PRIMARY KEY(mailbox_id,folder,epoch,uid)
);
CREATE TABLE IF NOT EXISTS workspace_message_pending (
 mailbox_id TEXT NOT NULL REFERENCES mailbox(id), folder TEXT NOT NULL,
 epoch INTEGER NOT NULL, uid INTEGER NOT NULL,
 reason TEXT NOT NULL CHECK(reason IN ('imap_body_incomplete','imap_body_uid','imap_message_too_large')),
 first_seen INTEGER NOT NULL, PRIMARY KEY(mailbox_id,folder,epoch,uid)
);
CREATE TABLE IF NOT EXISTS folder_cursor (
 mailbox_id TEXT NOT NULL REFERENCES mailbox(id), folder TEXT NOT NULL,
 epoch INTEGER NOT NULL, last_uid INTEGER NOT NULL, since_date TEXT NOT NULL,
 PRIMARY KEY(mailbox_id,folder)
);
CREATE TABLE IF NOT EXISTS attachment (
 id TEXT PRIMARY KEY, mailbox_id TEXT NOT NULL REFERENCES mailbox(id),
 digest TEXT NOT NULL, size INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS mailbox_settings (
 mailbox_id TEXT PRIMARY KEY REFERENCES mailbox(id), sync_days INTEGER NOT NULL CHECK(sync_days IN (30,90,365,0))
);
CREATE TABLE IF NOT EXISTS sender_preference (
 actor TEXT PRIMARY KEY, mailbox_id TEXT NOT NULL REFERENCES mailbox(id)
);
CREATE TABLE IF NOT EXISTS api_nonce (nonce TEXT PRIMARY KEY, expires INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS audit_event (
 id INTEGER PRIMARY KEY AUTOINCREMENT, actor TEXT NOT NULL, mailbox_id TEXT NOT NULL,
 action TEXT NOT NULL, object_id TEXT NOT NULL, at INTEGER NOT NULL
);
-- Exact lookup of a terminal outbox event, including existing v2 databases.
CREATE INDEX IF NOT EXISTS audit_outbox_receipt_idx
 ON audit_event(actor,mailbox_id,action,object_id);
"""

def canonical(value):
    return json.dumps(value, separators=(",", ":"), sort_keys=True, ensure_ascii=False).encode("utf-8")

def checked_id(value):
    if not isinstance(value, str) or not IDENT.fullmatch(value):
        raise ValueError("invalid identifier")
    return value

def parse_message(raw):
    if not isinstance(raw, bytes) or len(raw) > MAX_MESSAGE:
        raise ValueError("invalid message size")
    return BytesParser(policy=policy.default).parsebytes(raw)

def valid_arrival(value):
    # Upper bound and explicit integer keep local clock guesses out of provider evidence.
    return type(value) is int and 0 < value < 4102444800

def raw_date_header(headers):
    # Preserve the original Date as inert text, including malformed or timezone-less dates.
    # Some Python versions raise when parsing invalid Date headers through .get().
    values=[value for name,value in headers.raw_items() if name.casefold()=="date"]
    return " ".join(str(values[0]).split())[:128] if len(values)==1 else ""

def message_sort_time(headers):
    try:
        date = parsedate_to_datetime(raw_date_header(headers))
        # Unknown timezone remains unknown, not server-local time.
        if date.tzinfo is None:
            return UNKNOWN_ORDER_TIME
        stamp=int(date.timestamp())
        return stamp if valid_arrival(stamp) else UNKNOWN_ORDER_TIME
    except (AttributeError, ValueError, TypeError, OverflowError, OSError, UnicodeError):
        return UNKNOWN_ORDER_TIME

def exact_mid(value):
    value = str(value or "").strip()
    return value if MID.fullmatch(value) and len(value) <= 998 else None

class Store:
    def __init__(self, root, key):
        if not isinstance(key, bytes) or len(key) != 32:
            raise ValueError("32-byte independent store key required")
        if Path(root).exists():
            assert_private(Path(root))
        self.root = Path(root).resolve()
        self.root.mkdir(mode=0o700, parents=True, exist_ok=True)
        self.files = self.root / "attachments"
        self.files.mkdir(mode=0o700, exist_ok=True)
        assert_private(self.files)
        assert_private(self.root)
        self.db = self.root / "mail-center.sqlite3"
        self.aead = AESGCM(HKDF(algorithm=hashes.SHA256(), length=32, salt=None,
                                info=b"BYL mail center encryption v2").derive(key))
        self.index_key = HKDF(algorithm=hashes.SHA256(), length=32, salt=None,
                              info=b"BYL mail center index v2").derive(key)
        # Fail closed on the old plaintext synthetic schema; no automatic migration.
        if self.db.exists():
            assert_private(self.db)
            with closing(sqlite3.connect(str(self.db))) as c:
                names = {r[0] for r in c.execute("SELECT name FROM sqlite_master WHERE type='table'")}
                if names and "meta" not in names:
                    raise ValueError("unsupported plaintext prototype schema")
                if "meta" in names:
                    row = c.execute("SELECT value FROM meta WHERE name='key-check-v2'").fetchone()
                    if not row or self.open(row[0], "meta", "key-check-v2") != b"BYL-v2":
                        raise ValueError("store key or version mismatch")
        else:
            fd = os.open(str(self.db), os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
            os.close(fd)
            assert_private(self.db)
        # SQLite schema bootstrap runs before accepting requests.
        with self.tx() as c:
            c.executescript(SCHEMA)
            c.execute("BEGIN IMMEDIATE")
            # Backfill only once per indexed message, including legacy stores.
            for mid, mailbox, cipher in c.execute("""SELECT m.id,m.mailbox_id,m.raw FROM message m
                LEFT JOIN message_order_time t ON t.message_id=m.id WHERE t.message_id IS NULL"""):
                headers = BytesHeaderParser(policy=policy.default).parsebytes(self.open(cipher, "message", mailbox, mid))
                c.execute("INSERT INTO message_order_time VALUES (?,?)", (mid,message_sort_time(headers)))
            c.execute("INSERT OR IGNORE INTO meta VALUES (?,?)",
                      ("key-check-v2", self.seal(b"BYL-v2", "meta", "key-check-v2")))

    def seal(self, raw, *scope):
        nonce = os.urandom(12)
        return b"\x02" + nonce + self.aead.encrypt(nonce, raw, canonical(scope))

    def open(self, cipher, *scope):
        if not isinstance(cipher, bytes) or len(cipher) < 29 or cipher[:1] != b"\x02":
            raise ValueError("invalid encrypted value")
        try:
            return self.aead.decrypt(cipher[1:13], cipher[13:], canonical(scope))
        except InvalidTag:
            raise ValueError("encrypted value integrity failure") from None

    def fingerprint(self, raw, *scope):
        return hmac.new(self.index_key, canonical(scope) + b"\x00" + raw, hashlib.sha256).hexdigest()

    @contextmanager
    def tx(self):
        c = sqlite3.connect(str(self.db), timeout=5, isolation_level=None)
        try:
            c.execute("PRAGMA foreign_keys=ON")
            c.execute("PRAGMA trusted_schema=OFF")
            c.execute("BEGIN IMMEDIATE")
            yield c
            c.commit()
        except BaseException:
            c.rollback()
            raise
        finally:
            c.close()

    @contextmanager
    def read_tx(self):
        """Committed read snapshot; never reserve SQLite's writer lock.

        The production archive uses DELETE journaling. A reader may still
        delay a writer's commit, so the sole worker separately handles only
        explicit SQLite contention. No journal or schema change is required.
        """
        c = sqlite3.connect(self.db.resolve().as_uri() + "?mode=ro",
                            uri=True, timeout=5, isolation_level=None)
        try:
            c.execute("PRAGMA foreign_keys=ON")
            c.execute("PRAGMA trusted_schema=OFF")
            c.execute("PRAGMA query_only=ON")
            c.execute("BEGIN")
            yield c
            c.commit()
        except BaseException:
            c.rollback()
            raise
        finally:
            c.close()

    def health(self):
        with self.read_tx() as c:
            return c.execute("PRAGMA quick_check").fetchone()[0] == "ok"

    @staticmethod
    def audit(c, actor, mailbox, action, object_id):
        c.execute("INSERT INTO audit_event(actor,mailbox_id,action,object_id,at) VALUES (?,?,?,?,?)",
                  (actor, mailbox, action, object_id, int(time.time())))

    def grant(self, admin, mailbox, actor, read=False, send=False, manage=False):
        for value in (admin, mailbox, actor):
            checked_id(value)
        if not all(type(v) is bool for v in (read, send, manage)):
            raise ValueError("invalid permissions")
        # Trusted service boundary must authenticate the administrator before calling.
        with self.tx() as c:
            c.execute("INSERT OR IGNORE INTO mailbox(id) VALUES (?)", (mailbox,))
            c.execute("INSERT OR REPLACE INTO mailbox_grant VALUES (?,?,?,?,?)",
                      (mailbox, actor, int(read), int(send), int(manage)))
            self.audit(c, admin, mailbox, "grant", actor)

    def grant_shared(self, admin, mailbox, actor, read, send, manage):
        for value in (admin,mailbox,actor):
            checked_id(value)
        if not all(type(v) is bool for v in (read,send,manage)):
            raise ValueError("invalid permissions")
        with self.tx() as c:
            row=c.execute("SELECT kind,config FROM mailbox WHERE id=?",(mailbox,)).fetchone()
            if not row or row[0] not in ("shared","public") or not row[1]:
                raise PermissionError("shared mailbox required")
            c.execute("INSERT OR REPLACE INTO mailbox_grant VALUES (?,?,?,?,?)",
                      (mailbox,actor,int(read),int(send),int(manage)))
            self.audit(c,admin,mailbox,"grant",actor)

    def seed_test_grant(self, mailbox, actor, read=True, send=False):
        self.grant("fixture-admin", mailbox, actor, read, send)

    @staticmethod
    def require(c, actor, mailbox, operation):
        if operation not in ("can_read", "can_send", "can_manage"):
            raise ValueError("invalid operation")
        row = c.execute("SELECT " + operation + " FROM mailbox_grant WHERE mailbox_id=? AND actor=?",
                        (mailbox, actor)).fetchone()
        if not row or row[0] != 1:
            raise PermissionError("mailbox access denied")

    def configure(self, actor, mailbox, address, password, kind, enabled=False, admin=False):
        checked_id(actor)
        checked_id(mailbox)
        if kind not in ("personal", "shared", "public") or type(enabled) is not bool:
            raise ValueError("invalid mailbox configuration")
        if not isinstance(address, str) or len(address) > 254 or not re.fullmatch(r"[A-Za-z0-9.!#$%&'*+/=?^_{}|~-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,63}", address):
            raise ValueError("invalid mailbox address")
        if not isinstance(password, str) or not password or len(password) > 1024 or any(x in password for x in ("\r", "\n", "\x00")):
            raise ValueError("invalid mailbox credential")
        with self.tx() as c:
            if not admin:
                self.require(c, actor, mailbox, "can_manage")
                old = c.execute("SELECT kind,config,enabled FROM mailbox WHERE id=?", (mailbox,)).fetchone()
                if not old or old[0] != "personal" or kind != "personal":
                    raise PermissionError("administrator required")
                # Only administrators can enable a mailbox or change existing address identity.
                if bool(old[2]) != enabled:
                    raise PermissionError("administrator required")
                if old[1] and json.loads(self.open(old[1], "config", mailbox))["address"] != address:
                    raise PermissionError("administrator required")
            else:
                c.execute("INSERT OR IGNORE INTO mailbox(id) VALUES (?)", (mailbox,))
            # No queued message may silently change From because of a mailbox reconfiguration.
            old = c.execute("SELECT config FROM mailbox WHERE id=?", (mailbox,)).fetchone()
            if old and old[0]:
                previous = json.loads(self.open(old[0], "config", mailbox))
                if previous["address"] != address:
                    raise ValueError("mailbox address is immutable; provision a new mailbox ID")
            self._address_available(c, mailbox, address)
            encrypted = self.seal(canonical({"address": address, "password": password}), "config", mailbox)
            c.execute("UPDATE mailbox SET kind=?,config=?,enabled=? WHERE id=?", (kind, encrypted, int(enabled), mailbox))
            self.audit(c, actor, mailbox, "configure", mailbox)

    def _address_available(self, c, mailbox, address):
        for mid, cfg in c.execute("SELECT id,config FROM mailbox WHERE config IS NOT NULL AND id<>?", (mailbox,)):
            if json.loads(self.open(cfg, "config", mid))["address"].lower() == address.lower():
                raise ValueError("address already configured")

    def provision(self, actor, address, password, kind, sync_days, admin=False):
        checked_id(actor)
        if kind not in ("personal", "shared", "public") or (kind != "personal" and not admin):
            raise PermissionError("administrator required")
        if type(sync_days) is not int or sync_days not in (30,90,365,0):
            raise ValueError("invalid scope")
        if not isinstance(address, str) or len(address) > 254 or not re.fullmatch(r"[A-Za-z0-9.!#$%&'*+/=?^_{}|~-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,63}", address):
            raise ValueError("invalid address")
        if not isinstance(password, str) or not password or len(password)>1024 or any(x in password for x in ("\r","\n","\x00")):
            raise ValueError("invalid credential")
        mailbox = uuid.uuid4().hex
        with self.tx() as c:
            self._address_available(c, mailbox, address)
            cfg = self.seal(canonical({"address":address,"password":password}),"config",mailbox)
            c.execute("INSERT INTO mailbox(id,kind,config,enabled) VALUES (?,?,?,0)",(mailbox,kind,cfg))
            c.execute("INSERT INTO mailbox_settings VALUES (?,?)",(mailbox,sync_days))
            if kind == "personal":
                c.execute("INSERT INTO mailbox_grant VALUES (?,?,?,?,?)",(mailbox,actor,1,1,1))
            self.audit(c,actor,mailbox,"provision_disabled",mailbox)
        return mailbox

    def update_disabled_settings(self, actor, mailbox, password, days, admin=False):
        if not isinstance(password, str) or not password or len(password)>1024 or any(x in password for x in ("\r","\n","\x00")):
            raise ValueError("invalid credential")
        if type(days) is not int or days not in (30,90,365,0):
            raise ValueError("invalid scope")
        with self.tx() as c:
            row=c.execute("SELECT kind,config,enabled FROM mailbox WHERE id=?",(mailbox,)).fetchone()
            if not row or not row[1]:
                raise KeyError("mailbox not found")
            if row[2]:
                raise PermissionError("active mailbox rotation is gated")
            if row[0]=="personal":
                self.require(c,actor,mailbox,"can_manage")
            elif not admin:
                raise PermissionError("administrator required")
            old=c.execute("SELECT sync_days FROM mailbox_settings WHERE mailbox_id=?",(mailbox,)).fetchone()
            if old and old[0]!=days and c.execute("SELECT 1 FROM folder_cursor WHERE mailbox_id=? LIMIT 1",(mailbox,)).fetchone():
                raise ValueError("explicit sync migration required")
            cfg=json.loads(self.open(row[1],"config",mailbox))
            cfg["password"]=password
            c.execute("UPDATE mailbox SET config=? WHERE id=?",(self.seal(canonical(cfg),"config",mailbox),mailbox))
            c.execute("INSERT OR REPLACE INTO mailbox_settings VALUES (?,?)",(mailbox,days))
            self.audit(c,actor,mailbox,"update_disabled_settings",mailbox)

    def settings(self, actor, admin=False):
        own=self.mailboxes(actor)
        with self.read_tx() as c:
            pref=c.execute("SELECT mailbox_id FROM sender_preference WHERE actor=?",(actor,)).fetchone()
            for item in own:
                row=c.execute("SELECT sync_days FROM mailbox_settings WHERE mailbox_id=?",(item["id"],)).fetchone()
                item["sync_days"]=row[0] if row else 30
                item["default"]=bool(pref and pref[0]==item["id"] and item["send"] and item["enabled"])
            shared=[]
            if admin:
                for mid,kind,cfg,enabled in c.execute("SELECT id,kind,config,enabled FROM mailbox WHERE kind IN ('shared','public') ORDER BY id"):
                    row=c.execute("SELECT sync_days FROM mailbox_settings WHERE mailbox_id=?",(mid,)).fetchone()
                    grants=c.execute("SELECT actor,can_read,can_send,can_manage FROM mailbox_grant WHERE mailbox_id=? AND (can_read OR can_send OR can_manage)",(mid,)).fetchall()
                    shared.append({"id":mid,"kind":kind,"address":json.loads(self.open(cfg,"config",mid))["address"] if cfg else None,"enabled":bool(enabled),"sync_days":row[0] if row else 30,
                        "grants":[{"actor":a,"read":bool(r),"send":bool(d),"manage":bool(m)} for a,r,d,m in grants]})
        return {"mailboxes":own,"shared":shared,"admin":admin}

    def set_default(self, actor, mailbox):
        with self.tx() as c:
            self.require(c,actor,mailbox,"can_send")
            self._credentials(c,mailbox)
            c.execute("INSERT OR REPLACE INTO sender_preference VALUES (?,?)",(actor,mailbox))
            self.audit(c,actor,mailbox,"default_sender",mailbox)

    def update_scope(self, actor, mailbox, days, admin=False):
        if type(days) is not int or days not in (30,90,365,0):
            raise ValueError("invalid scope")
        with self.tx() as c:
            if not admin:
                self.require(c,actor,mailbox,"can_manage")
                kind=c.execute("SELECT kind FROM mailbox WHERE id=?",(mailbox,)).fetchone()
                if not kind or kind[0]!="personal":
                    raise PermissionError("administrator required")
            old=c.execute("SELECT sync_days FROM mailbox_settings WHERE mailbox_id=?",(mailbox,)).fetchone()
            if old and old[0]!=days and c.execute("SELECT 1 FROM folder_cursor WHERE mailbox_id=? LIMIT 1",(mailbox,)).fetchone():
                raise ValueError("explicit sync migration required")
            c.execute("INSERT OR REPLACE INTO mailbox_settings VALUES (?,?)",(mailbox,days))
            self.audit(c,actor,mailbox,"sync_scope",mailbox)

    def mailboxes(self, actor):
        with self.read_tx() as c:
            rows = c.execute("""SELECT m.id,m.kind,m.config,m.enabled,g.can_read,g.can_send,g.can_manage
                FROM mailbox m JOIN mailbox_grant g ON m.id=g.mailbox_id
                WHERE g.actor=? AND (g.can_read OR g.can_send OR g.can_manage) ORDER BY m.id""", (actor,)).fetchall()
            return [{"id": mid, "kind": kind, "address": json.loads(self.open(cfg, "config", mid))["address"] if cfg else None,
                     "enabled": bool(enabled), "read": bool(rd), "send": bool(sd), "manage": bool(mg)}
                    for mid, kind, cfg, enabled, rd, sd, mg in rows]

    def _credentials(self, c, mailbox):
        row = c.execute("SELECT config,enabled FROM mailbox WHERE id=?", (mailbox,)).fetchone()
        if not row or not row[0] or not row[1]:
            raise PermissionError("mailbox unavailable")
        return json.loads(self.open(row[0], "config", mailbox))

    def worker_credentials(self, mailbox):
        # Internal worker only; never exposed in HTTP.
        with self.tx() as c:
            return self._credentials(c, mailbox)

    def enqueue(self, actor, mailbox, idem, payload, configured_only=False):
        checked_id(idem)
        if not isinstance(payload, bytes) or len(payload) > MAX_MESSAGE:
            raise ValueError("invalid enqueue")
        digest = self.fingerprint(payload, "outbox", mailbox)
        with self.tx() as c:
            self.require(c, actor, mailbox, "can_send")
            if configured_only:
                self._credentials(c, mailbox)
            existing = c.execute("SELECT id,actor,payload_hash FROM outbox WHERE mailbox_id=? AND idem=?",
                                 (mailbox, idem)).fetchone()
            if existing:
                if existing[1:] != (actor, digest):
                    raise ValueError("idempotency conflict")
                return existing[0]
            job = uuid.uuid4().hex
            c.execute("INSERT INTO outbox VALUES (?,?,?,?,?,?,?)",
                      (job, mailbox, actor, idem, digest, self.seal(payload, "outbox", mailbox, job), "queued"))
            self.audit(c, actor, mailbox, "enqueue", job)
            return job

    def claim(self, job):
        with self.tx() as c:
            return c.execute("""UPDATE outbox SET state='sending'
                WHERE id=? AND state='queued' AND EXISTS (
                 SELECT 1 FROM mailbox_grant g WHERE g.mailbox_id=outbox.mailbox_id
                 AND g.actor=outbox.actor AND g.can_send=1)""", (job,)).rowcount == 1

    def _claimed(self, c, job):
        row = c.execute("SELECT mailbox_id,actor,payload,payload_hash FROM outbox WHERE id=? AND state='sending'", (job,)).fetchone()
        if not row:
            raise KeyError("no claimed job")
        mailbox, actor, cipher, digest = row
        self.require(c, actor, mailbox, "can_send")
        raw = self.open(cipher, "outbox", mailbox, job)
        if self.fingerprint(raw, "outbox", mailbox) != digest:
            raise ValueError("payload integrity failure")
        return mailbox, actor, raw

    def claimed_payload(self, job):
        with self.tx() as c:
            return self._claimed(c, job)[2]

    def worker_job(self, job):
        with self.tx() as c:
            mailbox, actor, raw = self._claimed(c, job)
            return mailbox, actor, raw, self._credentials(c, mailbox)

    def finish(self, job, outcome):
        if outcome not in ("accepted", "failed", "uncertain"):
            raise ValueError("invalid outcome")
        with self.tx() as c:
            row = c.execute("SELECT actor,mailbox_id FROM outbox WHERE id=? AND state='sending'", (job,)).fetchone()
            if not row:
                raise ValueError("invalid transition")
            c.execute("UPDATE outbox SET state=? WHERE id=?", (outcome, job))
            self.audit(c, row[0], row[1], outcome, job)

    def recover_after_exclusive_stop(self):
        # Only after all workers are proven stopped.
        with self.tx() as c:
            rows = c.execute("SELECT id,actor,mailbox_id FROM outbox WHERE state='sending'").fetchall()
            for job, actor, mailbox in rows:
                self.audit(c, actor, mailbox, "uncertain_recovery", job)
            return c.execute("UPDATE outbox SET state='uncertain' WHERE state='sending'").rowcount

    def state(self, actor, mailbox, job):
        with self.read_tx() as c:
            self.require(c, actor, mailbox, "can_read")
            row = c.execute("SELECT state FROM outbox WHERE id=? AND mailbox_id=? AND actor=?", (job, mailbox, actor)).fetchone()
            if not row:
                raise KeyError("not found")
            return row[0]

    def operation_receipt_capability(self, actor, mailbox):
        # A new native sender must negotiate this capability before posting.
        # Existing settings and legacy outbox projections stay unchanged.
        checked_id(actor)
        checked_id(mailbox)
        with self.read_tx() as c:
            self.require(c, actor, mailbox, "can_read")
            self.require(c, actor, mailbox, "can_send")
            # Latest bounded receipts are metadata-only and scoped to this actor.
            rows = c.execute(
                "SELECT id,state FROM outbox WHERE mailbox_id=? AND actor=? ORDER BY rowid DESC LIMIT 20",
                (mailbox, actor)
            ).fetchall()
            return {"operation_receipt": True, "version": 1,
                    "items": [self._operation_projection(c, actor, mailbox, job, state)
                              for job, state in rows]}

    @staticmethod
    def _operation_projection(c, actor, mailbox, job, state):
        accepted_at = None
        if state == "accepted":
            # Store.finish() writes the state and exact accepted audit event
            # in the same transaction. Historical rows with missing or
            # ambiguous audit evidence do not acquire an invented date.
            evidence = c.execute(
                "SELECT at FROM audit_event WHERE actor=? AND mailbox_id=? "
                "AND action='accepted' AND object_id=? LIMIT 2",
                (actor, mailbox, job)
            ).fetchall()
            if len(evidence) == 1 and valid_arrival(evidence[0][0]):
                accepted_at = evidence[0][0]
        return {"id": job, "state": state, "accepted_at": accepted_at}

    def operation_receipt(self, actor, mailbox, operation):
        # The native adapter records a cryptographically random operation key
        # before its single submit. This is a read-back only, never an enqueue.
        checked_id(actor)
        checked_id(mailbox)
        if not isinstance(operation, str) or not re.fullmatch(r"[a-f0-9]{64}", operation):
            raise ValueError("invalid operation key")
        with self.read_tx() as c:
            self.require(c, actor, mailbox, "can_read")
            self.require(c, actor, mailbox, "can_send")
            row = c.execute(
                "SELECT id,state FROM outbox WHERE mailbox_id=? AND actor=? AND idem=?",
                (mailbox, actor, operation)
            ).fetchone()
            if not row:
                raise KeyError("not found")
            return self._operation_projection(c, actor, mailbox, *row)

    def observe_epoch(self, mailbox, folder, epoch, since_date):
        if not isinstance(folder, str) or not folder or len(folder) > 255 or type(epoch) is not int or epoch <= 0:
            raise ValueError("invalid folder identity")
        with self.tx() as c:
            old = c.execute("SELECT epoch,last_uid,since_date FROM folder_cursor WHERE mailbox_id=? AND folder=?", (mailbox, folder)).fetchone()
            if old:
                if since_date is not None and since_date != old[2]:
                    raise ValueError("explicit sync-scope migration required")
                if old[0] == epoch:
                    return old[1], old[2]
                since_date = old[2]
            if not since_date:
                raise ValueError("initial sync requires explicit date")
            c.execute("INSERT OR REPLACE INTO folder_cursor VALUES (?,?,?,0,?)", (mailbox, folder, epoch, since_date))
            return 0, since_date

    def defer_uid(self, mailbox, folder, epoch, uid, reason, reconcile=False):
        """Retain a pending record and advance only together, never ingest content."""
        if (folder not in ("INBOX", "Sent") or type(epoch) is not int or not 1 <= epoch <= 4294967295
            or type(uid) is not int or not 1 <= uid <= 4294967295
            or reason not in ("imap_body_incomplete", "imap_body_uid", "imap_message_too_large")):
            raise ValueError("invalid pending message identity")
        with self.tx() as c:
            cursor = c.execute("SELECT epoch,last_uid FROM folder_cursor WHERE mailbox_id=? AND folder=?",
                               (mailbox,folder)).fetchone()
            if not cursor or cursor[0] != epoch or (uid < cursor[1] and not reconcile):
                raise ValueError("stale pending message identity")
            identity = (mailbox,folder,epoch,uid)
            if c.execute("SELECT 1 FROM inbox_uid WHERE mailbox_id=? AND folder=? AND epoch=? AND uid=?",identity).fetchone():
                raise ValueError("message already imported")
            c.execute("INSERT OR IGNORE INTO workspace_message_pending VALUES (?,?,?,?,?,?)",identity+(reason,int(time.time())))
            c.execute("UPDATE folder_cursor SET last_uid=MAX(last_uid,?) WHERE mailbox_id=? AND folder=? AND epoch=?",
                      (uid,mailbox,folder,epoch))

    def uid_snapshot(self, mailbox, folder, epoch):
        """Only canonical current folder identities; no decrypted message data."""
        with self.tx() as c:
            cursor=c.execute("SELECT epoch,last_uid,since_date FROM folder_cursor WHERE mailbox_id=? AND folder=?", (mailbox,folder)).fetchone()
            if cursor is None or cursor[0]!=epoch:
                raise ValueError("stale folder epoch")
            present={r[0] for r in c.execute("SELECT uid FROM inbox_uid WHERE mailbox_id=? AND folder=? AND epoch=?",(mailbox,folder,epoch))}
            pending={r[0]:r[1] for r in c.execute("SELECT uid,reason FROM workspace_message_pending WHERE mailbox_id=? AND folder=? AND epoch=?",(mailbox,folder,epoch))}
            return present,pending

    @staticmethod
    def _fallback_order(c, mailbox, folder, epoch, uid, arrival):
        if not valid_arrival(arrival):raise ValueError("invalid provider arrival")
        row=c.execute("""SELECT t.message_id,t.sort_at FROM inbox_uid u JOIN message_order_time t
            ON t.message_id=u.message_id WHERE u.mailbox_id=? AND u.folder=? AND u.epoch=? AND u.uid=?""",(mailbox,folder,epoch,uid)).fetchone()
        if row is None: raise ValueError("unknown exact UID")
        if row[1]!=UNKNOWN_ORDER_TIME:return False
        c.execute("UPDATE message_order_time SET sort_at=? WHERE message_id=? AND sort_at=?",(arrival,row[0],UNKNOWN_ORDER_TIME))
        c.execute("INSERT INTO message_order_evidence VALUES (?,?,?,?,?)",(row[0],folder,epoch,uid,arrival))
        return True

    def repair_order_time(self, mailbox, folder, epoch, uid, arrival, *, expected_message_id, apply=False):
        """Operator-supplied provider metadata only; default dry-run. No message body read.
        Caller must hold exclusive authorized maintenance and verify exact EXAMINE UIDVALIDITY
        plus UID FETCH INTERNALDATE. Never infer from a UID or wall clock.
        """
        if folder not in ("INBOX","Sent") or not valid_arrival(arrival) or type(apply) is not bool or not isinstance(expected_message_id,str) or not re.fullmatch(r"[a-f0-9]{32}",expected_message_id):
            raise ValueError("invalid exact repair evidence")
        if type(epoch) is not int or type(uid) is not int or not 1<=epoch<=4294967295 or not 1<=uid<=4294967295:
            raise ValueError("invalid repair identity")
        with self.tx() as c:
            current=c.execute("SELECT epoch FROM folder_cursor WHERE mailbox_id=? AND folder=?",(mailbox,folder)).fetchone()
            row=c.execute("""SELECT t.message_id,t.sort_at FROM inbox_uid u JOIN message_order_time t ON t.message_id=u.message_id
                  WHERE u.mailbox_id=? AND u.folder=? AND u.epoch=? AND u.uid=?""",(mailbox,folder,epoch,uid)).fetchone()
            if current!=(epoch,) or row is None or row[0]!=expected_message_id:raise ValueError("stale repair identity")
            if row[1]!=UNKNOWN_ORDER_TIME:
                existing=c.execute("SELECT folder,epoch,uid,arrival_at FROM message_order_evidence WHERE message_id=?",(row[0],)).fetchone()
                if existing==(folder,epoch,uid,arrival) and row[1]==arrival:return "already_applied"
                raise ValueError("order time already known or conflicting")
            if apply:
                self._fallback_order(c,mailbox,folder,epoch,uid,arrival)
                return "applied"
            return "would_repair"

    @staticmethod
    def order_projection(c,mid):
        # Older read-only Support snapshots intentionally do not migrate schema.
        if c.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='message_order_evidence'").fetchone():
            row=c.execute("""SELECT t.sort_at,e.arrival_at FROM message_order_time t LEFT JOIN message_order_evidence e
                         ON e.message_id=t.message_id WHERE t.message_id=?""",(mid,)).fetchone()
        else:
            row=c.execute("SELECT sort_at,NULL FROM message_order_time WHERE message_id=?",(mid,)).fetchone()
        if not row or not valid_arrival(row[0]):return {"sort_at":UNKNOWN_ORDER_TIME,"time_source":"unknown"}
        return {"sort_at":row[0],"time_source":"provider_internaldate" if row[1]==row[0] else "date_header"}

    def ingest_uid(self, mailbox, folder, epoch, uid, raw, advance=False, size_mismatch=False, internaldate=None, reconcile=False):
        if not folder or type(epoch) is not int or type(uid) is not int or epoch <= 0 or uid <= 0:
            raise ValueError("invalid UID identity")
        if internaldate is not None and not valid_arrival(internaldate):raise ValueError("invalid provider arrival")
        if reconcile and not advance:raise ValueError("reconciliation requires current cursor")
        parsed = parse_message(raw)
        digest = self.fingerprint(raw, "message", mailbox)
        own_mid = exact_mid(parsed.get("Message-ID"))
        header_id = self.fingerprint(own_mid.encode(), "mid", mailbox) if own_mid else None
        refs = MID.findall(str(parsed.get("References", ""))) + MID.findall(str(parsed.get("In-Reply-To", "")))
        with self.tx() as c:
            if advance:
                cursor = c.execute("SELECT epoch,last_uid FROM folder_cursor WHERE mailbox_id=? AND folder=?", (mailbox, folder)).fetchone()
                if not cursor or cursor[0] != epoch:
                    raise ValueError("stale folder epoch")
                if uid < cursor[1] and not reconcile:
                    raise ValueError("stale UID processing")
            identity = (mailbox, folder, epoch, uid)
            old = c.execute("SELECT digest FROM inbox_uid WHERE mailbox_id=? AND folder=? AND epoch=? AND uid=?", identity).fetchone()
            if old:
                if old[0] != digest:
                    raise ValueError("UID conflict")
                inserted = False
            else:
                same = c.execute("SELECT id FROM message WHERE mailbox_id=? AND fingerprint=?", (mailbox, digest)).fetchone()
                if same:
                    mid = same[0]
                else:
                    mid = uuid.uuid4().hex
                    thread = mid
                    # Never match by subject. Ambiguous or conflicting parent candidates stay separate.
                    candidates = set()
                    ambiguous = False
                    for ref in list(dict.fromkeys(refs))[-64:]:
                        idx = self.fingerprint(ref.encode(), "mid", mailbox)
                        rows = c.execute("SELECT thread_id FROM message WHERE mailbox_id=? AND header_id=? LIMIT 2", (mailbox, idx)).fetchall()
                        if len(rows) > 1:
                            ambiguous = True
                        elif rows:
                            candidates.add(rows[0][0])
                    if not ambiguous and len(candidates) == 1:
                        thread = next(iter(candidates))
                    c.execute("INSERT INTO message VALUES (?,?,?,?,?,?)",
                              (mid, mailbox, digest, header_id, thread, self.seal(raw, "message", mailbox, mid)))
                c.execute("INSERT OR IGNORE INTO message_order_time VALUES (?,?)", (mid,message_sort_time(parsed)))
                c.execute("INSERT INTO inbox_uid VALUES (?,?,?,?,?,?)", identity + (digest, mid))
                if size_mismatch:
                    self.audit(c, "system", mailbox, "imap_reported_size_mismatch", mid)
                inserted = True
            if internaldate is not None:
                # Require exact current-epoch ingest, including replay. Valid raw MIME Date
                # is never overwritten; an unknown index may be repaired by provider evidence.
                if not advance:raise ValueError("provider arrival requires current cursor")
                self._fallback_order(c,mailbox,folder,epoch,uid,internaldate)
            if advance:
                c.execute("UPDATE folder_cursor SET last_uid=MAX(last_uid,?) WHERE mailbox_id=? AND folder=? AND epoch=?",
                          (uid, mailbox, folder, epoch))
            return inserted

    def list_messages(self, actor, mailbox, limit=50, before=None):
        if type(limit) is not int or not 1 <= limit <= 100:
            raise ValueError("invalid page size")
        with self.read_tx() as c:
            self.require(c, actor, mailbox, "can_read")
            # Keyset by opaque ID: deterministic, not chronological.
            rows = c.execute("SELECT id,thread_id FROM message WHERE mailbox_id=? AND id<? ORDER BY id DESC LIMIT ?",
                             (mailbox, before or "z", limit)).fetchall()
            return [{"id": mid, "thread_id": thread} for mid, thread in rows]

    def message_raw(self, actor, mailbox, mid):
        with self.read_tx() as c:
            self.require(c, actor, mailbox, "can_read")
            row = c.execute("SELECT raw FROM message WHERE mailbox_id=? AND id=?", (mailbox, mid)).fetchone()
            if not row:
                raise KeyError("not found")
            return self.open(row[0], "message", mailbox, mid)

    def put_attachment(self, actor, mailbox, raw):
        if not isinstance(raw, bytes) or len(raw) > MAX_ATTACHMENT:
            raise ValueError("invalid attachment size")
        ident = uuid.uuid4().hex
        target = self.files / ident
        with self.tx() as c:
            self.require(c, actor, mailbox, "can_read")
            try:
                fd = os.open(str(target), os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
                with os.fdopen(fd, "wb") as f:
                    f.write(self.seal(raw, "attachment", mailbox, ident))
                    f.flush()
                    os.fsync(f.fileno())
                c.execute("INSERT INTO attachment VALUES (?,?,?,?)",
                          (ident, mailbox, self.fingerprint(raw, "attachment", mailbox, ident), len(raw)))
            except BaseException:
                target.unlink(missing_ok=True)
                raise
        return ident

    def get_attachment(self, actor, mailbox, ident):
        checked_id(ident)
        with self.read_tx() as c:
            self.require(c, actor, mailbox, "can_read")
            row = c.execute("SELECT digest,size FROM attachment WHERE id=? AND mailbox_id=?",
                            (ident, mailbox)).fetchone()
            if not row:
                raise KeyError("not found")
            target = self.files / ident
            if target.is_symlink() or target.stat().st_size > MAX_ATTACHMENT + 29:
                raise ValueError("attachment integrity failure")
            raw = self.open(target.read_bytes(), "attachment", mailbox, ident)
            if (self.fingerprint(raw, "attachment", mailbox, ident), len(raw)) != row:
                raise ValueError("attachment integrity failure")
            return raw

    def consume_nonce(self, nonce, now, expires):
        with self.tx() as c:
            c.execute("DELETE FROM api_nonce WHERE expires < ?", (now,))
            try:
                c.execute("INSERT INTO api_nonce VALUES (?,?)", (nonce, expires))
            except sqlite3.IntegrityError:
                raise PermissionError("replay denied") from None
