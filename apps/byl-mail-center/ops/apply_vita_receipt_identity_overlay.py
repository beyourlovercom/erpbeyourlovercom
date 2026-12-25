"""Add exact receipt identity to the pinned Vita GET result only.
Apply to an isolated, verified copy of vita_send.py; no DB/SMTP or service access.
Raw idempotency keys never leave the sender; hash + original reply binding are
internal signed evidence, not UI fields. Existing compose/SMTP logic unchanged.
"""
from pathlib import Path
import argparse

def apply(stage):
    path=stage.resolve()/'vita_send.py'
    if 'stage' not in stage.name.lower():
        raise ValueError('isolated stage required')
    raw=path.read_bytes()
    crlf=b'\r\n' in raw
    source=raw.decode('utf8').replace('\r\n','\n')
    changes=[
        ('SELECT state,created,accepted,sealed FROM send WHERE id=?',
         'SELECT state,created,accepted,sealed,idem,parent FROM send WHERE id=?'),
        ('                result.update(safe_outcome(c,job,row[0]))',
         '                result.update(request_hash=hashlib.sha256(row[4].encode("utf8")).hexdigest(),reply_to=row[5])\n                result.update(safe_outcome(c,job,row[0]))'),
        ('SELECT id,state,created,accepted,sealed FROM send ORDER BY created DESC,id DESC LIMIT 20',
         'SELECT id,state,created,accepted,sealed,idem,parent FROM send ORDER BY created DESC,id DESC LIMIT 20'),
        ('for job,state,created,accepted,sealed in rows:',
         'for job,state,created,accepted,sealed,idem,parent in rows:'),
        ('            outcomes={job:safe_outcome(c,job,state) for job,state,*_ in rows}',
         '            outcomes={job:safe_outcome(c,job,state) for job,state,*_ in rows}\n            recent=c.execute("SELECT id,state,accepted,idem,parent FROM send WHERE created>=? ORDER BY created DESC,id DESC LIMIT 201",(int(self.clock())-172800,)).fetchall()'),
        ('        return {"capabilities":{"send":True},"sender":SENDER,"actor":ACTOR,"mailbox":MAILBOX,"jobs":jobs}',
         '        evidence=[{"id":job,"state":state,"accepted_at":accepted,"request_hash":hashlib.sha256(idem.encode("utf8")).hexdigest(),"reply_to":parent} for job,state,accepted,idem,parent in recent[:200]]\n        return {"capabilities":{"send":True},"sender":SENDER,"actor":ACTOR,"mailbox":MAILBOX,"jobs":jobs,"receipt_evidence":evidence,"receipt_evidence_truncated":len(recent)>200}'),
        ('**outcomes[job]})',
         '"request_hash":hashlib.sha256(idem.encode("utf8")).hexdigest(),"reply_to":parent,**outcomes[job]})'),
    ]
    for old,new in changes:
        if source.count(old)!=1:raise ValueError('unexpected Vita adapter source')
        source=source.replace(old,new)
    compile(source,str(path),'exec')
    path.write_bytes(source.replace('\n','\r\n').encode('utf8') if crlf else source.encode('utf8'))

if __name__=='__main__':
    p=argparse.ArgumentParser()
    p.add_argument('stage',type=Path)
    apply(p.parse_args().stage)
