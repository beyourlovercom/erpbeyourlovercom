"""Bounded single-mailbox worker candidate. No automatic live startup.

Caller must provide exclusive worker ownership (including during recovery).
Network remains off by default. This is not a Windows scheduler or HTTP daemon.
"""
import json,re
from datetime import date,timedelta
from protocols import address,send_one,sync_folder

ID=re.compile(r"[a-f0-9]{32}")
ACTOR=re.compile(r"erp-[1-9][0-9]{0,18}")

class PilotWorker:
    def __init__(self,store,actor,mailbox,approved_address,*,imap_factory=None,smtp_factory=None,allow_network=False,guard=None,observe_seen=False):
        self.observe_seen=observe_seen
        if not ACTOR.fullmatch(actor) or not ID.fullmatch(mailbox):
            raise ValueError("explicit pilot mailbox and actor required")
        self.store,self.actor,self.mailbox=store,actor,mailbox
        self.approved=address(approved_address).casefold()
        self.imap,self.smtp,self.live=imap_factory,smtp_factory,allow_network
        self.guard=guard or (lambda:None)
        if allow_network and guard is None:
            raise PermissionError("live worker requires a runtime approval guard")

    def check(self,operation):
        self.guard()
        with self.store.tx() as c:
            if c.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():
                raise PermissionError("restored store quarantined")
            row=c.execute("SELECT kind,config,enabled FROM mailbox WHERE id=?",(self.mailbox,)).fetchone()
            if not row or row[0]!="personal" or not row[1] or row[2]!=1:
                raise PermissionError("enabled personal pilot required")
            self.store.require(c,self.actor,self.mailbox,operation)
            cred=json.loads(self.store.open(row[1],"config",self.mailbox))
            if cred["address"].casefold()!=self.approved:
                raise PermissionError("mailbox outside pilot")
            scope=c.execute("SELECT sync_days FROM mailbox_settings WHERE mailbox_id=?",(self.mailbox,)).fetchone()
            if scope!=(30,):raise PermissionError("pilot scope must be 30 days")
            # Refuse other actors' queued jobs rather than send on their behalf.
            if c.execute("SELECT 1 FROM outbox WHERE mailbox_id=? AND state='queued' AND actor<>?",(self.mailbox,self.actor)).fetchone():
                raise PermissionError("unexpected queued actor")
            return self.store.fingerprint(row[1],"workspace_revision",self.mailbox)

    def operation_guard(self,operation):
        revision=self.check(operation)
        def checked():
            if self.check(operation)!=revision:
                raise PermissionError("mailbox configuration changed")
        return checked

    def send_page(self,limit=1):
        if type(limit) is not int or not 1<=limit<=5:raise ValueError("bounded send limit")
        if self.smtp is None and not self.live:raise PermissionError("live SMTP disabled")
        checked=self.operation_guard("can_send")
        with self.store.tx() as c:
            jobs=[r[0] for r in c.execute("SELECT id FROM outbox WHERE mailbox_id=? AND actor=? AND state='queued' ORDER BY rowid LIMIT ?",(self.mailbox,self.actor,limit))]
        outcomes=[]
        for job in jobs:
            checked()
            outcome=send_one(self.store,job,factory=self.smtp,allow_network=self.live,guard=checked)
            if outcome is not None:outcomes.append(outcome)
            # Do not continue after an uncertain submission or provider failure.
            if outcome in ("failed","uncertain"):break
        return outcomes

    def sync_page(self,folder="INBOX",limit=10,*,today=None):
        if folder not in ("INBOX","Sent") or type(limit) is not int or not 1<=limit<=25:
            raise ValueError("bounded folder/page required")
        if self.imap is None and not self.live:raise PermissionError("live IMAP disabled")
        checked=self.operation_guard("can_read")
        with self.store.tx() as c:
            old=c.execute("SELECT since_date FROM folder_cursor WHERE mailbox_id=? AND folder=?",(self.mailbox,folder)).fetchone()
        floor=None if old else (today or date.today())-timedelta(days=30)
        return sync_folder(self.store,self.mailbox,folder=folder,since=floor,limit=limit,factory=self.imap,allow_network=self.live,guard=checked,observe_seen=self.observe_seen)
