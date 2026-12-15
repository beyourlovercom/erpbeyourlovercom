"""Disposable macOS encrypted-volume and launchd recovery UAT. No real mail."""
import gc
import os
import pathlib
import plistlib
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from http.client import HTTPConnection

sys.path.insert(0,str(pathlib.Path(__file__).resolve().parents[1]))
from mail_store import Store
from runtime_pilot import exclusive_write, backup, restore_quarantined
from service_api import signature

def cmd(args,data=None,timeout=40):
    r=subprocess.run([str(x) for x in args],input=data,stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=timeout)
    if r.returncode:
        raise RuntimeError("operation failed: "+str(args[0])+" "+str(args[1])+" rc="+str(r.returncode))
    return r.stdout

def detach(mount):
    gc.collect()
    for _ in range(5):
        try:
            cmd(["/usr/bin/hdiutil","detach",mount])
            return
        except RuntimeError:
            time.sleep(.5)
    raise RuntimeError("test volume still mounted; retain fixture directory")

def health(port,sign):
    ts=str(int(time.time()));n=secrets.token_hex(16);path="/v1/health"
    h={"X-BYL-Actor":"erp-1","X-BYL-Timestamp":ts,"X-BYL-Nonce":n,"X-BYL-Signature":signature(sign,"GET",path,"erp-1",ts,n,b"")}
    c=HTTPConnection("127.0.0.1",port,timeout=2)
    try:
        c.request("GET",path,headers=h)
        r=c.getresponse();b=r.read()
        return r.status==200 and b'"healthy":true' in b
    finally:
        c.close()

def main():
    if sys.platform!="darwin" or sys.version_info[:2]!=(3,12):
        raise SystemExit("macOS isolated Python 3.12 required")
    root_dir=pathlib.Path(sys.argv[1]).resolve()
    if not root_dir.is_dir() or root_dir.stat().st_mode & 0o077:
        raise SystemExit("private isolated runtime directory required")
    d=pathlib.Path(tempfile.mkdtemp(prefix="byl-l2l3-",dir=root_dir))
    img=d/"pilot.sparseimage";mount=d/"mount";mount.mkdir(mode=0o700)
    pw=secrets.token_hex(32).encode()+b"\n"
    mounted=False;loaded=False;label="com.byl.mailcenter.uat."+secrets.token_hex(6)
    domain="gui/"+str(os.getuid());service=domain+"/"+label
    runtime=pathlib.Path(__file__).resolve().parents[1]/"runtime_pilot.py"
    try:
        cmd(["/usr/bin/hdiutil","create","-size","256m","-fs","APFS","-type","SPARSE","-encryption","AES-256","-stdinpass","-volname","BYL-MAIL-UAT",img],pw,60)
        info=cmd(["/usr/bin/hdiutil","isencrypted",img]).decode()
        if "encrypted: YES" not in info:raise RuntimeError("encryption not confirmed")
        print("AES256_IMAGE_CREATED encrypted=YES",flush=True)
        cmd(["/usr/bin/hdiutil","attach","-stdinpass","-nobrowse","-owners","on","-mountpoint",mount,img],pw,60);mounted=True
        root=mount/"mail-data";keys=mount/"keys";out=mount/"backups";restore=mount/"restore"
        for x in (root,keys,out,restore):x.mkdir(mode=0o700)
        key,sign,bkey=secrets.token_bytes(32),secrets.token_bytes(32),secrets.token_bytes(32)
        exclusive_write(keys/"store",key);exclusive_write(keys/"sign",sign)
        store=Store(root,key);mid=store.provision("erp-1","synthetic@example.test","synthetic-only","personal",30)
        archive=out/"encrypted-backup"
        assert backup(root,key,bkey,archive)==1
        assert restore_quarantined(restore,key,bkey,archive)
        print("ENCRYPTED_VOLUME_BACKUP_RESTORE_PASS",flush=True)
        del store
        detach(mount);mounted=False
        assert not (mount/"mail-data"/"mail-center.sqlite3").exists()
        print("DETACH_DATA_INACCESSIBLE_PASS",flush=True)
        if not mount.exists():mount.mkdir(mode=0o700)
        cmd(["/usr/bin/hdiutil","attach","-stdinpass","-nobrowse","-owners","on","-mountpoint",mount,img],pw,60);mounted=True
        assert Store(root,key).settings("erp-1")["mailboxes"][0]["id"]==mid
        print("REMOUNT_READBACK_PASS",flush=True)
        with socket.socket() as sock:sock.bind(("127.0.0.1",0));port=sock.getsockname()[1]
        log=d/"service.log";config=d/"job.plist"
        plist={"Label":label,"ProgramArguments":[sys.executable,str(runtime),"--root",str(root),"--store-key",str(keys/"store"),"--signing-key",str(keys/"sign"),"--admin","erp-1","--port",str(port),"--seconds","60"],"RunAtLoad":True,"KeepAlive":True,"ThrottleInterval":2,"StandardOutPath":str(log),"StandardErrorPath":str(d/"service.err"),"LowPriorityIO":True,"ProcessType":"Background","Nice":10,"EnvironmentVariables":{"PYTHONDONTWRITEBYTECODE":"1"}}
        exclusive_write(config,plistlib.dumps(plist))
        cmd(["/bin/launchctl","bootstrap",domain,config]);loaded=True
        def wait_ready(previous=0):
            until=time.monotonic()+15
            while time.monotonic()<until:
                lines=log.read_text().count("READY ") if log.exists() else 0
                try:
                    if lines>previous and health(port,sign):return lines
                except OSError:pass
                time.sleep(.25)
            raise RuntimeError("signed service readiness failed")
        first=wait_ready()
        print("LAUNCHD_SIGNED_HEALTH_PASS",flush=True)
        cmd(["/bin/launchctl","kill","SIGTERM",service])
        second=wait_ready(first)
        print("LAUNCHD_AUTORESTART_PASS",first,second,flush=True)
        cmd(["/bin/launchctl","bootout",service]);loaded=False
        print("LAUNCHD_CLEANUP_PASS",flush=True)
    finally:
        # Never recursively clean a mounted directory or force-detach a volume.
        if loaded:
            cmd(["/bin/launchctl","bootout",service]);loaded=False
        if mounted or os.path.ismount(mount):
            detach(mount);mounted=False
        if os.path.ismount(mount):
            raise RuntimeError('test volume still mounted; retain fixture directory')
        shutil.rmtree(d)
        print("TEST_VOLUME_DETACHED_AND_FIXTURE_CLEANED",flush=True)
    print("DISPOSABLE_ENCRYPTED_VOLUME_AND_SUPERVISION_PASS",flush=True)

if __name__=="__main__":
    main()
