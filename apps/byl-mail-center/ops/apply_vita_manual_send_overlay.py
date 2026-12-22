"""Narrow versioned adapter for the actual Vita ingress/worker and Support read runtime.
Run only against an isolated copy of the reviewed production source.
No credentials, ACL, scheduled-task, or service registration changes.
"""
import argparse
from pathlib import Path

def edit(path, replacements):
    source = path.read_text(encoding="utf-8")
    for old, new in replacements:
        if source.count(old) != 1:
            raise ValueError("unexpected overlay source " + path.name + " / " + old[:70])
        source = source.replace(old,new)
    path.write_text(source, encoding="utf-8")

def support(stage):
    edit(stage/"protocols.py", [
        ('    result = message_preview(raw)\n    html =', '    result = message_preview(raw)\n    from mail_reply_target import detail_reply_target\n    result.update(detail_reply_target(raw, address))\n    html ='),
    ])

def vita(stage):
    edit(stage/"vita_send.py", [
        ('from service_api import signature', 'from service_api import signature\nfrom mail_reply_target import reply_target\nfrom vita_send_failure import SendFailure, safe_outcome, smtp_outcome'),
        ('recipient=None,clock=time.time', 'recipient=None,manual_recipients=False,clock=time.time'),
        ('        self.recipient=address(recipient).casefold() if recipient is not None else None',
         '        self.recipient=address(recipient).casefold() if recipient is not None else None\n        self.manual_recipients=manual_recipients is True\n        if self.enabled and (self.manual_recipients == bool(self.recipient)):\n            raise PermissionError("explicit recipient mode required")'),
        ('            c.execute("UPDATE send SET state=\'uncertain\' WHERE state=\'sending\'")',
         '            c.execute("CREATE TABLE IF NOT EXISTS send_failure (job TEXT PRIMARY KEY, reason TEXT NOT NULL, smtp_code INTEGER)")\n            c.execute("INSERT OR IGNORE INTO send_failure(job,reason) SELECT id,\'interrupted\' FROM send WHERE state=\'sending\'")\n            c.execute("UPDATE send SET state=\'uncertain\' WHERE state=\'sending\'")'),
        ('                if row[0]=="accepted":',
         '                result.update(safe_outcome(c,job,row[0]))\n                if row[0]=="accepted":'),
        ('        jobs=[]\n        for job,state,created,accepted,sealed in rows:',
         '            outcomes={job:safe_outcome(c,job,state) for job,state,*_ in rows}\n        jobs=[]\n        for job,state,created,accepted,sealed in rows:'),
        ('"format":"html" if "body_html" in data else "plain"})',
         '"format":"html" if "body_html" in data else "plain",**outcomes[job]})'),
        ('        parent=parse_message(self.archive.reply_source(ACTOR,MAILBOX,parent_id))\n        values=parent.get_all("Reply-To",[]) or parent.get_all("From",[])\n        recipients=getaddresses([str(v) for v in values])\n        if len(recipients)!=1:raise ValueError("ambiguous parent recipient")\n        to=[address(recipients[0][1])]',
         '        try:\n            parent=parse_message(self.archive.reply_source(ACTOR,MAILBOX,parent_id))\n        except PermissionError:\n            raise SendFailure("reply_source_denied") from None\n        except KeyError:\n            raise SendFailure("reply_parent_missing") from None\n        except (ValueError,TypeError):\n            raise SendFailure("reply_parent_invalid") from None\n        target, reason=reply_target(parent,address)\n        if reason:raise SendFailure(reason)\n        to=[target]'),
        ('raise ValueError("changed reply recipient")','raise SendFailure("reply_target_changed")'),
        ('            c.execute("UPDATE send SET state=\'failed\' WHERE state=\'queued\' AND created<?",(now-900,))',
         '            c.execute("INSERT OR IGNORE INTO send_failure(job,reason) SELECT id,\'queue_expired\' FROM send WHERE state=\'queued\' AND created<?",(now-900,))\n            c.execute("UPDATE send SET state=\'failed\' WHERE state=\'queued\' AND created<?",(now-900,))'),
        ('        state="failed"\n        try:', '        state="failed";reason="message_invalid";smtp_code=None\n        try:'),
        ('            payload=self.unlock_text(job,blob)', '            payload=self.unlock_text(job,blob)'),
        ('                payload=prepare(intent,original)\n            credentials=self.archive.credentials(ACTOR,MAILBOX)',
         '                try:payload=prepare(intent,original)\n                except ValueError:raise SendFailure("reply_parent_invalid") from None\n            try:credentials=self.archive.credentials(ACTOR,MAILBOX)\n            except (PermissionError,KeyError):raise SendFailure("sender_credentials_unavailable") from None'),
        ('if credentials.get("address")!=LOGIN:raise PermissionError("wrong provider identity")',
         'if credentials.get("address")!=LOGIN:raise SendFailure("sender_identity_invalid")'),
        ('if self.recipient and any(a.casefold()!=self.recipient for a in recipients):raise PermissionError("outside approved pilot")',
         'if self.recipient and any(a.casefold()!=self.recipient for a in recipients):raise SendFailure("recipient_not_authorized")'),
        ('            state=self.relay(credentials,recipients,raw,factory=factory)\n        except (PermissionError,KeyError,ValueError):pass',
         '            state,reason,smtp_code=self.relay(credentials,recipients,raw,factory=factory)\n        except SendFailure as exc:reason=exc.reason\n        except PermissionError:reason="authorization_denied"\n        except (KeyError,ValueError,TypeError):reason="message_invalid"'),
        ('                raise RuntimeError("outbox outcome cannot reconcile")\n        return state',
         '                raise RuntimeError("outbox outcome cannot reconcile")\n            if state != "accepted":c.execute("INSERT OR REPLACE INTO send_failure(job,reason,smtp_code) VALUES(?,?,?)",(job,reason,smtp_code))\n        return state'),
    ])
    path=stage/"vita_send.py"
    source=path.read_text(encoding="utf-8")
    old=source.index("    def relay(")
    if source[old:].count("def relay") != 1 or "client.data(raw)" not in source[old:]:
        raise ValueError("unexpected relay source")
    # Only the final method is replaced in the verified current Vita adapter.
    if any(line.startswith("    def ") for line in source[old:].splitlines()[1:]):
        raise ValueError("unexpected trailing methods")
    path.write_text(source[:old]+'''    def relay(self,creds,recipients,raw,*,factory):
        return smtp_outcome(self.guard,LOGIN,SENDER,creds,recipients,raw,factory,SMTP_HOST,SMTP_PORT,tls_context)
''',encoding="utf-8")
    edit(stage/"vita_ingress.py", [
        ('if not isinstance(outbox.archive,NoArchive) or not outbox.recipient:',
         'if not isinstance(outbox.archive,NoArchive) or not (outbox.recipient or outbox.manual_recipients):'),
        ('no archive credentials; exact pilot recipient required','no archive credentials; explicit recipient mode required'),
    ])
    edit(stage/"vita_scm.py", [('enabled=enable,recipient=OWNER','enabled=enable,manual_recipients=True')])
    worker=stage/"worker"/"vita_worker.py"
    source=worker.read_text(encoding="utf-8")
    if source.count("enabled=True,recipient=OWNER")!=2:raise ValueError("unexpected worker recipient source")
    worker.write_text(source.replace("enabled=True,recipient=OWNER","enabled=True,manual_recipients=True"),encoding="utf-8")

if __name__=="__main__":
    p=argparse.ArgumentParser()
    p.add_argument("role",choices=["support","vita"])
    p.add_argument("stage",type=Path)
    a=p.parse_args()
    stage=a.stage.resolve()
    if not stage.is_dir() or "stage" not in stage.name.lower():raise ValueError("isolated stage required")
    (support if a.role=="support" else vita)(stage)
