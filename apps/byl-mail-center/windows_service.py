"""Permanent Windows service, preactivation health-only; fail closed."""
import ipaddress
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
from storage_security import assert_private

NAME="BYLMailCenter"
ROOT=Path(r"E:\ai\007mailcenter")
MOUNT=ROOT/"storage"/"mounted"
CFG=ROOT/"config"/"service.json"
PROOF=ROOT/"config"/"volume-proof.json"
VOLUME="\\\\?\\Volume{9b307f71-2349-4593-bbc1-89969a09afc2}\\"
DATA_VOLUME=Path(VOLUME)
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

def verify_proof(proof,now):
    if (set(proof)!={"volume","protected","encrypted","method","unlocked","checked_at"} or
        not isinstance(proof["volume"],str) or proof["volume"].lower()!=VOLUME.lower() or
        proof["protected"] is not True or proof["encrypted"] is not True or
        proof["unlocked"] is not True or proof["method"]!="XtsAes256" or
        type(proof["checked_at"]) is not int or not 0<=now-proof["checked_at"]<=120):
        raise ValueError("fresh protected-volume proof required")

class VolumePathError(Exception):
    def __init__(self,point,exc):
        self.point=point
        self.winerror=getattr(exc,"winerror",None)
        self.kind=type(exc).__name__
        super().__init__("volume path verification failed")

def actual_volume(path):
    # FILE_NAME_OPENED | VOLUME_NAME_GUID: identity of actual opened object.
    # No backup privileges or access to volume device handles.
    point="open"
    try:
        h=win32file.CreateFile(str(path),0x80,
            win32con.FILE_SHARE_READ|win32con.FILE_SHARE_WRITE|win32con.FILE_SHARE_DELETE,
            None,win32con.OPEN_EXISTING,0x02000000,None)
        try:
            point="guid"
            final=win32file.GetFinalPathNameByHandle(h,9).lower()
        finally:
            h.Close()
        prefix,sep,_=final.partition("}\\")
        if not sep or not prefix.startswith("\\\\?\\volume{"):
            raise ValueError("actual volume GUID unavailable")
        return prefix+sep
    except Exception as exc:
        raise VolumePathError(point,exc) from None

def check_mount():
    # The administrator-owned proof attests the exact VHDX, M: and management
    # junction association. The service does not use or open the junction.
    # It independently validates actual opened data objects, never a path alias.
    expected=VOLUME.lower()
    for label,path,want in (("host",ROOT,False),("actual_data",DATA_VOLUME/"data",True)):
        try:
            actual=actual_volume(path)
        except VolumePathError as exc:
            exc.point=label+":"+exc.point
            raise
        if (actual==expected)!=want:
            raise ValueError("unexpected actual volume GUID")


def validate_config(c):
    if set(c)!={"volume","bind","peer","port","recovery_custody_confirmed"}:
        raise ValueError("invalid activation config")
    if c["volume"].lower()!=VOLUME.lower() or c["recovery_custody_confirmed"] is not True:
        raise ValueError("recovery custody not confirmed")
    if (ipaddress.ip_address(c["bind"]) not in TAILNET or ipaddress.ip_address(c["peer"]) not in TAILNET
        or c["bind"]==c["peer"] or type(c["port"]) is not int or c["port"]!=18746):
        raise ValueError("invalid private endpoint")
    return c

def check_data(path):
    assert_private(path)
    if actual_volume(path)!=VOLUME.lower():
        raise ValueError("file not on expected protected volume")

class GuardFailure(Exception):
    def __init__(self,point,exc):
        self.point=point+":"+exc.point if isinstance(exc,VolumePathError) else point
        self.winerror=getattr(exc,"winerror",None)
        self.kind=getattr(exc,"kind",type(exc).__name__)
        super().__init__("protected volume guard failed")

def guard(sid):
    point="proof"
    try:
        verify_proof(trusted_read(PROOF,sid),int(time.time()))
        point="mount"
        check_mount()
        for label,p in (("data",DATA_VOLUME/"data"),("attachments",DATA_VOLUME/"data"/"attachments"),
            ("database",DATA_VOLUME/"data"/"mail-center.sqlite3"),("key_dir",DATA_VOLUME/"keys"),
            ("store_key",DATA_VOLUME/"keys"/"store"),("sign_key",DATA_VOLUME/"keys"/"signing"),
            ("tls_cert",DATA_VOLUME/"keys"/"tls.pem"),("tls_key",DATA_VOLUME/"keys"/"tls.key")):
            point=label
            check_data(p)
        point="quarantine"
        if (DATA_VOLUME/"data"/".restore-quarantine").exists():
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

def factory(c,ctx):
    class PrivateHTTP(HTTPServer):
        def get_request(self):
            s,addr=self.socket.accept()
            try:
                if addr[0]!=c["peer"]:raise OSError("wrong peer")
                s.settimeout(4)
                return ctx.wrap_socket(s,server_side=True),addr
            except BaseException:
                s.close()
                raise
        def handle_error(self,*_):pass
    return lambda handler,port:PrivateHTTP((c["bind"],port),handler)

class MailCenterWindowsService(win32serviceutil.ServiceFramework):
    _svc_name_=NAME
    _svc_display_name_="BYL Mail Center (Preactivation)"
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
        stage="identity"
        try:
            sid=identity()
            record_startup("dedicated_identity_verified")
            stage="singleton"
            mutex=win32event.CreateMutex(None,True,"Global\\BYLMailCenter-007")
            if win32api.GetLastError()==183:raise ValueError("duplicate service instance")
            stage="config"
            c=validate_config(trusted_read(CFG,sid))
            stage="volume_guard"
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
            server=make_server(HealthOnly(store,sign,sid),c["port"],factory=factory(c,ctx))
            server.timeout=.5
            record_startup("health_only_ready")
            servicemanager.LogInfoMsg("BYL_MAIL_CENTER_PREACTIVATION_HEALTH_ONLY_READY")
            while win32event.WaitForSingleObject(self.stop_event,0)==win32event.WAIT_TIMEOUT:
                stage="continuous_guard"
                guard(sid)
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
            if mutex is not None:mutex.Close()

if __name__=="__main__":
    servicemanager.Initialize()
    servicemanager.PrepareToHostSingle(MailCenterWindowsService)
    servicemanager.StartServiceCtrlDispatcher()