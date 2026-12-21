"""Strict, byte-preserving validator for confirmed outbound email HTML.

Inbound HTML is sanitized separately. Outbound HTML is supplied by the verified
composer, accepted only within this inert subset, and never rewritten after
confirmation. No images (including CID/data), forms, scripts or external CSS.
"""
from html.parser import HTMLParser
from html import escape
import re
from urllib.parse import urlsplit
from mail_html import TAGS, VOID, SIZE, STYLE, safe_style

MAX_OUTBOUND_HTML = 250_000
ALLOWED_TAGS = TAGS - {"img"}
TEXT_ATTRS = {"title", "alt"}
SIZE_ATTRS = {"width", "height", "border", "colspan", "rowspan", "cellspacing", "cellpadding"}
STYLE_ATTRS = {"bgcolor", "color", "face", "size"}

class ConfirmedHtml(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=False)
        self.stack = []
    def handle_starttag(self, tag, attrs):
        if tag not in ALLOWED_TAGS or len(self.stack) >= 128:
            raise ValueError("unsupported outgoing HTML")
        seen = set()
        for name, value in attrs:
            if name in seen or not isinstance(value, str):
                raise ValueError("invalid outgoing attribute")
            seen.add(name)
            if name in TEXT_ATTRS and len(value) <= 512:
                continue
            if name in SIZE_ATTRS and SIZE.fullmatch(value):
                continue
            if name in STYLE_ATTRS and len(value) <= 128 and STYLE.fullmatch(value):
                continue
            if name == "style" and len(value) <= 16384 and safe_style(value) == value:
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
        if tag not in VOID:
            self.stack.append(tag)
    def handle_endtag(self, tag):
        if not self.stack or self.stack.pop() != tag:
            raise ValueError("invalid outgoing HTML nesting")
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

def validate_outbound_html(value):
    if not isinstance(value, str) or not value.strip() or "\x00" in value or len(value.encode("utf-8")) > MAX_OUTBOUND_HTML:
        raise ValueError("invalid outgoing HTML length")
    parser = ConfirmedHtml()
    parser.feed(value)
    parser.close()
    if parser.stack:
        raise ValueError("unclosed outgoing HTML")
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
