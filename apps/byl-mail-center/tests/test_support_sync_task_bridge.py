from contextlib import contextmanager, nullcontext
from datetime import datetime, timezone
from types import SimpleNamespace as S
import unittest
from support_sync_task_bridge import SupportSyncTask, TaskUnavailable, dispatch_support_sync

ROOT = r"C:\support-fixture"
SCRIPT = ROOT + r"\triage-incremental-v1\code\scheduled_run.pyw"
PYTHONW = r"C:\fixture\pythonw.exe"
WRITER = "fixture-writer-sid"
NOW = 1797840000
ACTOR = "erp-fixture"
PREFIX = "/v1/mailboxes/" + "a"*32 + "/"


class One:
    Count = 1
    def __init__(self, item): self.item = item
    def Item(self, index):
        assert index == 1
        return self.item


class FakeTask:
    Path = r"\BYL-Support-Inbox-Incremental"
    Enabled = True
    State = 3
    LastTaskResult = 0
    LastRunTime = datetime.fromtimestamp(NOW-60).replace(tzinfo=timezone.utc)
    def __init__(self):
        self.runs = []
        self.Definition = S(Settings=S(Enabled=True,AllowDemandStart=True,MultipleInstances=2),
            Triggers=One(S(Repetition=S(Interval="PT5M"))),
            Principal=S(UserId=WRITER,LogonType=3),
            Actions=One(S(Type=0,Path=PYTHONW,WorkingDirectory=ROOT+r"\triage-incremental-v1\code",Arguments='"'+SCRIPT+'"')))
    def Run(self, arguments): self.runs.append(arguments);self.State = 4


class TaskBridgeTests(unittest.TestCase):
    def setUp(self):
        self.task = FakeTask()
        self.bridge = SupportSyncTask(ROOT,PYTHONW,WRITER, task_context=lambda:nullcontext(self.task),
                                      resolve_sid=lambda s:s,clock=lambda:NOW)

    def test_actual_state_and_one_fixed_trigger(self):
        self.assertTrue(self.bridge.available())
        self.assertEqual({"state":"idle","completed":NOW-60},self.bridge.status())
        self.assertEqual({"state":"queued","completed":NOW-60},self.bridge.start())
        self.assertEqual("running",self.bridge.start()["state"])
        self.assertEqual([""],self.task.runs)
        self.task.State=3;self.task.LastRunTime=datetime.fromtimestamp(NOW-1).replace(tzinfo=timezone.utc)
        self.assertEqual("idle",self.bridge.start()["state"])
        self.assertEqual([""],self.task.runs)

    def test_failure_is_not_success_and_retry_allowed(self):
        self.task.LastTaskResult=1
        self.assertEqual({"state":"failed","completed":0,"error":"support_incremental_task_failed"},self.bridge.status())
        self.assertEqual("queued",self.bridge.start()["state"])
        self.assertEqual([""],self.task.runs)

    def test_wrong_task_policy_identity_or_executable_never_runs(self):
        changes=[lambda t:setattr(t,"Path",r"\ArbitraryTask"),
            lambda t:setattr(t.Definition.Settings,"MultipleInstances",0),
            lambda t:setattr(t.Definition.Settings,"AllowDemandStart",False),
            lambda t:setattr(t.Definition.Principal,"UserId","other"),
            lambda t:setattr(t.Definition.Actions.item,"Arguments",SCRIPT+" --arbitrary"),
            lambda t:setattr(t.Definition.Actions.item,"Path",r"C:\other.exe"),
            lambda t:setattr(t.Definition.Triggers.item.Repetition,"Interval","PT1M")]
        for change in changes:
            with self.subTest():
                self.setUp();change(self.task)
                self.assertFalse(self.bridge.available())
                with self.assertRaises(TaskUnavailable):self.bridge.start()
                self.assertEqual([],self.task.runs)

    def test_signed_scoped_dispatch_releases_reader_lease_before_run(self):
        held = False
        calls = []
        @contextmanager
        def lease():
            nonlocal held
            held=True
            try:yield
            finally:held=False
        def verify(method,path,headers,body):
            self.assertTrue(held);calls.append(method)
            if headers.get("signature")!="fixture-valid":raise PermissionError()
            return ACTOR
        def start():
            self.assertFalse(held)
            return self.bridge.start()
        service=S(owner=lease,verify=verify,sync_task=S(status=self.bridge.status,start=start))
        headers={"X-BYL-Actor":ACTOR,"signature":"fixture-valid"}
        self.assertIsNone(dispatch_support_sync(service,ACTOR,PREFIX,"POST",PREFIX+"sync/sent",headers,b"{}"))
        self.assertEqual(403,dispatch_support_sync(service,ACTOR,PREFIX,"POST",PREFIX+"sync/inbox",{**headers,"X-BYL-Actor":"admin"},b"{}")[0])
        self.assertEqual(400,dispatch_support_sync(service,ACTOR,PREFIX,"POST",PREFIX+"sync/inbox",headers,b'{"task":"other"}')[0])
        self.assertEqual(401,dispatch_support_sync(service,ACTOR,PREFIX,"POST",PREFIX+"sync/inbox",{**headers,"signature":"bad"},b"{}")[0])
        self.assertEqual([],self.task.runs)
        self.assertEqual(200,dispatch_support_sync(service,ACTOR,PREFIX,"GET",PREFIX+"sync/inbox",headers,b"")[0])
        self.assertEqual([],self.task.runs)
        self.assertEqual(202,dispatch_support_sync(service,ACTOR,PREFIX,"POST",PREFIX+"sync/inbox",headers,b"{}")[0])
        self.assertEqual([""],self.task.runs)
