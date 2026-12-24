"""Scoped local mailbox workspace projections. No network or provider mutations."""
from protocols import message_preview
from email import policy
from email.parser import BytesHeaderParser
import re
import json
import time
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
            items.append({"snippet":preview["text"][:100],"files":len(preview["attachments"]),"id":mid,"thread_id":item[1],"uid":uid,"subject":value("Subject",1000),
                "from":value("From",1000),"to":value("To",1000),"date_header":value("Date",128)})
        next_page={"epoch":current,"before":rows[limit-1][1]} if len(rows)>limit else None
        return {"folder":folder,"items":items,"next":next_page,
                "sync":{"state":"cursor_present","last_uid":last,"since_date":since}}

def folder_search(store, actor, mailbox, folder, query, page, limit, sort, read_ids=None, include_ids=None, has_attachments=False):
    """Search all currently synchronized rows before slicing; no plaintext index."""
    checked_id(actor); checked_id(mailbox)
    if (folder not in (*FOLDERS, 'all_mail') or not isinstance(query, str) or len(query)>200
            or type(page) is not int or not 0<=page<=100000
            or type(limit) is not int or limit not in (20,50,100,200)
            or sort not in ("asc","desc")):
        raise ValueError("invalid search/page")
    if read_ids is not None and (folder != 'all_mail' or not isinstance(read_ids, list)
           or len(read_ids) > 100000 or any(not isinstance(mid, str) or not re.fullmatch(r"[a-f0-9]{32}", mid) for mid in read_ids)):
        raise ValueError("invalid unread filter")
    if include_ids is not None and (not isinstance(include_ids,list) or len(include_ids)>100000
            or any(not isinstance(mid,str) or not re.fullmatch(r"[a-f0-9]{32}",mid) for mid in include_ids)):
        raise ValueError("invalid status filter")
    if type(has_attachments) is not bool:
        raise ValueError("invalid attachment filter")
    query=query.strip().casefold()
    direction="ASC" if sort=="asc" else "DESC"
    with store.tx() as c:
        store.require(c,actor,mailbox,"can_read")
        selected_folder=FOLDERS.get(folder)
        args=(mailbox,selected_folder,selected_folder,mailbox)
        source="""WITH grouped AS (
            SELECT u.message_id,MAX(u.uid) AS folder_uid,
                CASE WHEN MAX(CASE WHEN u.folder='INBOX' THEN 1 ELSE 0 END)=1 THEN 'inbox' ELSE 'sent' END AS direction
            FROM inbox_uid u JOIN folder_cursor fc
                ON fc.mailbox_id=u.mailbox_id AND fc.folder=u.folder AND fc.epoch=u.epoch
            WHERE u.mailbox_id=? AND u.folder IN ('INBOX','Sent') AND (? IS NULL OR u.folder=?)
            GROUP BY u.message_id)
            SELECT m.id,m.raw,m.thread_id,g.folder_uid,g.direction FROM grouped g
            JOIN message_order_time t ON t.message_id=g.message_id
            JOIN message m ON m.id=g.message_id WHERE m.mailbox_id=?"""
        if read_ids is not None:
            # Use one bound JSON parameter, not one SQL variable per ID. This is a
            # read-only query against the authorized mailbox archive, before pagination.
            source += " AND g.direction='inbox' AND m.id NOT IN (SELECT value FROM json_each(?))"
            args += (json.dumps(read_ids, separators=(',', ':')),)
        if include_ids is not None:
            source += " AND m.id IN (SELECT value FROM json_each(?))"
            args += (json.dumps(include_ids,separators=(',', ':')),)
        order=" ORDER BY t.sort_at "+direction+",g.folder_uid "+direction+",m.id "+direction
        start=page*limit
        items=[]; total=0; deadline=time.monotonic()+15
        def projection(mid,raw,thread,uid,folder_direction):
            p=message_preview(store.open(raw,"message",mailbox,mid))
            return p,{"id":mid,"thread_id":thread,"uid":uid,"folder":folder_direction,"subject":p["subject"],
                "from":p["from"],"to":p["to"],"date_header":p["date_header"],
                "snippet":p["text"][:100],"files":len(p["attachments"])}
        if not query and not has_attachments:
            total=c.execute("SELECT count(*) FROM ("+source+")",args).fetchone()[0]
            for mid,raw,thread,uid,folder_direction in c.execute(source+order+" LIMIT ? OFFSET ?",args+(limit,start)):
                _,item=projection(mid,raw,thread,uid,folder_direction)
                items.append(item)
        else:
            # Stream encrypted rows; only one decoded message at a time and
            # only the selected page is retained. Never report partial totals.
            for mid,raw,thread,uid,folder_direction in c.execute(source+order,args):
                if time.monotonic()>deadline:raise TimeoutError("search deadline")
                p,item=projection(mid,raw,thread,uid,folder_direction)
                fields=(mid,p["subject"],p["from"],p["to"],p["text"],p["message_id"] or "")
                if has_attachments and not item["files"]:continue
                if query and not any(query in value.casefold() for value in fields):continue
                if start<=total<start+limit:items.append(item)
                total+=1
        return {"items":items,"total":total,"next":page+1 if start+limit<total else None}

def outbox_page(store,actor,mailbox,limit=20):
    checked_id(actor);checked_id(mailbox)
    if type(limit) is not int or not 1<=limit<=25:raise ValueError("invalid page size")
    with store.tx() as c:
        store.require(c,actor,mailbox,"can_send")
        # Status belongs to the actual submitting actor; no cross-employee drafts.
        rows=c.execute("SELECT id,state FROM outbox WHERE mailbox_id=? AND actor=? ORDER BY rowid DESC LIMIT ?",
                       (mailbox,actor,limit)).fetchall()
        return {"items":[{"id":job,"state":state} for job,state in rows]}
