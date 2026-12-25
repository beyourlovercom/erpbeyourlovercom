"""Tencent protocol adapters. Real network is disabled unless explicitly enabled by caller."""
import base64
import binascii
from datetime import date
from email import policy
from email.message import EmailMessage
from email.utils import formatdate
import imaplib
import json
import re
import smtplib
import ssl
from mail_store import MAX_ATTACHMENT, MAX_MESSAGE, canonical, exact_mid, parse_message, MID, checked_id

ADDRESS = re.compile(r"[A-Za-z0-9.!#$%&'*+/=?^_{}|~-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,63}")
IMAP_HOST, IMAP_PORT = "imap.exmail.qq.com", 993
SMTP_HOST, SMTP_PORT = "smtp.exmail.qq.com", 465
TIMEOUT = 15
MAX_RECIPIENTS = 20

def strict_fields(data, required, optional=()):
    if not isinstance(data, dict) or set(data) - set(required) - set(optional) or set(required) - set(data):
        raise ValueError("invalid request fields")

def header(value, limit):
    if not isinstance(value, str) or not value.strip() or len(value) > limit or any(c in value for c in "\r\n\x00"):
        raise ValueError("invalid header")
    return value

def address(value):
    if not isinstance(value, str) or len(value) > 254 or not ADDRESS.fullmatch(value):
        raise ValueError("invalid recipient")
    return value

def b64_decode(value, limit):
    if not isinstance(value, str) or len(value) > ((limit + 2) // 3) * 4:
        raise ValueError("invalid encoded size")
    try:
        raw = base64.b64decode(value, validate=True)
    except (ValueError, binascii.Error):
        raise ValueError("invalid encoded bytes") from None
    if len(raw) > limit:
        raise ValueError("invalid encoded size")
    return raw

def prepare(data, parent=None):
    """Canonical validated send payload. Caller resolves any reply parent under ACL."""
    strict_fields(data, ("to", "subject", "body"), ("cc", "bcc", "attachments", "body_html"))
    result = {}
    seen = set()
    for field in ("to", "cc", "bcc"):
        values = data.get(field, [])
        if not isinstance(values, list):
            raise ValueError("invalid recipients")
        result[field] = []
        for val in values:
            val = address(val)
            # Do not silently hide accidentally repeated recipient.
            if val.lower() in seen:
                raise ValueError("duplicate recipient")
            seen.add(val.lower())
            result[field].append(val)
    if not result["to"] or len(seen) > MAX_RECIPIENTS:
        raise ValueError("recipient count out of range")
    result["subject"] = header(data["subject"], 250)
    body = data["body"]
    if not isinstance(body, str) or "\x00" in body or len(body.encode("utf-8")) > 250000:
        raise ValueError("invalid body")
    result["body"] = body
    if "body_html" in data:
        from mail_outbound_html import validate_outbound_html
        result["body_html"] = validate_outbound_html(data["body_html"])
    result["attachments"] = []
    items = data.get("attachments", [])
    if not isinstance(items, list) or len(items) > 8:
        raise ValueError("invalid attachments")
    total = 0
    for item in items:
        strict_fields(item, ("name", "data"))
        name = header(item["name"], 200)
        if "/" in name or "\\" in name or name in (".", ".."):
            raise ValueError("invalid filename")
        raw = b64_decode(item["data"], MAX_ATTACHMENT)
        total += len(raw)
        if total > MAX_ATTACHMENT:
            raise ValueError("attachment total too large")
        result["attachments"].append({"name": name, "data": base64.b64encode(raw).decode("ascii")})
    if not body.strip() and not items:
        raise ValueError("empty content")
    if parent is not None:
        mid = exact_mid(parent.get("Message-ID"))
        if not mid:
            raise ValueError("reply parent has no reliable Message-ID")
        refs = MID.findall(str(parent.get("References", "")))[-20:]
        result["reply"] = mid
        result["references"] = list(dict.fromkeys(refs + [mid]))
    return canonical(result)

def envelope(sender, job, payload):
    """Build RFC message from immutable validated payload; no user-controlled From/BCC header."""
    checked_id(job)
    address(sender)
    obj = json.loads(payload)
    base = {k: v for k, v in obj.items() if k not in ("reply", "references")}
    validated = json.loads(prepare(base))
    if "reply" in obj or "references" in obj:
        refs = obj.get("references")
        if not exact_mid(obj.get("reply")) or not isinstance(refs, list) or len(refs) > 21 or not all(exact_mid(v) for v in refs):
            raise ValueError("invalid reply references")
    msg = EmailMessage(policy=policy.SMTP)
    msg["From"] = sender
    msg["To"] = ", ".join(validated["to"])
    if validated["cc"]:
        msg["Cc"] = ", ".join(validated["cc"])
    msg["Subject"] = validated["subject"]
    msg["Message-ID"] = "<" + job + "@" + sender.split("@", 1)[1] + ">"
    msg["Date"] = formatdate(localtime=False)
    if "reply" in obj:
        msg["In-Reply-To"] = obj["reply"]
        msg["References"] = " ".join(obj["references"])
    msg.set_content(validated["body"])
    if "body_html" in validated:
        msg.add_alternative(validated["body_html"], subtype="html")
    for item in validated["attachments"]:
        msg.add_attachment(b64_decode(item["data"], MAX_ATTACHMENT),
                           maintype="application", subtype="octet-stream", filename=item["name"])
    raw = msg.as_bytes(policy=policy.SMTP)
    if len(raw) > MAX_MESSAGE:
        raise ValueError("message too large")
    return validated["to"] + validated["cc"] + validated["bcc"], raw

def tls_context():
    ctx = ssl.create_default_context()
    ctx.minimum_version = ssl.TLSVersion.TLSv1_2
    return ctx

def smtp_send(credentials, job, payload, factory=None, allow_network=False, guard=None):
    """Conservative all-recipient transaction. No retries; post-DATA ambiguity is terminal."""
    if factory is None and not allow_network:
        raise PermissionError("real SMTP disabled")
    sender = address(credentials["address"])
    recipients, raw = envelope(sender, job, payload)
    factory = factory or smtplib.SMTP_SSL
    guard=guard or (lambda:None)
    client, data_started = None, False
    try:
        guard()
        client = factory(SMTP_HOST, SMTP_PORT, timeout=TIMEOUT, context=tls_context())
        client.ehlo_or_helo_if_needed()
        guard()
        client.login(sender, credentials["password"])
        guard()
        code, _ = client.mail(sender)
        if code != 250:
            return "failed"
        for recipient in recipients:
            guard()
            code, _ = client.rcpt(recipient)
            if code not in (250, 251, 252):
                # No DATA has been submitted, so no partial recipient delivery.
                return "failed"
        guard()
        data_started = True
        code, _ = client.data(raw)
        if code == 250:
            return "accepted"
        return "failed" if 400 <= code <= 599 else "uncertain"
    except smtplib.SMTPDataError as exc:
        # Explicit server refusal is evidence; generic disconnect/timeout is not.
        return "failed" if 400 <= exc.smtp_code <= 599 else "uncertain"
    except (OSError, smtplib.SMTPException):
        return "uncertain" if data_started else "failed"
    finally:
        if client is not None:
            try:
                client.close()
            except Exception:
                pass

def send_one(store, job, factory=None, allow_network=False, guard=None):
    if factory is None and not allow_network:
        raise PermissionError("real SMTP disabled")
    if allow_network and not callable(guard):
        raise PermissionError("live send requires runtime approval")
    guard=guard or (lambda:None)
    guard()
    if not store.claim(job):
        return None
    try:
        _, _, payload, credentials = store.worker_job(job)
        outcome = smtp_send(credentials, job, payload, factory, allow_network, guard=guard)
    except (ValueError, PermissionError, KeyError):
        outcome = "failed"
    # Unexpected faults leave 'sending' for exclusive-stop uncertain recovery.
    store.finish(job, outcome)
    return outcome

def ok(response):
    status, data = response
    if status != "OK":
        raise RuntimeError("IMAP operation rejected")
    return data

def sent_folder(lines):
    # Some providers expose a localized mailbox without a SPECIAL-USE flag.
    known = {"Sent", "Sent Messages", "Sent Items", "Sent Mail", "&XfJT0ZAB-",
             "&XfJT0ZABkK5O9g-", "&XfJT0ZCuTvY-", "&XfJT0ZABdoSQrk72-"}
    candidates = set()
    for line in lines or ():
        if not isinstance(line, bytes):
            continue
        match = re.fullmatch(rb'\(([^)]*)\)\s+(?:"[^"]*"|NIL)\s+(?:"([^"]+)"|([^ ]+))', line.strip())
        if not match:
            continue
        flags = match[1].lower().split()
        name = match[2] or match[3]
        if b"\\noselect" in flags or not re.fullmatch(rb"[a-zA-Z0-9 &+,._/-]{1,120}", name):
            continue
        name = name.decode("ascii")
        if b"\\sent" in flags:
            return name
        if name in known:
            candidates.add(name)
    return next(iter(candidates)) if len(candidates) == 1 else "Sent"


class SyncFailure(RuntimeError):
    """Only fixed stage codes cross the service boundary."""
    def __init__(self, stage):
        super().__init__(stage)
        self.stage = stage


class BoundedIMAP(imaplib.IMAP4_SSL):
    def read(self, size):
        # imaplib uses read() for response literals. Stop before allocating
        # an oversized literal even when RFC822.SIZE was understated.
        if size > MAX_MESSAGE:
            self.shutdown()
            raise SyncFailure("imap_message_too_large")
        return super().read(size)


def sync_folder(store, mailbox, folder="INBOX", since=None, limit=25, factory=None, allow_network=False, guard=None, activation=None):
    """Read-only one bounded page. Single sync worker per mailbox/folder required.
    First sync requires explicit date. No implicit all-mail import, no STORE/EXPUNGE.
    """
    if factory is None and not allow_network:
        raise PermissionError("real IMAP disabled")
    if not isinstance(folder, str) or not re.fullmatch(r"[A-Za-z0-9 _./-]{1,120}", folder) or type(limit) is not int or not 1 <= limit <= 50:
        raise ValueError("invalid sync settings")
    if since is not None and type(since) is not date:
        raise ValueError("invalid initial date")
    if allow_network and not callable(guard):
        raise PermissionError("live sync requires runtime approval")
    guard=guard or (lambda:None)
    guard()
    credentials = store.worker_credentials(mailbox)
    guard()
    factory = factory or BoundedIMAP
    client = factory(IMAP_HOST, IMAP_PORT, ssl_context=tls_context(), timeout=TIMEOUT)
    try:
        guard()
        stage = "login"
        ok(client.login(credentials["address"], credentials["password"]))
        guard()
        stage = "list"
        remote = folder
        if folder == "Sent" and hasattr(client, "list"):
            status, lines = client.list()
            if status == "OK":
                remote = sent_folder(lines)
            guard()
        stage = "select_" + ("mapped" if remote != folder else "default")
        ok(client.select('"' + remote + '"', readonly=True))
        stage = "uidvalidity"
        tag, values = client.response("UIDVALIDITY")
        if tag != "UIDVALIDITY" or not values or not isinstance(values[-1], bytes) or not values[-1].isdigit():
            raise RuntimeError("missing UIDVALIDITY")
        epoch = int(values[-1])
        guard()
        if activation is not None and epoch != activation.epoch:
            raise SyncFailure("imap_activation_epoch_changed")
        last, floor = store.observe_epoch(mailbox, folder, epoch, since.isoformat() if since else None)
        floor = date.fromisoformat(floor)
        month = ("Jan","Feb","Mar","Apr","May","Jun","Jul","Aug","Sep","Oct","Nov","Dec")[floor.month-1]
        # Use the provider-supported date predicate and apply the local UID
        # boundary before fetching. Never request unrestricted history.
        stage = "search"
        criteria = ["SINCE", f"{floor.day:02d}-{month}-{floor.year}"]
        if activation is not None:
            bound = max(last, activation.floor)
            if bound >= 4294967295:
                return {"epoch": epoch, "processed": 0, "more": False}
            criteria = ["UID", f"{bound + 1}:*"]
        guard()
        data = ok(client.uid("SEARCH", None, *criteria))
        if not data or not isinstance(data[0], bytes):
            raise RuntimeError("invalid UID search")
        if activation is not None:
            tokens = data[0].split()
            if any(not token.isdigit() for token in tokens):
                raise SyncFailure("imap_activation_bad_uid")
            ids = activation.new_uids(epoch, last, [int(token) for token in tokens], 50)
            # A full page may have successors; one harmless extra poll is safe.
            saturation = len(ids) == 50
        else:
            ids = sorted(set(int(x) for x in data[0].split() if x.isdigit() and int(x) > last))
            saturation = False
        count = 0
        for offset, uid in enumerate(ids[:limit]):
            guard()
            stage = "fetch_size"
            metadata = ok(client.uid("FETCH", str(uid), "(UID RFC822.SIZE)"))
            joined = b" ".join(x for x in metadata if isinstance(x, bytes))
            size = re.search(rb"RFC822\.SIZE\s+(\d+)", joined)
            size_uids = re.findall(rb"\bUID\s+(\d+)", joined, re.I)
            if not size:
                if activation is None:
                    raise RuntimeError("missing size metadata")
                guard()
                store.defer_uid(mailbox, folder, epoch, uid, "imap_body_incomplete")
                continue
            guard()
            try:
                if not size_uids or {int(value) for value in size_uids} != {uid}:
                    raise SyncFailure("imap_body_uid")
                stage = "fetch_body"
                values = ok(client.uid("FETCH", str(uid), "(UID BODY.PEEK[])"))
                bodies = [(i, x) for i, x in enumerate(values or ()) if isinstance(x, tuple)
                          and len(x) == 2 and isinstance(x[0], bytes) and isinstance(x[1], bytes)]
                if len(bodies) != 1:
                    raise SyncFailure("imap_body_incomplete")
                index, (meta, raw) = bodies[0]
                if len(raw) > MAX_MESSAGE:
                    raise SyncFailure("imap_message_too_large")
                literal = re.search(rb"\bBODY\[\]\s+\{(\d+)\}$", meta, re.I)
                tail = values[index+1] if index+1 < len(values) else None
                if (not literal or len(raw) == 0 or len(raw) != int(literal[1])
                    or not isinstance(tail, bytes) or not re.fullmatch(rb"\s*(?:UID\s+\d+\s*)?\)", tail, re.I)):
                    raise SyncFailure("imap_body_incomplete")
                body_uids = re.findall(rb"\bUID\s+(\d+)", meta + b" " + tail, re.I)
                if not body_uids or {int(value) for value in body_uids} != {uid}:
                    raise SyncFailure("imap_body_uid")
                size_mismatch = len(raw) != int(size[1])
            except SyncFailure as exc:
                if exc.stage not in ("imap_body_incomplete","imap_body_uid","imap_message_too_large"):
                    raise
                guard()
                store.defer_uid(mailbox, folder, epoch, uid, exc.stage)
                if exc.stage == "imap_message_too_large":
                    # The size fence may have closed the socket. Start a fresh
                    # session on the next worker step before fetching another UID.
                    return {"epoch": epoch, "processed": count, "more": saturation or offset+1 < len(ids)}
                continue
            guard()
            stage = "persist"
            store.ingest_uid(mailbox, folder, epoch, uid, raw, advance=True, size_mismatch=size_mismatch)
            count += 1
        return {"epoch": epoch, "processed": count, "more": saturation or len(ids) > limit}
    except (PermissionError, ValueError, SyncFailure):
        raise
    except Exception as exc:
        raise SyncFailure("imap_" + stage) from exc
    finally:
        try:
            client.logout()
        except Exception:
            pass

def readable_mail_text(text, html_source=False):
    """Normalize only derived display; never rewrite source MIME."""
    text = text[:250000].replace("\r\n", "\n").replace("\r", "\n")
    # Some providers put escaped HTML whitespace and quote markers in a
    # text/plain part. Require repeated line-position evidence, not a lone
    # literal &nbsp; or &gt; in genuine plain text / code.
    marker = r"&(?:amp;)?(?:gt|#62|#x3e);"
    blank = r"&(?:amp;)?(?:nbsp|#160|#xa0);"
    quoted_lines = len(re.findall(r"(?im)^[ \t]*" + marker, text))
    encoded_blank_lines = len(re.findall(r"(?im)^[ \t]*(?:" + blank + r"[ \t]*)+$", text))
    if not html_source and not (quoted_lines >= 2 or encoded_blank_lines >= 2):
        return text
    text = re.sub(blank, " ", text, flags=re.I).replace("\u00a0", " ")
    text = re.sub(r"(?im)^([ \t]*(?:(?:>|" + marker + r")[ \t]*)+)",
                  lambda m: re.sub(marker, ">", m[0], flags=re.I), text)
    kept = []
    for line in text.split("\n"):
        line = line.rstrip(" \t")
        blank_quote = re.fullmatch(r"[ \t]*(?:>[ \t]*)*", line) is not None
        if blank_quote and kept and re.fullmatch(r"[ \t]*(?:>[ \t]*)*", kept[-1]) is not None:
            # Keep the deepest separator, rather than emitting repeated > lines.
            if line.count(">") > kept[-1].count(">"):
                kept[-1] = line
            continue
        kept.append(line)
    return "\n".join(kept).strip("\n")

def message_preview(raw):
    """Return inert plain text and attachment descriptors. Never render HTML or remote content."""
    parsed = parse_message(raw)
    plain = parsed.get_body(preferencelist=("plain",))
    text = ""
    html_source = False
    if plain:
        try:
            text = plain.get_content()
        except (ValueError, LookupError, UnicodeError):
            text = ""
    if not isinstance(text, str):
        text = ""
    if not text.strip():
        html = parsed.get_body(preferencelist=("html",))
        if html:
            try:
                from html.parser import HTMLParser
                chunks = []
                class BodyText(HTMLParser):
                    hidden = False
                    def handle_starttag(self, tag, attrs):
                        if tag in ("script", "style", "head"):
                            self.hidden = True
                        elif tag in ("p", "br", "li", "div", "tr"):
                            chunks.append("\n")
                    def handle_endtag(self, tag):
                        if tag in ("script", "style", "head"):
                            self.hidden = False
                    def handle_data(self, data):
                        if not self.hidden:
                            chunks.append(data)
                parser = BodyText()
                parser.feed(html.get_content()[:500000])
                parser.close()
                text = "".join(chunks).strip()
                html_source = True
            except (ValueError, LookupError, UnicodeError, AssertionError):
                text = ""
    attachments = []
    for i, part in enumerate(parsed.walk()):
        if part.get_content_disposition() == "attachment" or part.get_filename():
            name = part.get_filename() or "attachment"
            # Names are display metadata only, never filesystem paths.
            name = str(name).replace("\\", "/").split("/")[-1][:200]
            attachments.append({"part": i, "name": name or "attachment", "type": part.get_content_type()})
    return {"date_header":str(parsed.get("Date",""))[:128], "subject": str(parsed.get("Subject", ""))[:1000], "from": str(parsed.get("From", ""))[:2000],
            "to": str(parsed.get("To", ""))[:2000], "message_id": exact_mid(parsed.get("Message-ID")),
            "text": readable_mail_text(text, html_source)[:250000], "html_not_rendered": bool(parsed.get_body(preferencelist=("html",))),
            "attachments": attachments}

def message_detail(raw, *, allow_inline_images=True):
    """Add an inert HTML projection only for an explicit detail read."""
    from mail_html import safe_message_html
    result = message_preview(raw)
    from mail_reply_target import detail_reply_target
    result.update(detail_reply_target(raw, address))
    html = safe_message_html(parse_message(raw), allow_inline_images=allow_inline_images)
    if html:
        result["body_html"] = html
        result["html_not_rendered"] = False
    return result


def attachment_part(raw, index):
    if type(index) is not int or index < 0:
        raise ValueError("invalid part")
    for i, part in enumerate(parse_message(raw).walk()):
        if i == index and (part.get_content_disposition() == "attachment" or part.get_filename()):
            data = part.get_payload(decode=True)
            if not isinstance(data, bytes) or len(data) > MAX_ATTACHMENT:
                raise ValueError("attachment unavailable")
            return {"name":str(part.get_filename() or "attachment").replace(chr(92),"/").split("/")[-1][:200], "content_type": "application/octet-stream", "data": base64.b64encode(data).decode("ascii")}
    raise KeyError("attachment not found")
