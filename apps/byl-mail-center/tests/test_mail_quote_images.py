import base64,unittest
from hashlib import sha256
from email.message import EmailMessage
from email import policy
from mail_quote_images import resolve_quote,original_quote_assets,render_source_bound_mime
from email.parser import BytesParser
from mail_outbound_html import validate_outbound_html

PNG=base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j0u0AAAAASUVORK5CYII=")
HASH=sha256(PNG).hexdigest()
MARKER="cid:byl-quote-"+HASH+"@inline.local"
def original(*,referenced=True,attachment=False):
    p=EmailMessage(policy=policy.default);p["From"]="fixture@example.test";p["Message-ID"]="<original@example.test>";p.set_content("Original")
    p.add_alternative('<p>Original</p>'+('<img src="cid:fixture@inline.local">' if referenced else ''),subtype="html")
    p.get_body(("html",)).add_related(PNG,maintype="image",subtype="png",cid="<fixture@inline.local>",disposition="attachment" if attachment else "inline")
    return p
class SourceBoundImages(unittest.TestCase):
    def test_exact_source_pixel_and_html(self):
        html='<div>Reply</div><blockquote><table><tr><td><img src="'+MARKER+'"></td></tr></table></blockquote>'
        resolved,parts=resolve_quote(html,original())
        self.assertEqual(resolved,html.replace(MARKER,"cid:byl-"+HASH[:32]+"@inline.local"))
        self.assertEqual(len(parts),1);self.assertEqual(parts[0]["raw"],PNG);self.assertEqual(parts[0]["sha256"],HASH)
        self.assertEqual(parts[0]["mime"],"image/png")
    def test_wrong_source_remote_arbitrary_and_duplicate_denied(self):
        img='<img src="'+MARKER+'">'
        for html,src in [
            ('<blockquote>'+img+'</blockquote>',original(referenced=False)),
            ('<blockquote>'+img+'</blockquote>',original(attachment=True)),
            (img,original()),('<blockquote>'+img+img+'</blockquote>',original()),
            ('<blockquote><img src="https://tracker.example.test/x"></blockquote>',original()),
            ('<blockquote><img src="data:image/png;base64,iVBORw0KGgo="></blockquote>',original()),
            ('<blockquote><img src="cid:byl-quote-'+'a'*64+'@inline.local"></blockquote>',original())]:
            with self.subTest(html=html):
                with self.assertRaises(ValueError):resolve_quote(html,src)
    def test_no_image_unchanged(self):
        html='<div>Reply</div><blockquote><table><tr><td>Original</td></tr></table></blockquote>'
        self.assertEqual(resolve_quote(html,original()),(html,[]))

    def test_mime_worker_reply_and_forward_original_pixel(self):
        html='<div>Reply</div><blockquote><table><tr><td><img src="'+MARKER+'"></td></tr></table></blockquote>'
        intent={"to":["fixture@example.test"],"subject":"Re: Original","body":"Reply","body_html":html}
        for reply in (True,False):
            recipients,raw=render_source_bound_mime("vita@beyourlover.com","a"*32,intent,original(),reply=reply)
            self.assertEqual(recipients,["fixture@example.test"])
            mime=BytesParser(policy=policy.default).parsebytes(raw)
            self.assertEqual(str(mime["In-Reply-To"]) if mime["In-Reply-To"] else None,"<original@example.test>" if reply else None)
            cid="byl-"+HASH[:32]+"@inline.local"
            self.assertIn('<table>',mime.get_body(("html",)).get_content())
            self.assertIn('cid:'+cid,mime.get_body(("html",)).get_content())
            assets=[p for p in mime.walk() if p.get_content_type()=="image/png"]
            self.assertEqual(len(assets),1);self.assertEqual(assets[0].get_payload(decode=True),PNG)
            self.assertEqual(str(assets[0]["Content-ID"]),"<"+cid+">")
            with self.assertRaises(ValueError):validate_outbound_html(html.replace(MARKER,"cid:"+cid),[cid])
        with self.assertRaises(ValueError):
            render_source_bound_mime("vita@beyourlover.com","a"*32,dict(intent,attachments=[]),original())
