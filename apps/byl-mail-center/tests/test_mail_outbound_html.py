from email import policy
from email.message import EmailMessage
from email.parser import BytesParser
import unittest
from protocols import prepare,envelope
from mail_outbound_html import validate_outbound_html,text_html_block

class OutboundHtmlTests(unittest.TestCase):
    def test_exact_confirmed_html_and_plain_mime_with_explicit_attachment(self):
        original=EmailMessage();original["Message-ID"]="<reply@example.test>";original.set_content("original")
        html='<div style="white-space:pre-wrap;overflow-wrap:anywhere">Reply<br><a href="https://example.test/a?x=1&amp;y=2">link</a></div><blockquote><table><tr><td>Original</td></tr></table></blockquote>'
        plain="Reply\nOriginal"
        data={"to":["recipient@example.test"],"subject":"Synthetic","body":plain,"body_html":html,"attachments":[{"name":"explicit.txt","data":"YQ=="}]}
        targets,raw=envelope("sender@example.test","job",prepare(data,original))
        msg=BytesParser(policy=policy.default).parsebytes(raw)
        self.assertEqual(targets,["recipient@example.test"])
        self.assertEqual(msg["From"],"sender@example.test")
        self.assertEqual(msg["In-Reply-To"],"<reply@example.test>")
        self.assertEqual(msg.get_body(("html",)).get_content().rstrip("\r\n"),html)
        self.assertEqual(msg.get_body(("plain",)).get_content().replace("\r\n","\n").rstrip("\n"),plain)
        self.assertEqual([a.get_filename() for a in msg.iter_attachments()],["explicit.txt"])
        self.assertEqual(msg.get_body(("html",)).get_content_type(),"text/html")
    def test_legacy_plain_stays_plain_and_safe_text_signature(self):
        _,raw=envelope("sender@example.test","job",prepare({"to":["recipient@example.test"],"subject":"Old","body":"Legacy"}))
        self.assertIsNone(BytesParser(policy=policy.default).parsebytes(raw).get_body(("html",)))
        sig=text_html_block("Name & company\nhttps://example.test/x?a=1&b=2")
        self.assertEqual(validate_outbound_html(sig),sig)
        self.assertIn("Name &amp; company<br><a href=",sig)
    def test_unsafe_or_malformed_html_rejected_before_enqueue(self):
        for html in ('<img src="cid:original">','<img src="https://tracker.test/a">','<a href="javascript:alert(1)">x</a>',
                     '<a href="https://user:password@example.test/">x</a>','<div onclick="alert(1)">x</div>',
                     '<div style="background:url(https://tracker.test)">x</div>','<script>x</script>',
                     '<oops>x</oops>','<div>x','<div>raw <script','<!-- injected -->','<iframe src="https://evil.test"></iframe>',
                     '<div>'+'a'*250_001+'</div>'):
            with self.subTest(html=html[:60]):
                with self.assertRaises(ValueError):prepare({"to":["recipient@example.test"],"subject":"Unsafe","body":"fallback","body_html":html})

