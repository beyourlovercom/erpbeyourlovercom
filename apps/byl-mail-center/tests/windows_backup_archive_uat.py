"""Isolated Windows archive compatibility UAT, never a production backup runner."""
import io,os,re,sqlite3,zipfile,msvcrt,tempfile,shutil
from contextlib import contextmanager,closing
from pathlib import Path
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from cryptography.exceptions import InvalidTag
from mail_store import Store,checked_id
from storage_security import assert_private
MAX_BACKUP=32*1024*1024
MAGIC=b"BYL-MC-BACKUP-1"
def private_dir(p):
    p=Path(p)
    assert_private(p)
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
    p=Path(p)
    private_dir(p.parent)
    with p.open("xb") as f:f.write(data);f.flush();os.fsync(f.fileno())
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


def uat():
    # Separate synthetic private dirs, not the live data or keys.
    root=Path(tempfile.mkdtemp(prefix="byl-backup-uat-",dir="M:/"))
    outside=Path(tempfile.mkdtemp(prefix="byl-backup-uat-",dir=r"E:\ai\007mailcenter\backup"))
    try:
        for p in (root,outside):assert_private(p)
        original=root/"original";original.mkdir()
        target=root/"restore";target.mkdir()
        tampered=root/"tampered";tampered.mkdir()
        wrong=root/"wrong";wrong.mkdir()
        s_key=os.urandom(32);b_key=os.urandom(32)
        s=Store(original,s_key)
        mid=s.provision("erp-1","fixture@example.test","SYNTHETIC_ONLY_BACKUP_UAT","personal",30)
        with s.tx() as c:
            assert c.execute("SELECT COUNT(*) FROM mailbox").fetchone()[0]==1
        # The archive is encrypted before it leaves M:.
        dest=outside/"test.enc"
        assert backup(original,s_key,b_key,dest)==1
        raw=dest.read_bytes()
        assert raw.startswith(MAGIC)
        assert b"SQLite format" not in raw and b"SYNTHETIC_ONLY_BACKUP_UAT" not in raw
        print("OFF_VOLUME_ENCRYPTED_SYNTHETIC_ARCHIVE_PASS")
        assert restore_quarantined(target,s_key,b_key,dest)
        recovered=Store(target,s_key)
        assert (target/".restore-quarantine").exists()
        with recovered.tx() as c:
            assert c.execute("SELECT COUNT(*) FROM mailbox WHERE id=? AND enabled=0",(mid,)).fetchone()[0]==1
            assert c.execute("SELECT COUNT(*) FROM mailbox_grant WHERE can_read<>0 OR can_send<>0 OR can_manage<>0").fetchone()[0]==0
            assert c.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone()
        print("QUARANTINED_RESTORE_AND_GRANT_REVOCATION_PASS")
        corrupted=outside/"tampered.enc"
        corrupted.write_bytes(raw[:-1]+bytes([raw[-1]^1]))
        for source,key,to in ((corrupted,b_key,tampered),(dest,os.urandom(32),wrong)):
            try:restore_quarantined(to,s_key,key,source)
            except InvalidTag:pass
            else:raise AssertionError("tamper or wrong key accepted")
        print("TAMPER_AND_WRONG_KEY_REJECTED_PASS")
        print("WINDOWS_SYNTHETIC_BACKUP_CONTRACT_PASS")
    finally:
        shutil.rmtree(root)
        shutil.rmtree(outside)
        print("SYNTHETIC_BACKUP_FIXTURES_REMOVED")
if __name__=="__main__":uat()