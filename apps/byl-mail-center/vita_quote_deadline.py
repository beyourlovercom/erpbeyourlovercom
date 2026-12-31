"""Bounded, guarded capability lease; ordinary Vita mail is independent."""
import re
import time

MAX_SECONDS=1800
# Existing sender is hard-bound to the Vita Support role/mailbox. This distinct
# guarded production marker is not a deadline extension or a general actor grant.
# Both modes present is an ambiguous state: fail closed.
PRODUCTION_MARKER=b"BYL-VITA18-SUPPORT-SOURCE-QUOTE-V1\n"

def enabled(path,guard,clock=time.time):
    try:
        production=path.with_name("source-quote-production-on")
        # Never silently switch from malformed/expired temporary lease to
        # production. Requiring exclusive mode also keeps rollback deterministic.
        if production.exists() or production.is_symlink():
            if path.exists() or path.is_symlink():return False
            guard(production,"readonly")
            with production.open("rb") as f:raw=f.read(len(PRODUCTION_MARKER)+1)
            guard(production,"readonly")
            return raw==PRODUCTION_MARKER
        guard(path,"readonly")
        with path.open("rb") as f:
            raw=f.read(32)
            if f.read(1):return False
        guard(path,"readonly")
        if not re.fullmatch(rb"[0-9]{10}\n",raw):return False
        expires=int(raw)
        now=clock()
        return 0 < expires-now <= MAX_SECONDS
    except Exception:
        return False
