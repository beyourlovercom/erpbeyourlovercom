"""Offline five-source candidate. The Windows SCM service does not select this mode."""
from contextlib import ExitStack, contextmanager
from dataclasses import dataclass
from pathlib import Path
import re

from mail_store import Store
from pilot_worker import ACTOR, ID
from workspace_runtime import WorkspaceRuntime

SOURCES = ("andy", "hiko", "pr", "support", "newsletter")
ROUTE = re.compile(r"/v1/mailboxes/([a-f0-9]{32})/(?:folders|sync|tags|outbox|messages)(?:/[^?#]*)?")


@dataclass(frozen=True)
class Source:
    name: str
    mailbox: str
    actor: str


def topology(manifest):
    """Only canonical private configuration; never infer a source from login/email."""
    if not isinstance(manifest, dict) or set(manifest) != set(SOURCES):
        raise ValueError("exactly five canonical sources required")
    sources = []
    for name in SOURCES:
        row = manifest[name]
        if not isinstance(row, dict) or set(row) != {"mailbox", "actor"}:
            raise ValueError("invalid source configuration")
        mailbox, actor = row["mailbox"], row["actor"]
        if not isinstance(mailbox, str) or not ID.fullmatch(mailbox) or not isinstance(actor, str) or not ACTOR.fullmatch(actor):
            raise ValueError("invalid source scope")
        sources.append(Source(name, mailbox, actor))
    if len({s.mailbox for s in sources}) != len(SOURCES):
        raise ValueError("duplicate mailbox mapping")
    return tuple(sources)


class OfflineRouter:
    def __init__(self, by_id):
        self._by_id = by_id
        self._closed = False

    def request(self, method, path, headers, body):
        match = ROUTE.fullmatch(path)
        runtime = self._by_id.get(match.group(1)) if match and not self._closed else None
        if runtime is None:
            return 401, {"error": "authentication_failed"}
        if method not in ("GET", "POST") or (method == "POST" and not re.fullmatch(r"/v1/mailboxes/[a-f0-9]{32}/sync/(?:inbox|sent)", path)):
            return 405, {"error": "offline_operation_disabled"}
        return runtime.request(method, path, headers, body)

    def poll_fixture(self, mailbox, folder, *, today=None):
        """Manual test-only step; no background worker and no provider access."""
        runtime = self._by_id.get(mailbox) if not self._closed else None
        if runtime is None or runtime.worker.imap is None:
            raise PermissionError("offline fixture unavailable")
        return runtime.sync_jobs.step(folder, today=today)


@contextmanager
def stage_offline(base, manifest, *, enabled=False, guard, acquire_owner, store_keys, signing_key, fixtures=None):
    """Use disposable, preprovisioned isolated roots under a caller's exclusive lease."""
    if enabled is not True:
        raise PermissionError("multi-source staging disabled")
    scopes = topology(manifest)
    fixtures = fixtures or {}
    if not isinstance(fixtures, dict) or set(fixtures) - set(SOURCES):
        raise ValueError("invalid fixture sources")
    if not isinstance(signing_key, bytes) or len(signing_key) != 32 or set(store_keys) != set(SOURCES):
        raise ValueError("invalid isolated keys")
    if any(not isinstance(x, bytes) or len(x) != 32 for x in store_keys.values()):
        raise ValueError("invalid isolated keys")
    if len(set(store_keys.values()) | {signing_key}) != len(SOURCES) + 1:
        raise ValueError("independent keys required")
    base = Path(base)
    if not base.is_absolute() or base.resolve() != base or not base.is_dir():
        raise PermissionError("explicit existing staging base required")
    with ExitStack() as stack:
        roots = []
        for scope in scopes:
            root = base / scope.name
            if root.resolve() != root or not root.is_dir():
                raise PermissionError("noncanonical source directory")
            for item in (root, root / "attachments", root / "mail-center.sqlite3"):
                if item.resolve() != item or not item.exists():
                    raise PermissionError("preprovisioned isolated store required")
                guard(item)
            if (root / ".restore-quarantine").exists():
                raise PermissionError("quarantined source")
            roots.append(root)
        for root in roots:
            stack.enter_context(acquire_owner(root))
        runtimes = {}
        for scope, root in zip(scopes, roots):
            def approved(root=root):
                for item in (root, root / "attachments", root / "mail-center.sqlite3"):
                    guard(item)
                if (root / ".restore-quarantine").exists():
                    raise PermissionError("quarantined source")
            store = Store(root, store_keys[scope.name])
            with store.tx() as conn:
                if conn.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():
                    raise PermissionError("quarantined source")
                if conn.execute("SELECT id FROM mailbox").fetchall() != [(scope.mailbox,)]:
                    raise PermissionError("store does not match canonical mailbox")
            runtime = WorkspaceRuntime(
                store, signing_key, {"actor": scope.actor, "mailbox": scope.mailbox,
                                     "approved_address": scope.name + "@beyourlover.com"},
                approved, live=False, imap=fixtures.get(scope.name),
            )
            runtimes[scope.mailbox] = runtime
        for runtime in runtimes.values():
            runtime.sync_jobs.recover_after_exclusive_stop()
        router = OfflineRouter(runtimes)
        try:
            yield router
        finally:
            router._closed = True
