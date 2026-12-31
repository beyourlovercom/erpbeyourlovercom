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

from shipping_notification_provider import ShippingStore,ShippingService,make_private_server,process_one
from storage_security import assert_private

FIELDS={"enabled","smtp_enabled","shipping_alias_verified","root","bind","peer","port",
        "api_key_file","payload_key_file","tls_cert_file","tls_key_file","smtp_password_file"}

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
    c=json.loads(raw.decode("utf-8"))
    if not isinstance(c,dict) or set(c)!=FIELDS or any(type(c[k]) is not bool for k in ("enabled","smtp_enabled","shipping_alias_verified")):
        raise ValueError("invalid shipping config")
    if any(c[k] is not True for k in ("enabled","smtp_enabled","shipping_alias_verified")):
        raise PermissionError("shipping runtime disabled")
    file_keys=["api_key_file","payload_key_file","tls_cert_file","tls_key_file","smtp_password_file"]
    if any(not isinstance(c[k],str) for k in file_keys) or len({Path(c[k]).resolve() for k in file_keys})!=len(file_keys):
        raise ValueError("independent private files required")
    return c,hashlib.sha256(raw).digest()

def prepare_runtime(config_path):
    cfg,config_digest=load_config(config_path)
    raw_api=private_file(cfg["api_key_file"],32)
    raw_payload=private_file(cfg["payload_key_file"],32)
    if len(raw_api)!=32 or len(raw_payload)!=32 or raw_api==raw_payload:
        raise ValueError("independent shipping keys required")
    password=private_file(cfg["smtp_password_file"],1024).decode("utf-8")
    if not password or any(c in password for c in "\r\n\x00"):
        raise ValueError("invalid shipping authentication material")
    # Keep separate protected file identities; never print them.
    trusted={k:hashlib.sha256(private_file(cfg[k],65536)).digest() for k in
             ("api_key_file","payload_key_file","tls_cert_file","tls_key_file","smtp_password_file")}
    def guard():
        current,digest=load_config(config_path)
        if digest!=config_digest or current!=cfg:
            raise PermissionError("shipping runtime config changed")
        if any(hashlib.sha256(private_file(cfg[k],65536)).digest()!=v for k,v in trusted.items()):
            raise PermissionError("shipping runtime authentication material changed")
    guard()
    tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.minimum_version=ssl.TLSVersion.TLSv1_2
    tls.load_cert_chain(cfg["tls_cert_file"],cfg["tls_key_file"])
    store=ShippingStore(Path(cfg["root"]),raw_payload)
    service=ShippingService(store,raw_api,enabled=True)
    return cfg,tls,store,service,password,guard

def run(config_path):
    cfg,tls,store,service,password,guard=prepare_runtime(config_path)
    stop=threading.Event()
    worker_failed=threading.Event()
    server=make_private_server(service,cfg["bind"],cfg["port"],cfg["peer"],tls)
    def worker():
        try:
            while not stop.is_set():
                guard()
                result=process_one(store,password,alias_verified=True,allow_network=True,guard=guard)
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
