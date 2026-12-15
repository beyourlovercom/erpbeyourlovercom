"""V1.2 bounded encrypted backup/restore, ordinary private NTFS folders.
Fixed paths, no mail networking, no source changes, no exported keys.
The existing 32 MiB pilot archive bound remains deliberate.
"""
import io,os,re,sqlite3,zipfile,msvcrt,tempfile,shutil,time
from pathlib import Path
from contextlib import contextmanager,closing
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from mail_store import Store,checked_id
from storage_security import assert_private
import win32security

ROOT=Path(r"E:\ai\007mailcenter")
MAX_BACKUP=32*1024*1024
MAGIC=b"BYL-MC-BACKUP-1"

def private_dir(p):
    p=Path(p);assert_private(p)
    if not p.is_dir():raise ValueError("directory required")
    return p.resolve()

@contextmanager
def exclusive(root):
    root=private_dir(root)
    with (root/".runtime.lock").open("a+b") as lock:
        assert_private(root/".runtime.lock")
        lock.seek(0,2)
        if lock.tell()==0:lock.write(b"0");lock.flush()
        lock.seek(0);msvcrt.locking(lock.fileno(),msvcrt.LK_NBLCK,1)
        try:yield
        finally:lock.seek(0);msvcrt.locking(lock.fileno(),msvcrt.LK_UNLCK,1)

def exclusive_write(p,data):
    p=Path(p);private_dir(p.parent)
    with p.open("xb") as f:f.write(data);f.flush();os.fsync(f.fileno())

def source_private(path):
    path=Path(path)
    if not path.is_relative_to(ROOT):raise ValueError("unexpected path")
    sid=win32security.ConvertSidToStringSid(win32security.LookupAccountName(None,"NT SERVICE\\BYLMailCenter")[0])
    trusted={"S-1-5-18","S-1-5-32-544",sid}
    for p in (ROOT,*reversed([x for x in path.parents if x!=ROOT and x.is_relative_to(ROOT)]),path):
        if getattr(p.lstat(),"st_file_attributes",0)&0x400:raise ValueError("source reparse point")
        sd=win32security.GetNamedSecurityInfo(str(p),win32security.SE_FILE_OBJECT,win32security.OWNER_SECURITY_INFORMATION|win32security.DACL_SECURITY_INFORMATION)
        acl=sd.GetSecurityDescriptorDacl()
        if win32security.ConvertSidToStringSid(sd.GetSecurityDescriptorOwner()) not in trusted or acl is None or not acl.GetAceCount():
            raise ValueError("source ownership or ACL")
        for i in range(acl.GetAceCount()):
            ace=acl.GetAce(i)
            if len(ace)!=3 or ace[0][0]!=win32security.ACCESS_ALLOWED_ACE_TYPE or win32security.ConvertSidToStringSid(ace[2]) not in trusted|{"S-1-3-4"}:
                raise ValueError("untrusted source ACL")

def readkey(p):
    source_private(p)
    with p.open("rb") as f:k=f.read(33)
    if len(k)!=32:raise ValueError("invalid key size")
    return k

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


def run():
    outdir=ROOT/"backup"
    private_dir(outdir)
    data=ROOT/"data"
    source=data/"mail-center.sqlite3"
    source_private(source)
    source_private(data/"attachments")
    key=readkey(ROOT/"keys"/"store")
    bkey=readkey(ROOT/"admin-keys"/"backup-key")
    if key==bkey:raise ValueError("independent backup key required")
    with exclusive(outdir):
        # SQLite's online backup API gives one consistent database snapshot;
        # immutable attachment files must match the authenticated snapshot manifest.
        temp=Path(tempfile.mkdtemp(prefix="simple-backup-",dir=outdir))
        try:
            private_dir(temp)
            stage=temp/"snapshot";stage.mkdir()
            (stage/"attachments").mkdir()
            target=temp/"restore";target.mkdir()
            srcuri=source.as_uri()+"?mode=ro"
            deadline=time.monotonic()+60
            def progress(status,remaining,total):
                if time.monotonic()>deadline or total*4096>MAX_BACKUP*4:
                    raise RuntimeError("snapshot bound exceeded")
            with closing(sqlite3.connect(srcuri,uri=True,timeout=5)) as c:
                if c.execute("PRAGMA page_count").fetchone()[0]*c.execute("PRAGMA page_size").fetchone()[0]>MAX_BACKUP:
                    raise ValueError("pilot database bound")
                with closing(sqlite3.connect(str(stage/"mail-center.sqlite3"))) as d:
                    c.backup(d,pages=128,progress=progress,sleep=.05)
            with closing(sqlite3.connect(str(stage/"mail-center.sqlite3"))) as c:
                if c.execute("PRAGMA integrity_check").fetchone()[0]!="ok":raise ValueError("snapshot integrity")
                if c.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():raise ValueError("quarantined source")
                items=c.execute("SELECT id,size FROM attachment ORDER BY id").fetchall()
                counts={t:c.execute("SELECT COUNT(*) FROM "+t).fetchone()[0] for t in ("mailbox","attachment","message","outbox")}
            if len(items)>9999 or sum(n+29 for _,n in items)+(stage/"mail-center.sqlite3").stat().st_size>MAX_BACKUP:
                raise ValueError("pilot archive bound")
            for ident,n in items:
                checked_id(ident)
                if not re.fullmatch(r"[a-f0-9]{32}",ident) or n<0 or n>MAX_BACKUP:raise ValueError("invalid attachment")
                source_file=data/"attachments"/ident
                source_private(source_file)
                if source_file.stat().st_size!=n+29:raise ValueError("attachment size")
                with (stage/"attachments"/ident).open("xb") as d:
                    with source_file.open("rb") as c:shutil.copyfileobj(c,d)
            # Archive to staging, verify by isolated quarantined restore, then publish.
            staged=temp/"verified.enc"
            backup(stage,key,bkey,staged)
            if not restore_quarantined(target,key,bkey,staged):raise ValueError("restore health")
            s=Store(target,key)
            with s.tx() as c:
                if not c.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():raise ValueError("quarantine missing")
                if any(c.execute("SELECT COUNT(*) FROM "+t).fetchone()[0]!=n for t,n in counts.items()):raise ValueError("restore count mismatch")
                if c.execute("SELECT 1 FROM mailbox WHERE enabled<>0").fetchone():raise ValueError("restored mailbox active")
                if c.execute("SELECT 1 FROM mailbox_grant WHERE can_read<>0 OR can_send<>0 OR can_manage<>0").fetchone():raise ValueError("restored grant active")
            name="mail-center-v12-"+time.strftime("%Y%m%dT%H%M%SZ",time.gmtime())+".enc"
            final=outdir/name
            # Rename without overwrite (Windows). Staged and final are same drive.
            if final.exists():raise FileExistsError("backup destination exists")
            staged.rename(final)
            print("V12_ONLINE_SNAPSHOT_ENCRYPTED_BACKUP_RESTORE_PASS")
            print("ARCHIVE="+final.name)
            print("ARCHIVE_BYTES="+str(final.stat().st_size))
        finally:
            shutil.rmtree(temp)
            print("BACKUP_STAGING_CLEANUP_PASS")

if __name__=="__main__":
    try:run()
    except Exception as exc:
        # Fixed error type only; no paths, data, or keys printed.
        print("V12_BACKUP_FAILED:"+type(exc).__name__)
        raise SystemExit(1)