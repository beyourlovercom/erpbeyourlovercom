from datetime import date
from email import policy
from email.message import EmailMessage
import os
from pathlib import Path
import smtplib
import tempfile
import unittest
from mail_store import Store
from protocols import prepare, send_one, sync_folder, message_preview, attachment_part

def mail(mid="<one@example.test>", parent=None, body="fixture text", attach=False):
    m=EmailMessage(policy=policy.SMTP)
    m["From"]="sender@example.test"
    m["To"]="mailbox@example.test"
    m["Subject"]="Fixture"
    m["Message-ID"]=mid
    if parent:
        m["In-Reply-To"]=parent
        m["References"]=parent
    m.set_content(body)
    if attach:
        m.add_attachment(b"fixture bytes",maintype="application",subtype="octet-stream",filename="report.txt")
    return m.as_bytes(policy=policy.SMTP)

class FakeSMTP:
    def __init__(self,mode):
        self.mode=mode
        self.recipients=[]
        self.data_calls=0
        self.raw=None
    def __call__(self,host,port,**kw):
        assert (host,port)==("smtp.exmail.qq.com",465)
        assert kw["context"].check_hostname
        return self
    def ehlo_or_helo_if_needed(self):
        pass
    def login(self,*_):
        if self.mode=="login_rejected":
            raise smtplib.SMTPAuthenticationError(535,b"fixture")
    def mail(self,sender):
        assert sender=="mailbox@example.test"
        return 250,b"ok"
    def rcpt(self,recipient):
        self.recipients.append(recipient)
        if self.mode=="rcpt_rejected" and len(self.recipients)==2:
            return 550,b"fixture"
        return 250,b"ok"
    def data(self,raw):
        self.data_calls+=1
        self.raw=raw
        if self.mode=="timeout":
            raise TimeoutError("fixture")
        if self.mode=="data_rejected":
            raise smtplib.SMTPDataError(554,b"fixture")
        return 250,b"accepted"
    def close(self):
        pass

class FakeIMAP:
    def __init__(self,messages,epoch=1,fail=None):
        self.messages,self.epoch,self.fail=messages,epoch,fail
        self.calls=[]
    def __call__(self,host,port,**kw):
        assert (host,port)==("imap.exmail.qq.com",993)
        assert kw["ssl_context"].check_hostname
        return self
    def login(self,*_):
        return "OK",[b"ok"]
    def select(self,folder,readonly=False):
        assert readonly
        return "OK",[b"2"]
    def response(self,name):
        return name,[str(self.epoch).encode()]
    def uid(self,command,*args):
        self.calls.append((command,args))
        if command=="SEARCH":
            assert "SINCE" in args
            return "OK",[b" ".join(str(x).encode() for x in self.messages)]
        assert command=="FETCH"
        uid=int(args[0])
        if uid==self.fail:
            return "NO",[b"fixture"]
        raw=self.messages[uid]
        if args[1]=="(UID RFC822.SIZE)":
            return "OK",[f"1 (UID {uid} RFC822.SIZE {len(raw)})".encode()]
        if args[1]=="(UID RFC822.SIZE INTERNALDATE)":
            from datetime import datetime,timezone
            when=datetime.now(timezone.utc).strftime("%d-%b-%Y %H:%M:%S %z")
            return "OK",[f'1 (UID {uid} RFC822.SIZE {len(raw)} INTERNALDATE "{when}")'.encode()]
        assert args[1]=="(UID BODY.PEEK[])"
        return "OK",[(f"1 (UID {uid} BODY[] {{{len(raw)}}}".encode(),raw),b")"]
    def logout(self):
        pass

class TestProtocols(unittest.TestCase):
    def test_localized_sent_and_post_literal_uid(self):
        from protocols import sent_folder
        self.assertEqual('&XfJT0ZAB-',sent_folder([rb'(\HasNoChildren) "/" "&XfJT0ZAB-"']))
        self.assertEqual('Sent',sent_folder([rb'(\Noselect) "/" "&XfJT0ZAB-"']))
        class Provider(FakeIMAP):
            def uid(self, command, *args):
                if command=="SEARCH":
                    self.criteria=args
                    assert "UID" not in args
                if command=="FETCH" and args[1]=="(UID BODY.PEEK[])":
                    raw=self.messages[int(args[0])]
                    return "OK",[(f"1 (BODY[] {{{len(raw)}}}".encode(),raw),b" UID 1)"]
                return super().uid(command,*args)
        fake=Provider({1:mail()})
        self.assertEqual(1,sync_folder(self.store,"m1",since=date(2026,12,1),factory=fake)["processed"])
        self.assertEqual(0,sync_folder(self.store,"m1",factory=fake)["processed"])
    def test_reported_size_difference_is_audited_but_imported(self):
        class Provider(FakeIMAP):
            def uid(self, command, *args):
                if command == "FETCH" and args[1]=="(UID RFC822.SIZE)":
                    return "OK",[b"1 (UID 1 RFC822.SIZE 123456789)"]
                return super().uid(command,*args)
        fake=Provider({1:mail()})
        self.assertEqual(1,sync_folder(self.store,"m1",since=date(2026,12,1),factory=fake)["processed"])
        self.assertEqual(0,sync_folder(self.store,"m1",factory=fake)["processed"])
        with self.store.tx() as c:
            self.assertEqual(1,c.execute("SELECT COUNT(*) FROM audit_event WHERE action='imap_reported_size_mismatch'").fetchone()[0])

    def test_pending_mail_does_not_block_later_valid_messages(self):
        from protocols import SyncFailure, MAX_MESSAGE, BoundedIMAP
        class Provider(FakeIMAP):
            def uid(self, command, *args):
                if command=="FETCH" and args[1]=="(UID BODY.PEEK[])":
                    if args[0]=="1": raise SyncFailure("imap_message_too_large")
                    if args[0]=="2": return "OK",[(b"1 (UID 2 BODY[] {123}",b"broken"),b")"]
                    if args[0]=="3":
                        raw=self.messages[3]
                        return "OK",[(f"1 (UID 999 BODY[] {{{len(raw)}}}".encode(),raw),b")"]
                return super().uid(command,*args)
        fake=Provider({k:mail() for k in range(1,5)})
        first=sync_folder(self.store,"m1",since=date(2026,12,1),factory=fake)
        self.assertEqual((0,True),(first["processed"],first["more"]))
        second=sync_folder(self.store,"m1",factory=fake)
        self.assertEqual((1,False),(second["processed"],second["more"]))
        self.assertEqual(0,sync_folder(self.store,"m1",factory=fake)["processed"])
        with self.store.tx() as c:
            self.assertEqual([(1,"imap_message_too_large"),(2,"imap_body_incomplete"),(3,"imap_body_uid")],
                c.execute("SELECT uid,reason FROM workspace_message_pending ORDER BY uid").fetchall())
            self.assertEqual([(4,)],c.execute("SELECT uid FROM inbox_uid").fetchall())
            self.assertEqual((4,),c.execute("SELECT last_uid FROM folder_cursor").fetchone())
        class Connection:
            stopped=False
            def shutdown(self): self.stopped=True
        connection=Connection()
        with self.assertRaisesRegex(SyncFailure,"imap_message_too_large"):
            BoundedIMAP.read(connection,MAX_MESSAGE+1)
        self.assertTrue(connection.stopped)

    def test_transient_provider_failure_does_not_mark_mail_pending(self):
        from protocols import SyncFailure
        class Offline(FakeIMAP):
            def uid(self, command, *args):
                if command=="FETCH" and args[1]=="(UID BODY.PEEK[])":raise TimeoutError()
                return super().uid(command,*args)
        with self.assertRaisesRegex(SyncFailure,"imap_fetch_body"):
            sync_folder(self.store,"m1",since=date(2026,12,1),factory=Offline({1:mail()}))
        with self.store.tx() as c:
            self.assertEqual(0,c.execute("SELECT COUNT(*) FROM workspace_message_pending").fetchone()[0])
            self.assertEqual((0,),c.execute("SELECT last_uid FROM folder_cursor").fetchone())
        self.assertEqual(1,sync_folder(self.store,"m1",factory=FakeIMAP({1:mail()}))["processed"])

    def test_folder_sort_date_before_pagination_and_preserve_distinct_uid(self):
        from mailbox_workspace import folder_page
        # UID 2 and UID 3 share a subject and time but remain distinct messages.
        self.store.observe_epoch("m1","INBOX",7,"2026-12-01")
        for uid,day in [(1,20),(2,10),(3,10),(4,15)]:
            raw=(f"Subject: same\r\nDate: {day} Dec 2026 12:00:00 +0000\r\n\r\nnumber {uid}\r\n").encode()
            self.store.ingest_uid("m1","INBOX",7,uid,raw,advance=True)
        first=folder_page(self.store,"alice","m1","inbox",limit=2)
        second=folder_page(self.store,"alice","m1","inbox",**first["next"],limit=2)
        self.assertEqual([1,4],[item["uid"] for item in first["items"]])
        self.assertEqual([3,2],[item["uid"] for item in second["items"]])
        self.assertIsNone(second["next"])
        from workspace_tags import tags
        self.store.grant("admin","m1","alice",True,True,True)
        tag=tags(self.store,"alice","m1",{"op":"save","name":"Fixture","color":"teal"})["tags"][0]["id"]
        for item in first["items"]+second["items"]:
            tags(self.store,"alice","m1",{"op":"assign","mid":item["id"],"ids":[tag]})
        self.assertEqual(first["items"][0]["id"],tags(self.store,"alice","m1",{"op":"view","tag":tag,"page":0})["items"][0]["id"])
        with self.store.tx() as c:
            c.execute("DROP TABLE message_order_time")
        restored=Store(self.store.root,self.store_key)
        self.assertEqual([1,4],[item["uid"] for item in folder_page(restored,"alice","m1","inbox",limit=2)["items"]])

    def test_sent_special_use_and_html_only_inert_preview(self):
        class Sent(FakeIMAP):
            def list(self):
                return "OK",[rb'(\HasNoChildren \Sent) "/" "&XfJT0ZAB-"']
            def select(self, folder, readonly=False):
                self.selected = folder
                return super().select(folder,readonly)
        fake=Sent({1:mail()})
        sync_folder(self.store,"m1",folder="Sent",since=date(2026,12,1),factory=fake)
        self.assertEqual('"&XfJT0ZAB-"',fake.selected)
        html = EmailMessage(policy=policy.SMTP)
        html.set_content('<style>foo</style><p>Hello &amp; welcome</p><script>secret()</script><img src="https://example.test/">',subtype='html')
        self.assertEqual("Hello & welcome",message_preview(html.as_bytes())["text"])
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.store_key=os.urandom(32)
        self.store=Store(Path(self.tmp.name)/"store",self.store_key)
        self.store.grant("admin","m1","alice",True,True)
        self.store.grant("admin","m2","bob",True,True)
        self.store.configure("admin","m1","mailbox@example.test","test-only-value","personal",True,admin=True)
        self.draft={"to":["recipient@example.test"],"bcc":["second@example.test"],"subject":"Fixture","body":"Test body"}
    def tearDown(self):
        self.tmp.cleanup()
    def queue(self,key="one"):
        return self.store.enqueue("alice","m1",key,prepare(self.draft),configured_only=True)
    def sync(self,messages,epoch=1,fail=None,limit=25,since=None):
        fake=FakeIMAP(messages,epoch,fail)
        result=sync_folder(self.store,"m1",since=since,limit=limit,factory=fake)
        return result,fake
    def test_smtp_accepted_once_bcc(self):
        job=self.queue()
        smtp=FakeSMTP("ok")
        self.assertEqual("accepted",send_one(self.store,job,factory=smtp))
        self.assertEqual(["recipient@example.test","second@example.test"],smtp.recipients)
        self.assertNotIn(b"second@example.test",smtp.raw)
        self.assertIn(b"From: mailbox@example.test",smtp.raw)
        self.assertIsNone(send_one(self.store,job,factory=smtp))
        self.assertEqual(1,smtp.data_calls)
    def test_smtp_rejections_before_data(self):
        for mode in ("login_rejected","rcpt_rejected"):
            smtp=FakeSMTP(mode)
            job=self.queue(mode)
            self.assertEqual("failed",send_one(self.store,job,factory=smtp))
            self.assertEqual(0,smtp.data_calls)
    def test_smtp_explicit_data_refusal(self):
        job=self.queue()
        smtp=FakeSMTP("data_rejected")
        self.assertEqual("failed",send_one(self.store,job,factory=smtp))
        self.assertEqual(1,smtp.data_calls)
    def test_smtp_uncertain_no_automatic_retry(self):
        job=self.queue()
        smtp=FakeSMTP("timeout")
        self.assertEqual("uncertain",send_one(self.store,job,factory=smtp))
        self.assertIsNone(send_one(self.store,job,factory=smtp))
        self.assertEqual(1,smtp.data_calls)
    def test_real_network_disabled(self):
        job=self.queue()
        with self.assertRaises(PermissionError):
            send_one(self.store,job)
        self.assertEqual("queued",self.store.state("alice","m1",job))
        with self.assertRaises(PermissionError):
            sync_folder(self.store,"m1",since=date(2026,12,1))
    def test_imap_incremental_epoch_and_scope(self):
        msgs={1:mail(),2:mail("<two@example.test>","<one@example.test>")}
        self.assertEqual(1,self.sync(msgs,limit=1,since=date(2026,12,1))[0]["processed"])
        result,fake=self.sync(msgs)
        self.assertEqual(1,result["processed"])
        self.assertTrue(all(c[0] in ("SEARCH","FETCH") for c in fake.calls))
        self.assertEqual(0,self.sync(msgs)[0]["processed"])
        self.assertEqual(2,self.sync(msgs,epoch=2)[0]["processed"])
        rows=self.store.list_messages("alice","m1")
        self.assertEqual(2,len(rows))
        self.assertEqual(1,len({r["thread_id"] for r in rows}))
        with self.assertRaises(ValueError):
            self.sync(msgs,since=date(2026,11,1))
    def test_imap_failure_resumes_at_cursor(self):
        msgs={1:mail(),2:mail("<two@example.test>")}
        with self.assertRaises(RuntimeError):
            self.sync(msgs,fail=2,since=date(2026,12,1))
        self.assertEqual(1,len(self.store.list_messages("alice","m1")))
        self.assertEqual(1,self.sync(msgs)[0]["processed"])
        self.assertEqual(2,len(self.store.list_messages("alice","m1")))
    def test_imap_explicit_initial_date(self):
        with self.assertRaises(ValueError):
            self.sync({1:mail()})
        self.assertEqual([],self.store.list_messages("alice","m1"))
    def test_ambiguous_headers_not_merged_by_subject(self):
        for i,raw in enumerate((mail(),mail(body="different"),mail("<reply@example.test>","<one@example.test>"),mail("<other@example.test>")),1):
            self.store.ingest_uid("m1","INBOX",1,i,raw)
        rows=self.store.list_messages("alice","m1")
        self.assertEqual(4,len(rows))
        self.assertEqual(4,len({r["thread_id"] for r in rows}))
    def test_exact_sent_duplicate_and_mailbox_isolation(self):
        raw=mail()
        self.store.ingest_uid("m1","INBOX",1,1,raw)
        self.store.ingest_uid("m1","Sent",5,7,raw)
        self.store.ingest_uid("m2","INBOX",1,1,raw)
        a=self.store.list_messages("alice","m1")
        b=self.store.list_messages("bob","m2")
        self.assertEqual(1,len(a))
        self.assertEqual(1,len(b))
        self.assertNotEqual(a[0]["id"],b[0]["id"])
    def test_attachment_and_reply(self):
        raw=mail(attach=True)
        self.store.ingest_uid("m1","INBOX",1,1,raw)
        mid=self.store.list_messages("alice","m1")[0]["id"]
        raw=self.store.message_raw("alice","m1",mid)
        with self.assertRaises(PermissionError):
            self.store.message_raw("bob","m1",mid)
        preview=message_preview(raw)
        self.assertIn("fixture text",preview["text"])
        self.assertEqual("report.txt",preview["attachments"][0]["name"])
        self.assertEqual("Zml4dHVyZSBieXRlcw==",attachment_part(raw,preview["attachments"][0]["part"])["data"])
        from mail_store import parse_message
        job=self.store.enqueue("alice","m1","reply",prepare(self.draft,parse_message(raw)),configured_only=True)
        smtp=FakeSMTP("ok")
        self.assertEqual("accepted",send_one(self.store,job,factory=smtp))
        self.assertIn(b"In-Reply-To: <one@example.test>",smtp.raw)
