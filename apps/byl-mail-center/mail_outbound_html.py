"""Strict, byte-preserving validator for confirmed outbound email HTML.

Inbound HTML is sanitized separately. Outbound HTML is supplied by the verified
composer, accepted only within this inert subset, and never rewritten after
confirmation. Only verified fixed company PNGs inside the composer-marked
signature are allowed; only separately validated raster MIME attachments may be referenced by CID.
All quote/data/arbitrary remote images remain blocked.
No forms, scripts or external CSS.
"""
from html.parser import HTMLParser
from html import escape
import re
from urllib.parse import urlsplit
from mail_html import TAGS, VOID, SIZE, STYLE, PROPS, safe_style, signature_icon_name, signature_icon_data, signature_icon_cid
import base64

MAX_OUTBOUND_HTML = 250_000
ALLOWED_TAGS = TAGS
TEXT_ATTRS = {"title", "alt"}
SIZE_ATTRS = {"width", "height", "border", "colspan", "rowspan", "cellspacing", "cellpadding"}
STYLE_ATTRS = {"bgcolor", "color", "face", "size"}

SIGNATURE_ICON_BASE = "https://www.beyourlover.com/wp-content/uploads/2025/08/"
SIGNATURE_ICON_NAMES = ("email-icon01.png", "email-icon02.png", "email-icon03.png", "email-icon04.png",
                        "email-icon05.png", "email-icon06.png", "email-icon07.png")
SIGNATURE_ICON_URLS = frozenset(SIGNATURE_ICON_BASE + name for name in SIGNATURE_ICON_NAMES)
SIGNATURE_LAYOUT_VALUES = {
    "display": {"block","inline","inline-block","flex","inline-flex","table","table-row","table-cell"},
    "align-items": {"center","start","end","flex-start","flex-end","baseline","stretch"},
    "align-self": {"auto","center","start","end","flex-start","flex-end","baseline","stretch"},
    "justify-content": {"center","start","end","flex-start","flex-end","space-between","space-around","space-evenly"},
    "flex-direction": {"row","row-reverse","column","column-reverse"},
    "flex-wrap": {"nowrap","wrap","wrap-reverse"},
}

def signature_layout(key, value):
    v = value.lower()
    if key in SIGNATURE_LAYOUT_VALUES:
        return v in SIGNATURE_LAYOUT_VALUES[key]
    length = r"[0-9]{1,3}(?:\.[0-9]{1,2})?(?:px|pt|em|rem|%)"
    if key in {"gap","row-gap","column-gap"}:
        return bool(re.fullmatch(r"(?:0|"+length+r")(?: (?:0|"+length+r"))?",v))
    if key in {"flex-grow","flex-shrink"}:
        return bool(re.fullmatch(r"[0-9]{1,2}(?:\.[0-9]{1,3})?",v))
    if key == "flex-basis":
        return v in {"auto","content","0"} or bool(re.fullmatch(length,v))
    if key == "flex":
        number = r"[0-9]{1,2}(?:\.[0-9]{1,3})?"
        return v in {"auto","none","initial"} or bool(re.fullmatch(number+r"(?: "+number+r")?(?: (?:auto|0|"+length+r"))?",v))
    return False

def safe_signature_style(value):
    # Keep inbound projection and ordinary outgoing style rules unchanged.
    # Match the ERP signature canonicalizer's limited additional layout styles.
    result = []
    for item in value[:16384].split(";"):
        key, sep, val = item.partition(":")
        key, val = key.strip().lower(), val.strip()
        if (sep and (key in PROPS or signature_layout(key,val)) and len(val) <= 300 and STYLE.fullmatch(val)
                and not re.search(r"(?i)url|expression|image|javascript|@|\\\\",val)):
            result.append(key + ":" + val)
    return ";".join(result)

class ConfirmedHtml(HTMLParser):
    def __init__(self, inline_ids=(), quote_inline_ids=()):
        super().__init__(convert_charrefs=False)
        self.stack = []
        self.signature_active = False
        self.signature_seen = False
        self.inline_ids = set(inline_ids)
        self.quote_inline_ids = set(quote_inline_ids)
        if not self.quote_inline_ids <= self.inline_ids:raise ValueError("unbound quote inline identity")
        self.inline_seen = set()
    def handle_starttag(self, tag, attrs):
        if tag not in ALLOWED_TAGS or len(self.stack) >= 128:
            raise ValueError("unsupported outgoing HTML")
        signature_node = attrs == [("data-byl-signature", "v1")] and tag == "div" and not self.stack and not self.signature_seen
        if signature_node:
            self.signature_active = True
            self.signature_seen = True
        if tag == "img" and not self.signature_active and any(t == "blockquote" for t, _ in self.stack):
            src=str(dict(attrs).get("src",""))
            if not (src.startswith("cid:") and (signature_icon_name(src) or src[4:] in self.quote_inline_ids)):
                raise ValueError("image inside outgoing quote")
        seen = set()
        for name, value in attrs:
            if name in seen or not isinstance(value, str):
                raise ValueError("invalid outgoing attribute")
            seen.add(name)
            if signature_node and name == "data-byl-signature":
                continue
            if tag == "img" and name == "src":
                if self.signature_active and value in SIGNATURE_ICON_URLS:
                    continue
                if value.startswith("cid:") and signature_icon_name(value):
                    continue
                if not self.signature_active and value.startswith("cid:") and value[4:] in self.inline_ids and value[4:] not in self.inline_seen:
                    self.inline_seen.add(value[4:])
                    continue
                raise ValueError("unvalidated outgoing image source")
            if name in TEXT_ATTRS and len(value) <= 512:
                continue
            if name in SIZE_ATTRS and SIZE.fullmatch(value):
                continue
            if name in STYLE_ATTRS and len(value) <= 128 and STYLE.fullmatch(value):
                continue
            if name == "style" and len(value) <= 16384 and (safe_signature_style(value) if self.signature_active else safe_style(value)) == value:
                continue
            if name in {"align", "valign"} and value.lower() in {"left","right","center","justify","top","middle","bottom","baseline"}:
                continue
            if tag == "a" and name == "href" and len(value) <= 2048 and not any(ord(c) < 32 or c.isspace() or c == "\\" for c in value):
                url = urlsplit(value)
                if url.scheme in {"https","http"} and url.hostname and url.username is None and url.password is None:
                    continue
            raise ValueError("unsafe outgoing attribute")
        if tag == "a" and "href" not in seen:
            raise ValueError("missing link target")
        if tag == "img" and "src" not in seen:
            raise ValueError("missing signature image source")
        if tag not in VOID:
            self.stack.append((tag,signature_node))
    def handle_endtag(self, tag):
        if not self.stack:
            raise ValueError("invalid outgoing HTML nesting")
        opened, signature_node = self.stack.pop()
        if opened != tag:
            raise ValueError("invalid outgoing HTML nesting")
        if signature_node:
            self.signature_active = False
    def handle_startendtag(self, tag, attrs):
        if tag not in VOID:
            raise ValueError("invalid outgoing self-close")
        self.handle_starttag(tag,attrs)
    def handle_data(self, data):
        if "<" in data:
            raise ValueError("raw markup in outgoing text")
    def handle_comment(self, data):
        raise ValueError("unsupported outgoing HTML comment")
    def handle_decl(self, decl):
        raise ValueError("unsupported outgoing declaration")
    def unknown_decl(self, data):
        raise ValueError("unsupported outgoing declaration")
    def handle_pi(self, data):
        raise ValueError("unsupported outgoing processing instruction")

def validate_outbound_html(value, inline_ids=(), *, quote_inline_ids=()):
    if not isinstance(value, str) or not value.strip() or "\x00" in value or len(value.encode("utf-8")) > MAX_OUTBOUND_HTML:
        raise ValueError("invalid outgoing HTML length")
    parser = ConfirmedHtml(inline_ids, quote_inline_ids)
    parser.feed(value)
    parser.close()
    if parser.stack:
        raise ValueError("unclosed outgoing HTML")
    if parser.inline_seen != parser.inline_ids:
        raise ValueError("unreferenced inline image")
    return value


def text_html_block(text):
    """Same deterministic text signature projection as the composer."""
    chunks=re.split(r'(https?://[^\s<>"\']+)',text.replace("\r\n","\n").replace("\r","\n"),flags=re.I)
    output=[]
    for i,part in enumerate(chunks):
        safe=escape(part,quote=True)
        if i%2:
            try:
                url=urlsplit(part)
                if len(part)<=2048 and url.scheme in {"http","https"} and url.hostname and url.username is None and url.password is None and "\\" not in part:
                    output.append('<a href="'+safe+'">'+safe+'</a>')
                    continue
            except ValueError:
                pass
        output.append(safe.replace("\n","<br>"))
    return '<div style="white-space:pre-wrap;overflow-wrap:anywhere">'+"".join(output)+"</div>"


def embed_company_signature_assets(html):
    """Translate only approved brand raster image tags to deterministic MIME CID.
    The confirmed body remains immutable; MIME transport uses local static pixels.
    """
    edits=[]; names=[]
    offsets=[0]
    for line in html.splitlines(keepends=True):offsets.append(offsets[-1]+len(line))
    class Assets(HTMLParser):
        def handle_starttag(self,tag,attrs):
            if tag!="img":return
            source=dict(attrs).get("src","")
            name=signature_icon_name(source)
            if not name:return
            if name not in names:names.append(name)
            line,col=self.getpos();start=offsets[line-1]+col
            old=self.get_starttag_text()
            replacement="<img"+"".join(" "+k+'="'+escape("cid:"+signature_icon_cid(name) if k=="src" else v,quote=True)+'"' for k,v in attrs)+">"
            edits.append((start,start+len(old),replacement))
        def handle_startendtag(self,tag,attrs):self.handle_starttag(tag,attrs)
    parser=Assets();parser.feed(html);parser.close()
    for start,end,replacement in reversed(edits):html=html[:start]+replacement+html[end:]
    return html,[(signature_icon_cid(name),base64.b64decode(signature_icon_data(name).split(",",1)[1],validate=True)) for name in names]
