"""Explicit bounded authentication task candidate; never performs provider I/O in HTTP.

Job state is durable; one task per mailbox. Credential rotation invalidates results.
Caller owns the single-worker lifecycle. No automatic retries or enabled mailbox.
"""
import json,time,uuid
from connection_probe import check_auth
from activation_settings import validate_scope

class AuthJob:
    def __init__(self,store,actor,approved_address,clock=time.time):
        self.store=store
        self.actor,self.approved=validate_scope(actor,approved_address)
        self.clock=clock
        with store.tx() as c:
            c.execute("""CREATE TABLE IF NOT EXISTS auth_job (
                mailbox_id TEXT PRIMARY KEY REFERENCES mailbox(id), id TEXT NOT NULL UNIQUE,
                actor TEXT NOT NULL, revision TEXT NOT NULL,
                state TEXT NOT NULL CHECK(state IN ('queued','running','passed','failed','interrupted')),
                requested INTEGER NOT NULL, imap INTEGER NOT NULL DEFAULT 0, smtp INTEGER NOT NULL DEFAULT 0)""")

    def _scope(self,c,mailbox):
        if c.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():
            raise PermissionError("quarantined store")
        self.store.require(c,self.actor,mailbox,"can_manage")
        row=c.execute("SELECT kind,config,enabled FROM mailbox WHERE id=?",(mailbox,)).fetchone()
        if not row or row[0]!="personal" or not row[1] or row[2]:
            raise PermissionError("disabled personal pilot required")
        if c.execute("SELECT sync_days FROM mailbox_settings WHERE mailbox_id=?",(mailbox,)).fetchone()!=(30,):
            raise PermissionError("pilot scope must be 30 days")
        cfg=json.loads(self.store.open(row[1],"config",mailbox))
        if cfg["address"].casefold()!=self.approved:raise PermissionError("wrong pilot address")
        return cfg,self.store.fingerprint(row[1],"auth_revision",mailbox)

    def request(self,mailbox):
        now=int(self.clock())
        with self.store.tx() as c:
            _,rev=self._scope(c,mailbox)
            old=c.execute("SELECT id,state,requested,revision FROM auth_job WHERE mailbox_id=?",(mailbox,)).fetchone()
            if old and old[1]=="running":
                raise ValueError("authentication already running")
            if old and old[1]=="queued" and old[3]==rev:return old[0]
            if old and now-old[2]<60:raise ValueError("authentication rate limit")
            job=uuid.uuid4().hex
            c.execute("INSERT OR REPLACE INTO auth_job VALUES (?,?,?,?,?,?,0,0)",(mailbox,job,self.actor,rev,"queued",now))
            self.store.audit(c,self.actor,mailbox,"auth_queued",job)
            return job

    def status(self,mailbox,job):
        with self.store.tx() as c:
            _,rev=self._scope(c,mailbox)
            row=c.execute("SELECT state,revision,imap,smtp FROM auth_job WHERE mailbox_id=? AND id=? AND actor=?",(mailbox,job,self.actor)).fetchone()
            if not row:raise KeyError("authentication job missing")
            if row[1]!=rev:return {"state":"interrupted","imap":False,"smtp":False}
            return {"state":row[0],"imap":bool(row[2]),"smtp":bool(row[3])}

    def latest(self,mailbox):
        with self.store.tx() as c:
            _,rev=self._scope(c,mailbox)
            row=c.execute("SELECT state,revision,imap,smtp FROM auth_job WHERE mailbox_id=? AND actor=?",(mailbox,self.actor)).fetchone()
            if not row:return {"state":"not_tested","imap":False,"smtp":False}
            if row[1]!=rev:return {"state":"interrupted","imap":False,"smtp":False}
            return {"state":row[0],"imap":bool(row[2]),"smtp":bool(row[3])}

    def run(self,mailbox,job,*,imap_factory=None,smtp_factory=None,allow_network=False,guard=None):
        if not allow_network and (imap_factory is None or smtp_factory is None):
            raise PermissionError("live authentication disabled")
        if allow_network and guard is None:
            raise PermissionError("live authentication approval required")
        guard=guard or (lambda:None)
        guard()
        with self.store.tx() as c:
            cfg,rev=self._scope(c,mailbox)
            row=c.execute("SELECT state,revision,requested FROM auth_job WHERE mailbox_id=? AND id=? AND actor=?",(mailbox,job,self.actor)).fetchone()
            if not row or row[0]!="queued":return None
            if row[1]!=rev or not 0<=int(self.clock())-row[2]<=300:
                c.execute("UPDATE auth_job SET state='interrupted' WHERE id=?",(job,))
                return None
            c.execute("UPDATE auth_job SET state='running' WHERE id=?",(job,))
        def current_guard():
            guard()
            with self.store.tx() as c:
                _,current=self._scope(c,mailbox)
                row=c.execute("SELECT state,revision FROM auth_job WHERE id=? AND actor=?",(job,self.actor)).fetchone()
                if current!=rev or row!=("running",rev):
                    raise PermissionError("authentication approval changed")
        try:
            current_guard()
            result=check_auth(cfg,imap_factory,smtp_factory,allow_network,guard=current_guard)
            current_guard()
            state="passed" if result["ok"] else "failed"
            imap=int(result["imap"]=="authenticated");smtp=int(result["smtp"]=="authenticated")
        except Exception:
            state,imap,smtp="interrupted",0,0
        with self.store.tx() as c:
            try:_,current=self._scope(c,mailbox)
            except (ValueError,KeyError,PermissionError):current=None
            if current!=rev:state,imap,smtp="interrupted",0,0
            c.execute("UPDATE auth_job SET state=?,imap=?,smtp=? WHERE id=? AND state='running'",(state,imap,smtp,job))
            self.store.audit(c,self.actor,mailbox,"auth_"+state,job)
        return state

    def next_queued(self):
        with self.store.tx() as c:
            row=c.execute("SELECT mailbox_id,id FROM auth_job WHERE actor=? AND state='queued' ORDER BY requested,id LIMIT 1",(self.actor,)).fetchone()
            return row

    def recover_after_exclusive_stop(self):
        with self.store.tx() as c:
            return c.execute("UPDATE auth_job SET state='interrupted' WHERE actor=? AND state IN ('queued','running')",(self.actor,)).rowcount
