import unittest
from mail_reply_target import detail_reply_target, detail_reply_all
from protocols import address
from vita_send_failure import safe_outcome,smtp_outcome
import sqlite3,smtplib
class ReplyTargetTests(unittest.TestCase):
    def target(self, headers):return detail_reply_target(headers+b"\r\n\r\nbody",address)
    def test_reply_to_overrides_from(self):
        self.assertEqual(self.target(b"From: robot@example.test\r\nReply-To: Customer <customer@example.test>"),{"reply_target":"customer@example.test","reply_target_error":None})
    def test_from_when_header_absent(self):
        self.assertEqual(self.target(b"From: Customer <customer@example.test>")["reply_target"],"customer@example.test")
    def test_invalid_ambiguous_no_fallback(self):
        for h in (b"Reply-To: broken",b"Reply-To: a@example.test,b@example.test",b"Reply-To: a@example.test\r\nReply-To: b@example.test",b"Reply-To: Group: a@example.test;"):
            result=self.target(b"From: robot@example.test\r\n"+h)
            self.assertIsNone(result["reply_target"]);self.assertIsNotNone(result["reply_target_error"])
    def test_reply_all_exact_visible_addresses_never_bcc(self):
        raw=b"From: sender@example.test\r\nTo: Self <self@example.test>, peer@example.test\r\nCc: PEER@example.test, another@example.test\r\nBcc: hidden@example.test\r\n\r\nbody"
        self.assertEqual(detail_reply_all(raw,address),{"reply_all_addresses":["self@example.test","peer@example.test","another@example.test"]})
    def test_reply_all_invalid_headers_fail_closed(self):
        for header in (b"To: broken",b"To: a@example.test\r\nTo: b@example.test",b"To: Group: a@example.test;"):
            self.assertEqual(detail_reply_all(header+b"\r\n\r\nbody",address),{})
    def test_old_outcome_and_whitelist(self):
        c=sqlite3.connect(":memory:")
        self.assertEqual({},safe_outcome(c,"id","failed"))
        c.execute("CREATE TABLE send_failure (job TEXT,reason TEXT,smtp_code INT)")
        c.execute("INSERT INTO send_failure VALUES ('id','private-address@example.test',535)")
        self.assertEqual({},safe_outcome(c,"id","failed"))
        c.execute("UPDATE send_failure SET reason='smtp_login'")
        self.assertEqual({"failure_reason":"smtp_login","smtp_code":535},safe_outcome(c,"id","failed"))
        self.assertEqual({},safe_outcome(c,"id","accepted"))
if __name__=="__main__":unittest.main()
