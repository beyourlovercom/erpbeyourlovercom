from email.message import EmailMessage
import unittest
from protocols import message_preview


class MailDisplayTextTest(unittest.TestCase):
    def project(self, text, subtype="plain"):
        m = EmailMessage()
        m.set_content(text, subtype=subtype)
        raw = m.as_bytes()
        return message_preview(raw)["text"]

    def test_plain_literal_entities_stay_literal(self):
        text = "Document syntax: &nbsp; and &gt; are HTML entities.\n\n\nKeep spacing."
        self.assertEqual(self.project(text), text + "\n")

    def test_legacy_escaped_quote_and_paragraphs(self):
        text = "Hello\r\n&nbsp;\r\n&amp;nbsp;\r\n&gt; First&nbsp;line\r\n&gt;\r\n&gt;\r\n&gt; &gt; Nested\r\n"
        self.assertEqual(self.project(text), "Hello\n\n> First line\n>\n> > Nested")

    def test_html_projection_is_inert_with_paragraphs(self):
        text = "<p>First&nbsp;line</p><div><br><br></div><p>Second</p><script>omit me</script><p>&lt;b&gt;literal&lt;/b&gt;</p>"
        self.assertEqual(self.project(text, "html"), "First line\n\nSecond\n<b>literal</b>")

    def test_projection_bounds_input_before_entity_detection(self):
        prefix = "Literal &nbsp; example. " + "x" * 260000
        displayed = self.project(prefix + "\n&nbsp;\n&nbsp;\n&gt; beyond preview\n")
        self.assertEqual(displayed, prefix[:250000])
