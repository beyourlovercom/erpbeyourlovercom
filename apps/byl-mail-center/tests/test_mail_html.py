import unittest
from email.message import EmailMessage
from protocols import message_detail, message_preview

class SafeMailHtml(unittest.TestCase):
    def test_woo_layout_and_plain_quote(self):
        msg = EmailMessage()
        msg.set_content("Quote remains plain")
        msg.add_alternative("""<html><head><style>p{color:red}</style></head><body style="background-color:#f2f2f2"><table style="border-collapse:collapse;width:100%"><tr><td bgcolor="#9b3245" style="color:#fff;font-size:24px">New Order</td></tr><tr><td>Product</td></tr></table></body></html>""", subtype="html")
        raw=msg.as_bytes()
        result=message_detail(raw)
        self.assertEqual(result["text"].strip(), "Quote remains plain")
        self.assertIn("<table",result["body_html"])
        self.assertIn("background-color:#f2f2f2",result["body_html"])
        self.assertIn("color:#fff",result["body_html"])
        self.assertIn('bgcolor="#9b3245"',result["body_html"])
        self.assertNotIn("body_html",message_preview(raw))
    def test_untrusted_content_removed_and_inline_only(self):
        msg=EmailMessage()
        msg.set_content("Plain")
        msg.add_alternative("""<div onclick="steal()" style="color:red;background:url(https://evil.invalid);width:50%"><script>evil()</script><form action="https://evil.invalid"><input></form><iframe src="https://evil.invalid"></iframe><a href="https://evil.invalid">Readable link</a><img src="https://evil.invalid/track" alt="Remote image"><img srcset="https://evil.invalid" src="cid:logo@example.test"><img src="cid:private@example.test"><svg><script>evil()</script></svg></div>""",subtype="html")
        html=msg.get_body(("html",))
        html.add_related(b"\x89PNG\r\n\x1a\nfixture",maintype="image",subtype="png",cid="<logo@example.test>")
        msg.add_attachment(b"\x89PNG\r\n\x1a\nprivate",maintype="image",subtype="png",cid="<private@example.test>",filename="private.png")
        safe=message_detail(msg.as_bytes())["body_html"]
        for bad in ("onclick","evil","<script","<iframe","<form","srcset","background:url","private.png"):
            self.assertNotIn(bad,safe)
        for visible in ("Readable link","color:red","width:50%","Remote image","data:image/png;base64"):
            self.assertIn(visible,safe)
        self.assertEqual(safe.count("data:image/png"),1)
        restricted=message_detail(msg.as_bytes(),allow_inline_images=False)["body_html"]
        self.assertNotIn("data:image",restricted)
        self.assertIn("Readable link",restricted)
        self.assertIn("Remote image",restricted)
    def test_plain_or_oversize_html_falls_back(self):
        msg=EmailMessage();msg.set_content("Plain")
        self.assertNotIn("body_html",message_detail(msg.as_bytes()))
        msg.add_alternative("a"*500001,subtype="html")
        self.assertEqual(message_detail(msg.as_bytes())["text"].strip(),"Plain")
        self.assertNotIn("body_html",message_detail(msg.as_bytes()))
