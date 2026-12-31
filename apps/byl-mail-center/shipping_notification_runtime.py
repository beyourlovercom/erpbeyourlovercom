"""Explicitly gated shipping-only private TLS + one-claim SMTP runtime candidate.

No automatic install or startup. The production service account, alias, keys,
CA/TLS, and ACL must be separately provisioned and verified before enablement.
This entrypoint never loads the existing Support or Vita outbox or credentials.
"""
import argparse
import hashlib
import json
from pathlib import Path
import ssl
import threading
import time

from shipping_notification_provider import ShippingStore,ShippingService,make_private_server,process_one,valid_sender
from storage_security import assert_private

FIELDS={"enabled","smtp_enabled","root","bind","peer","port",
        "api_key_file","payload_key_file","tls_cert_file","tls_key_file","profiles"}

def private_file(path, limit):
    path=Path(path)
    if not path.is_absolute() or path.resolve()!=path or not path.is_file():
        raise ValueError("canonical private file required")
    assert_private(path.parent)
    assert_private(path)
    if not 0<path.stat().st_size<=limit:
        raise ValueError("invalid private file size")
    return path.read_bytes()

def load_config(path):
    raw=private_file(path,8192)
    def pairs(values):
        result={}
        for key,value in values:
            if key in result:raise ValueError("duplicate shipping config field")
            result[key]=value
        return result
    c=json.loads(raw.decode("utf-8"),object_pairs_hook=pairs)
    if not isinstance(c,dict) or set(c)!=FIELDS or any(type(c[k]) is not bool for k in ("enabled","smtp_enabled")):
        raise ValueError("invalid shipping config")
    if any(c[k] is not True for k in ("enabled","smtp_enabled")):
        raise PermissionError("shipping runtime disabled")
    profiles=c["profiles"]
    if not isinstance(profiles,dict) or not profiles or len(profiles)>32:raise ValueError("invalid profile registry")
    file_paths=[c[k] for k in ("api_key_file","payload_key_file","tls_cert_file","tls_key_file")]
    if any(not isinstance(f,str) for f in file_paths) or len({Path(f).resolve() for f in file_paths})!=len(file_paths):
        raise ValueError("independent private files required")
    reserved={Path(f).resolve() for f in file_paths}
    credentials={}
    for sender,profile in profiles.items():
        if not valid_sender(sender) or not isinstance(profile,dict) or set(profile)!={"enabled","verified","auth_address","smtp_password_file"}:
            raise ValueError("invalid sender profile")
        if type(profile["enabled"]) is not bool or type(profile["verified"]) is not bool or not valid_sender(profile["auth_address"]):
            raise ValueError("invalid profile authorization")
        if profile["enabled"] and not profile["verified"]:raise ValueError("unverified enabled profile")
        path=profile["smtp_password_file"]
        if not isinstance(path,str) or not Path(path).is_absolute() or Path(path).resolve()!=Path(path):raise ValueError("canonical credential reference required")
        ref=Path(path)
        if ref in reserved or (ref in credentials and credentials[ref]!=profile["auth_address"]):raise ValueError("credential identity conflict")
        credentials[ref]=profile["auth_address"]
    return c,hashlib.sha256(raw).digest()

def prepare_runtime(config_path):
    cfg,config_digest=load_config(config_path)
    raw_api=private_file(cfg["api_key_file"],32)
    raw_payload=private_file(cfg["payload_key_file"],32)
    if len(raw_api)!=32 or len(raw_payload)!=32 or raw_api==raw_payload:
        raise ValueError("independent shipping keys required")
    profiles={}
    paths={cfg[k] for k in ("api_key_file","payload_key_file","tls_cert_file","tls_key_file")}
    for sender,profile in cfg["profiles"].items():
        if not profile["enabled"]:continue
        password=private_file(profile["smtp_password_file"],1024).decode("utf-8")
        if not password or any(c in password for c in "\r\n\x00"):
            raise ValueError("invalid shipping authentication material")
        profiles[sender]={"sender":sender,"auth_address":profile["auth_address"],"verified":True,"password":password}
        paths.add(profile["smtp_password_file"])
    if not profiles:raise PermissionError("no enabled sender profiles")
    trusted={p:hashlib.sha256(private_file(p,65536)).digest() for p in paths}
    def guard():
        current,digest=load_config(config_path)
        if digest!=config_digest or current!=cfg:
            raise PermissionError("shipping runtime config changed")
        if any(hashlib.sha256(private_file(p,65536)).digest()!=v for p,v in trusted.items()):
            raise PermissionError("shipping runtime authentication material changed")
    guard()
    tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.minimum_version=ssl.TLSVersion.TLSv1_2
    tls.load_cert_chain(cfg["tls_cert_file"],cfg["tls_key_file"])
    store=ShippingStore(Path(cfg["root"]),raw_payload)
    service=ShippingService(store,raw_api,enabled=True,allowed_senders=profiles)
    return cfg,tls,store,service,profiles,guard

def run(config_path):
    cfg,tls,store,service,profiles,guard=prepare_runtime(config_path)
    stop=threading.Event()
    worker_failed=threading.Event()
    server=make_private_server(service,cfg["bind"],cfg["port"],cfg["peer"],tls)
    def worker():
        try:
            while not stop.is_set():
                guard()
                result=process_one(store,profiles,allow_network=True,guard=guard)
                if result is None:stop.wait(0.25)
        except BaseException:
            # Unhandled faults leave claimed messages sending. Do not resume or
            # expose a possibly sensitive exception, and do not auto-reclaim.
            worker_failed.set()
            stop.set()
    thread=threading.Thread(target=worker,name="shipping-notification-worker",daemon=False)
    thread.start()
    try:
        while not stop.is_set():
            guard()
            server.handle_request()
    finally:
        stop.set()
        server.server_close()
        thread.join()
    if worker_failed.is_set():
        raise RuntimeError("shipping worker stopped; inspect exact receipts")

def main():
    parser=argparse.ArgumentParser(description="Independent gated shipping notification candidate")
    parser.add_argument("--config",required=True)
    args=parser.parse_args()
    try:
        run(Path(args.config))
        return 0
    except (ValueError,PermissionError,OSError,RuntimeError):
        # No credential/configuration paths, headers, recipient or body output.
        print("SHIPPING_RUNTIME_NOT_ENABLED_OR_STOPPED")
        return 1

if __name__=="__main__":
    raise SystemExit(main())
