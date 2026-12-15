"""Read-only, exact-ID receipt verification for a separately authorized self-test.
No broad historical import and no sender invocation from this module.
"""
import imaplib
import re
from email.utils import getaddresses
from mail_store import parse_message
from protocols import address, IMAP_HOST, IMAP_PORT, tls_context, TIMEOUT, ok

MAX_RECEIPT_BYTES=65536

def verify_self_receipt(credentials, approved_address, job_id, marker, factory=None, allow_network=False, guard=None):
    sender=address(credentials["address"])
    if sender.casefold()!=address(approved_address).casefold():
        raise PermissionError("test mailbox not approved")
    if factory is None and not allow_network:
        raise PermissionError("live receipt verification disabled")
    if not re.fullmatch(r"[a-f0-9]{32}",job_id) or not re.fullmatch(r"BYL-MC-CANARY-[A-F0-9]{32}",marker):
        raise ValueError("invalid canary identity")
    mid="<"+job_id+"@"+sender.split("@",1)[1]+">"
    factory=factory or imaplib.IMAP4_SSL
    guard=guard or (lambda:None)
    guard()
    client=factory(IMAP_HOST,IMAP_PORT,ssl_context=tls_context(),timeout=TIMEOUT)
    try:
        guard()
        ok(client.login(sender,credentials["password"]))
        guard()
        ok(client.select("INBOX",readonly=True))
        guard()
        data=ok(client.uid("SEARCH",None,"HEADER","Message-ID",'"'+mid+'"'))
        if not data or not isinstance(data[0],bytes):
            raise RuntimeError("invalid search result")
        ids=data[0].split()
        if len(ids)>3 or any(not v.isdigit() or int(v)<=0 for v in ids):
            return {"status":"ambiguous","verified":False}
        matches=0
        for uid in ids:
            guard()
            meta=ok(client.uid("FETCH",uid.decode(),"(UID RFC822.SIZE)"))
            rawmeta=b" ".join(v for v in meta if isinstance(v,bytes))
            size=re.search(rb"RFC822\.SIZE\s+(\d+)",rawmeta)
            check=re.search(rb"\bUID\s+(\d+)",rawmeta)
            if not size or not check or int(check[1])!=int(uid) or int(size[1])>MAX_RECEIPT_BYTES:
                return {"status":"ambiguous","verified":False}
            guard()
            data=ok(client.uid("FETCH",uid.decode(),"(UID BODY.PEEK[])"))
            bodies=[x for x in data if isinstance(x,tuple) and len(x)==2 and isinstance(x[0],bytes) and isinstance(x[1],bytes)]
            if len(bodies)!=1:
                return {"status":"ambiguous","verified":False}
            meta,raw=bodies[0]
            check=re.search(rb"\bUID\s+(\d+)",meta)
            if not check or int(check[1])!=int(uid) or len(raw)!=int(size[1]):
                return {"status":"ambiguous","verified":False}
            msg=parse_message(raw)
            senders=[v.casefold() for _,v in getaddresses([str(msg.get("From",""))])]
            recipients=[v.casefold() for _,v in getaddresses([str(msg.get("To",""))])]
            body=msg.get_body(preferencelist=("plain",))
            if str(msg.get("Message-ID","")).strip()==mid and senders==[sender.casefold()] and recipients==[sender.casefold()] and body and body.get_content().strip()==marker:
                matches+=1
        return {"status":"verified" if matches==1 and len(ids)==1 else "pending" if not ids else "ambiguous",
                "verified":matches==1 and len(ids)==1}
    finally:
        try:client.logout()
        except Exception:pass
