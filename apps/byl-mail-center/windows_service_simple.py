"""V1.2 ordinary-directory Windows service, health-only until ERP acceptance."""
import ipaddress
import re
import json
import os
from pathlib import Path
import ssl
import time
from http.server import HTTPServer
import servicemanager
import win32api,win32con,win32event,win32file,win32security,win32service,win32serviceutil
from mail_store import Store
from service_api import Service,make_server
from activation_settings import ActivationSettings,validate_scope
from auth_job import AuthJob
from auth_dispatcher import AuthDispatcher
from storage_security import assert_private

NAME="BYLMailCenter"
ROOT=Path(r"E:\ai\007mailcenter")
DATA_VOLUME=ROOT
CFG=ROOT/"config"/"service-simple.json"
TAILNET=ipaddress.ip_network("100.64.0.0/10")
ADMIN={"S-1-5-18","S-1-5-32-544"}
MUTATE=0x10000000|0x40000000|0x10000|0x40000|0x80000|0x116|0x40

def identity():
    token=win32security.OpenProcessToken(win32api.GetCurrentProcess(),win32con.TOKEN_QUERY)
    try:
        current=win32security.ConvertSidToStringSid(win32security.GetTokenInformation(token,win32security.TokenUser)[0])
        expected=win32security.ConvertSidToStringSid(win32security.LookupAccountName(None,"NT SERVICE\\"+NAME)[0])
        groups=win32security.GetTokenInformation(token,win32security.TokenGroups)
        if current!=expected or any(win32security.ConvertSidToStringSid(g[0]) in ADMIN and g[1]&4 for g in groups):
            raise PermissionError("dedicated non-admin service identity required")
        return current
    finally:token.Close()

def trusted_read(path,sid):
    st=path.lstat()
    if getattr(st,"st_file_attributes",0)&0x400 or not path.is_file() or st.st_size>8192:
        raise ValueError("untrusted configuration file")
    sd=win32security.GetNamedSecurityInfo(str(path),win32security.SE_FILE_OBJECT,win32security.OWNER_SECURITY_INFORMATION|win32security.DACL_SECURITY_INFORMATION)
    owner=win32security.ConvertSidToStringSid(sd.GetSecurityDescriptorOwner())
    acl=sd.GetSecurityDescriptorDacl()
    if owner not in ADMIN or acl is None or not acl.GetAceCount():
        raise PermissionError("administrator owned configuration required")
    for n in range(acl.GetAceCount()):
        ace=acl.GetAce(n)
        if len(ace)!=3 or ace[0][0]!=win32security.ACCESS_ALLOWED_ACE_TYPE:
            raise PermissionError("unsupported configuration ACL")
        trustee=win32security.ConvertSidToStringSid(ace[2])
        if trustee not in ADMIN|{sid,"S-1-3-4"} or (trustee==sid and ace[1]&MUTATE):
            raise PermissionError("untrusted configuration ACL")
    return json.loads(path.read_text(encoding="utf-8-sig"))

def validate_config(c):
    base={"storage","bind","peer","port"}
    if set(c)==base:
        pass
    elif set(c)==base|{"mode","actor","approved_address","mailbox"} and c["mode"]=="workspace":
        validate_scope(c["actor"],c["approved_address"])
        if not re.fullmatch("[a-f0-9]{32}",c["mailbox"]):
            raise ValueError("invalid workspace mailbox")
    elif set(c)==base|{"mode","actor","approved_address"} and c["mode"] in ("settings_pilot","auth_pilot"):
        validate_scope(c["actor"],c["approved_address"])
    else:
        raise ValueError("invalid simple storage config")
    if c["storage"]!="ordinary_directory":
        raise ValueError("invalid simple storage config")
    if (ipaddress.ip_address(c["bind"]) not in TAILNET or ipaddress.ip_address(c["peer"]) not in TAILNET
        or c["bind"]==c["peer"] or type(c["port"]) is not int or c["port"]!=18746):
        raise ValueError("invalid private endpoint")
    return c

def check_data(path):
    # No virtual disk or drive mount dependency. Require exact ordinary project
    # paths, private NTFS ACL and no reparse point on any managed ancestor.
    path=Path(path)
    if not path.is_relative_to(ROOT):
        raise ValueError("outside project")
    for p in (ROOT,*reversed([x for x in path.parents if x!=ROOT and x.is_relative_to(ROOT)]),path):
        assert_private(p)
        if p!=ROOT and not p.is_relative_to(ROOT):
            raise ValueError("unexpected path")
    if not path.exists():raise ValueError("required file missing")

class GuardFailure(Exception):
    def __init__(self,point,exc):
        self.point=point
        self.winerror=getattr(exc,"winerror",None)
        self.kind=type(exc).__name__
        super().__init__("ordinary directory guard failed")

def guard(sid):
    point="config"
    try:
        validate_config(trusted_read(CFG,sid))
        for label,p in (("data",ROOT/"data"),("attachments",ROOT/"data"/"attachments"),
            ("database",ROOT/"data"/"mail-center.sqlite3"),("key_dir",ROOT/"keys"),
            ("store_key",ROOT/"keys"/"store"),("sign_key",ROOT/"keys"/"signing"),
            ("tls_cert",ROOT/"keys"/"tls.pem"),("tls_key",ROOT/"keys"/"tls.key")):
            point=label
            check_data(p)
        if (ROOT/"data"/".restore-quarantine").exists():
            raise ValueError("quarantined store")
        return True
    except Exception as exc:
        raise GuardFailure(point,exc) from None

def record_startup(state, stage=None, error_type=None, winerror=None):
    directory=ROOT/"logs"
    assert_private(directory)
    temp=directory/("startup-"+str(os.getpid())+"-"+str(time.time_ns())+".json")
    with temp.open("x",encoding="utf-8") as f:
        json.dump({"state":state,"pid":os.getpid(),"at":int(time.time()),"stage":stage,"error_type":error_type,"winerror":winerror},f)
        f.flush()
        os.fsync(f.fileno())

def readkey(p):
    check_data(p)
    with p.open("rb") as f:k=f.read(33)
    if len(k)!=32:raise ValueError("invalid key")
    return k

class HealthOnly(Service):
    def __init__(self,store,sign,sid):
        super().__init__(store,sign,settings_only=True)
        self.sid=sid
    def request(self,method,path,headers,body):
        try:guard(self.sid)
        except Exception:return 503,{"error":"activation_gate_closed"}
        if method!="GET" or path!="/v1/health":
            return 409,{"error":"preactivation_health_only"}
        return super().request(method,path,headers,body)

class ScopedSettings(ActivationSettings):
    def __init__(self,store,sign,sid,config,auth_jobs=None):
        super().__init__(store,sign,config["actor"],config["approved_address"],auth_jobs=auth_jobs)
        self.sid,self.config=sid,config
    def request(self,method,path,headers,body):
        try:
            guard(self.sid)
            if validate_config(trusted_read(CFG,self.sid))!=self.config:
                raise ValueError("configuration changed")
        except Exception:return 503,{"error":"activation_gate_closed"}
        return super().request(method,path,headers,body)

def factory(c,ctx):
    class PrivateHTTP(HTTPServer):
        def get_request(self):
            s,addr=self.socket.accept()
            try:
                if addr[0] not in (c["peer"],c["bind"]):raise OSError("wrong peer")
                s.settimeout(4)
                return ctx.wrap_socket(s,server_side=True),addr
            except BaseException:
                s.close()
                raise
        def handle_error(self,*_):pass
    return lambda handler,port:PrivateHTTP((c["bind"],port),handler)

class MailCenterWindowsService(win32serviceutil.ServiceFramework):
    _svc_name_=NAME
    _svc_display_name_="BYL Mail Center V1.2 (Health only)"
    def __init__(self,args):
        super().__init__(args)
        self.stop_event=win32event.CreateEvent(None,0,0,None)
    def SvcStop(self):
        self.ReportServiceStatus(win32service.SERVICE_STOP_PENDING)
        win32event.SetEvent(self.stop_event)
    def SvcDoRun(self):
        server=None
        sid=None
        mutex=None
        dispatcher=None
        stage="identity"
        try:
            sid=identity()
            record_startup("dedicated_identity_verified")
            stage="singleton"
            mutex=win32event.CreateMutex(None,True,"Global\\BYLMailCenter-007")
            if win32api.GetLastError()==183:raise ValueError("duplicate service instance")
            stage="config"
            c=validate_config(trusted_read(CFG,sid))
            stage="directory_guard"
            guard(sid)
            stage="keys"
            key=readkey(DATA_VOLUME/"keys"/"store")
            sign=readkey(DATA_VOLUME/"keys"/"signing")
            if key==sign:raise ValueError("independent keys required")
            stage="store"
            store=Store(DATA_VOLUME/"data",key)
            with store.tx() as db:
                if db.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():raise ValueError("quarantined store")
            if not store.health():raise ValueError("unhealthy store")
            stage="tls"
            ctx=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            ctx.minimum_version=ssl.TLSVersion.TLSv1_2
            ctx.load_cert_chain(str(DATA_VOLUME/"keys"/"tls.pem"),str(DATA_VOLUME/"keys"/"tls.key"))
            stage="listener"
            pilot=c.get("mode") in ("settings_pilot","auth_pilot")
            jobs=None
            if c.get("mode") in ("auth_pilot","workspace"):
                stage="auth_dispatcher"
                jobs=AuthJob(store,c["actor"],c["approved_address"])
                def approved():
                    if win32event.WaitForSingleObject(self.stop_event,0)!=win32event.WAIT_TIMEOUT:
                        raise PermissionError("service stopping")
                    guard(sid)
                    if validate_config(trusted_read(CFG,sid))!=c:
                        raise PermissionError("approval changed")
                if c["mode"]=="workspace":
                    from workspace_runtime import WorkspaceRuntime
                    workspace=WorkspaceRuntime(store,sign,c,approved,live=True)
                else:
                    dispatcher=AuthDispatcher(jobs,approved,allow_network=True)
                    dispatcher.start()
            stage="listener"
            handler=ScopedSettings(store,sign,sid,c,auth_jobs=jobs) if pilot else HealthOnly(store,sign,sid)
            if c.get("mode")=="workspace":handler=workspace
            server=make_server(handler,c["port"],factory=factory(c,ctx))
            server.timeout=.5
            if c.get("mode")=="workspace":
                workspace.start()
                dispatcher=workspace
            record_startup("workspace_ready" if c.get("mode")=="workspace" else "auth_pilot_ready" if jobs else "settings_pilot_ready" if pilot else "health_only_ready")
            servicemanager.LogInfoMsg("BYL_MAIL_CENTER_RESTRICTED_SERVICE_READY")
            while win32event.WaitForSingleObject(self.stop_event,0)==win32event.WAIT_TIMEOUT:
                stage="continuous_directory_guard"
                guard(sid)
                if validate_config(trusted_read(CFG,sid))!=c:
                    raise ValueError("configuration changed; restart required")
                if dispatcher is not None and not dispatcher.healthy():
                    raise RuntimeError("authentication dispatcher stopped")
                stage="request"
                server.handle_request()
        except Exception as exc:
            if sid is not None:
                try:record_startup("activation_gate_blocked",stage+":"+exc.point if isinstance(exc,GuardFailure) else stage,exc.kind if isinstance(exc,GuardFailure) else type(exc).__name__,getattr(exc,"winerror",None))
                except Exception:pass
            servicemanager.LogErrorMsg("BYL_MAIL_CENTER_ACTIVATION_GATE_BLOCKED")
            raise RuntimeError("Mail Center activation gate blocked") from None
        finally:
            if server:server.server_close()
            if dispatcher is not None:dispatcher.stop()
            if mutex is not None:mutex.Close()

if __name__=="__main__":
    servicemanager.Initialize()
    servicemanager.PrepareToHostSingle(MailCenterWindowsService)
    servicemanager.StartServiceCtrlDispatcher()