import sqlite3, unittest
from contextlib import contextmanager
from unittest.mock import patch
from greta_andy_read import GretaAndyRead
A='a'*32; B='b'*32; M='c'*32
class Fake:
    def __init__(self):
        self.db=sqlite3.connect(':memory:')
        self.db.executescript('''CREATE TABLE inbox_uid(mailbox_id,folder,epoch,uid,message_id);
        CREATE TABLE folder_cursor(mailbox_id,folder,epoch);
        CREATE TABLE message(id,mailbox_id,raw); CREATE TABLE message_order_time(message_id,sort_at);''')
        self.audit_rows=[]; self.allowed=True
    @contextmanager
    def tx(self): yield self.db
    def require(self,c,actor,box,right):
        if not self.allowed or (actor,box,right)!=('erp-1',M,'can_read'): raise PermissionError()
    def open(self,raw,*_):return raw
    def audit(self,c,actor,box,event,target):self.audit_rows.append((actor,box,event,target))
    def add(self,mid,folder,epoch,uid,box=M):
        self.db.execute('INSERT INTO message VALUES (?,?,?)',(mid,box,b'From: foo@example.test\r\nTo: bar@example.test\r\nSubject: Fixture\r\n\r\nSample'))
        self.db.execute('INSERT INTO message_order_time VALUES (?,?)',(mid,uid))
        self.db.execute('INSERT INTO inbox_uid VALUES (?,?,?,?,?)',(box,folder,epoch,uid,mid))
class Test(unittest.TestCase):
    def setUp(self):
        self.s=Fake()
        self.s.db.executemany('INSERT INTO folder_cursor VALUES (?,?,?)',[(M,'INBOX',2),(M,'Sent',3)])
        self.s.add(A,'INBOX',2,10);self.s.add(B,'Sent',3,20)
        self.s.add('d'*32,'INBOX',1,30);self.s.add('e'*32,'INBOX',2,30,'f'*32)
        self.view=GretaAndyRead(self.s,M,'erp-1','erp-60',enabled=True)
    def test_scopes(self):
        for a in ('erp-1','erp-2','erp-59'):
            with self.assertRaises(PermissionError):self.view.get(a,'inbox')
        with self.assertRaises(PermissionError):GretaAndyRead(self.s,M,'erp-1','erp-60').get('erp-60','inbox')
        for p in ('send','sync','outbox','settings','../sent','inbox/messages/'+B,'inbox/messages/'+'d'*32,'inbox/messages/'+'e'*32):
            with self.assertRaises(KeyError):self.view.get('erp-60',p)
    def test_folder_and_audit(self):
        self.assertEqual([A],[r['id'] for r in self.view.get('erp-60','inbox')['items']])
        self.assertEqual([B],[r['id'] for r in self.view.get('erp-60','sent')['items']])
        self.assertTrue(all(r[0]=='erp-60' for r in self.s.audit_rows))
    def test_revoked_owner(self):
        self.s.allowed=False
        with self.assertRaises(PermissionError):self.view.get('erp-60','inbox')
    def test_detail_only_correct_folder(self):
        with patch('greta_andy_read.message_detail',return_value={'subject':'fixture'}):
            self.assertEqual('fixture',self.view.get('erp-60','sent/messages/'+B)['subject'])
        with patch('greta_andy_read.attachment_part',return_value={'name':'fixture.txt'}):
            self.assertEqual('fixture.txt',self.view.get('erp-60','inbox/messages/'+A+'/attachments/1')['name'])
    def test_page_stable(self):
        for i in range(40,65):
            self.s.add(f'{i:032x}','INBOX',2,i)
        first=self.view.get('erp-60','inbox')
        second=self.view.get('erp-60','inbox/before/'+first['next'])
        self.assertEqual(20,len(first['items']))
        self.assertEqual(6,len(second['items']))
        self.assertFalse({r['id'] for r in first['items']} & {r['id'] for r in second['items']})
