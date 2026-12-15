import json
import os
from pathlib import Path
import shutil
import subprocess
import unittest
from service_api import signature

class TestPhpContract(unittest.TestCase):
    def test_php_python_signature_equivalence(self):
        php=shutil.which("php")
        self.assertIsNotNone(php,"PHP CLI required for ERP bridge contract test")
        key=os.urandom(32)
        path="/v1/mailboxes/m1/outbox"
        actor="employee-1"
        timestamp="1800000000"
        nonce=os.urandom(16).hex()
        body='{"subject":"测试邮件","body":"fixture"}'
        fixture={"key":key.hex(),"path":path,"actor":actor,"timestamp":timestamp,"nonce":nonce,"body":body}
        script=('require "erp_contract.php"; '
                '$f=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR); '
                'echo json_encode(bylMailCenterHeaders(hex2bin($f["key"]),"POST",$f["path"],$f["actor"],$f["timestamp"],$f["nonce"],$f["body"]),JSON_THROW_ON_ERROR);')
        r=subprocess.run([php,"-r",script],input=json.dumps(fixture),text=True,capture_output=True,check=True,timeout=10,
                         cwd=Path(__file__).resolve().parents[1])
        headers=json.loads(r.stdout)
        self.assertEqual(signature(key,"POST",path,actor,timestamp,nonce,body.encode()),headers["X-BYL-Signature"])
        self.assertEqual(actor,headers["X-BYL-Actor"])
