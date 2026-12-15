"""Development-only loopback HTTP contract. No public listener or ERP auth integration."""
import hashlib
import hmac
from http.server import BaseHTTPRequestHandler, HTTPServer
import json
import re
import socket
import time
from mail_store import canonical, checked_id, parse_message
from protocols import prepare, message_preview, attachment_part, strict_fields

MAX_REQUEST = 8 * 1024 * 1024
WINDOW = 60
NONCE = re.compile(r"[0-9a-f]{32,64}")
HEX = re.compile(r"[0-9a-f]{64}")

def signature(key, method, path, actor, timestamp, nonce, body):
    # JSON array avoids delimiter ambiguities; signed body hash binds all content.
    return hmac.new(key, canonical(["BYL-MC-V1", method, path, actor, timestamp, nonce,
                                   hashlib.sha256(body).hexdigest()]), hashlib.sha256).hexdigest()

class Service:
    def __init__(self, store, service_key, admins=(), clock=time.time, settings_only=False, connection_probe=None, thread_access=False):
        if not isinstance(service_key, bytes) or len(service_key) < 32:
            raise ValueError("independent API key required")
        self.store, self.key, self.clock = store, service_key, clock
        self.admins = frozenset(checked_id(x) for x in admins)
        self.settings_only = settings_only
        self.connection_probe = connection_probe
        self.thread_access = thread_access is True

    def verify(self, method, path, headers, body):
        actor = headers.get("X-BYL-Actor", "")
        ts = headers.get("X-BYL-Timestamp", "")
        nonce = headers.get("X-BYL-Nonce", "")
        given = headers.get("X-BYL-Signature", "")
        now = int(self.clock())
        if not re.fullmatch(r"[A-Za-z0-9_-]{1,128}", actor) or not re.fullmatch(r"\d{1,12}", ts) or not NONCE.fullmatch(nonce) or not HEX.fullmatch(given):
            raise PermissionError("invalid authentication")
        if abs(now - int(ts)) > WINDOW:
            raise PermissionError("expired authentication")
        expected = signature(self.key, method, path, actor, ts, nonce, body)
        if not hmac.compare_digest(expected, given):
            raise PermissionError("invalid authentication")
        self.store.consume_nonce(nonce, now, int(ts)+WINDOW)
        return actor

    def request(self, method, path, headers, body):
        if len(body) > MAX_REQUEST:
            return 413, {"error": "request_too_large"}
        try:
            actor = self.verify(method, path, headers, body)
        except PermissionError:
            return 401, {"error": "authentication_failed"}
        except Exception:
            return 503, {"error": "service_unavailable"}
        try:
            if method == "GET" and body:
                raise ValueError("GET body not allowed")
            data = json.loads(body) if method == "POST" else {}
            if method == "POST" and not isinstance(data, dict):
                raise ValueError("invalid object")
            if method == "GET" and path == "/v1/health":
                healthy = self.store.health()
                return (200 if healthy else 503), {"healthy": healthy, "mode": "isolated-development"}
            if method == "GET" and path == "/v1/mailboxes":
                return 200, {"mailboxes": self.store.mailboxes(actor)}
            admin = actor in self.admins
            if method == "GET" and path == "/v1/settings":
                return 200, self.store.settings(actor, admin=admin)
            if method == "POST" and path == "/v1/settings/provision":
                strict_fields(data, ("address","password","kind","sync_days"))
                mailbox = self.store.provision(actor, admin=admin, **data)
                return 201, {"id":mailbox,"enabled":False}
            parts = path.split("/")
            if len(parts) < 5 or parts[:3] != ["", "v1", "mailboxes"]:
                return 404, {"error": "not_found"}
            mailbox = checked_id(parts[3])
            action = parts[4]
            admin = actor in self.admins
            if self.settings_only and action not in ("settings","grants","default","test"):
                return 409, {"error":"pilot_operation_disabled"}
            if action == "threads":
                if not self.thread_access:
                    return 409, {"error":"thread_access_disabled"}
                if len(parts) < 7:
                    return 404, {"error":"not_found"}
                thread = checked_id(parts[5])
                if method == "POST" and len(parts) == 7 and parts[6] == "authorize":
                    strict_fields(data, ())
                    return 200, {"allowed": self.store.thread_authorize(actor, mailbox, thread), "version": 1}
                if method == "GET" and parts[6] == "messages":
                    if len(parts) == 7:
                        return 200, self.store.thread_messages(actor, mailbox, thread)
                    if len(parts) == 8:
                        preview = message_preview(self.store.thread_message_raw(actor, mailbox, thread, checked_id(parts[7])))
                        return 200, {k:preview[k] for k in ("subject","from","to","text","html_not_rendered")}
                return 404, {"error":"not_found"}
            if len(parts) == 5 and method == "POST" and action == "test":
                strict_fields(data, ())
                if self.connection_probe is None:
                    return 409, {"error":"provider_auth_gated"}
                return 200, self.connection_probe(actor,mailbox,admin)
            if len(parts) == 5 and method == "POST" and action == "settings":
                strict_fields(data, ("password","days"))
                self.store.update_disabled_settings(actor,mailbox,admin=admin,**data)
                return 200, {"updated":True}
            if len(parts) == 5 and method == "POST" and action == "default":
                strict_fields(data, ())
                self.store.set_default(actor, mailbox)
                return 200, {"updated":True}
            if len(parts) == 5 and method == "POST" and action == "scope":
                strict_fields(data, ("days",))
                self.store.update_scope(actor, mailbox, data["days"], admin=admin)
                return 200, {"updated":True}
            if len(parts) == 5 and method == "POST" and action == "configure":
                strict_fields(data, ("address", "password", "kind", "enabled"))
                self.store.configure(actor, mailbox, admin=admin, **data)
                return 200, {"configured": True}
            if len(parts) == 5 and method == "POST" and action == "grants":
                if not admin:
                    raise PermissionError("administrator required")
                strict_fields(data, ("actor", "read", "send", "manage"))
                grant = self.store.grant_shared if self.settings_only else self.store.grant
                grant(actor, mailbox, data["actor"], data["read"], data["send"], data["manage"])
                return 200, {"updated": True}
            if len(parts) == 5 and method == "POST" and action == "outbox":
                strict_fields(data, ("idempotency_key", "message"), ("reply_to",))
                parent = None
                if "reply_to" in data:
                    mid = checked_id(data["reply_to"])
                    parent = parse_message(self.store.message_raw(actor, mailbox, mid))
                payload = prepare(data["message"], parent)
                job = self.store.enqueue(actor, mailbox, data["idempotency_key"], payload, configured_only=True)
                return 202, {"id": job, "status": self._safe_enqueue_status(actor, mailbox, job)}
            if len(parts) == 6 and method == "GET" and action == "outbox":
                return 200, {"id": checked_id(parts[5]), "status": self.store.state(actor, mailbox, parts[5])}
            if len(parts) == 5 and method == "GET" and action == "messages":
                return 200, {"messages": self.store.list_messages(actor, mailbox)}
            if len(parts) == 6 and method == "GET" and action == "messages":
                return 200, message_preview(self.store.message_raw(actor, mailbox, checked_id(parts[5])))
            if len(parts) == 8 and method == "GET" and action == "messages" and parts[6] == "attachments":
                if not re.fullmatch(r"\d{1,6}", parts[7]):
                    raise ValueError("invalid part")
                raw = self.store.message_raw(actor, mailbox, checked_id(parts[5]))
                return 200, attachment_part(raw, int(parts[7]))
            return 404, {"error": "not_found"}
        except PermissionError:
            return 403, {"error": "access_denied"}
        except KeyError:
            return 404, {"error": "not_found"}
        except (ValueError, TypeError, UnicodeError, RecursionError):
            return 400, {"error": "invalid_request"}
        except Exception:
            # No exception body, mail content, password or signature in responses/logs.
            return 503, {"error": "service_unavailable"}

    def _safe_enqueue_status(self, actor, mailbox, job):
        try:
            return self.store.state(actor, mailbox, job)
        except PermissionError:
            return "submitted"

def make_server(service, port=0, *, factory=None):
    """Loopback-only test server, one concurrent request, never install a daemon here."""
    class Handler(BaseHTTPRequestHandler):
        protocol_version = "HTTP/1.0"
        def setup(self):
            super().setup()
            self.connection.settimeout(8)
        def log_message(self, *_):
            pass
        def do_GET(self):
            self.handle_request()
        def do_POST(self):
            self.handle_request()
        def handle_request(self):
            self.close_connection = True
            try:
                lengths = self.headers.get_all("Content-Length", [])
                invalid = (self.headers.get("Transfer-Encoding") is not None or len(lengths) > 1 or
                           (self.command == "POST" and len(lengths) != 1) or
                           any(len(self.headers.get_all(h, [])) != 1 for h in
                               ("X-BYL-Actor", "X-BYL-Timestamp", "X-BYL-Nonce", "X-BYL-Signature")))
                if invalid:
                    status, payload = 400, {"error": "invalid_request"}
                elif lengths and not re.fullmatch(r"\d{1,9}", lengths[0]):
                    status, payload = 400, {"error": "invalid_request"}
                else:
                    n = int(lengths[0]) if lengths else 0
                    if n > MAX_REQUEST:
                        status, payload = 413, {"error": "request_too_large"}
                    else:
                        body = self.rfile.read(n)
                        if len(body) != n:
                            status, payload = 400, {"error": "invalid_request"}
                        else:
                            status, payload = service.request(self.command, self.path, self.headers, body)
                raw = canonical(payload)
                self.send_response(status)
                self.send_header("Content-Type", "application/json; charset=utf-8")
                self.send_header("Content-Length", str(len(raw)))
                self.send_header("Cache-Control", "no-store")
                self.send_header("X-Content-Type-Options", "nosniff")
                self.end_headers()
                self.wfile.write(raw)
            except (OSError, socket.timeout):
                pass
    return HTTPServer(("127.0.0.1", port), Handler) if factory is None else factory(Handler, port)
