import ast
import json
import hashlib
import hmac
import ssl
import socket
import time
import threading
import tempfile
import re
import sqlite3
import secrets
from pathlib import Path
from contextlib import contextmanager, nullcontext, closing
from http.server import HTTPServer, BaseHTTPRequestHandler
from datetime import datetime, timedelta, timezone
from cryptography import x509
from cryptography.hazmat.primitives import hashes,serialization
from cryptography.hazmat.primitives.asymmetric import rsa
from cryptography.x509.oid import NameOID
from support_transport import BoundedSupportTls, ArchiveBusy, guarded_archive_lease
# Supply source-only directories. Never import the installed daemon or use
# its settings, data, keys, or task. All execution is synthetic loopback.
import argparse
parser=argparse.ArgumentParser()
parser.add_argument("--original-source",type=Path,required=True)
parser.add_argument("--stage",type=Path,required=True)
args=parser.parse_args()
ROOT=args.original_source.resolve(strict=True)
STAGE=args.stage.resolve(strict=True)
assert "stage" in STAGE.name.lower() or "staging" in str(STAGE.parent).lower()
assert ROOT != STAGE and ROOT not in STAGE.parents
assert (STAGE/"source-stage").is_dir()
def extract(path,name):
    tree=ast.parse(path.read_text(encoding='utf-8-sig'))
    found=[n for n in tree.body if isinstance(n,(ast.ClassDef,ast.FunctionDef)) and n.name==name];assert len(found)==1
    return compile(ast.Module(body=found,type_ignores=[]),str(path),'exec')
actor='erp-777'; admin='erp-778'; mailbox='a'*32; prefix='/v1/mailboxes/'+mailbox+'/'
ns=dict(globals())
ns.update({'ACTOR':actor,'MAILBOX':mailbox,'ADDRESS':'synthetic@example.invalid','PREFIX':prefix,'ROUTE':re.compile(re.escape(prefix)+r'folders/(?:inbox|sent)'), 'BIND':'127.0.0.1','PORT':0,'PEER':'127.0.0.1','MAX_REQUEST':8*1024*1024,'WINDOW':60,'NONCE':re.compile(r'[0-9a-f]{32,64}'),'HEX':re.compile(r'[0-9a-f]{64}'),'canonical':lambda o:json.dumps(o,separators=(',',':')).encode(),'Lock':threading.Lock})
for file,name in [('service_api.py','signature'),('service_api.py','Service'),('service_api.py','make_server'),('support_sync_task_bridge.py','dispatch_support_sync'),('support_archive_acl.py','shared_guarded_lease')]:
    exec(extract(ROOT/file,name),ns)
for file,name in [('support_read_sidecar.py','SupportReadService'),('support_scm.py','SupportTls')]:
    exec(extract(STAGE/'source-stage'/file,name),ns)
key=rsa.generate_private_key(public_exponent=65537,key_size=2048)
name=x509.Name([x509.NameAttribute(NameOID.COMMON_NAME,'localhost.synthetic')])
cert=(x509.CertificateBuilder().subject_name(name).issuer_name(name).public_key(key.public_key()).serial_number(x509.random_serial_number()).not_valid_before(datetime.now(timezone.utc)-timedelta(minutes=1)).not_valid_after(datetime.now(timezone.utc)+timedelta(hours=1)).sign(key,hashes.SHA256()))
checks={}
def ck(name,condition):
    checks[name]=bool(condition)
    assert condition,name
with tempfile.TemporaryDirectory(dir=STAGE) as td:
    p=Path(td);(p/'key.pem').write_bytes(key.private_bytes(serialization.Encoding.PEM,serialization.PrivateFormat.TraditionalOpenSSL,serialization.NoEncryption()));(p/'cert.pem').write_bytes(cert.public_bytes(serialization.Encoding.PEM))
    archive=p/'archive.lock';archive.write_bytes(b'0')
    nonce=p/'nonce.sqlite'
    with closing(sqlite3.connect(nonce)) as db,db:db.execute('create table seen (nonce text primary key, expires integer)')
    tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);tls.minimum_version=ssl.TLSVersion.TLSv1_2;tls.load_cert_chain(p/'cert.pem',p/'key.pem')
    client=ssl._create_unverified_context()
    entered=threading.Event();release=threading.Event();slow=threading.Event()
    class Store:
        admin_grant=(admin,mailbox)
        def consume_nonce(self,n,now,expires):
            with closing(sqlite3.connect(nonce,timeout=3)) as db,db:
                try:db.execute('insert into seen values (?,?)',(n,expires))
                except sqlite3.IntegrityError:raise PermissionError('replay') from None
        def settings(self,actor,admin=False):
            if slow.is_set():
                entered.set();release.wait(4)
            return {'synthetic':True}
    class Task:
        calls=0
        def available(self):return True
        def status(self):return {'state':'queued' if self.calls else 'idle'}
        def start(self):
            if not self.calls:time.sleep(.15);self.calls+=1
            return self.status()
    task=Task()
    class Candidate(ns['SupportReadService']):
        def check_scope(self,store,initial=False):
            self.guard()
            return 'synthetic-only'
    guard_denied=threading.Event()
    def guard(_=None):
        if guard_denied.is_set():raise PermissionError('synthetic ACL denial')
    api=Candidate(Store(),b'K'*32,guard,owner=lambda:guarded_archive_lease(archive,guard),admin_actor=admin,sync_task=task)
    srv=ns['make_server'](api,factory=lambda handler,_port:ns['SupportTls'](handler,tls));port=srv.server_address[1]
    stop=threading.Event()
    def loop():
        while not stop.is_set():srv.handle_request()
    server=threading.Thread(target=loop);server.start()
    def req(path='/v1/settings',act=actor,n=None,good=True,method='GET',body=b'',source=None):
        n=n or secrets.token_hex(16);ts=str(int(time.time()));sig=ns['signature'](b'K'*32,method,path,act,ts,n,body) if good else '0'*64
        started=time.perf_counter()
        with socket.create_connection(('127.0.0.1',port),timeout=2,source_address=source) as raw:
            with client.wrap_socket(raw,server_hostname='localhost.synthetic') as s:
                handshake=(time.perf_counter()-started)*1000;s.settimeout(8)
                hdr=f'{method} {path} HTTP/1.0\r\nHost: localhost\r\nX-BYL-Actor: {act}\r\nX-BYL-Timestamp: {ts}\r\nX-BYL-Nonce: {n}\r\nX-BYL-Signature: {sig}\r\nContent-Length: {len(body)}\r\n\r\n'
                s.sendall(hdr.encode()+body);data=b''
                while True:
                    buf=s.recv(4096)
                    if not buf:break
                    data+=buf
        head,body=data.split(b'\r\n\r\n',1)
        return int(head.split()[1]),json.loads(body),round(handshake,1)
    try:
        ck('authorized_actor',req()[0]==200)
        ck('authorized_pinned_admin',req(act=admin)[0]==200)
        ck('unknown_actor',req(act='erp-999')[0]==401)
        ck('wrong_signature',req(good=False)[0]==401)
        # Active canonical read owns the exact same OS-byte lease; second TLS does not queue behind it.
        slow.set();first=[]
        t=threading.Thread(target=lambda:first.append(req()));t.start();assert entered.wait(2)
        nonce2=secrets.token_hex(16);b=req(n=nonce2)
        ck('busy_precise',b[0]==503 and b[1]=={'error':'archive_busy'})
        ck('concurrent_handshake_under_2s',b[2]<1500)
        ck('busy_bad_signature_denied',req(good=False)[0]==401)
        ck('busy_replay_denied',req(n=nonce2)[0]==401)
        release.set();t.join(5);slow.clear()
        ck('first_read_completed',first[0][0]==200)
        ck('next_read_recovers',req()[0]==200)
        # Real legacy maintenance lease is identical; no new read bypass.
        with ns['shared_guarded_lease'](archive,guard):
            ck('old_maintenance_excludes_read',req()[1]=={'error':'archive_busy'})
        # Different process holds the original CRT byte lock.
        import subprocess,sys
        held=subprocess.Popen([sys.executable,'-c','import msvcrt,sys; f=open(sys.argv[1],"r+b"); msvcrt.locking(f.fileno(),msvcrt.LK_NBLCK,1); print("held",flush=True); sys.stdin.readline(); f.seek(0);msvcrt.locking(f.fileno(),msvcrt.LK_UNLCK,1)',str(archive)],stdin=subprocess.PIPE,stdout=subprocess.PIPE,text=True)
        try:
            assert held.stdout.readline().strip()=='held'
            ck('cross_process_writer_excludes_read',req()[1]=={'error':'archive_busy'})
        finally:
            held.communicate(input='exit\\n',timeout=5)
        ck('cross_process_releases',req()[0]==200)
        guard_denied.set();ck('guard_denial_not_busy',req()[1]=={'error':'service_unavailable'});guard_denied.clear()
        try:req(source=('127.0.0.2',0));badpeer=False
        except OSError:badpeer=True
        ck('wrong_peer_denied',badpeer)
        # Slow raw sockets use at most four slots, absence of TLS cannot stall accepts.
        raw=[socket.create_connection(('127.0.0.1',port),timeout=2)]
        time.sleep(.08)
        ck('slow_tls_other_peer_progress',req()[0]==200)
        raw += [socket.create_connection(('127.0.0.1',port),timeout=2) for _ in range(3)]
        time.sleep(.15)
        try:req();sat=False
        except (OSError,ValueError):sat=True
        ck('saturation_closed_no_unsigned_busy',sat)
        with srv._lock:ck('bounded_slots',len(srv._workers)<=4)
        for r in raw:r.close()
        time.sleep(.2);ck('slot_recovery',req()[0]==200)
        # Same process sync dispatch serialized, original Task Scheduler contract retained.
        route=prefix+'sync/inbox';rs=[]
        sends=[threading.Thread(target=lambda:rs.append(req(route,method='POST',body=b'{}'))) for _ in range(2)]
        for x in sends:x.start()
        for x in sends:x.join(5)
        ck('one_sync_dispatch',task.calls==1 and len(rs)==2 and all(x[0]==202 for x in rs))
        ck('admin_sync_denied',req(route,act=admin,method='POST',body=b'{}')[0]==403)
        pending=socket.create_connection(('127.0.0.1',port),timeout=2);time.sleep(.05)
        stop.set();server.join(1);start=time.perf_counter();srv.server_close();pending.close()
        ck('stop_drains_slow_tls',time.perf_counter()-start<2 and not server.is_alive() and not srv._workers)
        print(json.dumps({'checks':checks,'count':len(checks),'busy_handshake_ms':b[2],'live_touched':False}))
    finally:
        stop.set();server.join(2);srv.server_close()
