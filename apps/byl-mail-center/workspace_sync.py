"""Durable scoped workspace sync progress using the existing PilotWorker.
No independent scheduler or provider authentication. The service lifetime owns
the sole worker, calls step(), and recovers interrupted work after exclusive stop.
"""
import time
from mail_store import UNKNOWN_ORDER_TIME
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
            c.execute("""CREATE TABLE IF NOT EXISTS workspace_sync_retry (
                mailbox_id TEXT NOT NULL,folder TEXT NOT NULL,attempt INTEGER NOT NULL,
                next_at INTEGER NOT NULL, PRIMARY KEY(mailbox_id,folder))""")
            c.execute("""CREATE TABLE IF NOT EXISTS workspace_sync_reconcile (
                mailbox_id TEXT NOT NULL,folder TEXT NOT NULL,epoch INTEGER NOT NULL,
                checked_at INTEGER NOT NULL,provider_count INTEGER NOT NULL,imported INTEGER NOT NULL,
                pending INTEGER NOT NULL,missing INTEGER NOT NULL,latest_arrival INTEGER,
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
                now=int(self.clock())
                # Duplicate clicks after a completed cycle are a readback, not
                # another provider request. Manual retry of a hard failure remains available.
                completed=c.execute("SELECT completed FROM workspace_sync WHERE mailbox_id=? AND folder=?",(mailbox,folder)).fetchone()[0]
                if row[1]!="idle" or completed is None or not 0<=now-completed<10:
                    c.execute("UPDATE workspace_sync SET state='queued',requested=?,error=NULL WHERE mailbox_id=? AND folder=?",
                              (now,mailbox,folder))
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
            retry=c.execute("SELECT attempt,next_at FROM workspace_sync_retry WHERE mailbox_id=? AND folder=?",(mailbox,folder)).fetchone()
            summary=None
            newest=None
            invalid=0
            if cursor is not None:
                newest,invalid=c.execute("""SELECT MAX(CASE WHEN t.sort_at>0 THEN t.sort_at END),
                    COUNT(DISTINCT CASE WHEN t.sort_at=? THEN t.message_id END)
                    FROM inbox_uid u JOIN message_order_time t ON t.message_id=u.message_id
                    WHERE u.mailbox_id=? AND u.folder=? AND u.epoch=?""",(UNKNOWN_ORDER_TIME,mailbox,FOLDERS[folder],cursor[0])).fetchone()
                sr=c.execute("""SELECT checked_at,provider_count,imported,pending,missing,latest_arrival FROM workspace_sync_reconcile
                    WHERE mailbox_id=? AND folder=? AND epoch=?""",(mailbox,folder,cursor[0])).fetchone()
                if sr:summary=dict(zip(("checked_at","provider_count","imported","pending","missing","latest_arrival"),sr))
            return {"folder":folder,"state":row[0] if row else "not_started",
                    "requested":row[1] if row else None,"completed":row[2] if row else None,
                    "error":row[3] if row else None,"pages":row[4] if row else 0,
                    "message_count":count,"pending_count":pending_count,"pending":pending,"since_date":cursor[2] if cursor else None,
                    "last_uid":cursor[1] if cursor else None,"recent_reconcile":summary,
                    "latest_indexed_at":newest,"unknown_time_count":invalid,
                    "retry_at":retry[1] if retry else None,"retry_attempt":retry[0] if retry else 0}

    def recover_after_exclusive_stop(self):
        with self.store.tx() as c:
            rows=c.execute("SELECT folder FROM workspace_sync WHERE mailbox_id=? AND actor=? AND state='running'",(self.mailbox,self.actor)).fetchall()
            for (folder,) in rows:
                c.execute("INSERT OR REPLACE INTO workspace_sync_retry VALUES (?,?,?,?)",(self.mailbox,folder,1,int(self.clock())+30))
            return c.execute("UPDATE workspace_sync SET state='interrupted',error='worker_interrupted' WHERE mailbox_id=? AND actor=? AND state='running'",(self.mailbox,self.actor)).rowcount

    def step(self,folder,*,today=None):
        self.scope(self.actor,self.mailbox,folder)
        now=int(self.clock())
        with self.store.tx() as c:
            row=c.execute("SELECT state,completed FROM workspace_sync WHERE mailbox_id=? AND folder=? AND actor=?",(self.mailbox,folder,self.actor)).fetchone()
            # Initial history import requires an explicit request. Transient
            # outages retry only after persisted, capped backoff; hard errors
            # stay paused for the operator rather than repeatedly authenticating.
            if row is None:return None
            if row[0]=="idle" and row[1] is not None and now-row[1]>=self.interval:
                c.execute("UPDATE workspace_sync SET state='queued',requested=? WHERE mailbox_id=? AND folder=?",(now,self.mailbox,folder))
            if row[0] in ("failed","interrupted"):
                retry=c.execute("SELECT next_at FROM workspace_sync_retry WHERE mailbox_id=? AND folder=?",(self.mailbox,folder)).fetchone()
                if retry is not None and retry[0]<=now:
                    c.execute("UPDATE workspace_sync SET state='queued',requested=? WHERE mailbox_id=? AND folder=?",(now,self.mailbox,folder))
            claim=c.execute("UPDATE workspace_sync SET state='running',error=NULL WHERE mailbox_id=? AND folder=? AND actor=? AND state='queued'",(self.mailbox,folder,self.actor)).rowcount
            if not claim:return None
        try:
            result=self.worker.sync_page(FOLDERS[folder],limit=20,today=today,now=now)
        except Exception as exc:
            code=(exc.stage if isinstance(exc,SyncFailure) else
                  "scope_changed" if isinstance(exc,PermissionError) else
                  "message_or_scope_invalid" if isinstance(exc,ValueError) else
                  "provider_or_transport_error")
            with self.store.tx() as c:
                c.execute("UPDATE workspace_sync SET state='failed',error=? WHERE mailbox_id=? AND folder=? AND state='running'",(code,self.mailbox,folder))
                if isinstance(exc,SyncFailure) and exc.retryable:
                    saved=c.execute("SELECT attempt FROM workspace_sync_retry WHERE mailbox_id=? AND folder=?",(self.mailbox,folder)).fetchone()
                    attempt=min(6,(saved[0] if saved else 0)+1)
                    delay=(30,60,120,300,600,1800)[attempt-1]
                    c.execute("INSERT OR REPLACE INTO workspace_sync_retry VALUES (?,?,?,?)",(self.mailbox,folder,attempt,int(self.clock())+delay))
                else:
                    c.execute("DELETE FROM workspace_sync_retry WHERE mailbox_id=? AND folder=?",(self.mailbox,folder))
            return {"state":"failed","error":code}
        state="queued" if result["more"] else "idle"
        with self.store.tx() as c:
            c.execute("UPDATE workspace_sync SET state=?,completed=?,pages=pages+1 WHERE mailbox_id=? AND folder=? AND state='running'",
                      (state,int(self.clock()),self.mailbox,folder))
            c.execute("DELETE FROM workspace_sync_retry WHERE mailbox_id=? AND folder=?",(self.mailbox,folder))
            if (summary:=result.get("reconcile")) is not None:
                c.execute("INSERT OR REPLACE INTO workspace_sync_reconcile VALUES (?,?,?,?,?,?,?,?,?)",
                          (self.mailbox,folder,result["epoch"],summary["checked_at"],summary["provider_count"],summary["imported"],
                           summary["pending"],summary["missing"],summary["latest_arrival"]))
        return {"state":state,"processed":result["processed"],"more":result["more"]}
