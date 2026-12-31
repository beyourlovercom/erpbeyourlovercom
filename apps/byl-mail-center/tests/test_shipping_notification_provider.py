from concurrent.futures import ThreadPoolExecutor
from email import policy
from email.parser import BytesParser
import hashlib
import json
import os
from pathlib import Path
import sqlite3
import tempfile
import unittest

from mail_store import canonical
from service_api import signature
from shipping_notification_provider import (ShippingStore,ShippingService,ACTOR,PATH,receipt_signature,
    process_one,SENDER,REPLY_TO,AUTH_ADDRESS)

KEY=b's'*32
PAYLOAD_KEY=b'p'*32
ID='a'*64
class Clock:
    value=1800000000
    def __call__(self): return self.value

def message(id=ID,subject="Your tracking number",html="<p>Track <a href=\"https://www.ups.com/track?tracknum=TEST123\">parcel</a></p>"):
    # Match ERP's exact field order for request identity.
    return json.dumps(dict(idempotency_key=id,to="fixture@example.invalid",subject=subject,text="Your parcel tracking",html=html),
                      separators=(",",":"),ensure_ascii=False).encode()

class FakeSMTP:
    def __init__(self,mode="accepted"):self.mode=mode;self.data_calls=0;self.login_address=None;self.sender=None;self.recipient=None;self.mime=None
    def __call__(self,host,port,**kw):
        assert (host,port)==("smtp.exmail.qq.com",465)
        assert kw["context"].check_hostname
        return self
    def ehlo_or_helo_if_needed(self):pass
    def login(self,user,password):self.login_address=user;assert password=="synthetic-password"
    def mail(self,sender):self.sender=sender;return 250,b"ok"
    def rcpt(self,recipient):self.recipient=recipient;return (550 if self.mode=="rcpt-reject" else 250),b"fixture"
    def data(self,mime):
        self.data_calls+=1;self.mime=mime
        if self.mode=="timeout":raise TimeoutError("fixture")
        return (554 if self.mode=="data-reject" else 250),b"ok"
    def close(self):pass

class TestShippingProvider(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.root=Path(self.temp.name).resolve()/"shipping-notifications";self.root.mkdir(mode=0o700)
        self.clock=Clock()
        self.store=ShippingStore(self.root,PAYLOAD_KEY,self.clock)
        self.service=ShippingService(self.store,KEY,enabled=True,clock=self.clock)
        self.counter=0
    def tearDown(self):self.temp.cleanup()
    def send(self,method,path,raw=b"",actor=ACTOR,nonce=None,service=None):
        self.counter+=1
        nonce=nonce or f"{self.counter:032x}"
        ts=str(self.clock())
        headers={"X-BYL-Actor":actor,"X-BYL-Timestamp":ts,"X-BYL-Nonce":nonce,
                 "X-BYL-Signature":signature(KEY,method,path,actor,ts,nonce,raw)}
        status,body,sig=(service or self.service).request(method,path,headers,raw)
        if sig:
            self.assertEqual(receipt_signature(KEY,method,path,nonce,status,body),sig)
        return status,json.loads(body),sig
    def test_authenticated_receipt_and_encrypted_single_operation(self):
        raw=message()
        status,row,sig=self.send("POST",PATH,raw)
        self.assertEqual(202,status);self.assertIsNotNone(sig)
        self.assertEqual(hashlib.sha256(raw).hexdigest(),row["request_hash"])
        self.assertEqual("queued",row["state"])
        self.assertEqual(row,self.send("POST",PATH,raw)[1])
        self.assertEqual(409,self.send("POST",PATH,message(subject="Changed"))[0])
        self.assertEqual(row,self.send("GET",PATH+"/"+ID)[1])
        self.assertNotIn(b"fixture@example.invalid",(self.root/"shipping-outbox.sqlite3").read_bytes())
        self.assertNotIn(b"Your parcel tracking",(self.root/"shipping-outbox.sqlite3").read_bytes())
        with sqlite3.connect(self.store.path) as db:
            self.assertEqual(1,db.execute("SELECT COUNT(*) FROM shipping_outbox").fetchone()[0])
        fake=FakeSMTP()
        accepted=process_one(self.store,"synthetic-password",alias_verified=True,factory=fake)
        self.assertEqual("accepted",accepted["state"])
        self.assertEqual(self.clock(),accepted["accepted_at"])
        self.assertEqual(1,fake.data_calls)
        self.assertEqual(AUTH_ADDRESS,fake.login_address)
        self.assertEqual(SENDER,fake.sender)
        self.assertEqual("fixture@example.invalid",fake.recipient)
        m=BytesParser(policy=policy.default).parsebytes(fake.mime)
        self.assertEqual(SENDER,str(m["From"]));self.assertEqual(REPLY_TO,str(m["Reply-To"]))
        self.assertEqual("<shipping-"+ID+"@beyourlover.com>",str(m["Message-ID"]))
        self.assertEqual("fixture@example.invalid",str(m["To"]));self.assertIsNone(m["Bcc"])
        self.assertEqual(accepted,self.send("GET",PATH+"/"+ID)[1])
        self.assertEqual(accepted,self.send("POST",PATH,raw)[1])
        self.assertIsNone(process_one(self.store,"synthetic-password",alias_verified=True,factory=fake))
        self.assertEqual(1,fake.data_calls)
        with sqlite3.connect(self.store.path) as db:
            self.assertIsNone(db.execute("SELECT encrypted_payload FROM shipping_outbox").fetchone()[0])
    def test_disabled_bad_actor_nonce_replay_and_invalid_payload(self):
        off=ShippingService(self.store,KEY,clock=self.clock)
        self.assertEqual("unavailable",self.send("POST",PATH,message(),service=off)[1]["state"])
        self.assertEqual(401,self.send("POST",PATH,message(),actor="erp-1")[0])
        nonce="b"*32
        self.assertEqual(404,self.send("GET",PATH+"/"+ID,nonce=nonce)[0])
        self.assertEqual(401,self.send("GET",PATH+"/"+ID,nonce=nonce)[0])
        self.assertEqual(409,self.send("POST",PATH,message(html="<script>alert(1)</script>"))[0])
        self.assertEqual(409,self.send("POST",PATH,message(html="<a href=\"http://bad.example\">x</a>"))[0])
        self.assertEqual(409,self.send("POST",PATH,message(html="<a href=http://bad.example>x</a>"))[0])
        raw=message().replace(b'"subject":',b'"to":"other@example.invalid","subject":')
        self.assertEqual(409,self.send("POST",PATH,raw)[0])
        self.assertEqual("not_found",self.send("GET",PATH+"/"+ID)[1]["state"])
        with self.assertRaises(PermissionError):
            process_one(self.store,"synthetic-password",factory=FakeSMTP())
        with self.assertRaises(PermissionError):
            process_one(self.store,"synthetic-password",alias_verified=True)
    def test_one_claim_workers_and_uncertain_never_replayed(self):
        self.send("POST",PATH,message())
        with ThreadPoolExecutor(max_workers=5) as pool:
            claims=list(pool.map(lambda _:self.store.claim(),range(5)))
        self.assertEqual(1,sum(x is not None for x in claims))
        self.assertEqual("sending",self.send("GET",PATH+"/"+ID)[1]["state"])
        self.assertIsNone(self.store.claim())
        with self.assertRaises(PermissionError):self.store.recover_abandoned_claims()
        self.assertEqual(1,self.store.recover_abandoned_claims(worker_exclusively_stopped=True))
        self.assertEqual("uncertain",self.send("GET",PATH+"/"+ID)[1]["state"])
        self.assertEqual("uncertain",self.send("POST",PATH,message())[1]["state"])
        self.assertIsNone(self.store.claim())
    def test_post_data_timeout_and_expiry_are_terminal(self):
        self.send("POST",PATH,message())
        fake=FakeSMTP("timeout")
        row=process_one(self.store,"synthetic-password",alias_verified=True,factory=fake)
        self.assertEqual("uncertain",row["state"]);self.assertEqual("smtp_unknown",row["failure_code"])
        self.assertEqual(1,fake.data_calls)
        self.assertIsNone(process_one(self.store,"synthetic-password",alias_verified=True,factory=fake))
        second="c"*64
        self.send("POST",PATH,message(second));self.clock.value+=61
        row=self.send("GET",PATH+"/"+second)[1]
        self.assertEqual("failed",row["state"]);self.assertEqual("expired_unclaimed",row["failure_code"])
        self.assertIsNone(self.store.claim())
    def test_runtime_explicit_default_off_without_opening_listener_or_existing_store(self):
        from shipping_notification_runtime import load_config, FIELDS
        config=self.root/"disabled.json"
        values={k:"" for k in FIELDS}
        values.update(enabled=False,smtp_enabled=False,shipping_alias_verified=False)
        config.write_text(json.dumps(values));os.chmod(config,0o600)
        with self.assertRaises(PermissionError):load_config(config)
        self.assertEqual([],list(self.root.glob("*.pem")))

    def test_definite_refusal_never_sends_to_alternate(self):
        self.send("POST",PATH,message())
        fake=FakeSMTP("rcpt-reject")
        row=process_one(self.store,"synthetic-password",alias_verified=True,factory=fake)
        self.assertEqual("failed",row["state"]);self.assertEqual("smtp_rejected",row["failure_code"])
        self.assertEqual(0,fake.data_calls)
        self.assertEqual("fixture@example.invalid",fake.recipient)
        with self.assertRaises(ValueError):ShippingStore(self.root.parent,PAYLOAD_KEY,self.clock)

if __name__=="__main__":unittest.main()
