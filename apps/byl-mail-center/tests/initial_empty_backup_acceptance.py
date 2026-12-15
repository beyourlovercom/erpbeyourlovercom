"""Offline bootstrap backup acceptance only; refuses populated stores."""
from pathlib import Path
import os,sqlite3,tempfile,shutil,time
from contextlib import closing
from windows_service import actual_volume,VOLUME
from storage_security import assert_private
from mail_store import Store
from backup_archive_uat import backup,restore_quarantined,MAGIC
ROOT=Path(r"E:\ai\007mailcenter")
M=Path("M:/")
source=M/"data"/"mail-center.sqlite3"
assert actual_volume(source)==VOLUME.lower()
assert not source.is_symlink() and source.is_file()
outdir=ROOT/"backup"
assert_private(outdir)
if actual_volume(outdir)==VOLUME.lower():
    raise RuntimeError("backup destination must be outside protected volume")
# Read only the exact existing local protected key files; never output or export them.
def key_at(path):
    if actual_volume(path)!=VOLUME.lower() or path.is_symlink() or not path.is_file():
        raise ValueError("unexpected key location")
    with path.open("rb") as f:k=f.read(33)
    if len(k)!=32:raise ValueError("invalid key")
    return k
store_key=key_at(M/"keys"/"store")
backup_key=key_at(M/"admin-keys"/"backup-key")
if store_key==backup_key:raise ValueError("independent backup key required")
temp=Path(tempfile.mkdtemp(prefix="byl-empty-store-backup-",dir=M))
stamp=time.strftime("%Y%m%dT%H%M%SZ",time.gmtime())
out=outdir/("initial-empty-store-"+stamp+".enc")
try:
    assert_private(temp)
    stage=temp/"snapshot";stage.mkdir()
    target=temp/"restore";target.mkdir()
    (stage/"attachments").mkdir()
    with closing(sqlite3.connect(source.as_uri()+"?mode=ro",uri=True)) as src:
        if src.execute("PRAGMA integrity_check").fetchone()[0]!="ok":raise RuntimeError("source integrity")
        counts={t:src.execute("SELECT COUNT(*) FROM "+t).fetchone()[0] for t in ("mailbox","attachment","message","outbox")}
        if any(counts.values()):raise RuntimeError("bootstrap-only backup: source not empty")
        with closing(sqlite3.connect(str(stage/"mail-center.sqlite3"))) as dest:
            src.backup(dest)
    s=Store(stage,store_key)
    if not s.health():raise RuntimeError("snapshot key or integrity failure")
    if backup(stage,store_key,backup_key,out)!=1:raise RuntimeError("unexpected archive manifest")
    raw=out.read_bytes()
    if not raw.startswith(MAGIC) or b"SQLite format" in raw:raise RuntimeError("invalid encrypted archive")
    if not restore_quarantined(target,store_key,backup_key,out):raise RuntimeError("restore health failure")
    restored=Store(target,store_key)
    with restored.tx() as c:
        if not c.execute("SELECT 1 FROM meta WHERE name='restore-quarantine'").fetchone():raise RuntimeError("quarantine missing")
        if any(c.execute("SELECT COUNT(*) FROM "+t).fetchone()[0] for t in counts):raise RuntimeError("restore count mismatch")
    if not (target/".restore-quarantine").exists():raise RuntimeError("quarantine marker missing")
    print("ACTUAL_EMPTY_PROTECTED_STORE_BACKUP_AND_RESTORE_PASS")
    print("ENCRYPTED_ARCHIVE="+out.name)
    print("ARCHIVE_BYTES="+str(out.stat().st_size))
    print("PRODUCTION_SOURCE_READONLY_ZERO_MAILBOXES")
finally:
    shutil.rmtree(temp)
    print("RESTORE_FIXTURE_CLEANUP_PASS")