"""Disposable synthetic loopback server used only by the ERP integration test."""
import base64
import os
from pathlib import Path
import sys
sys.path.insert(0,str(Path(__file__).resolve().parents[1]))
from mail_store import Store
from service_api import Service,make_server

if __name__=="__main__":
    root=Path(os.environ["BYL_FIXTURE_ROOT"])
    if root.name.startswith("byl-mail-fixture-") is False or not root.is_dir():
        raise ValueError("isolated fixture directory required")
    store=Store(root/"data",os.urandom(32))
    key=base64.b64decode(os.environ["BYL_FIXTURE_SIGNING_KEY"],validate=True)
    admin=os.environ["BYL_FIXTURE_ADMIN"]
    server=make_server(Service(store,key,admins=(admin,),settings_only=True))
    print(server.server_port,flush=True)
    try:
        server.serve_forever()
    finally:
        server.server_close()
