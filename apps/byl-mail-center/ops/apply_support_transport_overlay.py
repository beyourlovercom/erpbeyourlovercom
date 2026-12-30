"""Prepare the reviewed Support concurrency overlay in an isolated stage only."""
import argparse
from pathlib import Path
from apply_support_manual_sync_overlay import edit


def apply(stage):
    edit(stage / "support_scm.py", [
        ("class SupportTls(TailnetTlsServer):\n    def __init__(self, handler, tls):\n        super().__init__(handler, BIND, PORT, PEER, tls)\n        self.timeout=0.5\n\n    def get_request(self):\n        conn,remote=self.socket.accept()\n        try:\n            if remote[0]!=self.peer:\n                raise OSError('wrong peer')\n            conn.settimeout(8)\n            return self.tls.wrap_socket(conn,server_side=True),remote\n        except OSError:\n            conn.close()\n            raise\n",
         "from support_transport import BoundedSupportTls, guarded_archive_lease\n\nclass SupportTls(BoundedSupportTls):\n    def __init__(self, handler, tls):\n        super().__init__(handler, BIND, PORT, PEER, tls)\n"),
        ("owner=lambda:shared_guarded_lease(lock,lambda p:support_guard(p,WRITER_SID))",
         "owner=lambda:guarded_archive_lease(lock,lambda p:support_guard(p,WRITER_SID))"),
    ])
    edit(stage / "support_read_sidecar.py", [
        ("class SupportReadService(Service):",
         "from support_transport import ArchiveBusy\nfrom threading import Lock\n\nclass SupportReadService(Service):"),
        ("        self.sync_task = sync_task\n",
         "        self.sync_task = sync_task\n        self.sync_dispatch_lock = Lock()\n"),
        ("        control = dispatch_support_sync(self, ACTOR, PREFIX, method, path, headers, body)\n        if control is not None:\n            return control\n",
         "        if path == PREFIX + 'sync/inbox':\n            with self.sync_dispatch_lock:\n                return dispatch_support_sync(self, ACTOR, PREFIX, method, path, headers, body)\n"),
        ("        except (BlockingIOError, OSError):\n            return 503, {'error': 'archive_busy'}\n",
         "        except ArchiveBusy:\n            # The exclusive archive is unavailable. Authenticate via only the\n            # independent nonce database; never read archive data without lease.\n            try:\n                Service.verify(self, method, path, headers, body)\n            except PermissionError:\n                return 401, {'error': 'authentication_failed'}\n            except Exception:\n                return 503, {'error': 'service_unavailable'}\n            return 503, {'error': 'archive_busy'}\n        except (BlockingIOError, OSError):\n            return 503, {'error': 'service_unavailable'}\n"),
    ])


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("stage", type=Path)
    stage = parser.parse_args().stage.resolve()
    if not stage.is_dir() or "stage" not in stage.name.lower():
        raise ValueError("isolated stage directory required")
    apply(stage)
