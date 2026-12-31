"""Independent shipping notification provider candidate. No install, no network by default.

Only ERP's exact shipping-service actor can submit; no mailbox workspace or manual
Vita outbox is consulted. SQLite contains encrypted immutable message bytes. A
queued operation gets one SMTP claim only; a crash after claim is never replayed.
"""
import hashlib
import hmac
import ipaddress
import json
import os
import re
import smtplib
import sqlite3
import ssl
import time
from contextlib import contextmanager
from email import policy
from email.message import EmailMessage
from email.utils import formatdate
from http.server import BaseHTTPRequestHandler
from pathlib import Path

from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from mail_store import canonical
from mail_outbound_html import ConfirmedHtml
from protocols import address, header, tls_context, SMTP_HOST, SMTP_PORT, TIMEOUT
from service_api import signature
from storage_security import assert_private
from support_transport import BoundedSupportTls

ACTOR = "erp-shipping-service"
SENDER = "shipping@beyourlover.com"
REPLY_TO = "support@beyourlover.com"
AUTH_ADDRESS = REPLY_TO
PATH = "/v1/shipping/outbox"
KEY = re.compile(r"[a-f0-9]{64}")
NONCE = re.compile(r"[a-f0-9]{32,64}")
MAX_REQUEST = 400_000
NONCE_WINDOW = 60
QUEUE_TTL = 60
SCHEMA = """
CREATE TABLE IF NOT EXISTS meta (schema_id TEXT PRIMARY KEY);
INSERT OR IGNORE INTO meta VALUES ('shipping-notifications-v1');
CREATE TABLE IF NOT EXISTS shipping_nonce(nonce TEXT PRIMARY KEY, expires INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS shipping_outbox(
 idempotency_key TEXT PRIMARY KEY, request_hash TEXT NOT NULL,
 encrypted_payload BLOB, state TEXT NOT NULL CHECK(state IN ('queued','sending','accepted','failed','uncertain')),
 created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL,
 claimed_at INTEGER, accepted_at INTEGER, failure_code TEXT
);
CREATE INDEX IF NOT EXISTS shipping_outbox_due ON shipping_outbox(state,created_at);
"""

def receipt(key, state, request_hash=None, accepted_at=None, failure_code=None):
    return {"idempotency_key": key, "state": state, "request_hash": request_hash,
            "sender": SENDER, "reply_to": REPLY_TO, "accepted_at": accepted_at,
            "failure_code": failure_code}

def receipt_signature(key, method, path, nonce, status, raw):
    return hmac.new(key, canonical(["BYL-SHIPPING-RECEIPT-V1", method, path, nonce, str(status),
                                    hashlib.sha256(raw).hexdigest()]), hashlib.sha256).hexdigest()

def valid_message(data):
    if not isinstance(data, dict) or set(data) != {"idempotency_key","to","subject","text","html"}:
        raise ValueError("invalid shipping message")
    if not isinstance(data["idempotency_key"], str) or not KEY.fullmatch(data["idempotency_key"]):
        raise ValueError("invalid operation identity")
    address(data["to"])
    header(data["subject"], 250)
    text, html = data["text"], data["html"]
    if not isinstance(text, str) or not text.strip() or "\x00" in text or len(text.encode("utf-8")) > 65536:
        raise ValueError("invalid text")
    if not isinstance(html, str) or len(html.encode("utf-8")) > 131072:
        raise ValueError("invalid HTML")
    # Use the existing byte-preserving inert HTML contract, adding the shipping
    # lane's narrower no-images and HTTPS-only link constraint. Parse attributes,
    # including unquoted values, rather than relying on a textual regex.
    class ShippingHtml(ConfirmedHtml):
        def handle_starttag(self,tag,attrs):
            if tag=="img" or any(k=="href" and not v.startswith("https://") for k,v in attrs if isinstance(v,str)):
                raise ValueError("shipping HTML permits HTTPS links only; no images")
            super().handle_starttag(tag,attrs)
    parser=ShippingHtml()
    parser.feed(html)
    parser.close()
    if parser.stack or not html.strip():
        raise ValueError("unclosed shipping HTML")
    return data

def decode_message(raw):
    # Reject duplicates before hashing/validation, never normalize recipient.
    def pairs(values):
        data = {}
        for k,v in values:
            if k in data:
                raise ValueError("duplicate field")
            data[k] = v
        return data
    return valid_message(json.loads(raw.decode("utf-8"), object_pairs_hook=pairs))

class ShippingStore:
    def __init__(self, root, payload_key, clock=time.time):
        root = Path(root)
        if not root.is_absolute() or root.name != "shipping-notifications" or root.resolve() != root:
            raise ValueError("independent shipping storage required")
        assert_private(root)
        if not isinstance(payload_key, bytes) or len(payload_key) != 32:
            raise ValueError("independent encryption key required")
        self.path = root/"shipping-outbox.sqlite3"
        if not self.path.exists():
            fd = os.open(self.path, os.O_WRONLY|os.O_CREAT|os.O_EXCL, 0o600)
            os.close(fd)
        assert_private(self.path)
        self.cipher, self.clock = AESGCM(payload_key), clock
        with self.tx() as c:
            existing = {r[0] for r in c.execute("SELECT name FROM sqlite_master WHERE type='table'")}
            if existing - {"meta","shipping_nonce","shipping_outbox"}:
                raise ValueError("not the shipping outbox database")
            if "meta" in existing and c.execute("SELECT schema_id FROM meta").fetchall() != [("shipping-notifications-v1",)]:
                raise ValueError("wrong shipping database schema")
            # Keep the initialization transaction and no reusable legacy queue.
            for statement in SCHEMA.split(";"):
                if statement.strip():
                    c.execute(statement)

    @contextmanager
    def tx(self):
        assert_private(self.path)
        c = sqlite3.connect(self.path, timeout=3, isolation_level=None)
        try:
            c.execute("PRAGMA busy_timeout=3000")
            c.execute("PRAGMA synchronous=FULL")
            c.execute("BEGIN IMMEDIATE")
            yield c
            c.commit()
        except BaseException:
            c.rollback()
            raise
        finally:
            c.close()

    def consume_nonce(self, nonce, now, expires):
        with self.tx() as c:
            c.execute("DELETE FROM shipping_nonce WHERE expires<?",(now,))
            try:
                c.execute("INSERT INTO shipping_nonce VALUES (?,?)",(nonce,expires))
            except sqlite3.IntegrityError:
                raise PermissionError("replayed nonce") from None

    def _row(self,c,key):
        return c.execute("SELECT state,request_hash,accepted_at,failure_code FROM shipping_outbox WHERE idempotency_key=?",(key,)).fetchone()

    def _receipt(self,key,row):
        return receipt(key,row[0],row[1],row[2],row[3]) if row else receipt(key,"not_found")

    def status(self,key):
        with self.tx() as c:
            self._expire(c)
            return self._receipt(key,self._row(c,key))

    def _expire(self,c):
        c.execute("UPDATE shipping_outbox SET state='failed',failure_code='expired_unclaimed',encrypted_payload=NULL WHERE state='queued' AND expires_at<=?",(int(self.clock()),))

    def enqueue(self,raw):
        data=decode_message(raw)
        key=data["idempotency_key"]
        digest=hashlib.sha256(raw).hexdigest()
        now=int(self.clock())
        with self.tx() as c:
            self._expire(c)
            row=self._row(c,key)
            if row:
                if not hmac.compare_digest(row[1],digest):
                    raise ValueError("operation payload conflict")
                return self._receipt(key,row)
            nonce=os.urandom(12)
            ciphertext=nonce+self.cipher.encrypt(nonce,raw,(key+":"+digest).encode("ascii"))
            c.execute("INSERT INTO shipping_outbox(idempotency_key,request_hash,encrypted_payload,state,created_at,expires_at) VALUES (?,?,?,'queued',?,?)",
                      (key,digest,ciphertext,now,now+QUEUE_TTL))
            return self._receipt(key,self._row(c,key))

    def claim(self):
        now=int(self.clock())
        with self.tx() as c:
            self._expire(c)
            row=c.execute("SELECT idempotency_key,request_hash,encrypted_payload,created_at,expires_at FROM shipping_outbox WHERE state='queued' ORDER BY created_at,idempotency_key LIMIT 1").fetchone()
            if row is None:
                return None
            key,digest,ciphertext,created,expires=row
            # Decrypt and verify inside transaction; corrupt data never reaches SMTP.
            try:
                raw=self.cipher.decrypt(ciphertext[:12],ciphertext[12:],(key+":"+digest).encode("ascii"))
                if hashlib.sha256(raw).hexdigest()!=digest or decode_message(raw)["idempotency_key"]!=key:
                    raise ValueError("invalid encrypted operation")
            except Exception:
                c.execute("UPDATE shipping_outbox SET state='failed',failure_code='smtp_predata_failure',encrypted_payload=NULL WHERE idempotency_key=? AND state='queued'",(key,))
                return None
            updated=c.execute("UPDATE shipping_outbox SET state='sending',claimed_at=? WHERE idempotency_key=? AND state='queued'",(now,key)).rowcount
            if updated!=1:
                raise RuntimeError("claim conflict")
            return key,raw,created,expires

    def finish(self,key,state,code=None):
        if state not in {"accepted","failed","uncertain"}:
            raise ValueError("invalid terminal state")
        if ((state=="accepted" and code is not None) or
            (state=="failed" and code not in {"smtp_rejected","smtp_predata_failure","alias_unverified","expired_unclaimed"}) or
            (state=="uncertain" and code not in {"smtp_unknown","worker_abandoned"})):
            raise ValueError("invalid terminal evidence")
        with self.tx() as c:
            updated=c.execute("UPDATE shipping_outbox SET state=?,failure_code=?,accepted_at=?,encrypted_payload=NULL WHERE idempotency_key=? AND state='sending'",
                              (state,code,int(self.clock()) if state=="accepted" else None,key)).rowcount
            if updated!=1:
                raise RuntimeError("terminal claim conflict")
            return self._receipt(key,self._row(c,key))

    def recover_abandoned_claims(self, *, worker_exclusively_stopped=False):
        # Explicit offline maintenance only. Never call on normal startup/GET.
        if worker_exclusively_stopped is not True:
            raise PermissionError("exclusive stopped worker proof required")
        with self.tx() as c:
            return c.execute("UPDATE shipping_outbox SET state='uncertain',failure_code='worker_abandoned',encrypted_payload=NULL WHERE state='sending'").rowcount

class ShippingService:
    def __init__(self,store,service_key,*,enabled=False,clock=time.time):
        if not isinstance(service_key,bytes) or len(service_key)!=32:
            raise ValueError("independent signing key required")
        self.store,self.key,self.enabled,self.clock=store,service_key,enabled is True,clock

    def request(self,method,path,headers,body):
        now=int(self.clock())
        actor,ts,nonce,given=(headers.get(h,"") for h in ("X-BYL-Actor","X-BYL-Timestamp","X-BYL-Nonce","X-BYL-Signature"))
        if (method not in {"GET","POST"} or len(body)>MAX_REQUEST or actor!=ACTOR
                or not re.fullmatch(r"[0-9]{1,12}",ts) or not NONCE.fullmatch(nonce)
                or not KEY.fullmatch(given) or abs(now-int(ts))>NONCE_WINDOW):
            return 401,canonical({"error":"authentication_failed"}),None
        expected=signature(self.key,method,path,actor,ts,nonce,body)
        if not hmac.compare_digest(expected,given):
            return 401,canonical({"error":"authentication_failed"}),None
        try:
            self.store.consume_nonce(nonce,now,int(ts)+NONCE_WINDOW)
        except PermissionError:
            return 401,canonical({"error":"authentication_failed"}),None
        except Exception:
            return 503,canonical({"error":"service_unavailable"}),None
        status,data=404,{"error":"not_found"}
        try:
            if method=="POST" and path==PATH:
                msg=decode_message(body)
                if not self.enabled:
                    status,data=503,receipt(msg["idempotency_key"],"unavailable")
                else:
                    data=self.store.enqueue(body)
                    status=202 if data["state"]=="queued" else 200
            elif method=="GET" and not body and path.startswith(PATH+"/") and KEY.fullmatch(path[len(PATH)+1:]):
                key=path[len(PATH)+1:]
                data=self.store.status(key)
                status=404 if data["state"]=="not_found" else 200
        except (ValueError,TypeError,UnicodeError,RecursionError):
            status,data=409,{"error":"invalid_or_conflicting_operation"}
        except Exception:
            status,data=503,{"error":"service_unavailable"}
        raw=canonical(data)
        return status,raw,receipt_signature(self.key,method,path,nonce,status,raw)

def build_message(key,raw,created_at):
    data=decode_message(raw)
    if key!=data["idempotency_key"]:
        raise ValueError("operation identity mismatch")
    msg=EmailMessage(policy=policy.SMTP)
    msg["From"]=SENDER
    msg["Reply-To"]=REPLY_TO
    msg["To"]=data["to"]
    msg["Subject"]=data["subject"]
    msg["Date"]=formatdate(created_at,localtime=False)
    msg["Message-ID"]="<shipping-"+key+"@beyourlover.com>"
    msg.set_content(data["text"])
    msg.add_alternative(data["html"],subtype="html")
    return data["to"],msg.as_bytes(policy=policy.SMTP)

def smtp_send_shipping(key,raw,created_at,expires_at,password,*,alias_verified=False,
                       allow_network=False,factory=None,guard=None,clock=time.time):
    if alias_verified is not True:
        return "failed","alias_unverified"
    if factory is None and (allow_network is not True or not callable(guard)):
        raise PermissionError("real SMTP disabled")
    if not isinstance(password,str) or not password or "\x00" in password or "\r" in password or "\n" in password:
        return "failed","smtp_predata_failure"
    guard=guard or (lambda:None)
    recipient,mime=build_message(key,raw,created_at)
    client,data_started=None,False
    try:
        guard()
        if int(clock())>=expires_at:
            return "failed","expired_unclaimed"
        client=(factory or smtplib.SMTP_SSL)(SMTP_HOST,SMTP_PORT,timeout=TIMEOUT,context=tls_context())
        client.ehlo_or_helo_if_needed()
        guard()
        client.login(AUTH_ADDRESS,password)
        guard()
        if client.mail(SENDER)[0]!=250:
            return "failed","smtp_rejected"
        if client.rcpt(recipient)[0] not in (250,251,252):
            return "failed","smtp_rejected"
        guard()
        if int(clock())>=expires_at:
            return "failed","expired_unclaimed"
        data_started=True
        code,_=client.data(mime)
        if code==250:
            return "accepted",None
        return ("failed","smtp_rejected") if 400<=code<=599 else ("uncertain","smtp_unknown")
    except smtplib.SMTPDataError as e:
        return ("failed","smtp_rejected") if 400<=e.smtp_code<=599 else ("uncertain","smtp_unknown")
    except (OSError,smtplib.SMTPException,PermissionError):
        return ("uncertain","smtp_unknown") if data_started else ("failed","smtp_predata_failure")
    finally:
        if client is not None:
            try:
                client.close()
            except Exception:
                pass

def process_one(store,password,*,alias_verified=False,allow_network=False,factory=None,guard=None):
    # The worker may only claim when its explicitly provisioned lane is enabled.
    if alias_verified is not True or (factory is None and (allow_network is not True or not callable(guard))):
        raise PermissionError("shipping worker is disabled")
    if callable(guard):
        guard()
    item=store.claim()
    if item is None:
        return None
    key,raw,created,expires=item
    outcome,code=smtp_send_shipping(key,raw,created,expires,password,alias_verified=alias_verified,
        allow_network=allow_network,factory=factory,guard=guard,clock=store.clock)
    return store.finish(key,outcome,code)

def make_private_server(service,bind,port,peer,tls):
    """Explicit private TLS only; caller provisions independent service/ACL and runtime approval."""
    tailnet=ipaddress.ip_network("100.64.0.0/10")
    if (ipaddress.ip_address(bind) not in tailnet or ipaddress.ip_address(peer) not in tailnet
        or bind==peer or type(port) is not int or not 1024<=port<=65535 or not isinstance(tls,ssl.SSLContext)):
        raise ValueError("private shipping endpoint required")
    class Handler(BaseHTTPRequestHandler):
        protocol_version="HTTP/1.0"
        def log_message(self,*_):
            pass
        def do_GET(self):
            self.handle_shipping()
        def do_POST(self):
            self.handle_shipping()
        def handle_shipping(self):
            self.close_connection=True
            try:
                lengths=self.headers.get_all("Content-Length",[])
                if (self.headers.get("Transfer-Encoding") is not None or len(lengths)>1
                    or (self.command=="POST" and len(lengths)!=1)
                    or any(len(self.headers.get_all(h,[]))!=1 for h in ("X-BYL-Actor","X-BYL-Timestamp","X-BYL-Nonce","X-BYL-Signature"))
                    or (lengths and not re.fullmatch(r"[0-9]{1,9}",lengths[0]))):
                    status,raw,sig=400,canonical({"error":"invalid_request"}),None
                else:
                    size=int(lengths[0]) if lengths else 0
                    if size>MAX_REQUEST:
                        status,raw,sig=413,canonical({"error":"request_too_large"}),None
                    else:
                        body=self.rfile.read(size)
                        if len(body)!=size:
                            status,raw,sig=400,canonical({"error":"invalid_request"}),None
                        else:
                            status,raw,sig=service.request(self.command,self.path,self.headers,body)
                self.send_response(status)
                self.send_header("Content-Type","application/json")
                self.send_header("Content-Length",str(len(raw)))
                self.send_header("Cache-Control","no-store")
                if sig:
                    self.send_header("X-BYL-Shipping-Receipt",sig)
                self.end_headers()
                self.wfile.write(raw)
            except OSError:
                pass
    return BoundedSupportTls(Handler,bind,port,peer,tls)
