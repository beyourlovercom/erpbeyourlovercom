"""Bounded, encrypted outbox-list metadata and authorized exact-message preview helpers.

Callers seal metadata under distinct AAD in the same transaction as their
existing immutable body payload. Never expose bytes in list or receipt rows.
"""
import json
from email import policy
from email.parser import BytesParser
from mail_store import canonical
from protocols import address, envelope, b64_decode
from mail_store import MAX_ATTACHMENT
from mail_html import safe_message_html

MAX_META=8192
LEGACY_BODY_LIMIT=1024*1024+65536
MAX_INLINE_PREVIEW=1_500_000

def summary(data):
    subject=data.get("subject")
    to=data.get("to")
    items=data.get("attachments",[])
    if not isinstance(subject,str) or len(subject)>250 or not isinstance(to,list) or not 1<=len(to)<=20 or not isinstance(items,list) or len(items)>8:
        raise ValueError("invalid outbox metadata")
    result={"subject":subject,"to":[address(a) for a in to],"format":"html" if "body_html" in data else "plain","attachment_count":len(items)}
    if len(canonical(result))>MAX_META-128:
        raise ValueError("outbox metadata too large")
    return result

def summary_bytes(data):
    return canonical(summary(data))

def read_summary(raw):
    if not isinstance(raw,bytes) or len(raw)>MAX_META-128:
        raise ValueError("invalid bounded metadata")
    result=json.loads(raw)
    if not isinstance(result,dict) or set(result)!={"subject","to","format","attachment_count"}:
        raise ValueError("invalid metadata fields")
    count=result["attachment_count"]
    if type(count) is not int or not 0<=count<=8 or result["format"] not in ("plain","html"):
        raise ValueError("invalid metadata count or format")
    fake={"subject":result["subject"],"to":result["to"],"attachments":[{}]*count}
    if result["format"]=="html":fake["body_html"]=""
    if summary(fake)!=result:
        raise ValueError("invalid metadata projection")
    return result

def legacy_summary(blob, decrypt):
    # Existing special channels admitted at most 1MiB requests, with no files.
    # A new large job without same-transaction metadata fails closed.
    if not isinstance(blob,bytes) or len(blob)>LEGACY_BODY_LIMIT:
        raise ValueError("missing summary for nonlegacy payload")
    data=json.loads(decrypt(blob))
    if data.get("attachments"):raise ValueError("nonlegacy attachment payload missing summary")
    return summary(data)

def accepted_detail(data,sender,job):
    result={"text":data["body"],"format":"html" if "body_html" in data else "plain"}
    if data.get("attachments"):
        result["attachment_parts"]=[{"part":i+1,"name":x["name"],"size":len(b64_decode(x["data"],MAX_ATTACHMENT)),"inline":"cid" in x} for i,x in enumerate(data["attachments"])]
    if "body_html" in data:
        result["body_html"]=data["body_html"]
        inline_count=sum(1 for x in data.get("attachments",[]) if "cid" in x)
        if inline_count:
            # Reconstruct only this already accepted authorized job, not the list.
            # It is a local MIME projection, never SMTP and never remote image IO.
            _,raw=envelope(sender,job,canonical(data))
            projection=safe_message_html(BytesParser(policy=policy.default).parsebytes(raw))
            if isinstance(projection,str) and len(projection.encode("utf8"))<=MAX_INLINE_PREVIEW:
                result["inline_preview"]=projection
                result["inline_preview_limited"]=projection.count('src="data:image/')<inline_count
            else:result["inline_preview_limited"]=True
    return result


def accepted_attachment(data,part):
    items=data.get("attachments",[])
    if type(part) is not int or not 1<=part<=min(8,len(items)):
        raise KeyError("attachment not found")
    item=items[part-1]
    # Canonical admitted payload only; no arbitrary path or CID lookup.
    b64_decode(item["data"],MAX_ATTACHMENT)
    return {"name":item["name"],"data":item["data"]}
