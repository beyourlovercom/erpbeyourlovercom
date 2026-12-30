import tempfile,unittest,json
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor
from vita_sent_fixture_scope import FixtureScope, TRACE, SUBJECT, RECIPIENT
SOURCE="a"*32
class FixtureScopeTest(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory();self.addCleanup(self.temp.cleanup)
        self.p=Path(self.temp.name);self.now=1000
        self.s=FixtureScope(self.p,lambda *a:None,lambda:self.now)
        self.s.path.write_text(json.dumps({"v":1,"issued":999,"expires":1020,"source":SOURCE}))
        self.msg={"to":[RECIPIENT],"subject":SUBJECT,"body":TRACE+"\n\noriginal","_quote_source":SOURCE}
    def binds(self,j="b"*32,idem="c"*64,created=1000,parent=None,msg=None):
        return self.s.match_and_bind(j,idem,created,parent,self.msg if msg is None else msg)
    def test_exact_one_binding_and_restart(self):
        with ThreadPoolExecutor(2) as e:
            results=list(e.map(lambda j:self.binds(j,j[0]*64),["b"*32,"d"*32]))
        self.assertEqual(sum(results),1)
        j=self.s.selected();self.assertIn(j,["b"*32,"d"*32])
        re=FixtureScope(self.p,lambda *a:None,lambda:self.now)
        self.assertEqual(re.selected(),j)
        self.assertFalse(self.binds("f"*32,"f"*64))
        self.now=1020;self.assertIsNone(self.s.selected())
        with self.assertRaises(PermissionError):self.s.require(j)
    def test_old_m02_unrelated_and_wrong_source_never_bind(self):
        self.assertFalse(self.binds(created=998))
        self.assertFalse(self.binds(parent=SOURCE))
        for k,v in [("body",TRACE.replace("M05","M02")),("subject","Re: "+SUBJECT),("to",["someone@example.test"]),("_quote_source","c"*32),("body","unrelated"),("cc",["other@example.test"])]:
            copy=dict(self.msg);copy[k]=v;self.assertFalse(self.binds(msg=copy))
        self.assertFalse(self.s.bound.exists())
        self.assertTrue(self.binds())
    def test_malformed_and_expired_lease_fails_closed(self):
        for lease in [{"v":True,"issued":999,"expires":1020,"source":SOURCE},{"v":1,"issued":1,"expires":3000,"source":SOURCE},{"v":1,"issued":999,"expires":1000,"source":SOURCE},{"v":1,"issued":1001,"expires":1020,"source":SOURCE}]:
            self.s.path.write_text(json.dumps(lease));self.assertFalse(self.binds())
        self.s.path.unlink();self.assertFalse(self.binds());self.assertFalse(self.s.bound.exists())
    def test_partial_binding_never_overwritten(self):
        self.s.bound.write_text("{")
        self.assertFalse(self.binds());self.assertIsNone(self.s.selected());self.assertEqual(self.s.bound.read_text(),"{")
