"""Explicit read-only delegation of an existing Andy archive; no provider I/O."""
import re
from protocols import message_preview, message_detail, attachment_part
from mail_store import checked_id

FOLDERS = {'inbox': 'INBOX', 'sent': 'Sent'}
ACTOR = re.compile(r'erp-[1-9][0-9]*\Z')
ID = r'[a-f0-9]{32}'
class GretaAndyRead:
    def __init__(self, store, mailbox, owner, delegate, *, enabled=False):
        if not ACTOR.fullmatch(owner) or not ACTOR.fullmatch(delegate) or owner == delegate:
            raise ValueError('invalid actors')
        self.store, self.mailbox, self.owner, self.delegate = store, checked_id(mailbox), owner, delegate
        self.enabled = enabled is True

    def get(self, actor, suffix):
        if not self.enabled or actor != self.delegate:
            raise PermissionError('denied')
        match = re.fullmatch(r'(inbox|sent)(?:/before/('+ID+r')|/messages/('+ID+r')(?:/attachments/([0-9]{1,6}))?)?', suffix)
        if not match:
            raise KeyError('unknown scope')
        folder, anchor, mid, part = match.groups()
        base = """WITH visible AS (
          SELECT m.id, m.raw, t.sort_at FROM inbox_uid u
          JOIN folder_cursor c ON c.mailbox_id=u.mailbox_id AND c.folder=u.folder AND c.epoch=u.epoch
          JOIN message m ON m.id=u.message_id AND m.mailbox_id=u.mailbox_id
          JOIN message_order_time t ON t.message_id=m.id
          WHERE u.mailbox_id=? AND u.folder=? GROUP BY m.id,m.raw,t.sort_at) """
        args = (self.mailbox,FOLDERS[folder])
        with self.store.tx() as db:
            # Check current owner archive read authority; no delegate owner impersonation or grant insertion.
            self.store.require(db, self.owner, self.mailbox, 'can_read')
            if mid:
                row = db.execute(base+'SELECT raw FROM visible WHERE id=?', args+(mid,)).fetchone()
                if not row: raise KeyError('not found')
                raw = self.store.open(row[0], 'message', self.mailbox, mid)
                self.store.audit(db, actor,self.mailbox,'andy_delegated_attachment_read' if part is not None else 'andy_delegated_message_read',mid)
                return attachment_part(raw,int(part)) if part is not None else message_detail(raw,allow_inline_images=True)
            boundary=''
            if anchor:
                a=db.execute(base+'SELECT sort_at FROM visible WHERE id=?',args+(anchor,)).fetchone()
                if not a: raise KeyError('stale anchor')
                boundary=' WHERE (sort_at,id)<(?,?)'
                args+=(a[0],anchor)
            rows=db.execute(base+'SELECT id,raw FROM visible'+boundary+' ORDER BY sort_at DESC,id DESC LIMIT 21',args).fetchall()
            items=[]
            for item, sealed in rows[:20]:
                raw=self.store.open(sealed,'message',self.mailbox,item)
                p=message_preview(raw)
                from email import policy
                from email.parser import BytesHeaderParser
                h=BytesHeaderParser(policy=policy.default).parsebytes(raw)
                items.append({'id':item,'subject':p['subject'],'from':p['from'],'to':str(h.get('To',''))[:1000],
                              'date_header':str(h.get('Date',''))[:128],'snippet':p['text'][:100]})
            self.store.audit(db,actor,self.mailbox,'andy_delegated_folder_read',self.mailbox)
            return {'folder':folder,'address':'andy@beyourlover.com','items':items,'next':rows[19][0] if len(rows)>20 else None}
