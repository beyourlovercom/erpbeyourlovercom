import unittest
from email.message import EmailMessage
from email import policy
from canary_receipt import verify_self_receipt

JOB="a"*32
MARKER="BYL-MC-CANARY-"+"B"*32
ADDRESS="fixture@example.test"
CREDS={"address":ADDRESS,"password":"fixture-value"}

class FakeMailbox:
    def __init__(self,body=MARKER,ids=b"7"):
        msg=EmailMessage(policy=policy.SMTP)
        msg["From"]=ADDRESS;msg["To"]=ADDRESS
        msg["Message-ID"]="<"+JOB+"@example.test>"
        msg.set_content(body)
        self.raw=msg.as_bytes()
        self.ids=ids;self.commands=[]
    def __call__(self,*args,**kw):
        assert kw["ssl_context"].check_hostname
        return self
    def login(self,*_):return "OK",[b"fixture"]
    def select(self,name,readonly=False):
        assert name=="INBOX" and readonly
        return "OK",[b"1"]
    def uid(self,command,*args):
        self.commands.append((command,args))
        if command=="SEARCH":
            assert args==(None,"HEADER","Message-ID",'"<'+JOB+'@example.test>"')
            return "OK",[self.ids]
        if args[1]=="(UID RFC822.SIZE)":
            return "OK",[f"1 (UID {args[0]} RFC822.SIZE {len(self.raw)})".encode()]
        assert args[1]=="(UID BODY.PEEK[])"
        return "OK",[(f"1 (UID {args[0]} BODY[] {{{len(self.raw)}}}".encode(),self.raw),b")"]
    def logout(self):pass

class TestReceipt(unittest.TestCase):
    def test_exact_self_receipt_and_read_only(self):
        fake=FakeMailbox()
        self.assertEqual({"status":"verified","verified":True},verify_self_receipt(CREDS,ADDRESS,JOB,MARKER,factory=fake))
        self.assertEqual(["SEARCH","FETCH","FETCH"],[x[0] for x in fake.commands])
    def test_wrong_marker_or_multiple_are_not_delivery(self):
        for fake in (FakeMailbox("different"),FakeMailbox(ids=b"7 8")):
            self.assertEqual({"status":"ambiguous","verified":False},verify_self_receipt(CREDS,ADDRESS,JOB,MARKER,factory=fake))
        self.assertEqual({"status":"pending","verified":False},verify_self_receipt(CREDS,ADDRESS,JOB,MARKER,factory=FakeMailbox(ids=b"")))
    def test_live_and_cross_account_denied(self):
        with self.assertRaises(PermissionError):
            verify_self_receipt(CREDS,ADDRESS,JOB,MARKER)
        with self.assertRaises(PermissionError):
            verify_self_receipt(CREDS,"other@example.test",JOB,MARKER,factory=FakeMailbox())
