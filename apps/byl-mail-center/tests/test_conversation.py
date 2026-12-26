"""Signed, synthetic mail conversation tests; no IMAP/SMTP calls."""
import os
import tempfile
import unittest
from pathlib import Path
from email.message import EmailMessage
from mail_store import Store, canonical
from service_api import Service, signature
from mailbox_workspace import folder_search
from unittest.mock import patch

class ConversationTest(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.store=Store(Path(self.tmp.name)/'mail',os.urandom(32))
        self.store.seed_test_grant('m1','alice',read=True,send=False)
        self.store.seed_test_grant('m2','bob',read=True,send=False)
        for box in ('m1','m2'):
            for folder in ('INBOX','Sent'):self.store.observe_epoch(box,folder,1,'2026-12-01')
        self.key=os.urandom(32);self.now=1800000000
        self.service=Service(self.store,self.key,clock=lambda:self.now)
        self.uid=0
    def tearDown(self):self.tmp.cleanup()
    def add(self,mid,reply=None,refs=None,folder='INBOX',box='m1',subject='Shared order 41946',day=25):
        self.uid+=1
        m=EmailMessage();m['From']='customer@example.test';m['To']='mailbox@example.test'
        m['Subject']=subject;m['Date']=f'Fri, {day} Dec 2026 12:00:00 +0000'
        if mid:m['Message-ID']=mid
        if reply:m['In-Reply-To']=reply
        if refs:m['References']=refs
        m.set_content('Synthetic fixture '+str(self.uid))
        self.store.ingest_uid(box,folder,1,self.uid,m.as_bytes(),advance=True)
        with self.store.tx() as c:return c.execute('SELECT message_id FROM inbox_uid WHERE mailbox_id=? AND folder=? AND epoch=1 AND uid=?',(box,folder,self.uid)).fetchone()[0]
    def call(self,anchor,actor='alice',box='m1',jobs=None,page=0,**extra):
        p='/v1/mailboxes/'+box+'/folders/all_mail/search'
        data={'query':'','page':page,'limit':20,'sort':'desc','conversation_anchor':anchor,**extra}
        if jobs is not None:data['reply_jobs']=jobs
        body=canonical(data);stamp=str(self.now);nonce=os.urandom(16).hex()
        headers={'X-BYL-Actor':actor,'X-BYL-Timestamp':stamp,'X-BYL-Nonce':nonce,'X-BYL-Signature':signature(self.key,'POST',p,actor,stamp,nonce,body)}
        return self.service.request('POST',p,headers,body)
    def test_out_of_order_reply_chain_and_same_subject_is_not_connection(self):
        child=self.add('<child@example.test>',reply='<parent@example.test>',day=25)
        root=self.add('<parent@example.test>',day=23)
        unrelated=self.add('<unrelated@example.test>',day=24)
        status,d=self.call(root)
        self.assertEqual(200,status);self.assertTrue(d['conversation_complete'])
        self.assertEqual([child,root],d['member_ids']);self.assertNotIn(unrelated,d['member_ids'])
        self.assertEqual([child,root],[r['id'] for r in d['items']])
        self.assertTrue(all('body_html' not in r and 'references' not in r for r in d['items']))
        self.assertEqual(403,self.call(root,actor='bob')[0])
        self.assertEqual([unrelated],self.call(unrelated)[1]['member_ids'])
    def test_accepted_virtual_receipt_and_archived_sent_dedup(self):
        root=self.add('<root@example.test>',day=23)
        job='a'*32;jobmid='<'+job+'@beyourlover.com>'
        customer=self.add('<new@example.test>',reply=jobmid,day=25)
        jobs=[{'job':job,'source':root}]
        self.assertEqual([customer,root],self.call(root,jobs=jobs)[1]['member_ids'])
        self.assertEqual([root],self.call(root)[1]['member_ids'])
        sent=self.add(jobmid,reply='<root@example.test>',folder='Sent',day=24)
        status,d=self.call(root,jobs=jobs);self.assertEqual(200,status)
        self.assertEqual([customer,sent,root],d['member_ids']);self.assertEqual([job],d['archived_receipt_jobs'])
        self.assertEqual(400,self.call(root,jobs=jobs+jobs)[0])
    def test_ambiguous_duplicate_header_and_cycle_do_not_merge(self):
        a=self.add('<dup@example.test>');b=self.add('<dup@example.test>')
        child=self.add('<c@example.test>',reply='<dup@example.test>')
        self.assertEqual([child],self.call(child)[1]['member_ids'])
        self.assertEqual([a],self.call(a)[1]['member_ids'])
        x=self.add('<x@example.test>',reply='<y@example.test>')
        y=self.add('<y@example.test>',reply='<x@example.test>')
        self.assertEqual([x],self.call(x)[1]['member_ids'])
        self.assertEqual([y],self.call(y)[1]['member_ids'])
        self.assertEqual(400,self.call(child,query='41946')[0])
    def test_current_uid_epoch_revocation_and_limit(self):
        a=self.add('<a@example.test>')
        b=self.add('<b@example.test>',reply='<a@example.test>')
        self.assertEqual(2,self.call(a)[1]['total'])
        with patch('mailbox_workspace._CONVERSATION_MAX_ROWS',1):
            status,d=self.call(a);self.assertEqual(200,status)
            self.assertFalse(d['conversation_complete']);self.assertEqual([a],d['member_ids'])
        self.store.observe_epoch('m1','INBOX',2,'2026-12-01')
        self.assertEqual(404,self.call(a)[0])
        self.store.seed_test_grant('m1','alice',read=False,send=False)
        self.assertEqual(403,self.call(b)[0])
    def test_more_than_one_page_is_stable_and_anchor_membership_is_explicit(self):
        root=self.add('<r@example.test>',day=20)
        latest=[]
        for i in range(23):latest.append(self.add(f'<n{i}@example.test>',reply='<r@example.test>',day=25))
        status,d=self.call(root);self.assertEqual(200,status)
        self.assertEqual(24,d['total']);self.assertEqual(20,len(d['items']));self.assertEqual(1,d['next'])
        self.assertIn(root,d['member_ids'])
        _,tail=self.call(root,page=1);self.assertEqual(d['member_ids'],tail['member_ids']);self.assertEqual(4,len(tail['items']));self.assertIsNone(tail['next'])
if __name__=='__main__':unittest.main()
