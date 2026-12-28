"""Inert, bounded HTML projection for an already ACL-authorized message."""
from html import escape
from html.parser import HTMLParser
from urllib.parse import unquote, urlsplit
from pathlib import Path
import json
import ipaddress
import base64
import re

MAX_HTML = 500_000
MAX_IMAGE = 512 * 1024
MAX_IMAGES = 1024 * 1024
TAGS = set("div p br span table thead tbody tfoot tr td th caption colgroup col h1 h2 h3 h4 h5 h6 ul ol li b strong em i u s small big sup sub blockquote pre code hr center font a img".split())
VOID = {"br", "hr", "img", "col"}
DROP = {"head", "script", "style", "iframe", "object", "embed", "svg", "math", "audio", "video", "template", "form", "button", "select", "textarea", "input"}
PROPS = set(("color background-color border border-color border-style border-width border-top border-bottom border-left border-right border-collapse border-spacing border-radius "
             "font font-size font-family font-weight font-style line-height text-align text-decoration vertical-align "
             "padding padding-top padding-bottom padding-left padding-right margin margin-top margin-bottom margin-left margin-right "
             "width min-width max-width height max-height white-space word-break overflow-wrap list-style-type").split())
STYLE = re.compile(r"^[a-zA-Z0-9 #.,%()'\-/+]*$")
SIZE = re.compile(r"^[0-9]{1,4}%?$")
CID = re.compile(r"^[A-Za-z0-9._@+%=-]{1,255}$")
MIME = {"image/png": b"\x89PNG\r\n\x1a\n", "image/jpeg": b"\xff\xd8\xff", "image/gif": b"GIF8", "image/webp": b"RIFF"}


# Fixed company PNGs obtained from the owner's same-path LOCAL WordPress assets.
# No live network request is performed when parsing or rendering an email.
_SIGNATURE_ICONS = json.loads((Path(__file__).with_name("signature_icons.json")).read_text(encoding="utf-8"))
SIGNATURE_ICON_PREFIX = "byl-signature-"
SIGNATURE_ICON_SUFFIX = "@signature.local"
SIGNATURE_ICON_PATH = "/wp-content/uploads/2025/08/"
def signature_icon_name(src):
    if src.startswith("cid:"+SIGNATURE_ICON_PREFIX) and src.endswith(SIGNATURE_ICON_SUFFIX):
        name=src[len("cid:"+SIGNATURE_ICON_PREFIX):-len(SIGNATURE_ICON_SUFFIX)]
        return name if name in _SIGNATURE_ICONS else None
    for host in ("www.beyourlover.com","beyourlover.com"):
        for scheme in ("https","http"):
            prefix=scheme+"://"+host+SIGNATURE_ICON_PATH
            if src.startswith(prefix) and src[len(prefix):] in _SIGNATURE_ICONS:
                return src[len(prefix):]
    return None

def signature_icon_cid(name):
    if name not in _SIGNATURE_ICONS:raise ValueError("unknown signature icon")
    return SIGNATURE_ICON_PREFIX+name+SIGNATURE_ICON_SUFFIX

def signature_icon_data(name):
    return _SIGNATURE_ICONS.get(name)

def safe_remote_image(src):
    # URL metadata only, never fetched by the server. Explicit client action required.
    if len(src)>2048 or any(ord(c)<33 or ord(c)==127 or c=="\\" for c in src):return None
    try:
        u=urlsplit(src)
        host=u.hostname or ""
        if u.scheme!="https" or u.username is not None or u.password is not None or u.port not in (None,443) or u.fragment:return None
        if not re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9.-]*\.[a-zA-Z]{2,63}",host) or host.endswith((".localhost",".local",".internal",".lan",".test",".invalid")):return None
        try:ipaddress.ip_address(host);return None
        except ValueError:pass
        return src
    except ValueError:return None


def safe_style(value):
    result = []
    for item in value[:16384].split(";"):
        key, sep, val = item.partition(":")
        key, val = key.strip().lower(), val.strip()
        if (sep and key in PROPS and len(val) <= 300 and STYLE.fullmatch(val)
                and not re.search(r"(?i)url|expression|image|javascript|@|\\\\", val)):
            result.append(key + ":" + val)
    return ";".join(result)


def inline_images(parsed):
    """Inline only MIME CID raster parts; unrelated attachments never embedded."""
    images, duplicate = {}, set()
    budget = MAX_IMAGES
    def walk(part):
        if part.get_content_type() == "message/rfc822" or part.get_content_disposition() == "attachment":
            return
        if part.is_multipart():
            for child in part.iter_parts():
                yield from walk(child)
        else:
            yield part
    for part in walk(parsed):
        kind = part.get_content_type()
        cid = str(part.get("Content-ID", "")).strip().strip("<>")
        if kind not in MIME or not CID.fullmatch(cid):
            continue
        if cid in images or cid in duplicate:
            duplicate.add(cid)
            images.pop(cid, None)
            continue
        data = part.get_payload(decode=True)
        if not isinstance(data, bytes) or not 0 < len(data) <= min(MAX_IMAGE, budget) or not data.startswith(MIME[kind]):
            continue
        if kind == "image/webp" and data[8:12] != b"WEBP":
            continue
        budget -= len(data)
        images[cid] = "data:" + kind + ";base64," + base64.b64encode(data).decode("ascii")
    return images


class InertHtml(HTMLParser):
    def __init__(self, images):
        super().__init__(convert_charrefs=True)
        self.images = images
        self.output, self.stack, self.hidden = [], [], []
        self.used_images = set()

    def handle_starttag(self, tag, attrs):
        if len(self.stack) + len(self.hidden) >= 128:
            raise ValueError("HTML nesting exceeds preview limit")
        if self.hidden:
            if tag in DROP and tag not in {"input", "embed"}:
                self.hidden.append(tag)
            return
        if tag in DROP:
            if tag not in {"input", "embed"}:
                self.hidden.append(tag)
            return
        if tag == "body":
            tag = "div"
        if tag not in TAGS:
            return
        attrs = dict(attrs)
        out = {}
        for name in ("title", "alt"):
            if isinstance(attrs.get(name), str):
                out[name] = attrs[name][:512]
        for name in ("width", "height", "border", "colspan", "rowspan", "cellspacing", "cellpadding"):
            if SIZE.fullmatch(str(attrs.get(name, ""))):
                out[name] = attrs[name]
        for name in ("align", "valign"):
            if str(attrs.get(name, "")).lower() in {"left","right","center","justify","top","middle","bottom","baseline"}:
                out[name] = attrs[name]
        for name in ("bgcolor", "color", "face", "size"):
            if STYLE.fullmatch(str(attrs.get(name, ""))) and attrs.get(name):
                out[name] = attrs[name][:128]
        style = safe_style(str(attrs.get("style", "")))
        if tag == "a":
            # Preserve link appearance but not external navigation from untrusted mail.
            tag = "span"
            style += ";text-decoration:underline;color:#245c98"
        if tag == "img":
            src = str(attrs.get("src", ""))
            cid = unquote(src[4:]).strip("<>") if src[:4].lower() == "cid:" else ""
            if cid in self.images and (cid not in self.used_images or ((icon:=signature_icon_name(src)) and self.images[cid]==signature_icon_data(icon))):
                self.used_images.add(cid)
                icon=signature_icon_name(src)
                if icon and self.images[cid]==signature_icon_data(icon):out["data-byl-signature-icon"]=icon
                else:out["src"] = self.images[cid]
            elif (icon:=signature_icon_name(src)) and not cid:
                out["data-byl-signature-icon"]=icon
            elif (remote:=safe_remote_image(src)):
                self.output.append('<span data-byl-remote-image="'+escape(remote,quote=True)+'">'+escape(out.get("alt","[外部图片已阻止]"))+'</span>')
                return
            else:
                self.output.append("<span>" + escape(out.get("alt", "[image blocked]")) + "</span>")
                return
        if style:
            out["style"] = style.lstrip(";")
        self.output.append("<" + tag + "".join(" " + k + '="' + escape(v, quote=True) + '"' for k, v in out.items()) + ">")
        if tag not in VOID:
            self.stack.append(tag)

    def handle_endtag(self, tag):
        if self.hidden:
            if tag == self.hidden[-1]:
                self.hidden.pop()
            return
        if tag == "a":
            tag = "span"
        if tag == "body":
            tag = "div"
        if tag not in self.stack:
            return
        while self.stack:
            opened = self.stack.pop()
            self.output.append("</" + opened + ">")
            if opened == tag:
                break

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)
        if tag not in VOID:
            self.handle_endtag(tag)

    def handle_data(self, data):
        if not self.hidden:
            self.output.append(escape(data))

    def result(self):
        return "".join(self.output) + "".join("</" + tag + ">" for tag in reversed(self.stack))


def safe_message_html(parsed, *, allow_inline_images=True):
    part = parsed.get_body(preferencelist=("html",))
    if not part:
        return None
    try:
        value = part.get_content()
        if not isinstance(value, str) or not value.strip() or len(value) > MAX_HTML:
            return None
        parser = InertHtml(inline_images(parsed) if allow_inline_images else {})
        parser.feed(value)
        parser.close()
        result = parser.result()
        return result if result.strip() and len(result.encode("utf-8")) <= MAX_HTML + 2 * MAX_IMAGES else None
    except (ValueError, LookupError, UnicodeError, AssertionError, RecursionError):
        return None
