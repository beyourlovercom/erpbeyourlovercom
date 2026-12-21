"""Support-only minimal projection. Caller supplies the opened canonical Support Store."""
from contextlib import closing
from email import errors, policy
from email.parser import BytesHeaderParser
import json
import re
import sqlite3
import urllib.request


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def https_sender(origin, bearer):
    if origin != "https://erp.beyourlover.com" or len(bearer) < 32:
        raise ValueError("invalid ERP projection destination")
    opener = urllib.request.build_opener(NoRedirect(), urllib.request.ProxyHandler({}))

    def send(rows):
        payload = json.dumps({"rows": rows}, ensure_ascii=False).encode()
        request = urllib.request.Request(origin + "/integration/support-mail/index", data=payload,
                                         headers={"Authorization": "Bearer " + bearer,
                                                  "Content-Type": "application/json", "Accept": "application/json"})
        with opener.open(request, timeout=15) as response:
            if response.status != 200:
                raise RuntimeError("index rejected")
            return json.loads(response.read(8192))["accepted"]
    return send


def https_thread_sender(origin, bearer):
    if origin != "https://erp.beyourlover.com" or len(bearer) < 32:
        raise ValueError("invalid ERP projection destination")
    opener = urllib.request.build_opener(NoRedirect(), urllib.request.ProxyHandler({}))

    def send(packet):
        payload = json.dumps(packet, ensure_ascii=False, separators=(",", ":")).encode()
        request = urllib.request.Request(origin + "/integration/support-mail/threads", data=payload,
                                         headers={"Authorization": "Bearer " + bearer,
                                                  "Content-Type": "application/json", "Accept": "application/json"})
        with opener.open(request, timeout=15) as response:
            if response.status != 200:
                raise RuntimeError("thread evidence rejected")
            return json.loads(response.read(8192))
    return send


def run_batch(store, mailbox, actor, checkpoint, send, only_id=None, activation=None):
    if not re.fullmatch("[a-f0-9]{32}", mailbox) or actor != "erp-18":
        raise ValueError("invalid Support binding")
    if only_id is not None and not re.fullmatch("[a-f0-9]{32}", only_id):
        raise ValueError("invalid pilot archive ID")
    with closing(sqlite3.connect(str(checkpoint), timeout=20)) as state, state:
        state.execute("CREATE TABLE IF NOT EXISTS support_index_ack (mailbox TEXT,id TEXT,PRIMARY KEY(mailbox,id))")
        # Serialize local runners, retain selected snapshot until ERP confirms exact set.
        state.execute("BEGIN IMMEDIATE")
        rows = []
        uri = store.db.resolve().as_uri() + "?mode=ro"
        with closing(sqlite3.connect(uri, uri=True)) as source:
            configs = source.execute("SELECT id,kind,config,enabled FROM mailbox ORDER BY id LIMIT 2").fetchall()
            if len(configs) != 1 or (configs[0][0], configs[0][1], configs[0][3]) != (mailbox, "personal", 1):
                raise PermissionError("not the isolated Support archive")
            if configs[0][2] is None or json.loads(store.open(configs[0][2], "config", mailbox)).get("address") != "support@beyourlover.com":
                raise PermissionError("not the approved Support account")
            if source.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():
                raise PermissionError("Support archive restore quarantine")
            store.require(source, actor, mailbox, "can_read")
            query = """
                SELECT m.id, t.sort_at,
                       CASE WHEN EXISTS (SELECT 1 FROM inbox_uid u
                         WHERE u.mailbox_id=m.mailbox_id AND u.message_id=m.id AND u.folder='INBOX')
                       THEN 'inbox' ELSE 'sent' END
                FROM message m JOIN message_order_time t ON t.message_id=m.id
                WHERE m.mailbox_id=? AND EXISTS (
                    SELECT 1 FROM inbox_uid u WHERE u.mailbox_id=m.mailbox_id AND u.message_id=m.id
                       AND u.folder IN ('INBOX','Sent')) AND (? IS NULL OR m.id=?)
            """
            bind = (mailbox, only_id, only_id)
            if activation is not None:
                query += """ AND EXISTS (
                    SELECT 1 FROM inbox_uid u WHERE u.mailbox_id=m.mailbox_id AND u.message_id=m.id
                    AND u.folder='INBOX' AND u.epoch=? AND u.uid>?)"""
                bind += (activation.epoch, activation.floor)
            cursor = source.execute(query + " ORDER BY m.id", bind)
            for ident, when, direction in cursor:
                if state.execute("SELECT 1 FROM support_index_ack WHERE mailbox=? AND id=?",
                                 (mailbox, ident)).fetchone():
                    continue
                encrypted = source.execute("SELECT raw FROM message WHERE mailbox_id=? AND id=?", (mailbox, ident)).fetchone()[0]
                raw = store.open(encrypted, "message", mailbox, ident)
                try:
                    headers = BytesHeaderParser(policy=policy.default).parsebytes(raw)
                    subject = " ".join(str(headers.get("Subject", "")).split())[:240]
                    subject = subject.encode("utf-8", errors="replace").decode("utf-8")
                except (ValueError, IndexError, UnicodeError, errors.MessageError):
                    subject = ""
                rows.append({"id": ident, "received_at": max(0, min(int(when), 253402300799)), "direction": direction, "subject": subject})
                if len(rows) == 50:
                    break
        if not rows:
            return 0
        ids = [row["id"] for row in rows]
        if send(rows) != ids:
            raise RuntimeError("incomplete ERP acknowledgement")
        state.executemany("INSERT INTO support_index_ack VALUES (?,?)", [(mailbox, ident) for ident in ids])
        return len(rows)
