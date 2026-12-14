"""M1 synthetic isolated foundation; no network or production credentials."""
import hashlib
import os
from pathlib import Path
import sqlite3
import tempfile
import uuid
from contextlib import contextmanager

SCHEMA = """
CREATE TABLE IF NOT EXISTS mailbox (id TEXT PRIMARY KEY);
CREATE TABLE IF NOT EXISTS mailbox_grant (
 mailbox_id TEXT NOT NULL REFERENCES mailbox(id), actor TEXT NOT NULL,
 can_read INTEGER NOT NULL CHECK(can_read IN (0,1)),
 can_send INTEGER NOT NULL CHECK(can_send IN (0,1)),
 PRIMARY KEY (mailbox_id,actor)
);
CREATE TABLE IF NOT EXISTS outbox (
 id TEXT PRIMARY KEY, mailbox_id TEXT NOT NULL REFERENCES mailbox(id),
 actor TEXT NOT NULL, idem TEXT NOT NULL, payload_hash TEXT NOT NULL, payload BLOB NOT NULL,
 state TEXT NOT NULL CHECK(state IN ('queued','sending','accepted','failed','uncertain')),
 UNIQUE(mailbox_id,idem)
);
CREATE TABLE IF NOT EXISTS inbox_uid (
 mailbox_id TEXT NOT NULL REFERENCES mailbox(id), folder TEXT NOT NULL,
 epoch INTEGER NOT NULL, uid INTEGER NOT NULL, digest TEXT NOT NULL,
 PRIMARY KEY(mailbox_id,folder,epoch,uid)
);
CREATE TABLE IF NOT EXISTS attachment (
 id TEXT PRIMARY KEY, mailbox_id TEXT NOT NULL REFERENCES mailbox(id),
 digest TEXT NOT NULL, size INTEGER NOT NULL
);
"""

class Store:
    def __init__(self, root):
        self.root = Path(root).resolve()
        self.root.mkdir(mode=0o700, parents=True, exist_ok=True)
        self.files = self.root / "attachments"
        self.files.mkdir(mode=0o700, exist_ok=True)
        self.db = self.root / "mail-center.sqlite3"
        with self.tx() as c:
            c.executescript(SCHEMA)

    @contextmanager
    def tx(self):
        c = sqlite3.connect(str(self.db), timeout=5, isolation_level=None)
        try:
            c.execute("PRAGMA foreign_keys=ON")
            c.execute("BEGIN IMMEDIATE")
            yield c
            c.commit()
        except BaseException:
            c.rollback()
            raise
        finally:
            c.close()

    def health(self):
        with self.tx() as c:
            return c.execute("PRAGMA quick_check").fetchone()[0] == "ok"

    def seed_test_grant(self, mailbox, actor, read=True, send=False):
        # Synthetic provisioning only; never expose this as a service endpoint.
        with self.tx() as c:
            c.execute("INSERT OR IGNORE INTO mailbox(id) VALUES (?)", (mailbox,))
            c.execute("INSERT OR REPLACE INTO mailbox_grant VALUES (?,?,?,?)",
                      (mailbox, actor, int(read), int(send)))

    @staticmethod
    def require(c, actor, mailbox, operation):
        if operation not in ("can_read", "can_send"):
            raise ValueError("invalid operation")
        row = c.execute("SELECT " + operation + " FROM mailbox_grant WHERE mailbox_id=? AND actor=?",
                        (mailbox, actor)).fetchone()
        if not row or row[0] != 1:
            raise PermissionError("mailbox access denied")

    def enqueue(self, actor, mailbox, idem, payload):
        if not idem or not isinstance(payload, bytes):
            raise ValueError("invalid enqueue")
        digest = hashlib.sha256(payload).hexdigest()
        with self.tx() as c:
            self.require(c, actor, mailbox, "can_send")
            existing = c.execute("SELECT id,actor,payload_hash FROM outbox WHERE mailbox_id=? AND idem=?",
                                 (mailbox, idem)).fetchone()
            if existing:
                if existing[1:] != (actor, digest):
                    raise ValueError("idempotency conflict")
                return existing[0]
            job = uuid.uuid4().hex
            c.execute("INSERT INTO outbox VALUES (?,?,?,?,?,?,?)",
                      (job, mailbox, actor, idem, digest, payload, "queued"))
            return job

    def claim(self, job):
        # Internal synthetic worker contract: recheck current send grant at claim.
        with self.tx() as c:
            return c.execute("""UPDATE outbox SET state='sending'
                WHERE id=? AND state='queued' AND EXISTS (
                 SELECT 1 FROM mailbox_grant g WHERE g.mailbox_id=outbox.mailbox_id
                 AND g.actor=outbox.actor AND g.can_send=1)""", (job,)).rowcount == 1

    def claimed_payload(self, job):
        # Internal fixture contract only; actual transport and encrypted storage deferred.
        with self.tx() as c:
            row = c.execute("SELECT mailbox_id,actor,payload,payload_hash FROM outbox WHERE id=? AND state='sending'", (job,)).fetchone()
            if not row:
                raise KeyError("no claimed job")
            self.require(c, row[1], row[0], "can_send")
            if hashlib.sha256(row[2]).hexdigest() != row[3]:
                raise ValueError("payload integrity failure")
            return row[2]

    def finish(self, job, outcome):
        if outcome not in ("accepted","failed","uncertain"):
            raise ValueError("invalid outcome")
        with self.tx() as c:
            if c.execute("UPDATE outbox SET state=? WHERE id=? AND state='sending'",
                         (outcome, job)).rowcount != 1:
                raise ValueError("invalid transition")

    def recover_after_exclusive_stop(self):
        # Caller must prove all workers stopped; never run concurrently with workers.
        with self.tx() as c:
            return c.execute("UPDATE outbox SET state='uncertain' WHERE state='sending'").rowcount

    def state(self, actor, mailbox, job):
        with self.tx() as c:
            self.require(c, actor, mailbox, "can_read")
            row = c.execute("SELECT state FROM outbox WHERE id=? AND mailbox_id=?", (job, mailbox)).fetchone()
            if not row:
                raise KeyError("not found")
            return row[0]

    def ingest_uid(self, mailbox, folder, epoch, uid, raw):
        # Internal fixture contract; full MIME/thread/cursor reconciliation is deferred.
        if not folder or epoch <= 0 or uid <= 0:
            raise ValueError("invalid UID identity")
        digest = hashlib.sha256(raw).hexdigest()
        with self.tx() as c:
            identity = (mailbox, folder, epoch, uid)
            old = c.execute("SELECT digest FROM inbox_uid WHERE mailbox_id=? AND folder=? AND epoch=? AND uid=?",
                            identity).fetchone()
            if old:
                if old[0] != digest:
                    raise ValueError("UID conflict")
                return False
            c.execute("INSERT INTO inbox_uid VALUES (?,?,?,?,?)", identity + (digest,))
            return True

    def put_attachment(self, actor, mailbox, raw):
        # Synthetic bytes only; encryption, message binding, size/type scanning and
        # multi-resource consistency are required before real-data enablement.
        ident = uuid.uuid4().hex
        target = self.files / ident
        with self.tx() as c:
            self.require(c, actor, mailbox, "can_read")
            try:
                with target.open("xb") as f:
                    f.write(raw)
                    f.flush()
                    os.fsync(f.fileno())
                c.execute("INSERT INTO attachment VALUES (?,?,?,?)",
                          (ident, mailbox, hashlib.sha256(raw).hexdigest(), len(raw)))
            except BaseException:
                target.unlink(missing_ok=True)
                raise
        return ident

    def get_attachment(self, actor, mailbox, ident):
        with self.tx() as c:
            self.require(c, actor, mailbox, "can_read")
            row = c.execute("SELECT digest,size FROM attachment WHERE id=? AND mailbox_id=?",
                            (ident, mailbox)).fetchone()
            if not row:
                raise KeyError("not found")
            raw = (self.files / ident).read_bytes()
            if (hashlib.sha256(raw).hexdigest(), len(raw)) != row:
                raise ValueError("attachment integrity failure")
            return raw
