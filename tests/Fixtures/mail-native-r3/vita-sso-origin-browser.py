"""Isolated real Chromium cross-origin POST, with synthetic data only."""
import html
import http.server
import os
import pathlib
import shutil
import ssl
import subprocess
import tempfile
import threading

chrome = os.environ.get("CHROME_PATH") or shutil.which("google-chrome") or shutil.which("chromium")
assert chrome, "Chromium is required for the genuine origin regression"
received = []
launch_origin = ""
mail_origin = ""

class Receiver(http.server.BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass
    def do_POST(self):
        body = self.rfile.read(int(self.headers["Content-Length"]))
        received.append((self.headers.get("Origin"), self.headers.get("Referer"), body))
        if self.headers.get("Origin") == launch_origin and body == b"code=synthetic":
            self.send_response(303)
            self.send_header("Location", "/done")
            self.end_headers()
        else:
            self.send_response(403)
            self.end_headers()
            self.wfile.write(b"DENIED")
    def do_GET(self):
        self.send_response(200)
        self.end_headers()
        self.wfile.write(b"SCOPED_ACCEPTED")

class Launch(http.server.BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass
    def do_GET(self):
        policy = self.path.split("/")[1]
        assert policy in ("no-referrer", "strict-origin")
        self.send_response(200)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.send_header("Referrer-Policy", policy)
        self.send_header("Content-Security-Policy", f"default-src 'none'; form-action {mail_origin}; script-src 'nonce-proof'; frame-ancestors 'none'; base-uri 'none'")
        self.end_headers()
        self.wfile.write(f"""<!doctype html><form method="post" action="{html.escape(mail_origin)}/exchange" id="f"><input name="code" value="synthetic"></form><script nonce="proof">document.getElementById('f').submit()</script>""".encode())

with tempfile.TemporaryDirectory(prefix="vita-origin-proof-") as directory:
    tmp = pathlib.Path(directory)
    cert, key = tmp / "cert.pem", tmp / "key.pem"
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=erp.example.test", "-keyout", str(key), "-out", str(cert)], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(cert, key)
    launch = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Launch)
    receive = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Receiver)
    launch_origin = f"https://erp.example.test:{launch.server_port}"
    mail_origin = f"https://mail.example.test:{receive.server_port}"
    for server in (launch, receive):
        server.socket = context.wrap_socket(server.socket, server_side=True)
        threading.Thread(target=server.serve_forever, daemon=True).start()
    try:
        for policy, expected in (("no-referrer", "null"), ("strict-origin", launch_origin)):
            # Ephemeral isolated browser only: synthetic self-signed certificates;
            # no real website, profile, cookie or account, and no external routing.
            cmd = [chrome, "--headless=new", "--no-sandbox", "--disable-dev-shm-usage", "--disable-background-networking", "--disable-gpu", "--no-first-run", "--no-default-browser-check", "--no-proxy-server", "--ignore-certificate-errors", f"--user-data-dir={tmp / policy}", "--host-resolver-rules=MAP erp.example.test 127.0.0.1,MAP mail.example.test 127.0.0.1", "--dump-dom", launch_origin + "/" + policy + "/private-example"]
            result = subprocess.run(cmd, capture_output=True, timeout=35)
            assert result.returncode == 0, "isolated Chromium failed"
            origin, referer, body = received[-1]
            assert origin == expected and body == b"code=synthetic", (policy, origin)
            assert referer is None if policy == "no-referrer" else referer == launch_origin + "/"
            assert (b"SCOPED_ACCEPTED" in result.stdout) == (policy == "strict-origin")
            print(f"{policy}: Origin {'null' if origin == 'null' else 'exact'}, referer {'absent' if referer is None else 'origin-only'}, {'303 accepted' if policy == 'strict-origin' else '403 denied'}")
        assert len(received) == 2
    finally:
        launch.shutdown()
        receive.shutdown()
