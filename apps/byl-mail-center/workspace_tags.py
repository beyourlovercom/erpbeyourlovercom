"""Mailbox-scoped virtual views. No IMAP writes."""
import uuid
import time
from protocols import strict_fields, message_preview
from mail_store import checked_id

COLORS = ('teal','blue','orange','purple','red','gray')


def tags(store, actor, mailbox, data=None):
    with store.tx() as c:
        store.require(c, actor, mailbox, 'can_read')
        c.execute("""CREATE TABLE IF NOT EXISTS workspace_tag(
            mailbox TEXT REFERENCES mailbox(id), id TEXT, name BLOB, digest TEXT, color TEXT,
            creator TEXT, editor TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY(mailbox,id), UNIQUE(mailbox,digest))""")
        c.execute("""CREATE TABLE IF NOT EXISTS workspace_mark(
            mailbox TEXT, tag TEXT, mid TEXT REFERENCES message(id), actor TEXT, created TEXT DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY(mailbox,tag,mid), FOREIGN KEY(mailbox,tag) REFERENCES workspace_tag(mailbox,id) ON DELETE CASCADE)""")
        def exists(t):
            return c.execute("SELECT 1 FROM workspace_tag WHERE mailbox=? AND id=?", (mailbox,checked_id(t))).fetchone()
        if data is not None:
            op = data.get('op')
            if op == 'view':
                strict_fields(data, ('op','tag','page'), ('limit','query','sort'))
                tag, page = data['tag'], data['page']
                limit, query, sort = data.get('limit',20), data.get('query',''), data.get('sort','desc')
                if (type(page) is not int or not 0 <= page <= 100000 or (tag != 'all' and not exists(tag))
                    or type(limit) is not int or limit not in (20,50,100,200)
                    or not isinstance(query,str) or len(query)>200 or sort not in ('asc','desc')):
                    raise ValueError()
                query=query.strip().casefold()
                args=(mailbox,mailbox,tag,tag)
                source="""SELECT m.id,m.raw FROM message m JOIN message_order_time t ON t.message_id=m.id
                    WHERE m.mailbox_id=? AND m.id IN
                    (SELECT mid FROM workspace_mark WHERE mailbox=? AND (?='all' OR tag=?))"""
                direction='ASC' if sort=='asc' else 'DESC'
                order=" ORDER BY t.sort_at "+direction+",m.rowid "+direction
                items=[]; total=0; start=page*limit; deadline=time.monotonic()+15
                if not query:
                    total=c.execute("SELECT count(*) FROM ("+source+")",args).fetchone()[0]
                    rows=c.execute(source+order+" LIMIT ? OFFSET ?",args+(limit,start))
                else:
                    rows=c.execute(source+order,args)
                for mid, raw in rows:
                    if time.monotonic()>deadline:raise TimeoutError("search deadline")
                    p=message_preview(store.open(raw,'message',mailbox,mid))
                    if query:
                        if not any(query in f.casefold() for f in (mid,p["subject"],p["from"],p["to"],p["text"],p["message_id"] or "")):continue
                        include=start<=total<start+limit
                        total+=1
                        if not include:continue
                    items.append(dict(id=mid,date_header=p['date_header'],subject=p['subject'],**{'from':p['from']},to=p['to'],
                                      snippet=p['text'][:100],files=len(p['attachments'])))
                return {'items':items,'total':total,'next':page+1 if start+limit<total else None}
            if op == 'marks':
                strict_fields(data, ('op','ids'))
                ids = data['ids']
                if not isinstance(ids,list) or len(ids)>200:
                    raise ValueError()
                return {'marks':{checked_id(mid):[r[0] for r in c.execute(
                    "SELECT tag FROM workspace_mark WHERE mailbox=? AND mid=?", (mailbox,mid))] for mid in ids}}
            store.require(c, actor, mailbox, 'can_manage')
            if op == 'assign':
                strict_fields(data, ('op','mid','ids'))
                mid, ids = checked_id(data['mid']), data['ids']
                if not c.execute("SELECT 1 FROM message WHERE mailbox_id=? AND id=?", (mailbox,mid)).fetchone():
                    raise KeyError()
                if not isinstance(ids,list) or len(ids)>100 or not all(exists(t) for t in ids):
                    raise ValueError()
                c.execute("DELETE FROM workspace_mark WHERE mailbox=? AND mid=?", (mailbox,mid))
                c.executemany("INSERT INTO workspace_mark(mailbox,tag,mid,actor) VALUES(?,?,?,?)",
                              [(mailbox,t,mid,actor) for t in set(ids)])
            elif op == 'delete':
                strict_fields(data, ('op','id'))
                c.execute("DELETE FROM workspace_tag WHERE mailbox=? AND id=?", (mailbox,checked_id(data['id'])))
            elif op == 'save':
                strict_fields(data, ('op','name','color'), ('id',))
                if not isinstance(data['name'],str):
                    raise ValueError()
                name = data['name'].strip()
                if not 1<=len(name)<=24 or not name.isprintable() or data['color'] not in COLORS:
                    raise ValueError()
                tid = checked_id(data['id']) if 'id' in data else uuid.uuid4().hex
                if 'id' in data and not exists(tid):
                    raise KeyError()
                digest = store.fingerprint(name.casefold().encode(),'tag',mailbox)
                if c.execute("SELECT 1 FROM workspace_tag WHERE mailbox=? AND digest=? AND id<>?",(mailbox,digest,tid)).fetchone():
                    raise ValueError()
                c.execute("""INSERT INTO workspace_tag(mailbox,id,name,digest,color,creator,editor)
                    VALUES(?,?,?,?,?,?,?) ON CONFLICT(mailbox,id) DO UPDATE SET name=excluded.name,
                    digest=excluded.digest,color=excluded.color,editor=excluded.editor,updated=CURRENT_TIMESTAMP""",
                    (mailbox,tid,store.seal(name.encode(),'tag',mailbox,tid),digest,data['color'],actor,actor))
            else:
                raise ValueError()
        rows = c.execute("""SELECT t.id,t.name,t.color,count(m.mid) FROM workspace_tag t
            LEFT JOIN workspace_mark m ON m.mailbox=t.mailbox AND m.tag=t.id
            WHERE t.mailbox=? GROUP BY t.id ORDER BY t.rowid""",(mailbox,))
        return {'tags':[dict(id=t,name=store.open(n,'tag',mailbox,t).decode(),color=color,count=count)
                        for t,n,color,count in rows],
                'total':c.execute("SELECT count(DISTINCT mid) FROM workspace_mark WHERE mailbox=?",(mailbox,)).fetchone()[0]}
