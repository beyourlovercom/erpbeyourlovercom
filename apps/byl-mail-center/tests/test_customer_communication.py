"""Exact visible correspondent queries across synthetic current archive, no network."""
import os
import tempfile
import unittest
from pathlib import Path
from email.message import EmailMessage
from mail_store import Store, canonical
from service_api import Service, signature
from unittest.mock import patch

class CustomerCommunicationTest(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory();self.store=Store(Path(self.tmp.name)/'mail',os.urandom(32))
        self.store.seed_test_grant('m1','alice',read=True,send=False)
        self.store.seed_test_grant('m2','bob',read=True,send=False)
        self.store.configure('admin','m1','mailbox@example.test','fixture-password','personal',True,admin=True)
        self.store.configure('admin','m2','other@example.test','fixture-password','personal',True,admin=True)
        for box in ('m1','m2'):
            for f in ('INBOX','Sent'):self.store.observe_epoch(box,f,1,'2026-12-01')
        self.key=os.urandom(32);self.now=1800000000;self.service=Service(self.store,self.key,clock=lambda:self.now);self.uid=0
    def tearDown(self):self.tmp.cleanup()
    def add(self,from_='Buyer@example.test',to='mailbox@example.test',folder='INBOX',subject='Fixture',cc=None,bcc=None,mid=None,box='m1'):
        self.uid+=1
        m=EmailMessage();m['From']=from_;m['To']=to;m['Subject']=subject;m['Date']='Fri, 25 Dec 2026 12:00:00 +0000'
        m['Message-ID']=mid or f'<msg{self.uid}@example.test>'
        if cc:m['Cc']=cc
        if bcc:m['Bcc']=bcc
        m.set_content('Synthetic content')
        self.store.ingest_uid(box,folder,1,self.uid,m.as_bytes(),advance=True)
        with self.store.tx() as c:return c.execute('SELECT message_id FROM inbox_uid WHERE mailbox_id=? AND folder=? AND epoch=1 AND uid=?',(box,folder,self.uid)).fetchone()[0]
    def call(self,anchor,kind='archive',address=None,actor='alice',box='m1',page=0,**extra):
        path='/v1/mailboxes/'+box+'/folders/all_mail/search'
        context={'anchor':anchor,'kind':kind,**extra}
        if address is not None:context['address']=address
        data={'query':'','page':page,'limit':20,'sort':'desc','customer_context':context}
        body=canonical(data);stamp=str(self.now);nonce=os.urandom(16).hex()
        headers={'X-BYL-Actor':actor,'X-BYL-Timestamp':stamp,'X-BYL-Nonce':nonce,'X-BYL-Signature':signature(self.key,'POST',path,actor,stamp,nonce,body)}
        return self.service.request('POST',path,headers,body)
    def test_exact_from_and_sent_to_not_subject_domain_cc_bcc_or_local_case(self):
        a=self.add(from_='Buyer@EXAMPLE.TEST',subject='Order A')
        b=self.add(from_='Buyer@example.test',subject='Order B')
        sent=self.add(from_='mailbox@example.test',to='Buyer@example.test',folder='Sent')
        wrong=[self.add(from_='buyer@example.test'),self.add(from_='Other@example.test',cc='Buyer@example.test'),
            self.add(from_='Other@example.test',to='Buyer@example.test'),self.add(from_='mailbox@example.test',to='Other@example.test',folder='Sent',bcc='Buyer@example.test'),
            self.add(from_='mailbox@example.test',to='Other@example.test',folder='Sent',cc='Buyer@example.test'),
            self.add(from_='Buyer@example.test',box='m2')]
        code,data=self.call(a);self.assertEqual(200,code);self.assertEqual(['Buyer@example.test'],data['customer_choices'])
        code,data=self.call(a,address='Buyer@example.test');self.assertEqual(200,code)
        self.assertEqual({a,b,sent},set(data['member_ids']));self.assertTrue(data['customer_complete'])
        self.assertTrue(all(x not in data['member_ids'] for x in wrong))
        self.assertEqual({a,b,sent},set(self.call(sent,address='Buyer@example.test')[1]['member_ids']))
        self.assertEqual(403,self.call(a,address='Other@example.test')[0])
        self.assertEqual(403,self.call(a,address='Buyer@example.test',actor='bob')[0])
        self.assertEqual([b],self.call(a,address='Buyer@example.test',filter_ids=[b,wrong[0]])[1]['member_ids'])
    def test_multi_recipient_requires_choice_and_excludes_mailbox_self(self):
        a=self.add(from_='mailbox@example.test',to='Buyer@example.test, Another@example.test, mailbox@example.test',folder='Sent')
        code,d=self.call(a);self.assertEqual(200,code)
        self.assertEqual(['Another@example.test','Buyer@example.test'],d['customer_choices'])
        self.assertEqual([],d['items'])
        self.assertEqual(403,self.call(a,address='mailbox@example.test')[0])
        self.assertEqual([a],self.call(a,address='Another@example.test')[1]['member_ids'])
        self.assertEqual([a],self.call(a,address='Buyer@example.test')[1]['member_ids'])
    def test_trusted_receipt_anchor_and_archived_sent_dedup(self):
        a=self.add();job='a'*32
        sent=self.add(from_='vita@beyourlover.com',to='Buyer@example.test',folder='Sent',mid='<'+job+'@beyourlover.com>')
        kwargs={'receipt_addresses':['Buyer@example.test','vita@beyourlover.com'],'self_addresses':['vita@beyourlover.com'],'receipt_jobs':[job]}
        code,d=self.call(job,kind='receipt',**kwargs);self.assertEqual(200,code);self.assertEqual(['Buyer@example.test'],d['customer_choices'])
        code,d=self.call(job,kind='receipt',address='Buyer@example.test',**kwargs);self.assertEqual(200,code)
        self.assertEqual({a,sent},set(d['member_ids']));self.assertEqual([job],d['archived_receipt_jobs'])
        self.assertEqual([],self.call(job,kind='receipt',address='Buyer@example.test',filter_ids=[a],**kwargs)[1]['archived_receipt_jobs'])
        self.assertEqual(403,self.call(job,kind='receipt',address='vita@beyourlover.com',**kwargs)[0])
        self.assertEqual(400,self.call(job,kind='receipt')[0])
    def test_stale_epoch_and_bounded_results_explicitly_incomplete(self):
        a=self.add();self.add()
        with patch('mailbox_workspace._CONVERSATION_MAX_ROWS',1):
            code,d=self.call(a,address='Buyer@example.test');self.assertEqual(200,code)
            self.assertFalse(d['customer_complete']);self.assertEqual('archive_limit',d['customer_reason']);self.assertEqual([a],d['member_ids'])
        self.store.observe_epoch('m1','INBOX',2,'2026-12-01')
        self.assertEqual(404,self.call(a,address='Buyer@example.test')[0])
        self.store.seed_test_grant('m1','alice',read=False,send=False)
        self.assertEqual(403,self.call(a,address='Buyer@example.test')[0])
    def test_pagination_keeps_same_exact_address_members(self):
        a=self.add()
        for i in range(25):self.add(subject=f'Order {i}')
        _,d=self.call(a,address='Buyer@example.test');self.assertEqual(26,d['total']);self.assertEqual(20,len(d['items']));self.assertEqual(1,d['next'])
        _,tail=self.call(a,address='Buyer@example.test',page=1);self.assertEqual(d['member_ids'],tail['member_ids']);self.assertEqual(6,len(tail['items']));self.assertIsNone(tail['next'])
if __name__=='__main__':unittest.main()
