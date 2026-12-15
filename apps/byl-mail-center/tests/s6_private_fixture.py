"""Bounded S6 Windows fixture: synthetic store, private peer only, no provider I/O."""
import os,ssl,time,tempfile,shutil,json
from pathlib import Path
from http.server import HTTPServer
import sys
sys.path.insert(0,r"E:\ai\007mailcenter\app")
from mail_store import Store
from service_api import Service,make_server
from storage_security import assert_private
ROOT=Path(r"E:\ai\007mailcenter")
BIND="100.99.21.57"; PEER="100.94.52.109"; PORT=18747
class FixtureService(Service):
    def request(self,method,path,headers,body):
        # Restrict writes to the existing settings-only API and synthetic addresses.
        if method=="POST" and path=="/v1/settings/provision":
            try:
                if json.loads(body).get("address") not in ("browser-fixture@example.test","shared-fixture@example.test"):
                    return 400,{"error":"fixture_address_required"}
            except Exception:
                return 400,{"error":"invalid_request"}
        return super().request(method,path,headers,body)
def main():
    scratch=Path(tempfile.mkdtemp(prefix="s6-private-uat-",dir=ROOT/"backup"))
    server=None
    try:
        assert_private(scratch)
        with (ROOT/"keys"/"signing").open("rb") as f:sign=f.read(33)
        if len(sign)!=32:raise ValueError("invalid signing key")
        store=Store(scratch/"data",os.urandom(32))
        ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        ctx.minimum_version=ssl.TLSVersion.TLSv1_2
        ctx.load_cert_chain(ROOT/"keys"/"tls.pem",ROOT/"keys"/"tls.key")
        class PrivateHTTP(HTTPServer):
            def get_request(self):
                s,addr=self.socket.accept()
                try:
                    if addr[0]!=PEER:raise OSError("wrong peer")
                    s.settimeout(4)
                    return ctx.wrap_socket(s,server_side=True),addr
                except BaseException:s.close();raise
            def handle_error(self,*_):pass
        server=make_server(FixtureService(store,sign,admins=("erp-1",),settings_only=True),PORT,factory=lambda handler,port:PrivateHTTP((BIND,port),handler))
        server.timeout=.5
        deadline=time.monotonic()+120
        print("S6_PRIVATE_WINDOWS_FIXTURE_READY",flush=True)
        while time.monotonic()<deadline:
            server.handle_request()
            # Finish only after the browser grant/revoke workflow has written both fixtures.
            with store.tx() as db:
                total=db.execute("SELECT COUNT(*) FROM mailbox").fetchone()[0]
                audit=db.execute("SELECT COUNT(*) FROM audit_event WHERE action='grant'").fetchone()[0]
            if total==2 and audit>=2:
                # A grace window allows the final UI readback after revocation.
                deadline=min(deadline,time.monotonic()+15)
        with store.tx() as db:
            total=db.execute("SELECT COUNT(*) FROM mailbox").fetchone()[0]
            enabled=db.execute("SELECT COUNT(*) FROM mailbox WHERE enabled<>0").fetchone()[0]
            grants=db.execute("SELECT COUNT(*) FROM audit_event WHERE action='grant'").fetchone()[0]
            sent=db.execute("SELECT COUNT(*) FROM outbox").fetchone()[0]
            received=db.execute("SELECT COUNT(*) FROM message").fetchone()[0]
        print("S6_FIXTURE_COUNTS mailboxes=%d enabled=%d grant_events=%d outbox=%d messages=%d"%(total,enabled,grants,sent,received),flush=True)
        if total!=2 or enabled or grants<2 or sent or received:raise RuntimeError("joint fixture acceptance incomplete")
        print("S6_WINDOWS_FIXTURE_READBACK_PASS",flush=True)
    finally:
        if server:server.server_close()
        shutil.rmtree(scratch)
        print("S6_WINDOWS_FIXTURE_CLEANUP_PASS",flush=True)
if __name__=="__main__":main()