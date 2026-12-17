"""Isolated policy fixture; not wired to provider, archive, or ERP."""
from dataclasses import dataclass
MAX_PAGE = 50
MAX_UID = 2**32 - 1

@dataclass(frozen=True)
class Activation:
    epoch: int
    floor: int

    @classmethod
    def from_uidnext(cls, epoch, uidnext):
        if type(epoch) is not int or type(uidnext) is not int or not (0 < epoch <= MAX_UID and 0 < uidnext <= MAX_UID):
            raise ValueError("unverified activation metadata")
        return cls(epoch, uidnext - 1)

    def new_uids(self, epoch, canonical_high, uids, limit=25):
        if type(epoch) is not int or epoch != self.epoch:
            raise RuntimeError("UIDVALIDITY changed; reconcile before resume")
        if type(limit) is not int or not 1 <= limit <= MAX_PAGE or type(canonical_high) is not int or not 0 <= canonical_high <= MAX_UID:
            raise ValueError("invalid cursor or limit")
        if any(type(uid) is not int or not 0 < uid <= MAX_UID for uid in uids):
            raise ValueError("invalid server UID")
        return sorted({uid for uid in uids if uid > max(self.floor, canonical_high)})[:limit]

    def projection_ids(self, archived, acked, limit=25):
        if type(limit) is not int or not 1 <= limit <= MAX_PAGE:
            raise ValueError("invalid limit")
        seen = set(acked)
        out = []
        for epoch, uid, ident in sorted(archived, key=lambda row: row[1]):
            if epoch == self.epoch and uid > self.floor and ident not in seen:
                seen.add(ident)
                out.append(ident)
                if len(out) == limit:
                    break
        return out
