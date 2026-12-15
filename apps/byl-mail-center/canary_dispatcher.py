"""One owner-approved self-test, under the existing exclusive service lifetime.
The normal auth queue still works. Never auto-resend; receipt polling is bounded.
"""
import time
from auth_dispatcher import AuthDispatcher

class CanaryDispatcher(AuthDispatcher):
    def __init__(self,jobs,canary,guard,*,allow_network=False,imap_factory=None,smtp_factory=None,clock=time.time):
        super().__init__(jobs,guard,allow_network=allow_network,imap_factory=imap_factory,smtp_factory=smtp_factory)
        if canary.jobs is not jobs:raise ValueError("canary scope mismatch")
        self.canary,self.clock=canary,clock
        self.next_receipt_at=0
        self.imap,self.smtp,self.live=imap_factory,smtp_factory,allow_network

    def start(self):
        self.guard()
        self.canary.recover_after_exclusive_stop()
        super().start()

    def candidate(self):
        # Only the existing exact approved personal mailbox and its grants.
        with self.jobs.store.tx() as c:
            rows=c.execute("""SELECT a.mailbox_id FROM auth_job a JOIN mailbox_grant g
                ON a.mailbox_id=g.mailbox_id AND a.actor=g.actor
                WHERE a.actor=? AND a.state='passed' AND a.imap=1 AND a.smtp=1
                AND g.can_read=1 AND g.can_send=1 AND g.can_manage=1""",(self.jobs.actor,)).fetchall()
            valid=[]
            for (mailbox,) in rows:
                try:
                    _,rev=self.canary.snapshot(c,mailbox)
                except (PermissionError,KeyError,ValueError):continue
                proof=c.execute("SELECT revision FROM auth_job WHERE mailbox_id=?",(mailbox,)).fetchone()
                if proof==(rev,):valid.append(mailbox)
            return valid[0] if len(valid)==1 else None

    def step(self):
        self.checked()
        mailbox=self.candidate()
        if mailbox is None:return
        with self.jobs.store.tx() as c:
            row=c.execute("SELECT id,state,receipt,requested FROM self_canary_job WHERE mailbox_id=? AND actor=?",(mailbox,self.jobs.actor)).fetchone()
        if row is None:
            try:job=self.canary.request(mailbox)
            except PermissionError:return # stale auth is not refreshed automatically
            row=(job,"queued","not_checked",int(self.clock()))
        job,state,receipt,requested=row
        if state=="queued":
            state=self.canary.send(mailbox,job,factory=self.smtp,allow_network=self.live,guard=self.checked)
        if state not in ("accepted","uncertain") or receipt=="verified":return
        now=self.clock()
        if not 0<=now-requested<=600 or now<self.next_receipt_at:return
        self.next_receipt_at=now+10
        try:self.canary.receipt(mailbox,job,factory=self.imap,allow_network=self.live,guard=self.checked)
        except (PermissionError,KeyError,ValueError,OSError,RuntimeError):
            # Bounded repeat of a read only; never retry the SMTP transaction.
            with self.jobs.store.tx() as c:self.jobs.store.audit(c,self.jobs.actor,mailbox,"canary_receipt_unconfirmed",job)

    def loop(self):
        try:
            while not self.stopping.is_set():
                self.checked()
                pending=self.jobs.next_queued()
                if pending:self.jobs.run(*pending,guard=self.checked,**self.options)
                self.step()
                self.stopping.wait(.5)
        except Exception:
            if not self.stopping.is_set():self.failed.set()
