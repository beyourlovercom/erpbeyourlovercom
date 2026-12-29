"""Synthetic verification of signed generic outbox operation-key readback."""
import json
import os
from pathlib import Path
import tempfile
import threading
import unittest
from http.client import HTTPConnection
from unittest.mock import patch

from mail_store import Store, canonical
from protocols import send_one
from service_api import Service, make_server, signature
from test_protocols import FakeSMTP


class GenericOperationReceiptTest(unittest.TestCase):
    KEY = "f" * 64
    MAILBOX = "a" * 32
    ACTOR = "erp-1"
    NOW = 1800000000

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.key = os.urandom(32)
        self.api_key = os.urandom(32)
        self.root = Path(self.tmp.name) / "store"
        self.store = Store(self.root, self.key)
        self.store.grant("admin", self.MAILBOX, self.ACTOR, True, True, True)
        self.store.configure("admin", self.MAILBOX, "mailbox@example.test",
                             "not-a-real-password", "personal", True, admin=True)
        self.service = Service(self.store, self.api_key, clock=lambda: self.NOW)
        self.outbox = "/v1/mailboxes/" + self.MAILBOX + "/outbox"
        self.capability = self.outbox + "/operations"
        self.operation = self.capability + "/" + self.KEY
        self.data = {"idempotency_key": self.KEY,
                     "message": {"to": ["recipient@example.test"], "subject": "fixture",
                                 "body": "synthetic payload"}}

    def tearDown(self):
        self.tmp.cleanup()

    def signed(self, method, path, actor=None, data=None):
        actor = actor or self.ACTOR
        raw = canonical(data) if data is not None else b""
        stamp, nonce = str(self.NOW), os.urandom(16).hex()
        return {"X-BYL-Actor": actor, "X-BYL-Timestamp": stamp, "X-BYL-Nonce": nonce,
                "X-BYL-Signature": signature(self.api_key, method, path, actor, stamp, nonce, raw)}, raw

    def call(self, method, path, actor=None, data=None):
        h, b = self.signed(method, path, actor, data)
        return self.service.request(method, path, h, b)

    def submit(self):
        status, response = self.call("POST", self.outbox, data=self.data)
        self.assertEqual(202, status)
        self.assertEqual({"id", "status"}, set(response))
        return response["id"]

    def test_lost_post_response_readback_and_no_second_send(self):
        # Simulated lost HTTP POST response; client already has exact durable key.
        self.assertEqual((200, {"operation_receipt": True, "version": 1, "items": []}), self.call("GET", self.capability))
        job = self.submit()
        self.assertEqual((200, {"id": job, "state": "queued", "accepted_at": None}),
                         self.call("GET", self.operation))
        self.assertEqual(job, self.submit())  # Existing provider dedup remains intact.
        fake = FakeSMTP("ok")
        with patch("mail_store.time.time", return_value=self.NOW):
            self.assertEqual("accepted", send_one(self.store, job, factory=fake))
        self.assertEqual(1, fake.data_calls)
        self.assertEqual((200, {"id": job, "state": "accepted", "accepted_at": self.NOW}),
                         self.call("GET", self.operation))
        self.assertEqual({"operation_receipt": True, "version": 1, "items": [{"id": job, "state": "accepted", "accepted_at": self.NOW}]}, self.call("GET", self.capability)[1])
        # Exact legacy route remains backward-compatible.
        self.assertEqual((200, {"id": job, "status": "accepted"}),
                         self.call("GET", self.outbox + "/" + job))
        self.assertIsNone(send_one(self.store, job, factory=fake))
        self.assertEqual(1, fake.data_calls)
        # More than a page of unrelated operations don't hide the exact receipt.
        for i in range(30):
            self.store.enqueue(self.ACTOR, self.MAILBOX, "%064x" % i, b"synthetic")
        self.assertNotIn(job, [row["id"] for row in self.call("GET", self.outbox)[1]["items"]])
        self.assertEqual(job, self.call("GET", self.operation)[1]["id"])
        recent = self.call("GET", self.capability)[1]["items"]
        self.assertEqual(20, len(recent))
        self.assertNotIn(job, [row["id"] for row in recent])
        self.assertTrue(all(set(row) == {"id", "state", "accepted_at"} for row in recent))
        with self.store.tx() as c:
            self.assertEqual(1, c.execute("SELECT COUNT(*) FROM outbox WHERE idem=?", (self.KEY,)).fetchone()[0])
            self.assertEqual(1, c.execute(
                "SELECT COUNT(*) FROM audit_event WHERE action='accepted' AND object_id=?", (job,)
            ).fetchone()[0])

    def test_read_only_and_cross_actor_mailbox_and_revocation(self):
        job = self.submit()
        self.store.grant("admin", self.MAILBOX, "erp-2", True, True, True)
        # Other authorized actor cannot enumerate the first actor's operation.
        self.assertEqual((404, {"error": "not_found"}), self.call("GET", self.operation, "erp-2"))
        self.assertEqual([], self.call("GET", self.capability, "erp-2")[1]["items"])
        self.assertEqual((403, {"error": "access_denied"}), self.call("GET", self.operation, "erp-3"))
        self.assertEqual(403, self.call("GET", self.capability, "erp-3")[0])
        other = "b" * 32
        self.store.grant("admin", other, self.ACTOR, True, True, True)
        self.assertEqual(404, self.call("GET", self.operation.replace(self.MAILBOX, other))[0])
        with self.store.tx() as c:
            before = c.execute("SELECT COUNT(*) FROM outbox").fetchone()
            events = c.execute("SELECT COUNT(*) FROM audit_event").fetchone()
        for _ in range(3):
            self.assertEqual(job, self.call("GET", self.operation)[1]["id"])
        with self.store.tx() as c:
            self.assertEqual(before, c.execute("SELECT COUNT(*) FROM outbox").fetchone())
            self.assertEqual(events, c.execute("SELECT COUNT(*) FROM audit_event").fetchone())
        self.store.grant("admin", self.MAILBOX, self.ACTOR, True, False, True)
        self.assertEqual(403, self.call("GET", self.operation)[0])
        self.assertEqual(403, self.call("GET", self.capability)[0])
        # Existing legacy job status remains readable: this doesn't widen access.
        self.assertEqual(200, self.call("GET", self.outbox + "/" + job)[0])
        self.store.grant("admin", self.MAILBOX, self.ACTOR, False, True, True)
        self.assertEqual(403, self.call("GET", self.operation)[0])

    def test_terminal_without_exact_timestamp_and_additive_index_upgrade(self):
        job = self.submit()
        self.assertTrue(self.store.claim(job))
        with patch("mail_store.time.time", return_value=self.NOW):
            self.store.finish(job, "accepted")
        # Existing v2 store upgraded without dropping or rewriting job states.
        with self.store.tx() as c:
            c.execute("DROP INDEX audit_outbox_receipt_idx")
        self.store = Store(self.root, self.key)
        self.service = Service(self.store, self.api_key, clock=lambda: self.NOW)
        with self.store.tx() as c:
            self.assertIsNotNone(c.execute("SELECT 1 FROM sqlite_master WHERE name='audit_outbox_receipt_idx'").fetchone())
        self.assertEqual(self.NOW, self.call("GET", self.operation)[1]["accepted_at"])
        # Duplicate or invalid/missing audit evidence must never become a timestamp.
        with self.store.tx() as c:
            c.execute("INSERT INTO audit_event(actor,mailbox_id,action,object_id,at) VALUES(?,?,?,?,?)",
                      (self.ACTOR, self.MAILBOX, "accepted", job, self.NOW))
        self.assertEqual((200, {"id": job, "state": "accepted", "accepted_at": None}),
                         self.call("GET", self.operation))
        with self.store.tx() as c:
            c.execute("DELETE FROM audit_event WHERE action='accepted' AND object_id=?", (job,))
        self.assertEqual(None, self.call("GET", self.operation)[1]["accepted_at"])
        with self.store.tx() as c:
            c.execute("INSERT INTO audit_event(actor,mailbox_id,action,object_id,at) VALUES(?,?,?,?,?)",
                      (self.ACTOR, self.MAILBOX, "accepted", job, -1))
        self.assertEqual(None, self.call("GET", self.operation)[1]["accepted_at"])

    def test_uncertain_failed_no_acceptance_date(self):
        job = self.submit()
        fake = FakeSMTP("timeout")
        self.assertEqual("uncertain", send_one(self.store, job, factory=fake))
        self.assertEqual((200, {"id": job, "state": "uncertain", "accepted_at": None}),
                         self.call("GET", self.operation))
        self.assertIsNone(send_one(self.store, job, factory=fake))
        self.assertEqual(1, fake.data_calls)
        key = "e" * 64
        self.data["idempotency_key"] = key
        other = self.submit()
        self.assertEqual("failed", send_one(self.store, other, factory=FakeSMTP("data_rejected")))
        self.assertEqual((200, {"id": other, "state": "failed", "accepted_at": None}),
                         self.call("GET", self.operation.replace(self.KEY, key)))

    def test_http_boundary_authentication_and_schema(self):
        job = self.submit()
        server = make_server(self.service)
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            connection = HTTPConnection("127.0.0.1", server.server_port, timeout=5)
            headers, body = self.signed("GET", self.operation)
            connection.request("GET", self.operation, headers=headers, body=body)
            response = connection.getresponse()
            self.assertEqual(200, response.status)
            self.assertEqual("no-store", response.getheader("Cache-Control"))
            self.assertEqual({"id": job, "state": "queued", "accepted_at": None}, json.loads(response.read()))
            connection.close()
            self.assertEqual(401, self.service.request("GET", self.operation, headers, body)[0])
        finally:
            server.shutdown()
            server.server_close()
            thread.join(timeout=5)
        self.assertEqual(404, self.call("GET", self.operation.replace(self.KEY, "0"*64))[0])
        self.assertEqual(400, self.call("GET", self.operation.replace(self.KEY, "invalid"))[0])
        self.assertEqual(400, self.call("GET", self.operation, data={})[0])
        self.assertEqual(404, self.call("POST", self.operation, data={})[0])
        self.assertEqual(404, self.call("POST", self.capability, data={})[0])


if __name__ == "__main__":
    unittest.main()
