"""Bounded Support read-state worker; called only inside the existing canonical writer lease."""
import re
import json
import urllib.request
from contextlib import closing
from protocols import BoundedIMAP, IMAP_HOST, IMAP_PORT, TIMEOUT, ok, tls_context
from support_incremental import check_archive
from support_triage_index import NoRedirect
from read_state_sync import apply, observe_exact, ReadConflict

UUID = re.compile(r"[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\Z")
ID = re.compile(r"[a-f0-9]{32}\Z")
CONFLICTS = {"invalid_identity", "original_missing_or_ambiguous", "provider_epoch_changed",
             "provider_uid_missing_or_ambiguous", "original_fingerprint_mismatch", "invalid_read_intent"}

def https_exchange(origin, bearer):
    if origin != "https://erp.beyourlover.com" or not re.fullmatch(r"[a-f0-9]{64}", bearer):
        raise ValueError("invalid dedicated read sync transport")
    opener = urllib.request.build_opener(NoRedirect(), urllib.request.ProxyHandler({}))
    def call(action, packet):
        if action not in ("claim", "receipt", "observe"):
            raise ValueError("invalid action")
        req = urllib.request.Request(origin + "/integration/mail-read-sync/" + action,
            data=json.dumps(packet, separators=(",", ":")).encode("utf8"),
            headers={"Authorization":"Bearer "+bearer, "Content-Type":"application/json", "Accept":"application/json"})
        with opener.open(req, timeout=12) as r:
            if r.status != 200:
                raise RuntimeError("read sync exchange unavailable")
            raw=r.read(8193)
            if len(raw)>8192:
                raise RuntimeError("oversize response")
            return json.loads(raw)
    return call

def valid(item, mailbox):
    return isinstance(item,dict) and item.get("mailbox")==mailbox and isinstance(item.get("message"),str) and ID.fullmatch(item["message"]) \
        and all(isinstance(item.get(k),str) and UUID.fullmatch(item[k]) for k in ("operation_id","lease_id")) \
        and type(item.get("generation")) is int and item["generation"]>0 and type(item.get("desired")) is bool \
        and type(item.get("historical")) is bool and not(item["historical"] and not item["desired"])

def run_read_intents(store, mailbox, actor, guard, exchange, factory=None, allow_network=False):
    check_archive(store, mailbox, actor, guard)
    if factory is None and not allow_network:
        raise PermissionError("real IMAP disabled")
    packet=exchange("claim",{"mailbox":mailbox,"limit":4})
    items=packet.get("items") if isinstance(packet,dict) else None
    if not isinstance(items,list) or len(items)>4 or not all(valid(i,mailbox) for i in items):
        raise ValueError("invalid scoped read intents")
    observed=packet.get("observe",[])
    if not isinstance(observed,list) or len(observed)>4 or any(not isinstance(x,dict) or not ID.fullmatch(str(x.get("message",""))) or type(x.get("generation")) is not int or x["generation"]<0 or (x.get("operation_id") is not None and not UUID.fullmatch(str(x["operation_id"]))) for x in observed):
        raise ValueError("invalid observation list")
    if not items and not observed:return 0
    if len({i["operation_id"] for i in items})!=len(items):raise ValueError("duplicate intent")
    creds=store.worker_credentials(mailbox)
    count=0
    with (factory or BoundedIMAP)(IMAP_HOST, IMAP_PORT, ssl_context=tls_context(), timeout=TIMEOUT) as client:
        guard();ok(client.login(creds["address"],creds["password"]))
        for item in items:
            guard()
            receipt={k:item[k] for k in ("mailbox","operation_id","generation","lease_id")}
            try:
                actual=apply(store,mailbox,item["message"],client,guard,desired=item["desired"],historical=item["historical"])
                receipt.update(actual);receipt["status"]="verified"
            except ReadConflict as exc:
                receipt["status"]="conflict" if str(exc) in CONFLICTS else "unknown"
            except Exception:
                receipt["status"]="unknown"
            # If the response is lost, next lease re-observes original FLAGS before any STORE.
            ack=exchange("receipt",receipt)
            if not isinstance(ack,dict) or ack.get("accepted") is not True:
                raise RuntimeError("read sync receipt was not accepted")
            count+=1
            # One unavailable message must not consume the entire bounded batch.
        # Separate exact read-only observations; do not modify provider flags here.
        for item in observed:
            guard()
            try:
                actual=observe_exact(store,mailbox,item["message"],client,guard)
                exchange("observe",{"mailbox":mailbox,"message":item["message"],"generation":item["generation"],"operation_id":item.get("operation_id"),**actual})
            except Exception:
                continue
    return count
