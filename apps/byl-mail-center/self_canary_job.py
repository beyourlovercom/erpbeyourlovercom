"""One explicitly requested self-test per scoped disabled mailbox.

Not registered with HTTP or a production dispatcher. Caller must hold the
exclusive service/worker lifecycle before recovery. No provider traffic by
default. No ordinary mailbox enabling, broad history import, or SMTP retry.
"""
import time,uuid
from protocols import prepare,smtp_send
from canary_receipt import verify_self_receipt

class SelfCanaryJob:
    def __init__(self,jobs,clock=time.time):
        self.jobs,self.store,self.actor,self.address=jobs,jobs.store,jobs.actor,jobs.approved
        self.clock=clock
        with self.store.tx() as c:
            c.execute("""CREATE TABLE IF NOT EXISTS self_canary_job (
                mailbox_id TEXT PRIMARY KEY REFERENCES mailbox(id), id TEXT NOT NULL UNIQUE,
                actor TEXT NOT NULL, revision TEXT NOT NULL, marker TEXT NOT NULL,
                requested INTEGER NOT NULL,
                state TEXT NOT NULL CHECK(state IN ('queued','sending','accepted','failed','uncertain','interrupted')),
                receipt TEXT NOT NULL DEFAULT 'not_checked'
                  CHECK(receipt IN ('not_checked','pending','ambiguous','verified')))""")

    def snapshot(self,c,mailbox,require_fresh_auth=False):
        cfg,revision=self.jobs._scope(c,mailbox)
        self.store.require(c,self.actor,mailbox,"can_send")
        self.store.require(c,self.actor,mailbox,"can_read")
        if require_fresh_auth:
            row=c.execute("SELECT revision,state,imap,smtp,requested FROM auth_job WHERE mailbox_id=? AND actor=?",(mailbox,self.actor)).fetchone()
            if not row or row[:4]!=(revision,"passed",1,1) or not 0<=int(self.clock())-row[4]<=600:
                raise PermissionError("recent matching authentication required")
        return cfg,revision

    def request(self,mailbox):
        with self.store.tx() as c:
            _,revision=self.snapshot(c,mailbox,True)
            old=c.execute("SELECT id,actor FROM self_canary_job WHERE mailbox_id=?",(mailbox,)).fetchone()
            if old:
                if old[1]!=self.actor:raise PermissionError("different canary actor")
                return old[0]
            job=uuid.uuid4().hex;marker="BYL-MC-CANARY-"+uuid.uuid4().hex.upper()
            c.execute("INSERT INTO self_canary_job VALUES (?,?,?,?,?,?,?,?)",(mailbox,job,self.actor,revision,marker,int(self.clock()),"queued","not_checked"))
            self.store.audit(c,self.actor,mailbox,"canary_queued",job)
            return job

    def status(self,mailbox,job):
        with self.store.tx() as c:
            _,revision=self.snapshot(c,mailbox)
            row=c.execute("SELECT state,receipt,revision FROM self_canary_job WHERE mailbox_id=? AND id=? AND actor=?",(mailbox,job,self.actor)).fetchone()
            if not row:raise KeyError("canary missing")
            return {"state":row[0],"receipt":row[1],"current_credentials":row[2]==revision}

    def network_guard(self,allow_network,factory,guard):
        if not allow_network and factory is None:raise PermissionError("live canary disabled")
        if allow_network and not callable(guard):raise PermissionError("live runtime approval required")
        return guard or (lambda:None)

    def send(self,mailbox,job,*,factory=None,allow_network=False,guard=None):
        guard=self.network_guard(allow_network,factory,guard)
        guard()
        with self.store.tx() as c:
            row=c.execute("SELECT revision,marker,requested,state FROM self_canary_job WHERE mailbox_id=? AND id=? AND actor=?",(mailbox,job,self.actor)).fetchone()
            if not row or row[3]!="queued":return None
            try:cfg,revision=self.snapshot(c,mailbox,True)
            except PermissionError:
                c.execute("UPDATE self_canary_job SET state='interrupted' WHERE id=?",(job,))
                return "interrupted"
            if row[0]!=revision or not 0<=int(self.clock())-row[2]<=300:
                c.execute("UPDATE self_canary_job SET state='interrupted' WHERE id=?",(job,))
                return "interrupted"
            marker=row[1]
            c.execute("UPDATE self_canary_job SET state='sending' WHERE id=?",(job,))
        def checked():
            guard()
            with self.store.tx() as c:
                _,current=self.snapshot(c,mailbox,True)
                if current!=revision or c.execute("SELECT state FROM self_canary_job WHERE id=?",(job,)).fetchone()!=("sending",):
                    raise PermissionError("canary approval changed")
        try:
            checked()
            payload=prepare({"to":[cfg["address"]],"subject":"BYL Mail Center connection self-test","body":marker})
            state=smtp_send(cfg,job,payload,factory,allow_network,guard=checked)
        except Exception:
            # Unknown interruption is terminal; never assume that DATA was not sent.
            state="uncertain"
        with self.store.tx() as c:
            c.execute("UPDATE self_canary_job SET state=? WHERE id=? AND state='sending'",(state,job))
            self.store.audit(c,self.actor,mailbox,"canary_"+state,job)
        return state

    def receipt(self,mailbox,job,*,factory=None,allow_network=False,guard=None):
        guard=self.network_guard(allow_network,factory,guard)
        guard()
        with self.store.tx() as c:
            cfg,revision=self.snapshot(c,mailbox)
            row=c.execute("SELECT state,revision,marker,receipt FROM self_canary_job WHERE mailbox_id=? AND id=? AND actor=?",(mailbox,job,self.actor)).fetchone()
            if not row or row[0] not in ("accepted","uncertain") or row[1]!=revision:
                raise PermissionError("no matching submitted canary")
            if row[3]=="verified":return {"status":"verified","verified":True}
            marker=row[2]
        def checked():
            guard()
            with self.store.tx() as c:
                _,current=self.snapshot(c,mailbox)
                if current!=revision:raise PermissionError("canary credentials changed")
        result=verify_self_receipt(cfg,self.address,job,marker,factory,allow_network,guard=checked)
        checked()
        with self.store.tx() as c:
            _,current=self.snapshot(c,mailbox)
            if current!=revision:raise PermissionError("canary credentials changed")
            c.execute("UPDATE self_canary_job SET receipt=? WHERE id=? AND receipt<>'verified'",(result["status"],job))
            self.store.audit(c,self.actor,mailbox,"canary_receipt_"+result["status"],job)
        return result

    def recover_after_exclusive_stop(self):
        with self.store.tx() as c:
            queued=c.execute("UPDATE self_canary_job SET state='interrupted' WHERE actor=? AND state='queued'",(self.actor,)).rowcount
            sending=c.execute("UPDATE self_canary_job SET state='uncertain' WHERE actor=? AND state='sending'",(self.actor,)).rowcount
            return queued,sending
