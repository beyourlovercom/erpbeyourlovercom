from pathlib import Path
import tempfile,time,json,secrets,hashlib
from email.message import EmailMessage
from email import policy
from vita_send import Outbox, ACTOR, MAILBOX, PATH
from service_api import signature
import vita_local_sent as local
class Archive:
    def credentials(self,*a):raise AssertionError("no provider access")
    def reply_source(self,*a):raise AssertionError("no provider access")
with tempfile.TemporaryDirectory() as tmp:
    root=Path(tmp).resolve()
    now=int(time.time())
    key=b'a'*32
    mode=local.LocalSentMode(root,lambda *a:None,kind='readonly')
    q=Outbox(root/'synthetic.sqlite',key,b'b'*32,Archive(),lambda:None,enabled=True,manual_recipients=True,clock=lambda:now,local_sent_mode=mode)
    q.install(exclusive=True)
    job='a'*32
    msg=EmailMessage(policy=policy.SMTP)
    msg['From']=msg['Reply-To']='vita@beyourlover.com';msg['To']='buyer@example.invalid';msg['Subject']='Synthetic local';msg['Message-ID']='<'+job+'@beyourlover.com>';msg.set_content('synthetic marker')
    raw=msg.as_bytes()
    with q.tx() as c:c.execute("INSERT INTO send VALUES (?,?,?,?,?,?,?,?)",(job,'idem1',b'h',q.lock_text(job,b'{}'),None,'accepted',now,now))
    flag=root/'sent-local-on';flag.write_text(str(now),'ascii')
    assert local.capture_accepted(q,job,raw,actor=ACTOR,mailbox=MAILBOX,expected_mailbox=MAILBOX,gate=mode.gate)
    def request(method,path,payload=None,actor=ACTOR,nonce=None):
        body=json.dumps(payload).encode() if payload is not None else b''
        ts=str(now);nonce=nonce or secrets.token_hex(16)
        h={'X-BYL-Actor':actor,'X-BYL-Timestamp':ts,'X-BYL-Nonce':nonce,'X-BYL-Signature':signature(key,method,path,actor,ts,nonce,body)}
        return q.request(method,path,h,body)
    path=PATH+'/local-sent/'
    nonce=secrets.token_hex(16)
    status,data=request('POST',path+'search',{'query':'synthetic','offset':0,'limit':20},nonce=nonce);assert status==200 and data['total']==1
    assert request('POST',path+'search',{'query':'synthetic','offset':0,'limit':20},nonce=nonce)[0]==401
    assert request('GET',path+job,actor='erp-17')[0]==401
    assert request('GET',path.replace(MAILBOX,'c'*32)+job)[0]==404
    status,data=request('GET',path+job);assert status==200 and data['folder']=='local_sent' and 'uid' not in data and 'synthetic marker' in data['text']
    assert request('POST',path+job,{})[0]==404
    flag.unlink();assert request('GET',path+job)[0]==403
    with q.tx() as c:
        c.execute("DELETE FROM vita_local_sent")
        c.execute("INSERT INTO sent_archive(job,sealed_mime,sha256,state) VALUES (?,?,?,'attempted')",(job,q.lock_text(job,raw),hashlib.sha256(raw).hexdigest()))
    marker={'job':job,'mailbox':MAILBOX,'actor':ACTOR,'sha256':hashlib.sha256(raw).hexdigest(),'trace':'synthetic marker','subject':'Synthetic local','recipient':'buyer@example.invalid','accepted_at':now,'expires_at':now+60}
    (root/'sent-local-fixture').write_text(json.dumps(marker),'ascii')
    status,data=request('GET',path+job);assert status==200 and data['fixture_only'] is True
    assert request('GET',path+'b'*32)[0]==404
    status,data=request('POST',path+'search',{'query':'synthetic','offset':0,'limit':20});assert status==200 and data['total']==1 and data['fixture_only'] is True
    with q.tx() as c:
        assert c.execute("SELECT COUNT(*) FROM vita_local_sent").fetchone()[0]==0
        assert c.execute("SELECT COUNT(*) FROM sent_archive").fetchone()[0]==1
        assert c.execute("SELECT state FROM send").fetchone()[0]=='accepted'
    (root/'sent-local-fixture').unlink();assert request('GET',path+job)[0]==403
    print('signed local original and exact fixture read only: PASS, replay actor mailbox refusal, no duplicate, no SMTP/IMAP/real data')
