import json
import unittest
from mail_outbound_receipt import summary,summary_bytes,read_summary,legacy_summary,accepted_detail,accepted_attachment,LEGACY_BODY_LIMIT
from protocols import prepare

class OutboundMetadataTests(unittest.TestCase):
    def test_small_projection_and_integrity_shape(self):
        canonical=json.loads(prepare({'to':['fixture@example.test'],'subject':'Synthetic','body':'private text','attachments':[{'name':'file.txt','data':'YQ=='}]}))
        out=summary_bytes(canonical)
        self.assertLess(len(out),256)
        self.assertNotIn(b'private text',out)
        self.assertNotIn(b'file.txt',out)
        self.assertEqual(1,read_summary(out)['attachment_count'])
        for invalid in (b'{}',b'{"subject":"x","to":["fixture@example.test"],"format":"html","attachment_count":true}',b'x'*9000):
            with self.assertRaises(ValueError):read_summary(invalid)
        legacy={**canonical,"attachments":[]}
        self.assertEqual(summary(legacy),legacy_summary(json.dumps(legacy).encode(),lambda x:x))
        with self.assertRaises(ValueError):legacy_summary(json.dumps(canonical).encode(),lambda x:x)
        with self.assertRaises(ValueError):legacy_summary(b'x'*(LEGACY_BODY_LIMIT+1),lambda x: (_ for _ in ()).throw(AssertionError('must not decrypt')))
    def test_accepted_preview_uses_only_linked_cid(self):
        cid='byl-'+'a'*32+'@inline.local'
        png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+iV1sAAAAASUVORK5CYII='
        data=json.loads(prepare({'to':['fixture@example.test'],'subject':'Synthetic','body':'image','body_html':'<div><img src="cid:'+cid+'"></div>','attachments':[{'name':'pixel.png','data':png,'cid':cid,'mime':'image/png'}]}))
        detail=accepted_detail(data,'sender@example.test','job')
        self.assertIn('cid:'+cid,detail['body_html'])
        self.assertIn('data:image/png;base64,',detail['inline_preview'])
        self.assertNotIn('attachments',detail)
        self.assertEqual(png,accepted_attachment(data,1)['data'])
        self.assertFalse(detail['inline_preview_limited'])
        with self.assertRaises(KeyError):accepted_attachment(data,2)
        large=__import__('base64').b64encode(b'\x89PNG\r\n\x1a\n'+b'x'*(600*1024)).decode()
        big={**data,'attachments':[dict(data['attachments'][0],data=large)]}
        limited=accepted_detail(json.loads(prepare(big)),'sender@example.test','job')
        self.assertTrue(limited['inline_preview_limited'])
        self.assertEqual(large,accepted_attachment(big,1)['data'])
