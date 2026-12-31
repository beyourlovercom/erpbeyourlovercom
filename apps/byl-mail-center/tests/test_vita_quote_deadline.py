import tempfile,unittest
from pathlib import Path
from vita_quote_deadline import enabled,PRODUCTION_MARKER
class Lease(unittest.TestCase):
    def test_strict_utc_and_acl(self):
        with tempfile.TemporaryDirectory() as tmp:
            path=Path(tmp)/"flag";now=[1900000000];permitted=[True]
            def guard(p,k):
                if not permitted[0] or not p.is_file() or k!="readonly":raise PermissionError()
            gate=lambda:enabled(path,guard,lambda:now[0])
            self.assertFalse(gate())
            for raw in (b"",b"1900001801\n",b"1900000000\n",b"1900000001\r\n",b"1900000001\nextra",b"x"*100):
                path.write_bytes(raw);self.assertFalse(gate())
            path.write_bytes(b"1900001800\n");self.assertTrue(gate())
            permitted[0]=False;self.assertFalse(gate());permitted[0]=True
            now[0]=1900001800;self.assertFalse(gate())
            path.unlink();self.assertFalse(gate())
    def test_explicit_production_mode_is_guarded_exclusive_and_revocable(self):
        with tempfile.TemporaryDirectory() as tmp:
            path=Path(tmp)/"source-quote-on"
            production=path.with_name("source-quote-production-on")
            allowed=[True]
            def guard(p,k):
                if not allowed[0] or not p.is_file() or p.is_symlink() or k!="readonly":raise PermissionError()
            gate=lambda:enabled(path,guard,lambda:1900000000)
            self.assertFalse(gate())
            for raw in (b"",b"true",PRODUCTION_MARKER+b"extra",b"BYL-GENERIC-SOURCE-QUOTE-V1\n"):
                production.write_bytes(raw);self.assertFalse(gate())
            production.write_bytes(PRODUCTION_MARKER);self.assertTrue(gate())
            path.write_bytes(b"1900000010\n");self.assertFalse(gate())
            path.unlink();self.assertTrue(gate())
            allowed[0]=False;self.assertFalse(gate());allowed[0]=True
            production.unlink();self.assertFalse(gate())
            path.write_bytes(b"1900000010\n");self.assertTrue(gate())
if __name__=="__main__":unittest.main()
