"""Pinned source-only Vita quote-marker overlay; isolated stage, never live."""
from pathlib import Path
import argparse,hashlib

ORIGINAL=("be886064c452ee63b8f4f127959094b2f790d1b3302ab31912306a7c73f2e3be","62ac4fe2c842ec4991f5f522c4c5571ba663ffe171baaef4f2a93498bea8b90e")
ARCHIVE=("1a4bf5df172f5e74a327cd3429c9df002c039a60827eb11569597d35fa0429c3","e6fbb8453797ca4e40f16b8a944f3ab2caae2a4c625e33fbb8e67ca1615fcde6")
def sha(p):return hashlib.sha256(p.read_bytes()).hexdigest()
def patch(path,changes):
    raw=path.read_bytes();crlf=b"\r\n" in raw;s=raw.decode().replace("\r\n","\n")
    for old,new in changes:
        if s.count(old)!=1:raise ValueError("unexpected pinned source shape: "+path.name)
        s=s.replace(old,new)
    compile(s,str(path),"exec")
    return s.replace("\n","\r\n").encode() if crlf else s.encode()

def apply(stage):
    stage=stage.resolve()
    if "stage" not in stage.name.lower():raise ValueError("isolated stage required")
    files={n:stage/n for n in ("vita_send.py","worker/vita_worker.py","vita_scm.py","mail_outbound_html.py")}
    if (sha(files["vita_send.py"]),sha(files["worker/vita_worker.py"])) not in (ORIGINAL,ARCHIVE):
        raise ValueError("unexpected exact Vita/worker pair")
    expected={"vita_scm.py":"a18d56e883b6736d85c0848ab1dd8402481afaa21454e0cb0c9d616d78ad2322",
              "mail_outbound_html.py":"cad7f0edf17a53aee9f7f0c1e50f7397fe6f27931c1921982705dbd7179df3d5"}
    if any(sha(files[k])!=v for k,v in expected.items()):raise ValueError("unexpected source preimage")
    out={}
    out["mail_outbound_html.py"]=patch(files["mail_outbound_html.py"],[
        ('def __init__(self, inline_ids=()):','def __init__(self, inline_ids=(), quote_inline_ids=()):'),
        ('        self.inline_ids = set(inline_ids)\n        self.inline_seen = set()',
         '        self.inline_ids = set(inline_ids)\n        self.quote_inline_ids = set(quote_inline_ids)\n        if not self.quote_inline_ids <= self.inline_ids:raise ValueError("unbound quote inline identity")\n        self.inline_seen = set()'),
        ('        if tag == "img" and not self.signature_active and any(t == "blockquote" for t, _ in self.stack) and not (str(dict(attrs).get("src","")).startswith("cid:") and signature_icon_name(str(dict(attrs).get("src","")))):\n            raise ValueError("image inside outgoing quote")',
         '        if tag == "img" and not self.signature_active and any(t == "blockquote" for t, _ in self.stack):\n            src=str(dict(attrs).get("src",""))\n            if not (src.startswith("cid:") and (signature_icon_name(src) or src[4:] in self.quote_inline_ids)):\n                raise ValueError("image inside outgoing quote")'),
        ('def validate_outbound_html(value, inline_ids=()):','def validate_outbound_html(value, inline_ids=(), *, quote_inline_ids=()):'),
        ('parser = ConfirmedHtml(inline_ids)','parser = ConfirmedHtml(inline_ids, quote_inline_ids)'),
    ])
    out["vita_send.py"]=patch(files["vita_send.py"],[
        ('from vita_send_failure import SendFailure, safe_outcome, smtp_outcome',
         'from vita_send_failure import SendFailure, safe_outcome, smtp_outcome\nfrom mail_quote_images import prepare_source_bound_intent,render_source_bound_mime\nfrom mail_html import safe_message_html'),
        ('manual_recipients=False,clock=time.time):','manual_recipients=False,clock=time.time,source_quote_enabled=False):'),
        ('        self.manual_recipients=manual_recipients is True','        self.manual_recipients=manual_recipients is True\n        self.source_quote_enabled=source_quote_enabled is True'),
        ('{"capabilities":{"send":True},"sender":SENDER','{"capabilities":{"send":True,"source_quote_images":self.source_quote_enabled},"sender":SENDER'),
        ('set(data)-{"idempotency_key","message","reply_to"}','set(data)-{"idempotency_key","message","reply_to","quote_source"}'),
        ('        payload=prepare(intent,None)\n        prepared=json.loads(payload)',
         '        quote_source=data.get("quote_source")\n        if "quote_source" in data:\n            if not self.source_quote_enabled or not isinstance(quote_source,str) or not HEX.fullmatch(quote_source) or (parent_id is not None and parent_id!=quote_source):raise ValueError("source-bound quote capability or identity denied")\n            prepared=prepare_source_bound_intent(intent)\n            prepared["_quote_source"]=quote_source\n            payload=canonical(prepared)\n        else:\n            payload=prepare(intent,None)\n            prepared=json.loads(payload)'),
        ('            if parent is not None:\n                msg=json.loads(payload)',
         '            msg=json.loads(payload)\n            quote_source=msg.get("_quote_source")\n            if quote_source is not None:\n                if not self.source_quote_enabled or not HEX.fullmatch(quote_source) or (parent is not None and parent!=quote_source):raise SendFailure("reply_source_denied")\n                if parent is not None:original,to,subject=self.bind_reply(parent,msg)\n                else:\n                    try:original=parse_message(self.archive.reply_source(ACTOR,MAILBOX,quote_source))\n                    except PermissionError:raise SendFailure("reply_source_denied") from None\n                    except (KeyError,ValueError,TypeError):raise SendFailure("reply_parent_invalid") from None\n                    to,subject=msg["to"],msg["subject"]\n                intent={"to":to,"subject":subject,"body":msg["body"],"body_html":msg["body_html"]}\n                try:recipients,raw=render_source_bound_mime(SENDER,job,intent,original,reply=parent is not None)\n                except ValueError:raise SendFailure("reply_parent_invalid") from None\n                # Receipt renders inert exact original bytes when bounded; the\n                # accepted raw MIME remains authoritative (separately archived).\n                projected=safe_message_html(BytesParser(policy=policy.default).parsebytes(raw))\n                receipt={"to":to,"subject":subject,"body":msg["body"]}\n                if isinstance(projected,str) and len(projected.encode("utf8"))<=250000:receipt["body_html"]=projected\n                payload=canonical(receipt)\n            elif parent is not None:'),
        ('            recipients,raw=envelope(SENDER,job,payload)','            if quote_source is None:recipients,raw=envelope(SENDER,job,payload)'),
    ])
    out["vita_scm.py"]=patch(files["vita_scm.py"],[
        ('    if enable:guarded(ROOT/"submission-on","readonly")',
         '    if enable:guarded(ROOT/"submission-on","readonly")\n    quote_enabled=(ROOT/"source-quote-on").is_file()\n    if quote_enabled:guarded(ROOT/"source-quote-on","readonly")'),
        ('NoArchive(),queue_guard,enabled=enable,manual_recipients=True)',
         'NoArchive(),queue_guard,enabled=enable,manual_recipients=True,source_quote_enabled=quote_enabled)'),
    ])
    out["worker/vita_worker.py"]=patch(files["worker/vita_worker.py"],[
        ('            if not sys.argv[1:]:guarded(private/"sender-on","private")',
         '            if not sys.argv[1:]:guarded(private/"sender-on","private")\n            quote_enabled=(ROOT/"source-quote-on").is_file()\n            if quote_enabled:guarded(ROOT/"source-quote-on","readonly")'),
        ('enabled=True,manual_recipients=True)\n                # At most one message',
         'enabled=True,manual_recipients=True,source_quote_enabled=quote_enabled)\n                # At most one message'),
    ])
    for k,v in out.items():files[k].write_bytes(v)
if __name__=="__main__":
    p=argparse.ArgumentParser();p.add_argument("stage",type=Path);apply(p.parse_args().stage)
