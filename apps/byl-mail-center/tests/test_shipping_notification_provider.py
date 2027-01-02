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
SECOND="logistics@beyourlover.com"
PROFILES={SENDER:{"sender":SENDER,"auth_address":AUTH_ADDRESS,"password":"synthetic-password","verified":True},SECOND:{"sender":SECOND,"auth_address":SECOND,"password":"synthetic-password","verified":True}}
class Clock:
    value=1800000000
    def __call__(self): return self.value

def message(id=ID,sender=SENDER,subject="Your tracking number",html="<p>Track <a href=\"https://www.ups.com/track?tracknum=TEST123\">parcel</a></p>"):
    # Match ERP's exact field order for request identity.
    return json.dumps(dict(idempotency_key=id,sender=sender,to="fixture@example.invalid",subject=subject,text="Your parcel tracking",html=html),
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
        self.service=ShippingService(self.store,KEY,enabled=True,allowed_senders=PROFILES,clock=self.clock)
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
        accepted=process_one(self.store,PROFILES,factory=fake)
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
        self.assertIsNone(process_one(self.store,PROFILES,factory=fake))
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
            process_one(self.store,PROFILES)
    def test_one_claim_workers_and_uncertain_never_replayed(self):
        self.send("POST",PATH,message())
        with ThreadPoolExecutor(max_workers=5) as pool:
            claims=list(pool.map(lambda _:self.store.claim(PROFILES),range(5)))
        self.assertEqual(1,sum(x is not None for x in claims))
        self.assertEqual("sending",self.send("GET",PATH+"/"+ID)[1]["state"])
        self.assertIsNone(self.store.claim(PROFILES))
        with self.assertRaises(PermissionError):self.store.recover_abandoned_claims()
        self.assertEqual(1,self.store.recover_abandoned_claims(worker_exclusively_stopped=True))
        self.assertEqual("uncertain",self.send("GET",PATH+"/"+ID)[1]["state"])
        self.assertEqual("uncertain",self.send("POST",PATH,message())[1]["state"])
        self.assertIsNone(self.store.claim(PROFILES))
    def test_post_data_timeout_and_expiry_are_terminal(self):
        self.send("POST",PATH,message())
        fake=FakeSMTP("timeout")
        row=process_one(self.store,PROFILES,factory=fake)
        self.assertEqual("uncertain",row["state"]);self.assertEqual("smtp_unknown",row["failure_code"])
        self.assertEqual(1,fake.data_calls)
        self.assertIsNone(process_one(self.store,PROFILES,factory=fake))
        second="c"*64
        self.send("POST",PATH,message(second));self.clock.value+=61
        row=self.send("GET",PATH+"/"+second)[1]
        self.assertEqual("failed",row["state"]);self.assertEqual("expired_unclaimed",row["failure_code"])
        self.assertIsNone(self.store.claim(PROFILES))
    def test_runtime_explicit_default_off_without_opening_listener_or_existing_store(self):
        from shipping_notification_runtime import load_config, FIELDS
        config=self.root/"disabled.json"
        values={k:"" for k in FIELDS}
        values.update(enabled=False,smtp_enabled=False,profiles={})
        config.write_text(json.dumps(values));os.chmod(config,0o600)
        with self.assertRaises(PermissionError):load_config(config)
        self.assertEqual([],list(self.root.glob("*.pem")))

    def test_private_profile_registry_references(self):
        from shipping_notification_runtime import load_config
        config=self.root/"registry.json"
        profile={"enabled":True,"verified":True,"auth_address":AUTH_ADDRESS,"smtp_password_file":str(self.root/"auth.ref")}
        cfg={"enabled":True,"smtp_enabled":True,"root":str(self.root),"bind":"100.64.0.1","peer":"100.64.0.2","port":14443,
             **{name:str(self.root/name) for name in ("api_key_file","payload_key_file","tls_cert_file","tls_key_file")},
             "profiles":{SENDER:profile,SECOND:dict(profile)}}
        def write():
            config.write_text(json.dumps(cfg));os.chmod(config,0o600)
        write();self.assertEqual(cfg,load_config(config)[0]) # same approved mailbox reference; no copying
        cfg["profiles"][SECOND]["auth_address"]=SECOND;write()
        with self.assertRaises(ValueError):load_config(config)
        cfg["profiles"][SECOND]["smtp_password_file"]=str(self.root/"other.ref")
        cfg["profiles"][SECOND]["verified"]=False;write()
        with self.assertRaises(ValueError):load_config(config)
        cfg["profiles"][SECOND]["enabled"]=False;write()
        self.assertEqual(cfg,load_config(config)[0])
        self.assertFalse((self.root/"auth.ref").exists()) # config validation doesn't read secrets
    def test_selected_sender_and_immutable_receipt(self):
        second="c"*64
        self.assertEqual(403,self.send("POST",PATH,message(sender="unknown@beyourlover.com"))[0])
        self.assertEqual(409,self.send("POST",PATH,message(sender="outside@example.invalid"))[0])
        raw=message(second,sender=SECOND)
        self.assertEqual(SECOND,self.send("POST",PATH,raw)[1]["sender"])
        self.assertEqual(409,self.send("POST",PATH,message(second,sender=SENDER))[0])
        fake=FakeSMTP()
        result=process_one(self.store,PROFILES,factory=fake)
        self.assertEqual(SECOND,fake.sender);self.assertEqual(SECOND,fake.login_address)
        self.assertEqual(SECOND,str(BytesParser(policy=policy.default).parsebytes(fake.mime)["From"]))
        self.assertEqual(SECOND,result["sender"])
        disabled=ShippingService(self.store,KEY,enabled=True,allowed_senders=[SENDER],clock=self.clock)
        self.assertEqual(result,self.send("GET",PATH+"/"+second,service=disabled)[1])
        self.assertEqual(result,self.send("POST",PATH,raw,service=disabled)[1])
        third="d"*64
        self.send("POST",PATH,message(third,sender=SECOND))
        self.assertIsNone(process_one(self.store,{SENDER:PROFILES[SENDER]},factory=fake))
        self.assertEqual("failed",self.send("GET",PATH+"/"+third)[1]["state"])
        self.assertEqual(1,fake.data_calls)

    def test_actual_approved_template(self):
        template=Path(__file__).resolve().parents[3]/"resources/mail/shipping/default.html"
        html=template.read_text()
        values={"order_number":"#BYL-DEMO-001","carrier_name":"USPS","tracking_number":"PREVIEW123456789",
            "tracking_url":"https://tools.usps.com/go/TrackConfirmAction?tLabels=PREVIEW123456789",
            "items_rows_html":'<tr><td style="padding:12px 10px 12px 18px;border-top:1px solid #e7dce2;font-size:14px;line-height:20px;color:#332a30;word-break:break-word;">Sample Product A</td><td>SKU-001</td></tr>'}
        for k,v in values.items():html=html.replace("{{"+k+"}}",v)
        self.assertNotIn("{{",html)
        self.assertEqual(202,self.send("POST",PATH,message(html=html))[0])
        fake=FakeSMTP();self.assertEqual("accepted",process_one(self.store,PROFILES,factory=fake)["state"])
        self.assertIn("mailto:support@beyourlover.com",BytesParser(policy=policy.default).parsebytes(fake.mime).get_body(preferencelist=("html",)).get_content())
        self.assertEqual(409,self.send("POST",PATH,message("b"*64,html='<a href="mailto:other@beyourlover.com">x</a>'))[0])
        self.assertEqual(409,self.send("POST",PATH,message("b"*64,html='<img src="https://example.invalid/p.png">'))[0])

    def test_definite_refusal_never_sends_to_alternate(self):
        self.send("POST",PATH,message())
        fake=FakeSMTP("rcpt-reject")
        row=process_one(self.store,PROFILES,factory=fake)
        self.assertEqual("failed",row["state"]);self.assertEqual("smtp_rejected",row["failure_code"])
        self.assertEqual(0,fake.data_calls)
        self.assertEqual("fixture@example.invalid",fake.recipient)
        with self.assertRaises(ValueError):ShippingStore(self.root.parent,PAYLOAD_KEY,self.clock)

if __name__=="__main__":unittest.main()
