"""Bounded local service and encrypted offline backup operations; not a production daemon."""
import argparse
import fcntl
import io
import os
from pathlib import Path
import re
import signal
import sqlite3
import stat
import time
import zipfile
from contextlib import contextmanager, closing
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from mail_store import Store, checked_id
from service_api import Service, make_server

MAX_BACKUP = 32 * 1024 * 1024
MAGIC = b"BYL-MC-BACKUP-1"

def private_dir(path):
    path = Path(path)
    if path.is_symlink() or not path.is_dir() or path.stat().st_uid != os.getuid() or path.stat().st_mode & 0o077:
        raise ValueError("private owner directory required")
    return path.resolve()

def key_file(path):
    path = Path(path)
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW)
    with os.fdopen(fd,"rb") as f:
        mode = os.fstat(f.fileno())
        if not stat.S_ISREG(mode.st_mode) or mode.st_uid != os.getuid() or mode.st_mode & 0o077:
            raise ValueError("private key file required")
        data = f.read(33)
    if len(data) != 32:
        raise ValueError("invalid key size")
    return data

@contextmanager
def exclusive(root):
    root = private_dir(root)
    fd = os.open(root / ".runtime.lock", os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd,"r+b") as lock:
        st = os.fstat(lock.fileno())
        if not stat.S_ISREG(st.st_mode) or st.st_uid != os.getuid() or st.st_mode & 0o077:
            raise ValueError("private lock required")
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        try:
            yield
        finally:
            fcntl.flock(lock, fcntl.LOCK_UN)

def exclusive_write(path, data):
    path = Path(path)
    private_dir(path.parent)
    fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd,"wb") as f:
        f.write(data)
        f.flush()
        os.fsync(f.fileno())
    d = os.open(path.parent,os.O_RDONLY)
    try:
        os.fsync(d)
    finally:
        os.close(d)

def backup(root, store_key, backup_key, output):
    if len(backup_key) != 32 or backup_key == store_key:
        raise ValueError("independent backup key required")
    with exclusive(root):
        store = Store(root, store_key)
        if not store.health():
            raise ValueError("unhealthy source")
        # No worker or API process can run under this lock. Do not copy SQLite sidecars.
        with closing(sqlite3.connect(str(store.db))) as c:
            if c.execute("PRAGMA journal_mode").fetchone()[0].lower() == "wal":
                c.execute("PRAGMA wal_checkpoint(TRUNCATE)")
            if c.execute("PRAGMA integrity_check").fetchone()[0] != "ok":
                raise ValueError("database integrity failed")
            items = c.execute("SELECT id,mailbox_id,digest,size FROM attachment ORDER BY id").fetchall()
        contents = [("mail-center.sqlite3",store.db)]
        for ident,mailbox,digest,size in items:
            checked_id(ident)
            f=store.files/ident
            if f.is_symlink() or not f.is_file() or f.stat().st_size != size+29:
                raise ValueError("attachment integrity failed")
            raw=store.open(f.read_bytes(),"attachment",mailbox,ident)
            if len(raw)!=size or store.fingerprint(raw,"attachment",mailbox,ident)!=digest:
                raise ValueError("attachment integrity failed")
            contents.append(("attachments/"+ident,f))
        total=sum(f.stat().st_size for _,f in contents)
        if total > MAX_BACKUP or len(contents)>10000:
            raise ValueError("pilot backup size limit")
        buffer=io.BytesIO()
        with zipfile.ZipFile(buffer,"w",compression=zipfile.ZIP_STORED) as archive:
            for name,f in contents:
                archive.writestr(name,f.read_bytes())
        payload=buffer.getvalue()
        if len(payload)>MAX_BACKUP:
            raise ValueError("pilot backup size limit")
        nonce=os.urandom(12)
        exclusive_write(output,MAGIC+nonce+AESGCM(backup_key).encrypt(nonce,payload,MAGIC))
        return len(contents)

def restore_quarantined(root, store_key, backup_key, source):
    if len(backup_key)!=32 or backup_key==store_key:
        raise ValueError("independent backup key required")
    root=private_dir(root)
    source=Path(source)
    if source.is_symlink() or source.stat().st_size>MAX_BACKUP+len(MAGIC)+28:
        raise ValueError("invalid backup")
    data=source.read_bytes()
    if not data.startswith(MAGIC):
        raise ValueError("invalid backup")
    i=len(MAGIC)
    payload=AESGCM(backup_key).decrypt(data[i:i+12],data[i+12:],MAGIC)
    with exclusive(root):
        if set(p.name for p in root.iterdir()) != {".runtime.lock"}:
            raise ValueError("restore destination must be empty")
        exclusive_write(root/".restore-quarantine",b"1")
        with zipfile.ZipFile(io.BytesIO(payload)) as archive:
            names=archive.namelist()
            if len(names)!=len(set(names)) or "mail-center.sqlite3" not in names or len(names)>10000:
                raise ValueError("invalid backup manifest")
            if sum(f.file_size for f in archive.infolist())>MAX_BACKUP:
                raise ValueError("restore size limit")
            if any(n!="mail-center.sqlite3" and not re.fullmatch(r"attachments/[a-f0-9]{32}",n) for n in names):
                raise ValueError("invalid backup path")
            (root/"attachments").mkdir(mode=0o700)
            for name in names:
                exclusive_write(root/name,archive.read(name))
        store=Store(root,store_key)
        if not store.health():
            raise ValueError("restored store integrity failed")
        with store.tx() as c:
            # Never reactivate historical grants or queued mail after rollback.
            c.execute("UPDATE mailbox SET enabled=0")
            c.execute("UPDATE outbox SET state='uncertain' WHERE state IN ('queued','sending')")
            c.execute("UPDATE mailbox_grant SET can_read=0,can_send=0,can_manage=0")
            c.execute("DELETE FROM sender_preference")
            c.execute("INSERT OR REPLACE INTO meta VALUES (?,?)",("restore-quarantine",b"1"))
        return store.health()

def serve_bounded(root, store_key, signing_key, admin, port, seconds):
    if store_key==signing_key or len(signing_key)!=32 or not 1<=seconds<=120:
        raise ValueError("invalid bounded pilot configuration")
    with exclusive(root):
        if (Path(root)/".restore-quarantine").exists():
            raise ValueError("quarantined store cannot serve")
        store=Store(root,store_key)
        with store.tx() as c:
            if c.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():
                raise ValueError("quarantined store cannot serve")
        recovered=store.recover_after_exclusive_stop()
        # This service is settings-only. No scheduler, send or receive worker.
        server=make_server(Service(store,signing_key,admins=(checked_id(admin),),settings_only=True),port)
        stopping=False
        def stop(*_):
            nonlocal stopping
            stopping=True
        old=signal.signal(signal.SIGTERM,stop)
        server.timeout=0.25
        deadline=time.monotonic()+seconds
        try:
            print("READY port="+str(server.server_port)+" recovered="+str(recovered),flush=True)
            while not stopping and time.monotonic()<deadline:
                server.handle_request()
        finally:
            server.server_close()
            signal.signal(signal.SIGTERM,old)
            print("STOPPED",flush=True)

def main():
    parser=argparse.ArgumentParser()
    parser.add_argument("--root",required=True)
    parser.add_argument("--store-key",required=True)
    parser.add_argument("--signing-key",required=True)
    parser.add_argument("--admin",required=True)
    parser.add_argument("--port",type=int,default=0)
    parser.add_argument("--seconds",type=int,default=30)
    args=parser.parse_args()
    serve_bounded(args.root,key_file(args.store_key),key_file(args.signing_key),args.admin,args.port,args.seconds)

if __name__=="__main__":
    main()
