import os,tempfile,time,unittest,threading
from pathlib import Path
from mail_store import Store
from auth_job import AuthJob
from auth_dispatcher import AuthDispatcher
from test_first_mailbox_worker import AuthIMAP,AuthSMTP

class DispatcherTest(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.store=Store(Path(self.temp.name)/"store",os.urandom(32))
        self.actor="erp-4"
        self.address="fixture@example.test"
        self.mid=self.store.provision(self.actor,self.address,"fixture","personal",30)
        self.jobs=AuthJob(self.store,self.actor,self.address)
        self.i,self.s=AuthIMAP(),AuthSMTP()
    def tearDown(self):
        self.temp.cleanup()
    def worker(self,guard=lambda:None):
        return AuthDispatcher(self.jobs,guard,imap_factory=self.i,smtp_factory=self.s)
    def until(self,condition):
        end=time.monotonic()+5
        while not condition():
            if time.monotonic()>end:self.fail("dispatcher condition timeout")
            time.sleep(.025)
    def test_explicit_queue_and_recovery(self):
        j=self.jobs.request(self.mid)
        w=self.worker();w.start()
        try:
            self.assertEqual("interrupted",self.jobs.status(self.mid,j)["state"])
            self.assertEqual([],self.i.calls)
            with self.store.tx() as c:c.execute("UPDATE auth_job SET requested=requested-61")
            j=self.jobs.request(self.mid)
            self.until(lambda:self.jobs.status(self.mid,j)["state"]=="passed")
            self.assertTrue(w.healthy())
            self.assertEqual(["connect","login","logout"],self.i.calls)
            self.assertEqual(["connect","hello","login","close"],self.s.calls)
            self.assertFalse(self.store.settings(self.actor)["mailboxes"][0]["enabled"])
        finally:w.stop()
        self.assertFalse(w.healthy())
    def test_rotation_during_imap_blocks_smtp(self):
        original=self.i.login
        def login(*args):
            result=original(*args)
            self.store.update_disabled_settings(self.actor,self.mid,"new-fixture",30)
            return result
        self.i.login=login
        j=self.jobs.request(self.mid)
        self.assertEqual("interrupted",self.jobs.run(self.mid,j,imap_factory=self.i,smtp_factory=self.s))
        self.assertEqual([],self.s.calls)
        self.assertEqual("interrupted",self.jobs.status(self.mid,j)["state"])
    def test_guard_shutdown_prevents_login(self):
        allow=threading.Event();allow.set()
        def guard():
            if not allow.is_set():raise PermissionError("scope closed")
        original=self.i.login
        def login(*args):
            result=original(*args);allow.clear();return result
        self.i.login=login
        j=self.jobs.request(self.mid)
        self.assertEqual("interrupted",self.jobs.run(self.mid,j,imap_factory=self.i,smtp_factory=self.s,guard=guard))
        self.assertEqual([],self.s.calls)
    def test_failed_runtime_guard_does_not_start(self):
        def guard():raise PermissionError("closed")
        w=self.worker(guard)
        with self.assertRaises(PermissionError):w.start()
        self.assertFalse(w.healthy())
        self.assertEqual([],self.i.calls)
