"""Scoped local mailbox workspace projections. No network or provider mutations."""
from protocols import message_preview, address
from email import policy
from email.parser import BytesHeaderParser
import re
import json
import time
from mail_store import checked_id, MID, exact_mid, Store, raw_date_header
from collections import OrderedDict
from threading import Lock

FOLDERS={"inbox":"INBOX","sent":"Sent"}

def folder_page(store,actor,mailbox,folder,epoch=None,before=None,limit=20):
    checked_id(actor);checked_id(mailbox)
    if folder not in FOLDERS or type(limit) is not int or not 1<=limit<=25:
        raise ValueError("invalid folder/page")
    if (epoch is None)!=(before is None) or (epoch is not None and
        (type(epoch) is not int or type(before) is not int or not 1<=epoch<=4294967295 or not 1<=before<=4294967295)):
        raise ValueError("invalid page cursor")
    with store.read_tx() as c:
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
        items=[]; deadline=time.monotonic()+15
        for mid,uid in rows[:limit]:
            if time.monotonic()>deadline:raise TimeoutError("folder deadline")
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
                "from":value("From",1000),"to":value("To",1000),"date_header":raw_date_header(headers),**Store.order_projection(c,mid)})
        if time.monotonic()>deadline:raise TimeoutError("folder deadline")
        next_page={"epoch":current,"before":rows[limit-1][1]} if len(rows)>limit else None
        return {"folder":folder,"items":items,"next":next_page,
                "sync":{"state":"cursor_present","last_uid":last,"since_date":since}}

def folder_search(store, actor, mailbox, folder, query, page, limit, sort, read_ids=None, include_ids=None, has_attachments=False, conversation_anchor=None, reply_jobs=None, customer_context=None):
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
    if customer_context is not None:
        if folder!='all_mail' or query or read_ids is not None or include_ids is not None or has_attachments or conversation_anchor is not None or reply_jobs is not None or sort!='desc':
            raise ValueError("customer query cannot mix folder predicates")
        return customer_search(store,actor,mailbox,customer_context,page,limit)
    if conversation_anchor is not None:
        if folder!='all_mail' or query or read_ids is not None or include_ids is not None or has_attachments or sort!='desc':
            raise ValueError("conversation query cannot mix folder predicates")
        return conversation_search(store,actor,mailbox,conversation_anchor,page,limit,reply_jobs)
    if reply_jobs is not None:raise ValueError("receipt links require a conversation anchor")
    query=query.strip().casefold()
    direction="ASC" if sort=="asc" else "DESC"
    with store.read_tx() as c:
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
                "snippet":p["text"][:100],"files":len(p["attachments"]),**Store.order_projection(c,mid)}
        if not query and not has_attachments:
            total=c.execute("SELECT count(*) FROM ("+source+")",args).fetchone()[0]
            for mid,raw,thread,uid,folder_direction in c.execute(source+order+" LIMIT ? OFFSET ?",args+(limit,start)):
                if time.monotonic()>deadline:raise TimeoutError("search deadline")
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
        if time.monotonic()>deadline:raise TimeoutError("search deadline")
        return {"items":items,"total":total,"next":page+1 if start+limit<total else None}

# This metadata cache holds no plaintext message body, addresses or RFC IDs.
# Immutable row fingerprint keys, bounded memory, and current visibility/ACL
# are verified on each request; deleted/old-epoch content cannot be revived.
_CONVERSATION_HEADERS=OrderedDict()
_CONVERSATION_LOCK=Lock()
_CONVERSATION_MAX_ROWS=1000
_CONVERSATION_MAX_BYTES=64*1024*1024

def _customer_address(value):
    """Exact mailbox identity: preserve local part, normalize only domain."""
    try:value=address(value)
    except ValueError:return None
    local,domain=value.rsplit("@",1)
    if len(local)>64 or local.startswith(".") or local.endswith(".") or ".." in local:return None
    if any(not label or len(label)>63 or label.startswith("-") or label.endswith("-") for label in domain.split(".")):return None
    return local+"@"+domain.lower()

def _parsed_headers(data):
    head=re.split(br"\r?\n\r?\n",data,maxsplit=1)[0]
    if len(head)>131072:raise ValueError("conversation headers exceed bound")
    return BytesHeaderParser(policy=policy.default).parsebytes(head+b"\n\n")

def _header_addresses(parsed,field):
    values=parsed.get_all(field,[])
    if len(values)!=1:return ()
    header=values[0]
    if getattr(header,"defects",()):return ()
    candidates=[]
    for item in getattr(header,"addresses",()):
        normalized=_customer_address(item.addr_spec)
        if normalized is None:return ()
        if normalized not in candidates:candidates.append(normalized)
    return tuple(candidates) if len(candidates)<=20 else ()

def _conversation_headers(store,mailbox,mid,fingerprint,raw_loader):
    key=(id(store),mailbox,mid,fingerprint)
    now=time.monotonic()
    with _CONVERSATION_LOCK:
        saved=_CONVERSATION_HEADERS.get(key)
        if saved and now-saved[0]<180:
            _CONVERSATION_HEADERS.move_to_end(key)
            return saved[1]
    data=store.open(raw_loader(),"message",mailbox,mid)
    parsed=_parsed_headers(data)
    def hashed(value):return store.fingerprint(value.encode(),"mid",mailbox)
    own=exact_mid(parsed.get("Message-ID"))
    reply=MID.findall(str(parsed.get("In-Reply-To","")))
    refs=MID.findall(str(parsed.get("References","")))
    if len(parsed.get_all("Message-ID",[]))>1 or len(parsed.get_all("In-Reply-To",[]))>1 or len(parsed.get_all("References",[]))>1 or len(reply)>1 or len(refs)>64:
        payload=(hashed(own) if own else None,(),(),True)
    else:
        payload=(hashed(own) if own else None,tuple(hashed(x) for x in reply),tuple(hashed(x) for x in refs),False)
    payload+=tuple(tuple(store.fingerprint(value.encode(),"customer-address",mailbox) for value in _header_addresses(parsed,field)) for field in ("From","To"))
    with _CONVERSATION_LOCK:
        _CONVERSATION_HEADERS[key]=(now,payload)
        _CONVERSATION_HEADERS.move_to_end(key)
        while len(_CONVERSATION_HEADERS)>2400:_CONVERSATION_HEADERS.popitem(last=False)
    return payload

def conversation_search(store,actor,mailbox,anchor,page,limit,reply_jobs=None):
    if not isinstance(anchor,str) or not re.fullmatch(r"[a-f0-9]{32}",anchor):raise ValueError("invalid conversation anchor")
    if reply_jobs is None:reply_jobs=[]
    if not isinstance(reply_jobs,list) or len(reply_jobs)>200:raise ValueError("invalid receipt links")
    trusted={}
    for item in reply_jobs:
        if not isinstance(item,dict) or set(item)!={"job","source"} or any(not isinstance(v,str) or not re.fullmatch(r"[a-f0-9]{32}",v) for v in item.values()):
            raise ValueError("invalid receipt link")
        if item["job"] in trusted:raise ValueError("duplicate receipt job")
        trusted[item["job"]]=item["source"]
    with store.read_tx() as c:
        store.require(c,actor,mailbox,"can_read")
        grouped="""WITH grouped AS (
            SELECT u.message_id,MAX(u.uid) AS folder_uid,
              CASE WHEN MAX(CASE WHEN u.folder='INBOX' THEN 1 ELSE 0 END)=1 THEN 'inbox' ELSE 'sent' END AS direction
            FROM inbox_uid u JOIN folder_cursor fc ON fc.mailbox_id=u.mailbox_id AND fc.folder=u.folder AND fc.epoch=u.epoch
            WHERE u.mailbox_id=? AND u.folder IN ('INBOX','Sent') GROUP BY u.message_id)
            SELECT m.id,m.fingerprint,m.header_id,g.folder_uid,g.direction,t.sort_at,length(m.raw)
            FROM grouped g JOIN message m ON m.id=g.message_id JOIN message_order_time t ON t.message_id=m.id
            WHERE m.mailbox_id=?"""
        args=(mailbox,mailbox)
        rows=c.execute(grouped+" ORDER BY t.sort_at DESC,g.folder_uid DESC,m.id DESC LIMIT ?",args+(_CONVERSATION_MAX_ROWS+1,)).fetchall()
        by_id={row[0]:row for row in rows}
        if anchor not in by_id:
            selected=c.execute(grouped+" AND m.id=?",args+(anchor,)).fetchone()
            if selected is None:raise KeyError("conversation anchor unavailable")
            by_id[anchor]=selected
        reason=None;members={anchor};archived={}
        if len(rows)>_CONVERSATION_MAX_ROWS:
            reason="archive_limit"
        else:
            heads={};owners={};deadline=time.monotonic()+8;uncached_bytes=0
            try:
                for mid,fp,_header,_uid,_direction,_sort,size in rows:
                    if time.monotonic()>deadline:raise TimeoutError()
                    def raw_loader():
                        nonlocal uncached_bytes
                        uncached_bytes+=size
                        if uncached_bytes>_CONVERSATION_MAX_BYTES:raise OverflowError("archive size limit")
                        return c.execute("SELECT raw FROM message WHERE mailbox_id=? AND id=?",(mailbox,mid)).fetchone()[0]
                    own,reply,refs,malformed,*_addresses=_conversation_headers(store,mailbox,mid,fp,raw_loader)
                    heads[mid]=(own,reply,refs,malformed)
                    if own:owners.setdefault(own,[]).append(mid)
            except OverflowError:
                reason="archive_size_limit"
            except (TimeoutError,ValueError,UnicodeError):
                reason="headers_unavailable"
            if not reason:
                # The accepted Vita job's actual stable SMTP Message-ID is
                # <job@beyourlover.com>. Only signed, actor-scoped accepted reply
                # receipts supplied by ERP participate. No subject/order match.
                virtual={}
                for job,source in trusted.items():
                    if source not in by_id:continue
                    token=store.fingerprint(("<"+job+"@beyourlover.com>").encode(),"mid",mailbox)
                    copies=owners.get(token,[])
                    if not copies:virtual[token]=source
                    elif len(copies)==1 and by_id[copies[0]][4]=="sent":
                        virtual[token]=source;archived[job]=copies[0]
                parent={}
                for mid,(own,reply,refs,malformed) in heads.items():
                    if malformed or (own and len(owners.get(own,[]))!=1):continue
                    # Prefer the direct reply header. Only then use the latest
                    # resolvable exact reference, never merge via subject alone.
                    for token in (*reply,*reversed(refs)):
                        matches=owners.get(token,[])
                        if len(matches)>1:break
                        candidate=virtual.get(token) or (matches[0] if matches else None)
                        if candidate:
                            if candidate!=mid:parent[mid]=candidate
                            break
                for job,mid in archived.items():
                    source=trusted[job]
                    if mid!=source:parent[mid]=source
                # A malformed cycle is not a valid conversation edge.
                cycles=set()
                for start in parent:
                    seen=set();cur=start
                    while cur in parent:
                        if cur in seen:cycles.update(seen);break
                        seen.add(cur);cur=parent[cur]
                graph={}
                for child,target in parent.items():
                    if child in cycles or target in cycles:continue
                    graph.setdefault(child,set()).add(target);graph.setdefault(target,set()).add(child)
                pending=[anchor]
                while pending:
                    for member in graph.get(pending.pop(),()):
                        if member not in members:members.add(member);pending.append(member)
        ordered=sorted((by_id[mid] for mid in members),key=lambda r:(r[5],r[3],r[0]),reverse=True)
        total=len(ordered);items=[]
        for mid,fp,header_id,uid,direction,sort_at,size in ordered[page*limit:(page+1)*limit]:
            raw=c.execute("SELECT raw FROM message WHERE mailbox_id=? AND id=?",(mailbox,mid)).fetchone()[0]
            preview=message_preview(store.open(raw,"message",mailbox,mid))
            items.append({"id":mid,"folder":direction,**Store.order_projection(c,mid),"date_header":preview["date_header"],
                "subject":preview["subject"],"from":preview["from"],"to":preview["to"],
                "snippet":preview["text"][:100],"files":len(preview["attachments"])})
        return {"items":items,"total":total,"next":page+1 if (page+1)*limit<total else None,
            "conversation_complete":reason is None,"conversation_reason":reason,
            "archived_receipt_jobs":[job for job,mid in archived.items() if mid in members],
            "member_ids":[row[0] for row in ordered]}


def customer_search(store,actor,mailbox,context,page,limit):
    """Explicit customer identity within this archive, separate from RFC threads."""
    if not isinstance(context,dict) or set(context)-{"anchor","kind","address","self_addresses","receipt_addresses","receipt_jobs","filter_ids"} or not {"anchor","kind"}<=set(context):
        raise ValueError("invalid customer context")
    anchor=context["anchor"];kind=context["kind"]
    if not isinstance(anchor,str) or not re.fullmatch(r"[a-f0-9]{32}",anchor) or kind not in ("archive","receipt"):
        raise ValueError("invalid customer anchor")
    chosen=context.get("address")
    if chosen is not None and _customer_address(chosen)!=chosen:raise ValueError("invalid customer address")
    def addresses(key):
        values=context.get(key,[])
        if not isinstance(values,list) or len(values)>20 or any(_customer_address(v)!=v for v in values):raise ValueError("invalid address scope")
        return set(values)
    def opaque_ids(key,limit_n):
        values=context.get(key,[])
        if not isinstance(values,list) or len(values)>limit_n or any(not isinstance(v,str) or not re.fullmatch(r"[a-f0-9]{32}",v) for v in values):
            raise ValueError("invalid identity set")
        if len(set(values))!=len(values):raise ValueError("duplicate identity")
        return set(values)
    own=addresses("self_addresses")
    receipt_addresses=addresses("receipt_addresses")
    receipt_jobs=opaque_ids("receipt_jobs",100)
    filter_ids=opaque_ids("filter_ids",1000) if "filter_ids" in context else None
    if kind=="archive" and receipt_addresses:raise ValueError("archive anchor cannot assert receipt recipients")
    if kind=="receipt" and (not receipt_addresses or anchor not in receipt_jobs):raise ValueError("receipt anchor missing evidence")
    mailbox_config=next((row for row in store.mailboxes(actor) if row.get("id")==mailbox and row.get("read") is True),None)
    if not mailbox_config:raise PermissionError("mailbox access denied")
    configured=_customer_address(mailbox_config.get("address"))
    # A missing self identity is not permission to combine arbitrary addresses.
    if not configured:raise PermissionError("mailbox identity unavailable")
    own.add(configured)
    with store.read_tx() as c:
        store.require(c,actor,mailbox,"can_read")
        grouped="""WITH grouped AS (
            SELECT u.message_id,MAX(u.uid) AS folder_uid,
              CASE WHEN MAX(CASE WHEN u.folder='INBOX' THEN 1 ELSE 0 END)=1 THEN 'inbox' ELSE 'sent' END AS direction
            FROM inbox_uid u JOIN folder_cursor fc ON fc.mailbox_id=u.mailbox_id AND fc.folder=u.folder AND fc.epoch=u.epoch
            WHERE u.mailbox_id=? AND u.folder IN ('INBOX','Sent') GROUP BY u.message_id)
            SELECT m.id,m.fingerprint,m.header_id,g.folder_uid,g.direction,t.sort_at,length(m.raw)
            FROM grouped g JOIN message m ON m.id=g.message_id JOIN message_order_time t ON t.message_id=m.id
            WHERE m.mailbox_id=?"""
        args=(mailbox,mailbox)
        if kind=="archive":
            row=c.execute(grouped+" AND m.id=?",args+(anchor,)).fetchone()
            if row is None:raise KeyError("customer anchor unavailable")
            raw=c.execute("SELECT raw FROM message WHERE mailbox_id=? AND id=?",(mailbox,anchor)).fetchone()[0]
            parsed=_parsed_headers(store.open(raw,"message",mailbox,anchor))
            candidates=set(_header_addresses(parsed,"From" if row[4]=="inbox" else "To"))
        else:candidates=receipt_addresses
        own_fold={v.casefold() for v in own}
        choices=sorted(v for v in candidates if v.casefold() not in own_fold)
        if chosen is None:
            return {"customer_choices":choices,"customer_address":None,"items":[],"total":0,"next":None,
                    "all_member_ids":[],"member_ids":[],"archived_receipt_jobs":[],"archived_receipt_links":[],"customer_complete":True,"customer_reason":None}
        if chosen not in choices:raise PermissionError("customer address not present in the selected message")
        rows=c.execute(grouped+" ORDER BY t.sort_at DESC,g.folder_uid DESC,m.id DESC LIMIT ?",args+(_CONVERSATION_MAX_ROWS+1,)).fetchall()
        reason=None;matches=[];archived={}
        token=store.fingerprint(chosen.encode(),"customer-address",mailbox)
        receipt_tokens={store.fingerprint(("<"+job+"@beyourlover.com>").encode(),"mid",mailbox):job for job in receipt_jobs}
        anchor_row=row if kind=="archive" else None
        if len(rows)>_CONVERSATION_MAX_ROWS:
            reason="archive_limit";rows=rows[:_CONVERSATION_MAX_ROWS]
            if anchor_row is not None and anchor not in {r[0] for r in rows}:
                rows=rows[:-1]+[anchor_row]
        deadline=time.monotonic()+8;uncached_bytes=0;owners={}
        try:
            for row in rows:
                mid,fp,header,uid,direction,sort_at,size=row
                if time.monotonic()>deadline:raise TimeoutError()
                def raw_loader():
                    nonlocal uncached_bytes
                    uncached_bytes+=size
                    if uncached_bytes>_CONVERSATION_MAX_BYTES:raise OverflowError("archive size limit")
                    return c.execute("SELECT raw FROM message WHERE mailbox_id=? AND id=?",(mailbox,mid)).fetchone()[0]
                own_mid,_reply,_refs,_malformed,from_tokens,to_tokens=_conversation_headers(store,mailbox,mid,fp,raw_loader)
                if own_mid:owners.setdefault(own_mid,[]).append(row)
                if token in (from_tokens if direction=="inbox" else to_tokens):matches.append(row)
        except OverflowError:reason="archive_size_limit"
        except (TimeoutError,ValueError,UnicodeError):reason="headers_unavailable"
        # Already validated against the exact anchor's From/To above. Preserve
        # available results without claiming all archived history was searched.
        if anchor_row is not None and anchor not in {r[0] for r in matches}:matches.append(anchor_row)
        matches.sort(key=lambda r:(r[5],r[3],r[0]),reverse=True)
        matched_ids={row[0] for row in matches}
        # Duplicate-header uniqueness is only established over a complete scan.
        if reason is None:
            for header,job in receipt_tokens.items():
                copies=owners.get(header,[])
                if len(copies)==1 and copies[0][4]=="sent" and copies[0][0] in matched_ids:archived[job]=copies[0][0]
        all_ids=[row[0] for row in matches]
        filtered=[row for row in matches if filter_ids is None or row[0] in filter_ids]
        items=[]
        for mid,fp,header,uid,direction,sort_at,size in filtered[page*limit:(page+1)*limit]:
            raw=c.execute("SELECT raw FROM message WHERE mailbox_id=? AND id=?",(mailbox,mid)).fetchone()[0]
            preview=message_preview(store.open(raw,"message",mailbox,mid))
            items.append({"id":mid,"folder":direction,**Store.order_projection(c,mid),"date_header":preview["date_header"],
                "subject":preview["subject"],"from":preview["from"],"to":preview["to"],"snippet":preview["text"][:100],"files":len(preview["attachments"])})
        return {"customer_choices":choices,"customer_address":chosen,"items":items,"total":len(filtered),
            "next":page+1 if (page+1)*limit<len(filtered) else None,"all_member_ids":all_ids,
            "member_ids":[row[0] for row in filtered],"archived_receipt_jobs":[job for job,mid in archived.items() if any(r[0]==mid for r in filtered)],
            "archived_receipt_links":[{"job":job,"message":mid} for job,mid in archived.items() if any(r[0]==mid for r in filtered)],
            "customer_complete":reason is None,"customer_reason":reason}


def outbox_page(store,actor,mailbox,limit=20):
    checked_id(actor);checked_id(mailbox)
    if type(limit) is not int or not 1<=limit<=25:raise ValueError("invalid page size")
    with store.read_tx() as c:
        store.require(c,actor,mailbox,"can_send")
        # Status belongs to the actual submitting actor; no cross-employee drafts.
        rows=c.execute("SELECT id,state FROM outbox WHERE mailbox_id=? AND actor=? ORDER BY rowid DESC LIMIT ?",
                       (mailbox,actor,limit)).fetchall()
        return {"items":[{"id":job,"state":state} for job,state in rows]}
