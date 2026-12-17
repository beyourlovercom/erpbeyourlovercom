"""Single-owner workspace lifetime, after the existing SCM singleton and private ACL gates."""
import json
import re
import threading
from pilot_worker import PilotWorker
from service_api import Service
from workspace_sync import WorkspaceSync


class WorkspaceRuntime(Service):
    def __init__(self, store, key, config, guard, *, live=False, imap=None, smtp=None, observe_seen=False):
        self.guard = guard
        guard()
        self.worker = w = PilotWorker(store, config['actor'], config['mailbox'], config['approved_address'],
                                      guard=guard, allow_network=live, imap_factory=imap, smtp_factory=smtp, observe_seen=observe_seen)
        self.stop_event = threading.Event()
        self.thread = threading.Thread(target=self.loop, name='workspace')
        super().__init__(store, key, sync_jobs=WorkspaceSync(w))

    def activate(self):
        self.guard()
        w = self.worker
        with self.store.tx() as c:
            if c.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():
                raise PermissionError('restore quarantine')
            for right in ('can_manage','can_read','can_send'):
                self.store.require(c,w.actor,w.mailbox,right)
            row = c.execute("""SELECT m.config,a.revision FROM mailbox m
                JOIN mailbox_settings s ON s.mailbox_id=m.id JOIN auth_job a ON a.mailbox_id=m.id
                WHERE m.id=? AND m.kind='personal' AND s.sync_days=30 AND a.actor=?
                AND a.state='passed' AND a.imap=1 AND a.smtp=1""",(w.mailbox,w.actor)).fetchone()
            if not row or self.store.fingerprint(row[0],'auth_revision',w.mailbox)!=row[1]:
                raise PermissionError('current dual authentication required')
            if json.loads(self.store.open(row[0],'config',w.mailbox))['address'].casefold()!=w.approved:
                raise PermissionError('different address')
            if c.execute("SELECT 1 FROM outbox WHERE mailbox_id=? AND state='queued'",(w.mailbox,)).fetchone():
                raise PermissionError('review existing queued mail before activation')
            c.execute("UPDATE outbox SET state='uncertain' WHERE mailbox_id=? AND state='sending'",(w.mailbox,))
            c.execute("UPDATE mailbox SET enabled=1 WHERE id=?",(w.mailbox,))
            self.store.audit(c,w.actor,w.mailbox,'workspace_start',w.mailbox)
        self.sync_jobs.recover_after_exclusive_stop()

    def start(self):
        self.activate()
        self.thread.start()

    def stop(self):
        self.stop_event.set()
        if self.thread.is_alive():
            self.thread.join()
        w = self.worker
        with self.store.tx() as c:
            c.execute("UPDATE mailbox SET enabled=0 WHERE id=?",(w.mailbox,))
            self.store.audit(c,w.actor,w.mailbox,'workspace_stop',w.mailbox)

    def healthy(self):
        return self.thread.is_alive()

    def loop(self):
        while not self.stop_event.wait(1):
            self.guard()
            self.worker.send_page()
            for folder in ('inbox','sent'):
                if self.stop_event.is_set():
                    return
                self.sync_jobs.step(folder)

    def verify(self, method, path, headers, body):
        self.guard()
        actor = super().verify(method,path,headers,body)
        if method=='GET' and path=='/v1/health' and actor in (self.worker.actor,'erp-health-uat'):
            return actor
        if actor!=self.worker.actor:
            raise PermissionError()
        if method=='GET' and path=='/v1/settings':
            return actor
        if not re.fullmatch('/v1/mailboxes/'+self.worker.mailbox+r'/(?:folders|sync|tags|outbox|messages)(?:/.*)?',path):
            raise PermissionError()
        self.worker.check('can_read')
        return actor

    def request(self, method, path, headers, body):
        status,data=super().request(method,path,headers,body)
        if status==200 and path=='/v1/settings':
            data={'admin':False,'shared':[],'mailboxes':[m for m in data['mailboxes'] if m['id']==self.worker.mailbox]}
        return status,data
