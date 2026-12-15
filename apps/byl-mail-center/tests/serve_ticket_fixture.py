"""Loopback fixture only: never calls a provider."""
import os,base64,sys
from pathlib import Path
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from mail_store import Store
from service_api import Service,make_server
root=Path(os.environ["BYL_FIXTURE_ROOT"])
assert root.name.startswith("byl-ticket-mail-fixture-") and root.is_dir()
store=Store(root/"data",os.urandom(32))
actor=os.environ["BYL_FIXTURE_ACTOR"]
for box in ("customer","factory"):
    store.grant("admin",box,actor,True,False,False)
    store.configure("admin",box,box+"@example.invalid","fixture","personal",True,admin=True)
    store.ingest_uid(box,"INBOX",1,1,("From: sender@example.invalid\r\nTo: "+box+"@example.invalid\r\nSubject: Synthetic "+box+"\r\nMessage-ID: <"+box+"@example.invalid>\r\n\r\nfixture-"+box).encode())
server=make_server(Service(store,base64.b64decode(os.environ["BYL_FIXTURE_SIGNING_KEY"],validate=True),thread_access=True,admins=(os.environ["BYL_FIXTURE_ADMIN"],) if os.environ.get("BYL_FIXTURE_ADMIN") else ()))
print(server.server_port,flush=True)
try:server.serve_forever()
finally:server.server_close()
