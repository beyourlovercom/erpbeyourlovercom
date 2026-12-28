from email import policy
from email.message import EmailMessage
from email.parser import BytesParser
import unittest
import json
import base64
from pathlib import Path
import shutil
import subprocess
from protocols import prepare,envelope
from mail_outbound_html import validate_outbound_html,text_html_block,SIGNATURE_ICON_BASE,SIGNATURE_ICON_URLS
from mail_html import safe_message_html, signature_icon_cid, signature_icon_data, safe_remote_image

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
    def test_inline_raster_related_mime_and_attachment_validation(self):
        cid="byl-"+"a"*32+"@inline.local"
        png=base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+iV1sAAAAASUVORK5CYII=")
        item={"name":"pixel.png","data":base64.b64encode(png).decode(),"cid":cid,"mime":"image/png"}
        html='<div><b>Reply</b><span style="color:#ff0000">red</span><img src="cid:'+cid+'" alt="pixel.png" style="max-width:100%;height:auto"></div>'
        data={"to":["recipient@example.test"],"subject":"Fixture","body":"Reply red [图片：pixel.png]","body_html":html,
              "attachments":[item,{"name":"file.txt","data":"YQ=="}]}
        _,raw=envelope("sender@example.test","job",prepare(data))
        msg=BytesParser(policy=policy.default).parsebytes(raw)
        self.assertEqual("multipart/mixed", msg.get_content_type())
        self.assertEqual("multipart/alternative",msg.get_payload()[0].get_content_type())
        self.assertEqual("multipart/related",msg.get_payload()[0].get_payload()[1].get_content_type())
        self.assertEqual(html,msg.get_body(("html",)).get_content().rstrip("\r\n"))
        self.assertIn("[图片：pixel.png]",msg.get_body(("plain",)).get_content())
        inline=next(p for p in msg.walk() if p.get("Content-ID"))
        self.assertEqual("<"+cid+">",inline["Content-ID"])
        self.assertEqual("inline",inline.get_content_disposition())
        self.assertEqual(png,inline.get_payload(decode=True))
        self.assertEqual(["file.txt"],[p.get_filename() for p in msg.iter_attachments()])
        self.assertIn("data:image/png;base64,",safe_message_html(msg))
        for bad in [
            {**data,"attachments":[]},
            {**data,"attachments":[item,item]},
            {**data,"attachments":[{**item,"mime":"image/svg+xml"}]},
            {**data,"attachments":[{**item,"data":"YQ=="}]},
            {**data,"attachments":[{**item,"cid":"elsewhere"}]},
            {**data,"body_html":"<div>no image</div>"},
            {**data,"body_html":html+html},
            {**data,"body_html":"<blockquote>"+html+"</blockquote>"},
            {**data,"body_html":'<div data-byl-signature="v1">'+html+'</div>'},
            {**data,"attachments":[item]*9},
            {**data,"attachments":[item,{"name":"big","data":base64.b64encode(b"x"*(5*1024*1024)).decode()}]},
        ]:
            with self.subTest(keys=list(bad)):
                with self.assertRaises(ValueError):prepare(bad)

    def test_legacy_plain_stays_plain_and_safe_text_signature(self):
        _,raw=envelope("sender@example.test","job",prepare({"to":["recipient@example.test"],"subject":"Old","body":"Legacy"}))
        self.assertIsNone(BytesParser(policy=policy.default).parsebytes(raw).get_body(("html",)))
        sig=text_html_block("Name & company\nhttps://example.test/x?a=1&b=2")
        self.assertEqual(validate_outbound_html(sig),sig)
        self.assertIn("Name &amp; company<br><a href=",sig)
    def test_fixed_brand_signature_icons_and_layout_preserve_exact_mime(self):
        icons=''.join('<img src="'+SIGNATURE_ICON_BASE+f'email-icon{i:02d}.png" alt="Icon" width="18" style="width:18px;margin-right:5px">' for i in range(1,8))
        html='<div>Reply</div><hr><div data-byl-signature="v1"><div style="display:flex;align-items:center;justify-content:space-between;gap:5px">'+icons+'Andy</div></div><blockquote>Original quote</blockquote>'
        self.assertEqual(len(SIGNATURE_ICON_URLS),7)
        self.assertEqual(validate_outbound_html(html),html)
        _,raw=envelope("sender@example.test","job",prepare({"to":["recipient@example.test"],"subject":"Fixture","body":"Reply\nAndy","body_html":html}))
        msg=BytesParser(policy=policy.default).parsebytes(raw)
        transport=msg.get_body(("html",)).get_content().rstrip("\r\n")
        self.assertNotIn(SIGNATURE_ICON_BASE,transport)
        related=[p for p in msg.walk() if p.get_content_type()=="image/png"]
        self.assertEqual(len(related),7)
        for part in related:
            cid=str(part["Content-ID"]).strip("<>")
            name=cid.removeprefix("byl-signature-").removesuffix("@signature.local")
            self.assertIn("cid:"+signature_icon_cid(name),transport)
            self.assertEqual(part.get_payload(decode=True),base64.b64decode(signature_icon_data(name).split(",",1)[1]))
        # Incoming / quote readers never fetch these URLs; display cached/attached exact pixels.
        projected=safe_message_html(msg)
        self.assertNotIn(SIGNATURE_ICON_BASE,projected)
        self.assertNotIn("display:flex",projected)
        self.assertEqual(projected.count("data-byl-signature-icon="),7)


    def test_cached_company_signature_and_explicit_remote_metadata(self):
        msg=EmailMessage()
        msg.set_content("plain")
        msg.add_alternative('<p>Original <b>formatted</b></p><img src="http://www.beyourlover.com/wp-content/uploads/2025/08/email-icon01.png"><img alt="External" src="https://cdn.example.com/picture.png?x=1"><img src="https://127.0.0.1/private"><img src="https://host.local/secret"><img src="https://user:pass@cdn.example.com/x">',subtype="html")
        html=safe_message_html(msg)
        self.assertIn('data-byl-signature-icon="email-icon01.png"',html)
        self.assertIn('data-byl-remote-image="https://cdn.example.com/picture.png?x=1"',html)
        self.assertNotIn('src="https:',html)
        for bad in ("127.0.0.1","host.local","user:pass"):
            self.assertNotIn(bad,html)
        self.assertIsNone(safe_remote_image("https://cdn.example.com:444/x"))
        quote='<blockquote>Original<img src="cid:'+signature_icon_cid("email-icon01.png")+'"></blockquote>'
        self.assertEqual(validate_outbound_html(quote),quote)
        _,raw=envelope("sender@example.test","job",prepare({"to":["recipient@example.test"],"subject":"Fixture","body":"Original","body_html":quote}))
        parsed=BytesParser(policy=policy.default).parsebytes(raw)
        self.assertEqual(len([p for p in parsed.walk() if p.get_content_type()=="image/png"]),1)
        self.assertIn('data-byl-signature-icon="email-icon01.png"',safe_message_html(parsed))

    def test_images_and_extra_layout_restricted_to_single_top_level_signature(self):
        valid=SIGNATURE_ICON_BASE+"email-icon07.png"
        wrap=lambda item:'<div data-byl-signature="v1">'+item+'</div>'
        image=lambda src:'<img src="'+src+'">'
        blocked=[image(valid), '<blockquote>'+wrap(image(valid))+'</blockquote>',
            wrap(image(valid))+wrap(image(valid)), wrap(image(valid))+'<blockquote>'+image(valid)+'</blockquote>',
            wrap(image(valid+"?uid=123")), wrap(image(valid+"#fragment")),
            wrap(image(valid.replace("https:","http:"))),
            wrap(image(SIGNATURE_ICON_BASE+"email-icon08.png")),
            wrap(image("https://www.beyourlover.com/other.png")), wrap(image("https://tracker.test/x.png")),
            wrap(image("data:image/png;base64,abcd")),wrap(image("cid:original")),
            wrap('<img src="'+valid+'" srcset="https://tracker.test/x">'),wrap('<img src="'+valid+'" onerror="foo()">'),
            wrap('<img alt="missing source">'),wrap('<img src="'+valid+'" style="background:url(https://tracker.test)">'),
            wrap('<div style="position:fixed">x</div>'),wrap('<div style="display:none">x</div>'),
            '<div style="display:flex">ordinary body</div>']
        for html in blocked:
            with self.subTest(html=html):
                with self.assertRaises(ValueError):
                    validate_outbound_html(html)

    @unittest.skipUnless(shutil.which("php") and (Path(__file__).resolve().parents[3]/"app/Modules/Identity/Application/MailSignatureMarkup.php").is_file(),"PHP and repository canonicalizer are needed for actual cross-runtime signature test")
    def test_actual_php_canonical_signature_accepts_exact_python_transport(self):
        target=Path(__file__).resolve().parents[3]/"app/Modules/Identity/Application/MailSignatureMarkup.php"
        raw='<div style="display:flex;align-items:center;justify-content:space-between;gap:5px;position:fixed"><img src="http://www.beyourlover.com/wp-content/uploads/2025/08/email-icon07.png" width="18" alt="Website" style="margin-right:5px" onerror="bad()">Andy<img src="https://tracker.test/x.png"></div>'
        code="require $argv[1]; $m=new App\\Modules\\Identity\\Application\\MailSignatureMarkup(); echo json_encode($m->canonical(stream_get_contents(STDIN),'') , JSON_THROW_ON_ERROR);"
        canonical=json.loads(subprocess.run(["php","-r",code,str(target)],input=raw,text=True,capture_output=True,check=True).stdout)
        self.assertEqual(canonical["text"],"Andy")
        self.assertIn('style="display:flex;align-items:center;justify-content:space-between;gap:5px"',canonical["html"])
        self.assertIn(SIGNATURE_ICON_BASE+"email-icon07.png",canonical["html"])
        for bad in ["tracker.test","onerror","position:fixed","http://"]:
            self.assertNotIn(bad,canonical["html"])
        final='<div>Fixture</div><hr><div data-byl-signature="v1">'+canonical["html"]+'</div>'
        self.assertEqual(validate_outbound_html(final),final)

    def test_unsafe_or_malformed_html_rejected_before_enqueue(self):
        for html in ('<img src="cid:original">','<img src="https://tracker.test/a">','<a href="javascript:alert(1)">x</a>',
                     '<a href="https://user:password@example.test/">x</a>','<div onclick="alert(1)">x</div>',
                     '<div style="background:url(https://tracker.test)">x</div>','<script>x</script>',
                     '<oops>x</oops>','<div>x','<div>raw <script','<!-- injected -->','<iframe src="https://evil.test"></iframe>',
                     '<div>'+'a'*250_001+'</div>'):
            with self.subTest(html=html[:60]):
                with self.assertRaises(ValueError):prepare({"to":["recipient@example.test"],"subject":"Unsafe","body":"fallback","body_html":html})
