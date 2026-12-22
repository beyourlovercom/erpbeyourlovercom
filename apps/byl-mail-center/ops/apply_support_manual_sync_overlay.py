"""Apply manually reviewed Support task-bridge adapters only to an isolated stage."""
import argparse
from pathlib import Path


def edit(path, replacements):
    source = path.read_text(encoding="utf-8")
    for old, new in replacements:
        if source.count(old) != 1:
            raise ValueError("unexpected overlay source " + path.name + " / " + old[:70])
        source = source.replace(old, new)
    path.write_text(source, encoding="utf-8")


def apply(stage):
    edit(stage / "support_read_sidecar.py", [
        ("class SupportReadService(Service):",
         "from support_sync_task_bridge import dispatch_support_sync\n\nclass SupportReadService(Service):"),
        ("def __init__(self, store, key, guard, *, owner=nullcontext, admin_actor=None, **kwargs):",
         "def __init__(self, store, key, guard, *, owner=nullcontext, admin_actor=None, sync_task=None, **kwargs):"),
        ("        self.owner = owner\n",
         "        self.owner = owner\n        self.sync_task = sync_task\n"),
        ("    def request(self, method, path, headers, body):\n",
         "    def request(self, method, path, headers, body):\n        control = dispatch_support_sync(self, ACTOR, PREFIX, method, path, headers, body)\n        if control is not None:\n            return control\n"),
        ("            with self.owner():\n                return super().request(method, path, headers, body)",
         "            with self.owner():\n                status, data = super().request(method, path, headers, body)\n            if status == 200 and method == 'GET' and path == '/v1/settings' and headers.get('X-BYL-Actor') == ACTOR:\n                data = dict(data)\n                data['support_sync'] = self.sync_task is not None and self.sync_task.available()\n            return status, data"),
    ])
    edit(stage / "support_scm.py", [
        ("from support_archive_readonly import ReadOnlySupportStore",
         "from support_archive_readonly import ReadOnlySupportStore\nfrom support_sync_task_bridge import SupportSyncTask"),
        ("        api=SupportReadService(store,api_key,guard,admin_actor=admin,\n",
         "        api=SupportReadService(store,api_key,guard,admin_actor=admin,\n            sync_task=SupportSyncTask(ARCHIVE, Path(__file__).resolve().parent.parent / 'runtime' / 'venv' / 'Scripts' / 'pythonw.exe', WRITER_SID),\n"),
    ])


if __name__ == "__main__":
    p = argparse.ArgumentParser()
    p.add_argument("stage", type=Path)
    stage = p.parse_args().stage.resolve()
    if not stage.is_dir() or "stage" not in stage.name.lower():
        raise ValueError("isolated stage directory required")
    apply(stage)
