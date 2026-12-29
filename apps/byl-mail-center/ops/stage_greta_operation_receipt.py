"""Add operation receipts to an isolated existing alias-provider overlay.
No service startup, config, credentials, database or deployment access.
"""
from pathlib import Path
import argparse, ast

def once(text, old, new):
    if text.count(old) != 1:
        raise ValueError("exact source anchor mismatch")
    return text.replace(old,new,1)

def compose(text):
    text=once(text,'from protocols import address, header, prepare, smtp_send, strict_fields\n',
              'from protocols import address, header, prepare, smtp_send, strict_fields\nimport re\n')
    text=once(text,'            scope = (self.mailbox,self.actor)\n',
'''            c.execute("""CREATE TABLE IF NOT EXISTS workspace_greta_operation_alias (
                mailbox TEXT NOT NULL REFERENCES mailbox(id), actor TEXT NOT NULL,
                idem TEXT NOT NULL, job TEXT NOT NULL REFERENCES workspace_greta_outbox(job),
                request_hash TEXT NOT NULL, PRIMARY KEY(mailbox,actor,idem))""")
            scope = (self.mailbox,self.actor)
''')
    text=once(text,'''            old=c.execute("""SELECT job,request_hash,status FROM workspace_greta_outbox
                     WHERE mailbox=? AND actor=? AND idem=?""",(self.mailbox,actor,idem)).fetchone()
''','''            old=self._operation_row(c,actor,idem)
''')
    text=once(text,'''            if recent:
                return {"id":recent[0],"status":recent[1]}
''','''            if recent:
                c.execute("""INSERT INTO workspace_greta_operation_alias
                    (mailbox,actor,idem,job,request_hash) VALUES (?,?,?,?,?)""",
                    (self.mailbox,actor,idem,recent[0],request_hash))
                return {"id":recent[0],"status":recent[1]}
''')
    text=once(text,'    def status(self, actor, job):\n',
'''    def _operation_row(self, c, actor, idem):
        scope=(self.mailbox,actor,idem)
        original=c.execute("""SELECT job,request_hash,status,accepted_at
             FROM workspace_greta_outbox WHERE mailbox=? AND actor=? AND idem=?""",scope).fetchone()
        alias=c.execute("""SELECT a.job,a.request_hash,o.job,o.request_hash,o.status,o.accepted_at
             FROM workspace_greta_operation_alias a
             LEFT JOIN workspace_greta_outbox o ON o.job=a.job AND o.actor=a.actor
                   AND o.mailbox=a.mailbox
             WHERE a.mailbox=? AND a.actor=? AND a.idem=?""",scope).fetchone()
        if alias is not None:
            if original is not None or alias[0]!=alias[2] or alias[1]!=alias[3]:
                raise ValueError("ambiguous or inconsistent operation")
            return (alias[2],alias[3],alias[4],alias[5])
        return original

    @staticmethod
    def _receipt(row):
        job,_,state,stamp=row
        return {"id":job,"state":state,"accepted_at":stamp
                if state=="accepted" and type(stamp) is int and stamp>0 else None}

    def operation_receipt(self, actor, idem=None):
        self._check(actor)
        with self.store.tx() as c:
            self._credentials(c)
            if idem is not None:
                if not isinstance(idem,str) or not re.fullmatch(r"[a-f0-9]{64}",idem):
                    raise ValueError("invalid operation key")
                row=self._operation_row(c,actor,idem)
                if row is None:
                    raise KeyError("not found")
                return self._receipt(row)
            rows=c.execute("""SELECT job,request_hash,status,accepted_at
                 FROM workspace_greta_outbox WHERE mailbox=? AND actor=?
                 ORDER BY queued_at DESC,job DESC LIMIT 20""",
                 (self.mailbox,actor)).fetchall()
            return {"operation_receipt":True,"version":1,
                    "items":[self._receipt(row) for row in rows]}

    def reply_target(self, actor, parent_id):
        self._check(actor)
        if not isinstance(parent_id,str) or not re.fullmatch(r"[a-f0-9]{32}",parent_id):
            raise ValueError("invalid source")
        with self.store.tx() as c:
            self._credentials(c)
        parent,recipient,subject=self._reply_target(actor,parent_id)
        return {"id":parent_id,"recipient":recipient,"subject":subject}

    def _reply_target(self,actor,parent_id):
        parent=parse_message(self.inbox.reply_source(actor,parent_id))
        values=parent.get_all("Reply-To",[]) or parent.get_all("From",[])
        targets=getaddresses([str(v) for v in values])
        if len(targets)!=1:
            raise ValueError("ambiguous reply address")
        recipient=self._recipient_allowed(address(targets[0][1]))
        topic=str(parent.get("Subject","")).strip() or "(no subject)"
        subject=header((topic if topic.casefold().startswith("re:") else "Re: "+topic)[:250],250)
        return parent,recipient,subject

    def status(self, actor, job):
''')
    text=once(text,'''            parent=parse_message(self.inbox.reply_source(actor,parent_id))
            values=parent.get_all("Reply-To",[]) or parent.get_all("From",[])
            targets=getaddresses([str(v) for v in values])
            if len(targets)!=1:
                raise ValueError("ambiguous reply address")
            to=[self._recipient_allowed(address(targets[0][1]))]
            topic=str(parent.get("Subject","")).strip() or "(no subject)"
            subject=header((topic if topic.casefold().startswith("re:") else "Re: "+topic)[:250],250)
''','''            parent,recipient,subject=self._reply_target(actor,parent_id)
            to=[recipient]
''')
    return text

def runtime(text):
    return once(text,"                if suffix in ('send','signature','sent') or re.fullmatch(r'(?:status|sent)/[a-f0-9]{32}',suffix):\n",
'''                if (suffix=='operations' or re.fullmatch(r"operations/[a-f0-9]{64}",suffix)
                    or re.fullmatch(r"reply-target/[a-f0-9]{32}",suffix)):
                    if method!='GET' or self.greta_send is None or actor!=self.greta.actor:
                        raise PermissionError()
                    if suffix.startswith('reply-target/'):
                        return 200,self.greta_send.reply_target(actor,suffix.split('/')[1])
                    return 200,self.greta_send.operation_receipt(actor,suffix.split('/')[1] if '/' in suffix else None)
                if suffix in ('send','signature','sent') or re.fullmatch(r'(?:status|sent)/[a-f0-9]{32}',suffix):
''')

def stage(src,dst):
    src,dst=src.resolve(),dst.resolve()
    if not src.is_dir() or dst.exists() or src==dst or src in dst.parents or "stage" not in dst.name.lower():
        raise ValueError("new isolated stage directory required")
    changes={}
    for name,transform in (("greta_compose.py",compose),("workspace_runtime.py",runtime)):
        changes[name]=transform((src/name).read_text(encoding="utf-8-sig"))
        ast.parse(changes[name],filename=name)
    dst.mkdir()
    for name,value in changes.items():
        (dst/name).write_text(value,encoding="utf-8")

if __name__=="__main__":
    p=argparse.ArgumentParser();p.add_argument("source",type=Path);p.add_argument("destination",type=Path)
    a=p.parse_args();stage(a.source,a.destination)
