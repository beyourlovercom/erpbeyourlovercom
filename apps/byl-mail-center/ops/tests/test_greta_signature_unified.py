import base64,os,tempfile,unittest
from pathlib import Path
from email import policy
from email.parser import BytesParser
from email.message import EmailMessage
from mail_store import Store
from greta_alias_view import GretaReadView
from greta_compose import GretaCompose
from mail_outbound_html import text_html_block

class FakeSMTP:
    data_rows=[];logins=[];envelopes=[]
    def __init__(self,*a,**k):pass
    def ehlo_or_helo_if_needed(self):pass
    def login(self,account,password):self.logins.append(account)
    def mail(self,sender):self.envelopes.append(sender);return 250,b'ok'
    def rcpt(self,recipient):return 250,b'ok'
    def data(self,raw):self.data_rows.append(raw);return 250,b'ok'
    def close(self):pass

class GretaSendTests(unittest.TestCase):
    def test_existing_signature_confirmed_once_and_actual_mime(self):
        with tempfile.TemporaryDirectory() as t:
            st=Store(Path(t)/"store",os.urandom(32));mb="a"*32;owner="erp-123";actor="erp-456"
            st.grant("admin",mb,owner,True,True,True)
            st.configure(owner,mb,"andy@beyourlover.com","fixture-only","personal",True,admin=True)
            st.observe_epoch(mb,"INBOX",1,"2026-11-15")
            parent=EmailMessage();parent["Message-ID"]="<original@example.test>";parent["From"]="fixture@example.test";parent["Subject"]="Synthetic";parent.set_content("Orig")
            st.ingest_uid(mb,"INBOX",1,1,parent.as_bytes(),advance=True)
            with st.tx() as c:mid=c.execute("SELECT message_id FROM inbox_uid WHERE mailbox_id=? AND uid=1",(mb,)).fetchone()[0]
            reader=GretaReadView(st,mb,actor);reader.set_manual_share(owner,mid,True,False)
            composer=GretaCompose(st,owner,actor,mb,reader,lambda:None,pilot_recipient="fixture@example.test")
            composer.install()
            sig="Synthetic Greta signature";composer.signature(actor,sig)
            html=text_html_block("Reply")+"<blockquote><table><tr><td>Original</td></tr></table></blockquote><hr>"+text_html_block(sig)
            payload={"idempotency_key":"b"*32,"reply_to":mid,"body":"Reply","body_html":html,"signature_token":"v1:"+base64.b64encode(sig.encode()).decode()}
            result=composer.enqueue(actor,payload);self.assertEqual(result,composer.enqueue(actor,payload))
            with self.assertRaises(ValueError):composer.enqueue(actor,{**payload,"body_html":"<div>changed</div>"})
            with self.assertRaises(PermissionError):composer.enqueue("erp-999",payload)
            self.assertEqual("accepted",composer.send_one(factory=FakeSMTP));self.assertIsNone(composer.send_one(factory=FakeSMTP))
            self.assertEqual(1,len(FakeSMTP.data_rows));self.assertEqual(["andy@beyourlover.com"],FakeSMTP.logins);self.assertEqual(["greta@beyourlover.com"],FakeSMTP.envelopes)
            mime=BytesParser(policy=policy.default).parsebytes(FakeSMTP.data_rows[0])
            self.assertEqual("greta@beyourlover.com",mime["From"]);self.assertEqual("greta@beyourlover.com",mime["Reply-To"])
            self.assertEqual(html,mime.get_body(("html",)).get_content().rstrip("\r\n"))
            self.assertEqual(1,mime.get_body(("plain",)).get_content().count(sig));self.assertEqual([],list(mime.iter_attachments()))
            sent=composer.sent(actor,result["id"]);self.assertEqual(html,sent["body_html"]);self.assertEqual("html",sent["format"])
            # New ERP signature payload already contains the approved signature;
            # the old private store must never append the legacy signature again.
            new_html="<div>ERP reply</div><hr><div><b>ERP signature</b></div>"
            new_plain="ERP reply\n\nERP signature"
            new={"idempotency_key":"d"*32,"reply_to":mid,"body":new_plain,"body_html":new_html,"erp_signature":True}
            result2=composer.enqueue(actor,new);self.assertEqual(result2,composer.enqueue(actor,new))
            self.assertEqual("accepted",composer.send_one(factory=FakeSMTP));self.assertIsNone(composer.send_one(factory=FakeSMTP))
            mime2=BytesParser(policy=policy.default).parsebytes(FakeSMTP.data_rows[-1])
            self.assertEqual(mime2.get_body(("html",)).get_content().rstrip("\r\n"),new_html)
            self.assertEqual(mime2.get_body(("plain",)).get_content().count("ERP signature"),1)
            self.assertNotIn(sig,mime2.get_body(("plain",)).get_content())
            self.assertEqual("greta@beyourlover.com",mime2["From"])
            none={"idempotency_key":"e"*32,"reply_to":mid,"body":"No signature","body_html":"<div>No signature</div>","erp_signature":True}
            result3=composer.enqueue(actor,none);self.assertEqual("accepted",composer.send_one(factory=FakeSMTP))
            mime3=BytesParser(policy=policy.default).parsebytes(FakeSMTP.data_rows[-1])
            self.assertNotIn(sig,mime3.get_body(("plain",)).get_content())
            self.assertNotIn("ERP signature",mime3.get_body(("html",)).get_content())
            self.assertEqual(3,len(FakeSMTP.data_rows))
            with self.assertRaises(ValueError):composer.enqueue(actor,{**none,"idempotency_key":"f"*32,"erp_signature":False})
