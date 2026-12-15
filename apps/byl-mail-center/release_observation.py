"""Bounded release observation; local signed HTTPS only, never outputs secrets."""
import json,ssl,http.client,time,uuid,os
from pathlib import Path
from service_api import signature
ROOT=Path(r"E:\ai\007mailcenter")
def sample():
    result={"at":int(time.time()),"healthy":False,"http_status":0}
    c=None
    try:
        cfg=json.loads((ROOT/"config"/"service-simple.json").read_text(encoding="utf-8-sig"))
        if cfg["bind"]!="100.99.21.57" or cfg["port"]!=18746:raise ValueError("unexpected health endpoint")
        with (ROOT/"keys"/"signing").open("rb") as f:key=f.read(33)
        if len(key)!=32:raise ValueError("invalid signing key")
        ctx=ssl.create_default_context(cafile=str(ROOT/"admin-keys"/"ca.pem"))
        ctx.minimum_version=ssl.TLSVersion.TLSv1_2
        path="/v1/health";actor="erp-health-uat";ts=str(int(time.time()));nonce=uuid.uuid4().hex
        h={"X-BYL-Actor":actor,"X-BYL-Timestamp":ts,"X-BYL-Nonce":nonce,"X-BYL-Signature":signature(key,"GET",path,actor,ts,nonce,b"")}
        c=http.client.HTTPSConnection(cfg["bind"],cfg["port"],context=ctx,timeout=5,source_address=(cfg["bind"],0))
        c.request("GET",path,headers=h)
        r=c.getresponse();result["http_status"]=r.status
        payload=json.loads(r.read(8193))
        result["healthy"]=r.status==200 and payload.get("healthy") is True
    except Exception as exc:
        result["error_type"]=type(exc).__name__
    finally:
        if c:c.close()
    with (ROOT/"logs"/"release-observation-v12.jsonl").open("a",encoding="utf-8") as f:
        f.write(json.dumps(result,separators=(",",":"))+"\n");f.flush();os.fsync(f.fileno())
    return result["healthy"]
if __name__=="__main__":raise SystemExit(0 if sample() else 1)