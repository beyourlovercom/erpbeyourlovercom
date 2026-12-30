"""Bounded, guarded capability lease; ordinary Vita mail is independent."""
import re
import time

MAX_SECONDS=1800

def enabled(path,guard,clock=time.time):
    try:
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
