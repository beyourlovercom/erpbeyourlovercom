"""Scoped local mailbox workspace projections. No network or provider mutations."""
from protocols import message_preview
from email import policy
from email.parser import BytesHeaderParser
import re
from mail_store import checked_id

FOLDERS={"inbox":"INBOX","sent":"Sent"}

def folder_page(store,actor,mailbox,folder,epoch=None,before=None,limit=20):
    checked_id(actor);checked_id(mailbox)
    if folder not in FOLDERS or type(limit) is not int or not 1<=limit<=25:
        raise ValueError("invalid folder/page")
    if (epoch is None)!=(before is None) or (epoch is not None and
        (type(epoch) is not int or type(before) is not int or not 1<=epoch<=4294967295 or not 1<=before<=4294967295)):
        raise ValueError("invalid page cursor")
    with store.tx() as c:
        store.require(c,actor,mailbox,"can_read")
        cursor=c.execute("SELECT epoch,last_uid,since_date FROM folder_cursor WHERE mailbox_id=? AND folder=?",
                         (mailbox,FOLDERS[folder])).fetchone()
        if cursor is None:
            if epoch is not None:raise ValueError("folder cursor changed")
            return {"folder":folder,"items":[],"next":None,"sync":{"state":"not_started","last_uid":None,"since_date":None}}
        current,last,since=cursor
        if epoch is not None and epoch!=current:raise ValueError("folder cursor changed; refresh")
        # Group identical copies before applying the page boundary. Only current
        # UIDVALIDITY is visible, so an epoch change cannot mix stale folders.
        args=(mailbox,FOLDERS[folder],current)
        grouped="""WITH grouped AS (SELECT message_id,MAX(uid) AS folder_uid
            FROM inbox_uid WHERE mailbox_id=? AND folder=? AND epoch=? GROUP BY message_id) """
        boundary=""
        if before is not None:
            anchor=c.execute(grouped + """SELECT t.sort_at FROM grouped g
                JOIN message_order_time t ON t.message_id=g.message_id WHERE g.folder_uid=?""",args+(before,)).fetchone()
            if anchor is None:raise ValueError("folder cursor changed; refresh")
            boundary="WHERE (t.sort_at,g.folder_uid)<(?,?)"
            args+=(anchor[0],before)
        rows=c.execute(grouped + """SELECT g.message_id,g.folder_uid FROM grouped g
            JOIN message_order_time t ON t.message_id=g.message_id """ + boundary +
            " ORDER BY t.sort_at DESC,g.folder_uid DESC LIMIT ?",args+(limit+1,)).fetchall()
        items=[]
        for mid,uid in rows[:limit]:
            item=c.execute("SELECT raw,thread_id FROM message WHERE id=? AND mailbox_id=?",(mid,mailbox)).fetchone()
            if item is None:raise RuntimeError("folder reference missing")
            # Only inert text is projected, under the same read ACL as detail.
            raw=store.open(item[0],"message",mailbox,mid)
            headers=BytesHeaderParser(policy=policy.default).parsebytes(raw)
            def value(name,n):
                try:return str(headers.get(name,""))[:n]
                except (ValueError,TypeError,UnicodeError):return ""
            preview=message_preview(raw)
            flags = c.execute("""SELECT seen,observed_at FROM imap_uid_seen
                WHERE mailbox_id=? AND folder=? AND epoch=? AND uid=?""",(mailbox,FOLDERS[folder],current,uid)).fetchone()
            extra = {"unread": not bool(flags[0]), "seen_observed_at": flags[1]} if flags and folder=="inbox" else {}
            items.append({**extra,"snippet":preview["text"][:100],"files":len(preview["attachments"]),"id":mid,"thread_id":item[1],"uid":uid,"subject":value("Subject",1000),
                "from":value("From",1000),"to":value("To",1000),"date_header":value("Date",128)})
        next_page={"epoch":current,"before":rows[limit-1][1]} if len(rows)>limit else None
        return {"folder":folder,"items":items,"next":next_page,
                "sync":{"state":"cursor_present","last_uid":last,"since_date":since}}

def outbox_page(store,actor,mailbox,limit=20):
    checked_id(actor);checked_id(mailbox)
    if type(limit) is not int or not 1<=limit<=25:raise ValueError("invalid page size")
    with store.tx() as c:
        store.require(c,actor,mailbox,"can_send")
        # Status belongs to the actual submitting actor; no cross-employee drafts.
        rows=c.execute("SELECT id,state FROM outbox WHERE mailbox_id=? AND actor=? ORDER BY rowid DESC LIMIT ?",
                       (mailbox,actor,limit)).fetchall()
        return {"items":[{"id":job,"state":state} for job,state in rows]}
