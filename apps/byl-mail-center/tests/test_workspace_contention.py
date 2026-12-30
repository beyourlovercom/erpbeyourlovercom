import sqlite3
from contextlib import closing
import tempfile
import threading
import time
import unittest
from pathlib import Path

from mail_store import Store
from workspace_runtime import WorkspaceRuntime
from workspace_sync import WorkspaceSync


class WorkspaceContentionTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.store = Store.__new__(Store)
        self.store.db = Path(self.tmp.name) / 'fixture.sqlite'
        with closing(sqlite3.connect(self.store.db)) as c:
            c.executescript("""
                CREATE TABLE fixture (v INTEGER);
                INSERT INTO fixture VALUES (1);
                CREATE TABLE mailbox_grant (actor TEXT, mailbox_id TEXT, can_send INTEGER);
                INSERT INTO mailbox_grant VALUES ('owner','box',1);
                CREATE TABLE outbox (id TEXT, actor TEXT, mailbox_id TEXT, state TEXT);
                INSERT INTO outbox VALUES ('mine','owner','box','sending');
                INSERT INTO outbox VALUES ('other_actor','other','box','sending');
                INSERT INTO outbox VALUES ('other_box','owner','other_box','sending');
                INSERT INTO outbox VALUES ('queued','owner','box','queued');
                CREATE TABLE audit_event (actor TEXT,mailbox_id TEXT,action TEXT,object_id TEXT,at INTEGER);
                CREATE TABLE workspace_sync (mailbox_id TEXT,folder TEXT,actor TEXT,state TEXT,error TEXT);
                INSERT INTO workspace_sync VALUES ('box','inbox','owner','running',NULL);
                INSERT INTO workspace_sync VALUES ('box','sent','other','running',NULL);
                CREATE TABLE workspace_sync_retry (mailbox_id TEXT,folder TEXT,attempt INTEGER,next_at INTEGER,PRIMARY KEY(mailbox_id,folder));
            """)
            c.commit()
        self.threads = []
        self.errors = []
        self.old_hook = threading.excepthook
        threading.excepthook = lambda args: self.errors.append(args.exc_value)

    def tearDown(self):
        for runtime in self.threads:
            runtime.stop_event.set()
            runtime.thread.join(7)
        threading.excepthook = self.old_hook
        self.tmp.cleanup()

    def runtime(self, worker, sync, guard=lambda: None):
        rt = WorkspaceRuntime.__new__(WorkspaceRuntime)
        rt.store, rt.worker, rt.sync_jobs = self.store, worker, sync
        rt.guard, rt.stop_event = guard, threading.Event()
        # Installed Windows overlay also has the existing Greta worker.
        rt.greta_send, rt.greta_send_halted = None, False
        rt.thread = threading.Thread(target=rt.loop)
        self.threads.append(rt)
        return rt

    @staticmethod
    def error(code):
        exc = sqlite3.OperationalError("synthetic database exception")
        exc.sqlite_errorcode = code
        return exc

    def test_read_snapshot_is_query_only_without_writer_reservation(self):
        with self.store.read_tx() as r:
            self.assertEqual(r.execute("PRAGMA query_only").fetchone()[0], 1)
            self.assertEqual(r.execute("SELECT v FROM fixture").fetchone()[0], 1)
            with self.assertRaises(sqlite3.OperationalError):
                r.execute("UPDATE fixture SET v=2")
            # A writer may acquire RESERVED immediately even while this
            # DELETE-journal read snapshot is held. No BEGIN IMMEDIATE reader.
            with closing(sqlite3.connect(self.store.db, timeout=0.1, isolation_level=None)) as w:
                w.execute("BEGIN IMMEDIATE")
                self.assertEqual(w.execute("SELECT v FROM fixture").fetchone()[0], 1)
                w.rollback()
        with self.store.tx() as w:
            w.execute("UPDATE fixture SET v=3")

    def test_actual_7_9_second_read_contention_keeps_worker_healthy_and_never_resends(self):
        store = self.store
        entered = threading.Event()
        resumed = threading.Event()

        class Worker:
            actor, mailbox = 'owner', 'box'
            attempts = 0
            def send_page(self):
                self.attempts += 1
                if self.attempts == 1:
                    # Represent an interrupted operation's durable commit;
                    # no SMTP or real data is used by this test.
                    entered.set()
                    with store.tx() as c:
                        c.execute("UPDATE fixture SET v=4")
                else:
                    resumed.set()

        class Sync:
            def step(self, folder): pass

        worker = Worker()
        runtime = self.runtime(worker, Sync())
        with store.read_tx() as r:
            r.execute("SELECT v FROM fixture").fetchone()
            runtime.thread.start()
            self.assertTrue(entered.wait(3))
            time.sleep(7.9)
            self.assertTrue(runtime.healthy())
        self.assertTrue(resumed.wait(9), "worker did not recover")
        self.assertTrue(runtime.healthy())
        self.assertEqual(self.errors, [])
        with store.read_tx() as c:
            states = dict(c.execute("SELECT id,state FROM outbox"))
            self.assertEqual(states, {'mine':'uncertain','other_actor':'sending',
                                     'other_box':'sending','queued':'queued'})
            self.assertEqual(c.execute("SELECT actor,mailbox_id,action,object_id FROM audit_event").fetchall(),
                             [('owner','box','uncertain_recovery','mine')])
            self.assertEqual(c.execute("SELECT v FROM fixture").fetchone()[0], 1)

    def test_sync_contention_recovers_only_own_interrupted_folder(self):
        resumed = threading.Event()
        class Worker:
            actor, mailbox = 'owner', 'box'
            def send_page(self): pass
            def check(self, operation):
                assert operation == 'can_read'
        worker = Worker()
        sync = WorkspaceSync.__new__(WorkspaceSync)
        sync.store, sync.actor, sync.mailbox = self.store, worker.actor, worker.mailbox
        sync.clock = lambda: 1000
        attempts = []
        def step(folder):
            attempts.append(folder)
            if len(attempts) == 1:
                raise self.error(sqlite3.SQLITE_BUSY | 0x100)
            resumed.set()
        sync.step = step
        runtime = self.runtime(worker, sync)
        runtime.thread.start()
        self.assertTrue(resumed.wait(6))
        self.assertTrue(runtime.healthy())
        with self.store.read_tx() as c:
            rows = c.execute("SELECT folder,actor,state,error FROM workspace_sync ORDER BY folder").fetchall()
            self.assertEqual(rows, [('inbox','owner','interrupted','worker_interrupted'),
                                    ('sent','other','running',None)])
            self.assertEqual(c.execute("SELECT * FROM workspace_sync_retry").fetchall(),
                             [('box','inbox',1,1030)])
        self.assertEqual(self.errors, [])

    def test_unknown_errors_and_guard_failure_remain_fail_closed(self):
        self.assertTrue(WorkspaceRuntime._is_database_contention(self.error(sqlite3.SQLITE_LOCKED | 0x100)))
        self.assertFalse(WorkspaceRuntime._is_database_contention(self.error(sqlite3.SQLITE_IOERR)))
        self.assertFalse(WorkspaceRuntime._is_database_contention(sqlite3.OperationalError("database is locked")))
        self.assertFalse(WorkspaceRuntime._is_database_contention(PermissionError()))
        class Worker:
            actor, mailbox = 'owner', 'box'
            def send_page(self): raise PermissionError("scope revoked")
        class Sync:
            def step(self, folder): raise AssertionError("must not reach")
        runtime = self.runtime(Worker(), Sync())
        runtime.thread.start()
        runtime.thread.join(4)
        self.assertFalse(runtime.healthy())
        self.assertEqual(len(self.errors), 1)
        self.assertIsInstance(self.errors[0], PermissionError)


if __name__ == '__main__':
    unittest.main()
