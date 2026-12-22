"""Narrow, non-provider bridge to the existing canonical Support task.

No credentials, archive writes, scheduler registration, service installs, command
execution, or caller-supplied task/arguments. Task Scheduler owns concurrency.
"""
from contextlib import contextmanager
from pathlib import PureWindowsPath
import time

TASK_NAME = "BYL-Support-Inbox-Incremental"
TASK_PATH = "\\" + TASK_NAME
ERROR = "support_incremental_task_failed"


class TaskUnavailable(RuntimeError):
    pass


def _same_path(left, right):
    try:
        return str(PureWindowsPath(left)).casefold() == str(PureWindowsPath(right)).casefold()
    except (TypeError, ValueError):
        return False


class _ComTaskHandle:
    def __init__(self, raw):
        self.raw = raw

    def __getattr__(self, name):
        return getattr(self.raw, name)

    def close(self):
        self.raw = None


@contextmanager
def _registered_task():
    import pythoncom
    import win32com.client
    pythoncom.CoInitialize()
    scheduler = None
    handle = None
    try:
        scheduler = win32com.client.Dispatch("Schedule.Service")
        scheduler.Connect()
        handle = _ComTaskHandle(scheduler.GetFolder("\\").GetTask(TASK_NAME))
        yield handle
    finally:
        # Release IUnknown references before uninitializing this service thread.
        if handle is not None:
            handle.close()
        scheduler = None
        pythoncom.CoUninitialize()


def _resolve_sid(name):
    import win32security
    if str(name).startswith("S-1-"):
        return win32security.ConvertSidToStringSid(win32security.ConvertStringSidToSid(str(name)))
    sid, _, _ = win32security.LookupAccountName(None, str(name))
    return win32security.ConvertSidToStringSid(sid)


class SupportSyncTask:
    def __init__(self, archive, pythonw, writer_sid, *, task_context=_registered_task, resolve_sid=_resolve_sid, clock=time.time):
        self.code = PureWindowsPath(archive) / "triage-incremental-v1" / "code"
        self.script = self.code / "scheduled_run.pyw"
        self.pythonw = PureWindowsPath(pythonw)
        self.writer_sid = writer_sid
        self.task_context, self.resolve_sid, self.clock = task_context, resolve_sid, clock

    def _check(self, task):
        if str(task.Path).casefold() != TASK_PATH.casefold() or not task.Enabled:
            raise TaskUnavailable("unexpected Support task")
        definition = task.Definition
        settings = definition.Settings
        if not settings.Enabled or not settings.AllowDemandStart or int(settings.MultipleInstances) != 2:
            raise TaskUnavailable("Support no-overlap task unavailable")
        if int(definition.Triggers.Count) != 1 or str(definition.Triggers.Item(1).Repetition.Interval) != "PT5M":
            raise TaskUnavailable("unexpected Support schedule")
        principal = definition.Principal
        if self.resolve_sid(principal.UserId) != self.writer_sid or int(principal.LogonType) != 3:
            raise TaskUnavailable("unexpected Support task principal")
        actions = definition.Actions
        if int(actions.Count) != 1:
            raise TaskUnavailable("unexpected Support task actions")
        action = actions.Item(1)
        arguments = str(action.Arguments).strip()
        if arguments.startswith('"') and arguments.endswith('"'):
            arguments = arguments[1:-1]
        if (int(action.Type) != 0 or not _same_path(action.Path, self.pythonw)
                or not _same_path(action.WorkingDirectory, self.code)
                or not _same_path(arguments, self.script)):
            raise TaskUnavailable("unexpected Support task executable")

    def _last_run(self, task):
        try:
            dt = task.LastRunTime
            # Scheduler COM DATE represents local wall clock time; pywin32 may
            # attach a UTC TimeZoneInfo even on a non-UTC Windows host.
            stamp = int(dt.replace(tzinfo=None).timestamp())
            if dt.year < 2000 or stamp > self.clock() + 60:
                return 0
            return stamp
        except (AttributeError, OverflowError, OSError, ValueError, TypeError):
            return 0

    def _status(self, task):
        self._check(task)
        state = int(task.State)
        last = self._last_run(task)
        if state == 2:
            return {"state": "queued", "completed": 0}
        if state == 4:
            return {"state": "running", "completed": 0}
        if state != 3:
            raise TaskUnavailable("Support task not ready")
        if not last:
            return {"state": "not_started", "completed": 0}
        if int(task.LastTaskResult) == 0:
            return {"state": "idle", "completed": last}
        return {"state": "failed", "completed": 0, "error": ERROR}

    def available(self):
        try:
            self.status()
            return True
        except Exception:
            return False

    def status(self):
        with self.task_context() as task:
            return self._status(task)

    def start(self):
        with self.task_context() as task:
            status = self._status(task)
            if status["state"] in ("queued", "running"):
                return status
            # Coalesce repeat clicks/just-completed automatic runs.
            last = self._last_run(task)
            if last and 0 <= self.clock() - last < 10:
                return status
            # Do not bypass Scheduler policy (IgnoreNew); no replacement task.
            task.Run("")
            return {"state": "queued", "completed": status["completed"]}


def dispatch_support_sync(service, actor, prefix, method, path, headers, body):
    """Return None for every unrelated route; use the existing HMAC+scope verifier."""
    if path != prefix + "sync/inbox":
        return None
    if method not in ("GET", "POST") or (method == "GET" and body) or (method == "POST" and body != b"{}"):
        return 400, {"error": "invalid_request"}
    if headers.get("X-BYL-Actor") != actor:
        return 403, {"error": "access_denied"}
    try:
        # Revalidate the physical archive grant and replay protection using the
        # existing reader lease, then RELEASE it before any task invocation.
        with service.owner():
            authenticated = service.verify(method, path, headers, body)
    except PermissionError:
        return 401, {"error": "authentication_failed"}
    except Exception:
        return 503, {"error": "support_sync_unavailable"}
    if authenticated != actor:
        return 403, {"error": "access_denied"}
    if service.sync_task is None:
        return 409, {"error": "support_sync_not_enabled"}
    try:
        if method == "GET":
            return 200, service.sync_task.status()
        return 202, service.sync_task.start()
    except Exception:
        # Task ACL/COM failure is service-unavailable, not an ERP session denial.
        # Do not return raw OS errors, paths, actors, or mailbox data.
        return 503, {"error": "support_sync_unavailable"}
