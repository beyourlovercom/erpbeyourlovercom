import contextlib
from datetime import date
from pathlib import Path
import tempfile
import time
import unittest
from uuid import uuid4

from five_source_topology import SOURCES, stage_offline, topology
from mail_store import Store
from service_api import signature
from test_protocols import FakeIMAP, mail


class FiveSourceTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.base = Path(tmp.name).resolve()
        self.sign = b's' * 32
        self.keys, self.manifest, self.stores = {}, {}, {}
        self.owners = set()
        for i, source in enumerate(SOURCES, 1):
            key = self.keys[source] = bytes([i]) * 32
            st = self.stores[source] = Store(self.base / source, key)
            actor = f"erp-{i}"
            mid = st.provision(actor, source + "@beyourlover.com", "fixture-password", "personal", 30)
            with st.tx() as c:
                c.execute("UPDATE mailbox SET enabled=1 WHERE id=?", (mid,))
            self.manifest[source] = {"actor": actor, "mailbox": mid}
        self.imap = FakeIMAP({10: mail(), 11: mail()})

    @contextlib.contextmanager
    def take(self, root):
        if root in self.owners:
            raise PermissionError("owner already held")
        self.owners.add(root)
        try:
            yield
        finally:
            self.owners.remove(root)

    def stage(self, enabled=True):
        return stage_offline(self.base, self.manifest, enabled=enabled, guard=lambda _: None,
                             acquire_owner=self.take, store_keys=self.keys, signing_key=self.sign,
                             fixtures={"support": self.imap})

    def request(self, svc, source, action, method="GET", actor=None):
        target = self.manifest[source]
        actor = actor or target["actor"]
        path = "/v1/mailboxes/" + target["mailbox"] + "/" + action
        body = b"{}" if method == "POST" else b""
        ts, nonce = str(int(time.time())), uuid4().hex
        hdr = {"X-BYL-Actor": actor, "X-BYL-Timestamp": ts, "X-BYL-Nonce": nonce,
               "X-BYL-Signature": signature(self.sign, method, path, actor, ts, nonce, body)}
        return svc.request(method, path, hdr, body)

    def test_config_off_alias_and_duplicate_fail_closed(self):
        with self.assertRaises(PermissionError), self.stage(False):
            pass
        with self.assertRaises(ValueError):
            topology(dict(self.manifest, vita=self.manifest["support"]))
        with self.assertRaises(ValueError):
            topology(dict(self.manifest, hiko=self.manifest["support"]))
        self.assertEqual(set(x.name for x in self.base.iterdir()), set(SOURCES))

    def test_single_owner_support_dedup_restart_and_source_scope(self):
        support = self.manifest["support"]["mailbox"]
        with self.stage() as app:
            with self.assertRaises(PermissionError), self.stage():
                pass
            self.assertEqual(self.request(app, "support", "sync/inbox", actor="erp-1")[0], 401)
            self.assertEqual(self.request(app, "support", "outbox", "POST")[0], 405)
            self.assertEqual(self.request(app, "support", "sync/inbox", "POST")[0], 202)
            self.assertEqual(self.request(app, "support", "sync/inbox", "POST")[0], 202)
            self.assertEqual(app.poll_fixture(support, "inbox", today=date(2026, 12, 17))["state"], "idle")
            self.assertEqual(self.request(app, "support", "sync/inbox")[1]["message_count"], 1)
            self.assertIsNone(self.request(app, "andy", "sync/inbox")[1]["last_uid"])
            with self.stores["support"].tx() as c:
                c.execute("UPDATE workspace_sync SET state='running' WHERE mailbox_id=?", (support,))
        self.assertFalse(self.owners)
        self.assertEqual(self.request(app, "support", "sync/inbox")[0], 401)
        with self.stage() as app:
            status = self.request(app, "support", "sync/inbox")[1]
            self.assertEqual((status["state"], status["last_uid"], status["message_count"]), ("interrupted", 11, 1))
            self.assertEqual(self.request(app, "support", "sync/inbox", "POST")[0], 202)
            self.assertEqual(app.poll_fixture(support, "inbox")["state"], "idle")
            self.assertEqual(self.request(app, "support", "sync/inbox")[1]["message_count"], 1)
