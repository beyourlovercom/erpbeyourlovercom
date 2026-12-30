import socket
import ssl
import threading
import time
import tempfile
from pathlib import Path
from http.server import BaseHTTPRequestHandler
from datetime import datetime, timedelta, timezone
import unittest
from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import rsa
from cryptography.x509.oid import NameOID
from support_transport import BoundedSupportTls, ArchiveBusy, guarded_archive_lease


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def do_GET(self):
        self.send_response(200)
        self.end_headers()
        self.wfile.write(b"ok")


class SupportTransportTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        root = Path(self.temp.name)
        key = rsa.generate_private_key(public_exponent=65537, key_size=2048)
        name = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, "synthetic.local")])
        now = datetime.now(timezone.utc)
        cert = (x509.CertificateBuilder().subject_name(name).issuer_name(name)
                .public_key(key.public_key()).serial_number(x509.random_serial_number())
                .not_valid_before(now-timedelta(minutes=1))
                .not_valid_after(now+timedelta(hours=1)).sign(key, hashes.SHA256()))
        (root/"key.pem").write_bytes(key.private_bytes(serialization.Encoding.PEM,
            serialization.PrivateFormat.TraditionalOpenSSL, serialization.NoEncryption()))
        (root/"cert.pem").write_bytes(cert.public_bytes(serialization.Encoding.PEM))
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.minimum_version = ssl.TLSVersion.TLSv1_2
        tls.load_cert_chain(root/"cert.pem", root/"key.pem")
        self.client = ssl._create_unverified_context()
        self.server = BoundedSupportTls(Handler, "127.0.0.1", 0, "127.0.0.1", tls)
        self.stop = threading.Event()
        self.thread = threading.Thread(target=self.loop)
        self.thread.start()
        self.addCleanup(self.end)

    def loop(self):
        while not self.stop.is_set():
            self.server.handle_request()

    def end(self):
        self.stop.set()
        self.thread.join(2)
        self.server.server_close()
        self.assertFalse(self.thread.is_alive())

    def raw(self):
        return socket.create_connection(self.server.server_address, timeout=2)

    def get(self):
        with self.raw() as raw, self.client.wrap_socket(raw, server_hostname="synthetic.local") as conn:
            conn.sendall(b"GET / HTTP/1.0\r\nHost: synthetic.local\r\n\r\n")
            chunks = []
            while True:
                data = conn.recv(4096)
                if not data:
                    break
                chunks.append(data)
            return b"".join(chunks)

    def wait_workers(self, count):
        deadline = time.monotonic()+2
        while time.monotonic()<deadline:
            with self.server._lock:
                if len(self.server._workers)==count:
                    return
            time.sleep(.01)
        self.fail("worker count did not converge")

    def test_slow_tls_never_blocks_accept_and_bounded_overflow(self):
        peers = [self.raw()]
        try:
            self.wait_workers(1)
            self.assertIn(b" 200 ", self.get())
            self.wait_workers(1)
            peers += [self.raw() for _ in range(3)]
            self.wait_workers(4)
            with self.assertRaises(OSError):
                self.get()
            self.wait_workers(4)
        finally:
            for conn in peers:
                conn.close()
        self.wait_workers(0)
        self.assertIn(b" 200 ", self.get())

    def test_stop_wakes_negotiating_socket(self):
        with self.raw():
            self.wait_workers(1)
            started = time.monotonic()
            self.end()
            self.assertLess(time.monotonic()-started, 2)
            self.assertFalse(self.server._workers)

    def test_stop_drains_current_authenticated_handler_without_killing(self):
        entered = threading.Event()
        finish = threading.Event()
        done = threading.Event()
        original = Handler.do_GET
        def slow(handler):
            entered.set()
            finish.wait(3)
            done.set()
            try:
                original(handler)
            except OSError:
                pass
        Handler.do_GET = slow
        self.addCleanup(setattr, Handler, "do_GET", original)
        def call():
            try:
                self.get()
            except OSError:
                pass
        caller = threading.Thread(target=call)
        caller.start()
        try:
            self.assertTrue(entered.wait(2))
            self.stop.set()
            self.thread.join(2)
            close = threading.Thread(target=self.server.server_close)
            close.start()
            self.assertFalse(done.is_set())
            self.assertTrue(close.is_alive())
            finish.set()
            close.join(2)
            self.assertTrue(done.is_set())
            self.assertFalse(close.is_alive())
        finally:
            finish.set()
            caller.join(2)

    def test_wrong_peer_is_dropped_before_tls(self):
        self.server.peer = "127.0.0.2"
        with self.assertRaises(OSError):
            self.get()
        self.wait_workers(0)

    @unittest.skipUnless(__import__("sys").platform=="win32", "Windows byte lock")
    def test_existing_byte_lock_exclusive_and_guard_denial_not_busy(self):
        import msvcrt
        path = Path(self.temp.name)/"fixture.lock"
        path.write_bytes(b"0")
        with path.open("r+b") as old:
            msvcrt.locking(old.fileno(), msvcrt.LK_NBLCK, 1)
            try:
                with self.assertRaises(ArchiveBusy):
                    with guarded_archive_lease(path, lambda _: None):
                        self.fail("lease bypass")
            finally:
                old.seek(0)
                msvcrt.locking(old.fileno(), msvcrt.LK_UNLCK, 1)
        def deny(_):
            raise PermissionError("synthetic guard denial")
        with self.assertRaises(PermissionError):
            with guarded_archive_lease(path, deny):
                self.fail("guard bypass")
        with guarded_archive_lease(path, lambda _: None):
            pass
