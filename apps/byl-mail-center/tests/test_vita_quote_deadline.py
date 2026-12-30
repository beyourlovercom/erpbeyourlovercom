import tempfile,unittest
from pathlib import Path
from vita_quote_deadline import enabled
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
if __name__=="__main__":unittest.main()
