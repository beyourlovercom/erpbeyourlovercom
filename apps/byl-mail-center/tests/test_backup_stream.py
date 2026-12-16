import io
import os
from pathlib import Path
import tempfile
import unittest
import zipfile
from cryptography.exceptions import InvalidTag
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from backup_stream import MAGIC, encrypt_archive, verified_archive


class BackupStreamTest(unittest.TestCase):
    def test_legacy_both_directions_and_tamper(self):
        with tempfile.TemporaryDirectory() as d:
            root = Path(d)
            src, out = root/"fixture", root/"archive"
            key, nonce = os.urandom(32), os.urandom(12)
            src.write_bytes(b"test")
            encrypt_archive([("entry", src)], key, out)
            data = out.read_bytes()[len(MAGIC):]
            legacy = AESGCM(key).decrypt(data[:12],data[12:],MAGIC)
            with zipfile.ZipFile(io.BytesIO(legacy)) as z:
                self.assertEqual(b"test",z.read("entry"))
            out.write_bytes(MAGIC+nonce+AESGCM(key).encrypt(nonce,legacy,MAGIC))
            with verified_archive(out,key,root) as z:
                self.assertEqual(b"test", z.read("entry"))
            out.write_bytes(out.read_bytes()[:-1]+bytes([out.read_bytes()[-1]^1]))
            with self.assertRaises(InvalidTag), verified_archive(out,key,root):
                self.fail("unauthenticated archive exposed")

    def test_above_pilot_capacity(self):
        with tempfile.TemporaryDirectory() as d:
            root = Path(d)
            src, out = root/"fixture", root/"archive"
            with src.open("wb") as stream:
                stream.truncate(34*1024**2)
            key = os.urandom(32)
            encrypt_archive([("mail-center.sqlite3",src)],key,out)
            with verified_archive(out,key,root) as z:
                self.assertIsNone(z.testzip())
                self.assertEqual(src.stat().st_size,z.infolist()[0].file_size)
