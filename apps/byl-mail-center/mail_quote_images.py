"""Source-bound raster quote resolver, isolated capability contract.
No arbitrary uploaded bytes, no remote fetch, no SMTP or archive mutation.
"""
from html.parser import HTMLParser
from hashlib import sha256
import base64
import re
import json
from email import policy
from email.message import EmailMessage
from email.utils import formatdate
from mail_html import safe_message_html, MAX_IMAGE, MAX_IMAGES, MIME, signature_icon_name

MARKER=re.compile(r"cid:byl-quote-([a-f0-9]{64})@inline\.local")
DATA=re.compile(r"data:(image/(?:png|jpeg|gif));base64,([A-Za-z0-9+/=]+)")
MAX_QUOTE_IMAGES=8

class Sources(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True);self.assets={}
    def handle_starttag(self,tag,attrs):
        if tag!="img":return
        src=dict(attrs).get("src","")
        match=DATA.fullmatch(src)
        if not match:return
        mime,encoded=match.groups()
        try:data=base64.b64decode(encoded,validate=True)
        except ValueError:return
        if not 0<len(data)<=MAX_IMAGE or not data.startswith(MIME[mime]):return
        self.assets[sha256(data).hexdigest()]=(mime,data)

class Markers(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True);self.depth=0;self.markers=[];self.tags=[]
    def handle_starttag(self,tag,attrs):
        if tag=="blockquote":self.depth+=1
        if tag!="img":return
        if len([k for k,v in attrs if k=="src"])!=1:raise ValueError("quote image source ambiguous")
        src=dict(attrs).get("src","")
        mark=MARKER.fullmatch(src)
        if not mark:
            if signature_icon_name(src):return
            raise ValueError("unapproved outgoing image source")
        if self.depth<=0 or mark[1] in self.markers:raise ValueError("quote marker placement or duplicate invalid")
        self.markers.append(mark[1]);self.tags.append(self.get_starttag_text())
    def handle_endtag(self,tag):
        if tag=="blockquote":
            self.depth-=1
            if self.depth<0:raise ValueError("invalid quote nesting")
    def close(self):
        super().close()
        if self.depth!=0:raise ValueError("unclosed quote")

def original_quote_assets(original):
    """Only images already rendered from exact canonical MIME CID parts."""
    html=safe_message_html(original)
    if not html:return {}
    parser=Sources();parser.feed(html);parser.close()
    return parser.assets

def resolve_quote(body_html,original):
    """Resolve requested digest markers exclusively from exact original.
    Returns HTML preserving all non-src bytes and source-derived inline MIME
    descriptors for canonical worker use, never accepts caller attachment bytes.
    """
    if not isinstance(body_html,str) or len(body_html.encode("utf-8"))>250000:
        raise ValueError("quote HTML too large")
    parser=Markers();parser.feed(body_html);parser.close()
    if len(parser.markers)>MAX_QUOTE_IMAGES:raise ValueError("too many quoted images")
    if not parser.markers:return body_html,[]
    assets=original_quote_assets(original);total=0;parts=[];cids=set()
    for digest in parser.markers:
        if digest not in assets:raise ValueError("quoted image not in authorized original")
        mime,raw=assets[digest];total+=len(raw)
        if total>MAX_IMAGES:raise ValueError("quoted image budget exceeded")
        cid="byl-"+digest[:32]+"@inline.local"
        if cid in cids:raise ValueError("quoted image identity collision")
        cids.add(cid)
        marker="cid:byl-quote-"+digest+"@inline.local"
        # Only src attribute replacement. HTMLParser already proved one marker
        # image in a blockquote; any duplicate string elsewhere is rejected.
        pattern=re.compile(r"(\bsrc\s*=\s*['\"])"+re.escape(marker)+r"(['\"])")
        body_html, count=pattern.subn(lambda m:m[1]+"cid:"+cid+m[2],body_html)
        if count!=1 or marker in body_html:raise ValueError("invalid quote marker representation")
        parts.append({"cid":cid,"mime":mime,"raw":raw,"sha256":digest})
    return body_html,parts

def prepare_source_bound_intent(message, *, original=None):
    """Validate marker-only HTML without accessing any source at ingress.
    The returned JSON is an unsent sealed intent, not authorization to send.
    """
    if not isinstance(message,dict) or set(message)!={"to","subject","body","body_html"} or not isinstance(message["to"],list) or len(message["to"])!=1:
        raise ValueError("wrong source-bound sender envelope")
    html=message["body_html"]
    if not isinstance(html,str) or len(html.encode("utf-8"))>250000:raise ValueError("quote HTML too large")
    parser=Markers();parser.feed(html);parser.close()
    if not 1<=len(parser.markers)<=MAX_QUOTE_IMAGES:raise ValueError("source-bound quote markers required")
    from mail_outbound_html import validate_outbound_html
    ids={"byl-quote-"+digest+"@inline.local" for digest in parser.markers}
    validate_outbound_html(html,ids,quote_inline_ids=ids)
    masked=html
    for tag in parser.tags:
        if not isinstance(tag,str) or masked.count(tag)!=1:raise ValueError("invalid quote marker representation")
        masked=masked.replace(tag,"<span>[quoted image]</span>",1)
    from protocols import prepare
    validated=json.loads(prepare(dict(message,body_html=masked),original))
    validated["body_html"]=html
    return validated

def render_source_bound_mime(sender,job,message,original,*,reply=False):
    """Worker-only full MIME construction after exact original authorization.
    No caller attachment bytes or additional recipient fields accepted.
    """
    if sender!="vita@beyourlover.com" or not re.fullmatch(r"[a-f0-9]{32}",job):
        raise ValueError("wrong source-bound sender")
    validated=prepare_source_bound_intent(message,original=original if reply else None)
    html,parts=resolve_quote(validated["body_html"],original)
    ids={p["cid"] for p in parts}
    from mail_outbound_html import validate_outbound_html,embed_company_signature_assets
    from protocols import MAX_MESSAGE
    validate_outbound_html(html,ids,quote_inline_ids=ids)
    msg=EmailMessage(policy=policy.SMTP)
    msg["From"]=sender;msg["To"]=", ".join(validated["to"])
    msg["Subject"]=validated["subject"];msg["Message-ID"]="<"+job+"@beyourlover.com>";msg["Date"]=formatdate(localtime=False)
    if reply:
        msg["In-Reply-To"]=validated["reply"];msg["References"]=" ".join(validated["references"])
    msg.set_content(validated["body"])
    body,signature=embed_company_signature_assets(html)
    msg.add_alternative(body,subtype="html")
    part=msg.get_body(("html",))
    for cid,data in signature:
        part.add_related(data,maintype="image",subtype="png",cid="<"+cid+">",disposition="inline")
    for asset in parts:
        part.add_related(asset["raw"],maintype="image",subtype=asset["mime"].split("/")[1],cid="<"+asset["cid"]+">",disposition="inline")
    raw=msg.as_bytes(policy=policy.SMTP)
    if len(raw)>MAX_MESSAGE:raise ValueError("message too large")
    return validated["to"],raw
