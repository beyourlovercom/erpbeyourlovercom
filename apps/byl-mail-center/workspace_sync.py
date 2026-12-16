"""Durable scoped workspace sync progress using the existing PilotWorker.
No independent scheduler or provider authentication. The service lifetime owns
the sole worker, calls step(), and recovers interrupted work after exclusive stop.
"""
import time
from mailbox_workspace import FOLDERS
from protocols import SyncFailure

class WorkspaceSync:
    def __init__(self,worker,clock=time.time,interval=120):
        if type(interval) is not int or interval<60:raise ValueError("invalid sync interval")
        self.worker,self.store=worker,worker.store
        self.actor,self.mailbox=worker.actor,worker.mailbox
        self.clock,self.interval=clock,interval
        with self.store.tx() as c:
            c.execute("""CREATE TABLE IF NOT EXISTS workspace_sync (
                mailbox_id TEXT NOT NULL REFERENCES mailbox(id), folder TEXT NOT NULL,
                actor TEXT NOT NULL, state TEXT NOT NULL
                  CHECK(state IN ('queued','running','idle','failed','interrupted')),
                requested INTEGER NOT NULL, completed INTEGER,
                error TEXT, pages INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY(mailbox_id,folder))""")

    def scope(self,actor,mailbox,folder):
        if actor!=self.actor or mailbox!=self.mailbox or folder not in FOLDERS:
            raise PermissionError("outside workspace scope")
        self.worker.check("can_read")

    def request(self,actor,mailbox,folder):
        self.scope(actor,mailbox,folder)
        with self.store.tx() as c:
            row=c.execute("SELECT actor,state FROM workspace_sync WHERE mailbox_id=? AND folder=?",(mailbox,folder)).fetchone()
            if row and row[0]!=actor:raise PermissionError("different sync actor")
            if not row:
                c.execute("INSERT INTO workspace_sync VALUES (?,?,?,?,?,NULL,NULL,0)",
                          (mailbox,folder,actor,"queued",int(self.clock())))
            elif row[1] not in ("queued","running"):
                c.execute("UPDATE workspace_sync SET state='queued',requested=?,error=NULL WHERE mailbox_id=? AND folder=?",
                          (int(self.clock()),mailbox,folder))
        return self.status(actor,mailbox,folder)

    def status(self,actor,mailbox,folder):
        self.scope(actor,mailbox,folder)
        with self.store.tx() as c:
            row=c.execute("SELECT state,requested,completed,error,pages FROM workspace_sync WHERE mailbox_id=? AND folder=? AND actor=?",(mailbox,folder,actor)).fetchone()
            cursor=c.execute("SELECT epoch,last_uid,since_date FROM folder_cursor WHERE mailbox_id=? AND folder=?",(mailbox,FOLDERS[folder])).fetchone()
            count=0 if cursor is None else c.execute("SELECT COUNT(DISTINCT message_id) FROM inbox_uid WHERE mailbox_id=? AND folder=? AND epoch=?",(mailbox,FOLDERS[folder],cursor[0])).fetchone()[0]
            pending, pending_count = [], 0
            if cursor is not None:
                key = (mailbox,FOLDERS[folder],cursor[0])
                pending_count=c.execute("""SELECT COUNT(*) FROM workspace_message_pending
                    WHERE mailbox_id=? AND folder=? AND epoch=?""",key).fetchone()[0]
                pending=[{"uid":uid,"reason":reason} for uid,reason in c.execute(
                    """SELECT uid,reason FROM workspace_message_pending
                       WHERE mailbox_id=? AND folder=? AND epoch=? ORDER BY uid DESC LIMIT 20""",key)]
            return {"folder":folder,"state":row[0] if row else "not_started",
                    "requested":row[1] if row else None,"completed":row[2] if row else None,
                    "error":row[3] if row else None,"pages":row[4] if row else 0,
                    "message_count":count,"pending_count":pending_count,"pending":pending,"since_date":cursor[2] if cursor else None,
                    "last_uid":cursor[1] if cursor else None}

    def recover_after_exclusive_stop(self):
        with self.store.tx() as c:
            return c.execute("UPDATE workspace_sync SET state='interrupted',error='worker_interrupted' WHERE mailbox_id=? AND actor=? AND state='running'",(self.mailbox,self.actor)).rowcount

    def step(self,folder,*,today=None):
        self.scope(self.actor,self.mailbox,folder)
        now=int(self.clock())
        with self.store.tx() as c:
            row=c.execute("SELECT state,completed FROM workspace_sync WHERE mailbox_id=? AND folder=? AND actor=?",(self.mailbox,folder,self.actor)).fetchone()
            # Initial history import requires an explicit request. Later successful
            # folders can continue incrementally; errors await an operator retry.
            if row is None:return None
            if row[0]=="idle" and row[1] is not None and now-row[1]>=self.interval:
                c.execute("UPDATE workspace_sync SET state='queued',requested=? WHERE mailbox_id=? AND folder=?",(now,self.mailbox,folder))
            claim=c.execute("UPDATE workspace_sync SET state='running',error=NULL WHERE mailbox_id=? AND folder=? AND actor=? AND state='queued'",(self.mailbox,folder,self.actor)).rowcount
            if not claim:return None
        try:
            result=self.worker.sync_page(FOLDERS[folder],limit=20,today=today)
        except Exception as exc:
            code=(exc.stage if isinstance(exc,SyncFailure) else
                  "scope_changed" if isinstance(exc,PermissionError) else
                  "message_or_scope_invalid" if isinstance(exc,ValueError) else
                  "provider_or_transport_error")
            with self.store.tx() as c:
                c.execute("UPDATE workspace_sync SET state='failed',error=? WHERE mailbox_id=? AND folder=? AND state='running'",(code,self.mailbox,folder))
            return {"state":"failed","error":code}
        state="queued" if result["more"] else "idle"
        with self.store.tx() as c:
            c.execute("UPDATE workspace_sync SET state=?,completed=?,pages=pages+1 WHERE mailbox_id=? AND folder=? AND state='running'",
                      (state,int(self.clock()),self.mailbox,folder))
        return {"state":state,"processed":result["processed"],"more":result["more"]}
