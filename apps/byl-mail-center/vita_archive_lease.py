"""Vita-only nonblocking lease. Guard/open/body errors stay hard failures."""
from contextlib import contextmanager
from pathlib import Path
import errno,msvcrt
@contextmanager
def vita_guarded_lease(lock_path,guard):
    guard(lock_path)
    with Path(lock_path).open("rb") as f:
        try:
            msvcrt.locking(f.fileno(),msvcrt.LK_NBLCK,1)
        except PermissionError as exc:
            # Windows CRT lock violation, directly observed errno EACCES.
            # No guard/open/body exception is caught here; no bypass/retry.
            if exc.errno!=errno.EACCES:raise
            yield False
            return
        try:yield True
        finally:
            f.seek(0)
            msvcrt.locking(f.fileno(),msvcrt.LK_UNLCK,1)