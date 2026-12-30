"""Strict selection of a unique canonical Sent folder; no implicit default."""
import re
KNOWN = {"Sent", "Sent Messages", "Sent Items", "Sent Mail", "&XfJT0ZAB-",
         "&XfJT0ZABkK5O9g-", "&XfJT0ZCuTvY-", "&XfJT0ZABdoSQrk72-"}

def verified_sent_folder(lines):
    special, known = set(), set()
    for line in lines or ():
        if not isinstance(line, bytes):
            continue
        match = re.fullmatch(rb'\(([^)]*)\)\s+(?:"[^"]*"|NIL)\s+(?:"([^"]+)"|([^ ]+))', line.strip())
        if not match: continue
        flags = match[1].lower().split()
        raw = match[2] or match[3]
        if b"\\noselect" in flags or not re.fullmatch(rb"[a-zA-Z0-9 &+,._/-]{1,120}", raw):
            continue
        name = raw.decode("ascii")
        if b"\\sent" in flags: special.add(name)
        if name in KNOWN: known.add(name)
    candidates = special or known
    if len(candidates) != 1:
        raise RuntimeError("Sent provider folder missing or ambiguous")
    return next(iter(candidates))

