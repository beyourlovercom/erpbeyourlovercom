"""Synthetic-only acceptance for the staged private alias overlay.
Run with PYTHONPATH pointing to staged provider+original audited dependencies.
"""
import http.client
import json
import os
import secrets
import tempfile
import threading
import time
import unittest
from email.message import EmailMessage
from pathlib import Path
from mail_store import Store
from service_api import make_server,signature
from workspace_runtime import WorkspaceRuntime

class FakeSMTP:
    count=0
    def __init__(self,*a,**k):pass
    def ehlo_or_helo_if_needed(self):pass
    def login(self,*a):pass
    def mail(self,*a):return 250,b'ok'
    def rcpt(self,*a):return 250,b'ok'
    def data(self,*a):
        type(self).count+=1
        return 250,b'ok'
    def close(self):pass

class GretaOperations(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.store=Store(Path(self.temp.name)/'store',os.urandom(32))
        self.owner='erp-123';self.actor='erp-456';self.mb='a'*32
        self.store.grant('fixture-admin',self.mb,self.owner,True,True,True)
        self.store.configure(self.owner,self.mb,'andy@beyourlover.com','fixture-only','personal',True,admin=True)
        self.store.observe_epoch(self.mb,'INBOX',1,'2026-11-15')
        self.key=os.urandom(32)
        self.runtime=WorkspaceRuntime(self.store,self.key,
             {'actor':self.owner,'mailbox':self.mb,'approved_address':'andy@beyourlover.com',
              'greta_actor':self.actor,'greta_compose_enabled':True,'greta_send_mode':'standard',
              'greta_andy_read_enabled':True},lambda:None,live=False,smtp=FakeSMTP)
        self.compose=self.runtime.greta_send
        self.assertTrue(hasattr(self.compose,'operation_receipt'),'staged provider must be first on PYTHONPATH')
        self.compose.install()
        self.server=make_server(self.runtime)
        self.thread=threading.Thread(target=self.server.serve_forever,daemon=True)
        self.thread.start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.thread.join,2)
        self.addCleanup(self.server.shutdown)
        self.prefix='/v1/alias/greta/'
        FakeSMTP.count=0

    def call(self,suffix,actor=None,method='GET',data=None,nonce=None,good=True):
        path=self.prefix+suffix;actor=actor or self.actor
        body=json.dumps(data).encode() if data is not None else b''
        ts=str(int(time.time()));nonce=nonce or secrets.token_hex(16)
        digest=signature(self.key,method,path,actor,ts,nonce,body)
        headers={'X-BYL-Actor':actor,'X-BYL-Timestamp':ts,'X-BYL-Nonce':nonce,
                 'X-BYL-Signature':digest if good else '0'*64}
        c=http.client.HTTPConnection('127.0.0.1',self.server.server_address[1],timeout=5)
        try:
            c.request(method,path,body=body,headers=headers)
            r=c.getresponse();return r.status,json.loads(r.read())
        finally:c.close()

    def payload(self,op,body='Fixture body'):
        return {'idempotency_key':op,'to':['customer@example.invalid'],'subject':'Test','body':body}

    def enqueue(self,op,body='Fixture body'):
        return self.call('send',method='POST',data=self.payload(op,body))

    def count(self):
        with self.store.tx() as db:
            return db.execute('SELECT COUNT(*) FROM workspace_greta_outbox').fetchone()[0]

    def original(self,uid,shared,reply_to='authorized@example.invalid'):
        m=EmailMessage();m['Message-ID']='<fixture-%s@example.invalid>'%uid
        m['From']='sender@example.invalid';m['Reply-To']=reply_to;m['Subject']='Fixture question';m.set_content('Synthetic')
        self.store.ingest_uid(self.mb,'INBOX',1,uid,m.as_bytes(),advance=True)
        with self.store.tx() as c:
            mid=c.execute('SELECT message_id FROM inbox_uid WHERE mailbox_id=? AND uid=?',(self.mb,uid)).fetchone()[0]
        if shared:self.runtime.greta.set_manual_share(self.owner,mid,True,False)
        return mid

    def test_signed_cross_key_dedup_exact_receipt_legacy(self):
        a,b,c='a'*64,'b'*64,'c'*32
        status,first=self.enqueue(a);self.assertEqual(status,202)
        job=first['id']
        self.assertEqual(self.enqueue(b),(202,first))
        self.assertEqual(self.enqueue(c),(202,first))
        self.assertEqual(self.count(),1)
        self.assertEqual(self.enqueue(b,'Changed')[0],404)
        self.assertEqual(self.call('operations/'+a),(200,{'id':job,'state':'queued','accepted_at':None}))
        self.assertEqual(self.call('operations/'+b),(200,{'id':job,'state':'queued','accepted_at':None}))
        self.assertEqual(self.call('status/'+job),(200,first))
        self.assertEqual(self.call('operations/'+c)[0],404)
        self.assertEqual(self.compose.send_one(factory=FakeSMTP),'accepted')
        self.assertEqual(FakeSMTP.count,1)
        receipt=self.call('operations/'+b)[1];self.assertEqual(receipt['state'],'accepted')
        self.assertIs(type(receipt['accepted_at']),int)
        self.assertEqual(self.call('sent/'+job)[1]['accepted_at'],receipt['accepted_at'])
        listing=self.call('operations')[1]
        self.assertEqual(listing,{'operation_receipt':True,'version':1,'items':[receipt]})
        self.assertEqual(self.call('operations/'+'d'*64)[0],404)
        self.assertEqual(self.enqueue(b)[1]['id'],job);self.assertIsNone(self.compose.send_one(factory=FakeSMTP))
        self.assertEqual(FakeSMTP.count,1)
        # A new idempotency key after 900s is no longer content-deduped, while
        # persisted aliases remain exact. Simulate clock only (no send).
        self.compose.clock=lambda:time.time()+901
        self.assertEqual(self.enqueue(b)[1]['id'],job)
        self.assertNotEqual(self.enqueue('e'*64)[1]['id'],job)
        self.assertEqual(self.count(),2)

    def test_corrupt_alias_cannot_create_second_job(self):
        a,b='a'*64,'b'*64
        self.enqueue(a);self.enqueue(b)
        with self.store.tx() as c:
            c.execute("UPDATE workspace_greta_operation_alias SET request_hash='bad' WHERE idem=?",(b,))
        self.assertEqual(self.call('operations/'+b)[0],404)
        self.assertEqual(self.enqueue(b)[0],404)
        self.assertEqual(self.count(),1)

    def test_authorization_and_no_guessing(self):
        a='1'*64;self.enqueue(a)
        self.assertEqual(self.call('operations/'+a,self.owner)[0],403)
        self.assertEqual(self.call('operations','other-fixture')[0],403)
        self.assertEqual(self.call('operations',good=False)[0],403)
        nonce=secrets.token_hex(16)
        self.assertEqual(self.call('operations',nonce=nonce)[0],200)
        self.assertEqual(self.call('operations',nonce=nonce)[0],403)
        self.assertEqual(self.call('operations/'+('A'*64))[0],404)
        self.assertEqual(self.call('operations',method='POST',data={})[0],404)
        self.store.grant('fixture-admin',self.mb,self.owner,True,False,True)
        self.assertEqual(self.call('operations')[0],403)
        self.assertEqual(self.call('operations/'+a)[0],403)

    def test_reply_target_identity_and_revocation(self):
        mid=self.original(1,True);hidden=self.original(2,False)
        expected={'id':mid,'recipient':'authorized@example.invalid','subject':'Re: Fixture question'}
        self.assertEqual(self.call('reply-target/'+mid),(200,expected))
        self.assertEqual(self.call('reply-target/'+hidden)[0],404)
        op='f'*64
        result=self.call('send',method='POST',data={'idempotency_key':op,'reply_to':mid,'body':'Fixture reply'})
        self.assertEqual(result[0],202)
        self.runtime.greta.set_manual_share(self.owner,mid,False,False)
        self.assertEqual(self.call('reply-target/'+mid)[0],404)
        self.assertEqual(self.compose.send_one(factory=FakeSMTP),'failed')
        self.assertEqual(FakeSMTP.count,0)
        self.assertEqual(self.call('operations/'+op)[1]['state'],'failed')

    def test_old_accepted_evidence_no_invention_and_bounded_list(self):
        ids=[]
        for i in range(23):
            op=('%064x'%i)
            st,res=self.enqueue(op,'Fixture %s'%i); self.assertEqual(st,202);ids.append(res['id'])
        with self.store.tx() as c:
            c.execute("UPDATE workspace_greta_outbox SET status='accepted',accepted_at=NULL WHERE job=?",(ids[0],))
        self.assertEqual(self.call('operations/'+'0'*64)[1],{'id':ids[0],'state':'accepted','accepted_at':None})
        self.assertEqual(len(self.call('operations')[1]['items']),20)
        self.assertEqual(self.count(),23)

if __name__=='__main__':unittest.main()
