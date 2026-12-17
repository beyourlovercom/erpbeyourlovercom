"""One-use RSA exchange inside this private staging directory; never log bearer."""
import base64
import json
from pathlib import Path
import re
import sys
import win32crypt
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import padding, rsa
from storage_security import assert_private

LABEL=b"BYL-SUPPORT-INCREMENTAL-V1"
EXCHANGE=b"BYL-SUPPORT-R2-EXCHANGE-V1"

def main(action):
    root=Path(__file__).resolve().parent
    assert_private(root)
    private=root/"r2-exchange.dpapi"
    capsule=root/"r2-incoming.rsa"
    target=root/"push-key.dpapi"
    if action=="prepare":
        if target.exists() or capsule.exists(): raise RuntimeError()
        key=rsa.generate_private_key(public_exponent=65537,key_size=3072)
        raw=key.private_bytes(serialization.Encoding.DER,serialization.PrivateFormat.PKCS8,serialization.NoEncryption())
        with private.open("xb") as fh:
            fh.write(win32crypt.CryptProtectData(raw,"Support R2 private exchange",EXCHANGE,None,None,1))
        assert_private(private)
        pub=key.public_key().public_bytes(serialization.Encoding.DER,serialization.PublicFormat.SubjectPublicKeyInfo)
        print("R2_RSA_PUBLIC="+base64.b64encode(pub).decode("ascii"))
    elif action=="import":
        for f in (private,capsule): assert_private(f)
        key=serialization.load_der_private_key(win32crypt.CryptUnprotectData(private.read_bytes(),EXCHANGE,None,None,1)[1],None)
        packet=json.loads(key.decrypt(capsule.read_bytes(),padding.OAEP(mgf=padding.MGF1(hashes.SHA256()),algorithm=hashes.SHA256(),label=EXCHANGE)))
        if set(packet)!={"bearer","purpose"} or packet["purpose"]!="support-r2-index-only" or not re.fullmatch(r"[A-Za-z0-9_-]{48,128}",packet["bearer"]): raise ValueError()
        with target.open("xb") as fh:
            fh.write(win32crypt.CryptProtectData(packet["bearer"].encode("ascii"),"Support R2 index bearer",LABEL,None,None,1))
        assert_private(target)
        capsule.unlink()
        private.unlink()
        print("R2_ENCRYPTED_BEARER_STAGED")
    else:
        raise ValueError()

if __name__=="__main__":
    try: main(*sys.argv[1:])
    except Exception:
        print("R2_EXCHANGE_BLOCKED")
        raise SystemExit(1)
