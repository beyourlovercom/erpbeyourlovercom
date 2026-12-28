"""Prepare exact isolated Vita/Greta attachment candidates; never targets live paths.

This adapter intentionally preserves the deployed actor, credential, signing,
reply ACL, SMTP and recovery implementations not owned by the generic repo.
"""
import argparse
import hashlib
from pathlib import Path
import shutil

HASHES={
 "vita_send.py":"be886064c452ee63b8f4f127959094b2f790d1b3302ab31912306a7c73f2e3be",
 "greta_compose.py":"0f075d98b259f3460ed8250aa1d6e139bfd76288315f2229c0b78aeea6963338",
 "GretaAliasController.php":"f50289681e4da6be38175617242cc6e395d2122344e0917f71536e31b988b5b2",
 "vita_scm.py":"14a2dbfec4086c9d96371577f6ce07a5a2f19c559619d9b0ee64c40db352cf9c",
 "workspace_runtime.py":"aaf03928c3d33c36fda14cde841c302991f5ec6fb886b56b5869a7dc8bf7690b",
 "windows_service_simple.py":"9fce3d2f4b0e9cdb0c90e73c9dea6f1f9caf57d31791f384366385b346129b2c",
}
OLD_REGION="ef421d6f79522d5b10ef92379b909b070334bd9a81bacd421c9bcafd7a3a7314"
NEW_REGION="7114c683d7bb0092b047ca7a2d116a4133ca3f4ee0296d281018c3f99b7d68c4"

def digest(data):return hashlib.sha256(data).hexdigest()
def load(path):
    raw=path.read_bytes()
    if digest(raw)!=HASHES[path.name]:raise ValueError("unverified overlay source: "+path.name)
    return raw.decode("utf8").replace("\r\n","\n")
def replace(s,old,new,count=1):
    if s.count(old)!=count:raise ValueError("unexpected overlay anchor: "+old[:70])
    return s.replace(old,new)
def segment(s,start,end,new):
    a=s.index(start);b=s.index(end,a)
    return s[:a]+new+s[b:]
def save(path,s):path.write_bytes(s.encode("utf8"))

def core(stage,source):
    path=stage/"protocols.py"
    target=path.read_text(encoding="utf8")
    src=(source/"protocols.py").read_text(encoding="utf8")
    a=target.index("def prepare(");b=target.index("def tls_context(")
    ca=src.index("def prepare(");cb=src.index("def tls_context(")
    region=src[ca:cb]
    if digest(region.encode())!=NEW_REGION or digest(target[a:b].encode()) not in (OLD_REGION,NEW_REGION):
        raise ValueError("generic MIME contract drift")
    save(path,target[:a]+region+target[b:])
    for name in ("mail_outbound_html.py","mail_outbound_receipt.py"):
        shutil.copyfile(source/name,stage/name)

VITA_VIEW='''    def view(self,job=None):
        with self.tx() as c:
            if job:
                row=c.execute("SELECT state,created,accepted,sealed,idem,parent FROM send WHERE id=?",(job,)).fetchone()
                if row is None: raise KeyError("not found")
                data=json.loads(self.unlock_text(job,row[3]))
                result={"id":job,"status":row[0],"created_at":row[1],"accepted_at":row[2],**summary(data)}
                result.update(request_hash=hashlib.sha256(row[4].encode("utf8")).hexdigest(),reply_to=row[5])
                result.update(safe_outcome(c,job,row[0]))
                if row[0]=="accepted":result.update(accepted_detail(data,SENDER,job))
                return result
            rows=c.execute("""SELECT s.id,s.state,s.created,s.accepted,s.idem,s.parent,m.sealed,length(s.sealed)
                FROM send s LEFT JOIN send_summary m ON m.job=s.id ORDER BY s.created DESC,s.id DESC LIMIT 20""").fetchall()
            jobs=[]
            for job,state,created,accepted,idem,parent,meta,body_size in rows:
                if meta is not None:
                    info=read_summary(self.unlock_text(job+":summary-v1",meta))
                else:
                    if body_size>LEGACY_BODY_LIMIT:raise ValueError("missing bounded summary")
                    old=c.execute("SELECT sealed FROM send WHERE id=?",(job,)).fetchone()[0]
                    info=legacy_summary(old,lambda blob:self.unlock_text(job,blob))
                jobs.append({"id":job,"status":state,"created_at":created,"accepted_at":accepted,
                    **info,"request_hash":hashlib.sha256(idem.encode("utf8")).hexdigest(),"reply_to":parent,**safe_outcome(c,job,state)})
            recent=c.execute("SELECT id,state,accepted,idem,parent FROM send WHERE created>=? ORDER BY created DESC,id DESC LIMIT 201",(int(self.clock())-172800,)).fetchall()
        evidence=[{"id":job,"state":state,"accepted_at":accepted,"request_hash":hashlib.sha256(idem.encode("utf8")).hexdigest(),"reply_to":parent} for job,state,accepted,idem,parent in recent[:200]]
        return {"capabilities":{"send":True,**({"attachment_contract":1} if self.attachments_enabled else {})},"sender":SENDER,"actor":ACTOR,"mailbox":MAILBOX,"jobs":jobs,"receipt_evidence":evidence,"receipt_evidence_truncated":len(recent)>200}

'''
def vita_download(s):
    s=replace(s,"accepted_detail,LEGACY_BODY_LIMIT","accepted_detail,accepted_attachment,LEGACY_BODY_LIMIT")
    s=replace(s,'        if path!=PATH and not (method=="GET" and path.startswith(PATH+"/") and HEX.fullmatch(path[len(PATH)+1:])):',
        '        attachment=re.fullmatch(re.escape(PATH)+r"/([a-f0-9]{32})/attachments/([1-8])",path) if method=="GET" else None\n        if path!=PATH and not attachment and not (method=="GET" and path.startswith(PATH+"/") and HEX.fullmatch(path[len(PATH)+1:])):')
    s=replace(s,'            if method=="GET":\n                return 200,self.view', '            if method=="GET":\n                if attachment:return 200,self.attachment(attachment.group(1),int(attachment.group(2)))\n                return 200,self.view')
    anchor='    def bind_reply(self,parent_id,msg):'
    s=replace(s,anchor,'''    def attachment(self,job,part):
        if not HEX.fullmatch(job):raise KeyError("not found")
        with self.tx() as c:
            row=c.execute("SELECT sealed FROM send WHERE id=? AND state='accepted'",(job,)).fetchone()
            if row is None:raise KeyError("not found")
            return accepted_attachment(json.loads(self.unlock_text(job,row[0])),part)

'''+anchor)
    return s

def vita(stage):
    p=stage/"vita_send.py";s=load(p)
    s=replace(s,"from mail_reply_target import reply_target","from mail_reply_target import reply_target\nfrom mail_outbound_receipt import summary,summary_bytes,read_summary,legacy_summary,accepted_detail,LEGACY_BODY_LIMIT")
    s=replace(s,"LIMIT=1024*1024","LIMIT=8*1024*1024")
    s=replace(s,"manual_recipients=False,clock=time.time):","manual_recipients=False,attachments_enabled=False,clock=time.time):")
    s=replace(s,"        self.manual_recipients=manual_recipients is True","        self.manual_recipients=manual_recipients is True\n        self.attachments_enabled=attachments_enabled is True")
    s=replace(s,"len(body)>LIMIT","len(body)>(LIMIT if self.attachments_enabled else 1024*1024)")
    anchor='            c.execute("CREATE TABLE IF NOT EXISTS send_failure (job TEXT PRIMARY KEY, reason TEXT NOT NULL, smtp_code INTEGER)")'
    s=replace(s,anchor,anchor+'''
            c.execute("CREATE TABLE IF NOT EXISTS send_summary (job TEXT PRIMARY KEY, sealed BLOB NOT NULL CHECK(length(sealed)<=8192))")
            c.execute("CREATE TRIGGER IF NOT EXISTS send_summary_delete AFTER DELETE ON send BEGIN DELETE FROM send_summary WHERE job=OLD.id; END")''')
    s=replace(s,'any(msg.get(x) for x in ("cc","bcc","attachments"))','any(msg.get(x) for x in ("cc","bcc"))')
    s=replace(s,'        if not isinstance(msg.get("body"),str)','        if msg.get("attachments") and not self.attachments_enabled:raise ValueError("attachment capability disabled")\n        if not isinstance(msg.get("body"),str)')
    s=replace(s,'if not isinstance(msg.get("body"),str) or not msg["body"].strip():raise ValueError("empty text")',
                'if not isinstance(msg.get("body"),str) or (not msg["body"].strip() and not msg.get("attachments")):raise ValueError("empty content")')
    s=replace(s,'        if "body_html" in msg:intent["body_html"]=msg["body_html"]\n        payload=prepare(intent,None)',
                '        if "body_html" in msg:intent["body_html"]=msg["body_html"]\n        if "attachments" in msg:intent["attachments"]=msg["attachments"]\n        payload=prepare(intent,None)')
    s=replace(s,'                if "body_html" in msg:intent["body_html"]=msg["body_html"]\n                try:payload=prepare(intent,original)',
                '                if "body_html" in msg:intent["body_html"]=msg["body_html"]\n                if "attachments" in msg:intent["attachments"]=msg["attachments"]\n                try:payload=prepare(intent,original)')
    anchor='            c.execute("INSERT INTO send VALUES (?,?,?,?,?,\'queued\',?,NULL)",(job,idem,digest,self.lock_text(job,payload),parent_id,now))'
    s=replace(s,anchor,anchor+'\n            c.execute("INSERT INTO send_summary VALUES (?,?)",(job,self.lock_text(job+":summary-v1",summary_bytes(prepared))))')
    anchor='            if state != "accepted":c.execute("INSERT OR REPLACE INTO send_failure(job,reason,smtp_code) VALUES(?,?,?)",(job,reason,smtp_code))'
    s=replace(s,anchor,anchor+'\n            else:c.execute("INSERT OR REPLACE INTO send_summary VALUES (?,?)",(job,self.lock_text(job+":summary-v1",summary_bytes(json.loads(payload)))))')
    s=segment(s,"    def view(self,job=None):","    def bind_reply(",VITA_VIEW)
    save(p,vita_download(s))
    startup=stage/"vita_scm.py";v=load(startup)
    v=replace(v,'    if enable:guarded(ROOT/"submission-on","readonly")','    if enable:guarded(ROOT/"submission-on","readonly")\n    attachments=enable and (ROOT/"attachments-on").is_file()\n    if attachments:guarded(ROOT/"attachments-on","readonly")')
    v=replace(v,"NoArchive(),queue_guard,enabled=enable,manual_recipients=True)","NoArchive(),queue_guard,enabled=enable,manual_recipients=True,attachments_enabled=attachments)")
    save(startup,v)

GRETA_SENT='''    def sent(self, actor, job=None):
        self._check(actor)
        with self.store.tx() as c:
            if job is not None:
                row=c.execute("""SELECT job,payload,payload_hash,accepted_at FROM workspace_greta_outbox
                    WHERE mailbox=? AND actor=? AND status='accepted' AND job=?""",(self.mailbox,actor,checked_id(job))).fetchone()
                if row is None:raise KeyError("not found")
                job,blob,digest,stamp=row
                payload=self.store.open(blob,"greta_outbox",self.mailbox,job)
                if self.store.fingerprint(payload,"greta_outbox",self.mailbox)!=digest:raise ValueError("outbox integrity")
                data=json.loads(payload)
                return {"id":job,"accepted_at":stamp,**summary(data),**accepted_detail(data,GRETA,job)}
            rows=c.execute("""SELECT o.job,m.sealed,length(o.payload),o.accepted_at FROM workspace_greta_outbox o
                LEFT JOIN workspace_greta_outbox_summary m ON m.job=o.job
                WHERE o.mailbox=? AND o.actor=? AND o.status='accepted' ORDER BY o.accepted_at DESC,o.job DESC LIMIT 50""",(self.mailbox,actor)).fetchall()
            items=[]
            for job,meta,body_size,stamp in rows:
                if meta is not None:
                    info=read_summary(self.store.open(meta,"greta_outbox_summary",self.mailbox,job))
                else:
                    if body_size>LEGACY_BODY_LIMIT:raise ValueError("missing bounded summary")
                    blob,digest=c.execute("SELECT payload,payload_hash FROM workspace_greta_outbox WHERE mailbox=? AND actor=? AND job=?",(self.mailbox,actor,job)).fetchone()
                    def decrypt(value):
                        payload=self.store.open(value,"greta_outbox",self.mailbox,job)
                        if self.store.fingerprint(payload,"greta_outbox",self.mailbox)!=digest:raise ValueError("outbox integrity")
                        return payload
                    info=legacy_summary(blob,decrypt)
                items.append({"id":job,"accepted_at":stamp,**info})
            return {"folder":"sent","address":GRETA,"items":items,**({"attachment_contract":1} if self.attachments_enabled else {})}

'''
def greta_download(s):
    s=replace(s,"accepted_detail,LEGACY_BODY_LIMIT","accepted_detail,accepted_attachment,LEGACY_BODY_LIMIT")
    anchor='    def send_one(self, *, factory=None, allow_network=False):'
    s=replace(s,anchor,'''    def sent_attachment(self,actor,job,part):
        self._check(actor)
        with self.store.tx() as c:
            row=c.execute("SELECT payload,payload_hash FROM workspace_greta_outbox WHERE mailbox=? AND actor=? AND status='accepted' AND job=?",(self.mailbox,actor,checked_id(job))).fetchone()
            if row is None:raise KeyError("not found")
            payload=self.store.open(row[0],"greta_outbox",self.mailbox,job)
            if self.store.fingerprint(payload,"greta_outbox",self.mailbox)!=row[1]:raise ValueError("outbox integrity")
            return accepted_attachment(json.loads(payload),part)

'''+anchor)
    return s

def runtime_download(v):
    v=replace(v,"or re.fullmatch(r'(?:status|sent)/[a-f0-9]{32}',suffix):","or re.fullmatch(r'(?:status|sent)/[a-f0-9]{32}|sent/[a-f0-9]{32}/attachments/[1-8]',suffix):")
    anchor="                    if method=='GET' and (suffix=='sent' or suffix.startswith('sent/')):"
    v=replace(v,anchor,"""                    attachment=re.fullmatch(r'sent/([a-f0-9]{32})/attachments/([1-8])',suffix)
                    if method=='GET' and attachment:
                        return 200,self.greta_send.sent_attachment(actor,attachment.group(1),int(attachment.group(2)))
"""+anchor)
    return v

def erp_download(s):
    anchor="    public function composeStatus(Request $request, string $job)"
    s=replace(s,anchor,"""    public function sentAttachment(Request $request,string $job,string $part)
    {
        abort_unless($this->composeEnabled($request),404);
        return \\App\\Modules\\Identity\\Application\\MailComposeAttachments::downloadResponse($this->query($request,'sent/'.$job.'/attachments/'.$part));
    }

"""+anchor)
    return s

def runtime_capabilities(v):
    v=replace(v,"if suffix in ('send','signature','sent')","if suffix in ('send','signature','sent','capabilities')")
    anchor="                    if method=='POST' and self.greta_send_halted:"
    v=replace(v,anchor,"""                    if suffix=='capabilities' and method=='GET':
                        return 200,{'send':not self.greta_send_halted,'attachment_contract':1 if self.greta_send.attachments_enabled and not self.greta_send_halted else 0}
"""+anchor)
    return v

def erp_capabilities(s):
    anchor="    public function compose(Request $request)"
    s=replace(s,anchor,"""    private function attachmentCapability(Request $request): bool
    {
        if (!$this->composeEnabled($request) || config('byl_mail_center.greta_attachments_enabled')!==true) return false;
        try {
            $caps=$this->query($request,'capabilities');
            return ($caps['send']??false)===true && ($caps['attachment_contract']??null)===1;
        } catch (\\Throwable) { return false; }
    }

"""+anchor)
    s=replace(s,"abort_unless(config('byl_mail_center.greta_attachments_enabled')===true,422);","abort_unless($this->attachmentCapability($request),422,'专用发件通道尚未启用附件。');")
    s=replace(s,"'attachmentsEnabled' => $this->composeEnabled($request) && config('byl_mail_center.greta_attachments_enabled')===true","'attachmentsEnabled' => $this->attachmentCapability($request)")
    return s

def greta(stage):
    p=stage/"greta_compose.py";s=load(p)
    s=replace(s,"from protocols import address, header, prepare, smtp_send, strict_fields",
                "from protocols import address, header, prepare, smtp_send, strict_fields\nfrom mail_outbound_receipt import summary,summary_bytes,read_summary,legacy_summary,accepted_detail,LEGACY_BODY_LIMIT")
    anchor='''            c.execute("""CREATE INDEX IF NOT EXISTS greta_outbox_scope
                ON workspace_greta_outbox(mailbox,actor,status,queued_at,job)""")'''
    s=replace(s,anchor,anchor+'''
            c.execute("CREATE TABLE IF NOT EXISTS workspace_greta_outbox_summary (job TEXT PRIMARY KEY, sealed BLOB NOT NULL CHECK(length(sealed)<=8192))")
            c.execute("CREATE TRIGGER IF NOT EXISTS greta_outbox_summary_delete AFTER DELETE ON workspace_greta_outbox BEGIN DELETE FROM workspace_greta_outbox_summary WHERE job=OLD.job; END")''')
    s=replace(s,"pilot_recipient=None, clock=time.time):","pilot_recipient=None, attachments_enabled=False, clock=time.time):")
    s=replace(s,"        self.pilot_recipient = address(pilot_recipient).casefold() if pilot_recipient else None","        self.pilot_recipient = address(pilot_recipient).casefold() if pilot_recipient else None\n        self.attachments_enabled=attachments_enabled is True")
    s=replace(s,'        erp_signature=data.get("erp_signature",False)','        if "attachments" in data and not self.attachments_enabled:raise ValueError("attachment capability disabled")\n        erp_signature=data.get("erp_signature",False)')
    s=replace(s,'("to","subject","reply_to","body_html","signature_token","erp_signature"))','("to","subject","reply_to","body_html","signature_token","erp_signature","attachments"))')
    s=replace(s,'not body.strip() or "\\x00" in body','(not body.strip() and not data.get("attachments")) or "\\x00" in body')
    s=replace(s,'set(data)-{"body_html","signature_token","erp_signature"}','set(data)-{"body_html","signature_token","erp_signature","attachments"}')
    s=replace(s,'("body_html","signature_token","erp_signature"))','("body_html","signature_token","erp_signature","attachments"))')
    s=replace(s,'            payload=prepare(intent,parent)','            if "attachments" in data:intent["attachments"]=data["attachments"]\n            payload=prepare(intent,parent)')
    anchor='            self.store.audit(c,actor,self.mailbox,"greta_enqueue",job)'
    s=replace(s,anchor,'            c.execute("INSERT INTO workspace_greta_outbox_summary VALUES (?,?)",(job,self.store.seal(summary_bytes(json.loads(payload)),"greta_outbox_summary",self.mailbox,job)))\n'+anchor)
    s=segment(s,"    def sent(self, actor, job=None):","    def send_one(",GRETA_SENT)
    save(p,greta_download(s))
    runtime=stage/"workspace_runtime.py";v=load(runtime)
    v=replace(v,"pilot_recipient=recipient)","pilot_recipient=recipient,attachments_enabled=config.get('greta_attachments_enabled') is True)")
    save(runtime,runtime_download(runtime_capabilities(v)))
    startup=stage/"windows_service_simple.py";v=load(startup)
    v=replace(v,"def validate_config(c):","""def validate_config(c):
    if 'greta_attachments_enabled' in c:
        if (c['greta_attachments_enabled'] is not True or c.get('greta_compose_enabled') is not True
            or c.get('mode') != 'workspace' or c.get('approved_address') != 'andy@beyourlover.com' or 'greta_actor' not in c):
            raise ValueError('explicit Greta attachment authority required')
        validate_config({k:v for k,v in c.items() if k != 'greta_attachments_enabled'})
        return c""")
    save(startup,v)

def erp(stage):
    p=stage/"app/Modules/Identity/Experience/Controllers/GretaAliasController.php";s=load(p)
    s=replace(s,"        sort($keys);\n        $reply =",'''        if (array_key_exists('attachments',$data)) {
            abort_unless(config('byl_mail_center.greta_attachments_enabled')===true,422);
            $data['attachments']=\\App\\Modules\\Identity\\Application\\MailComposeAttachments::validated($data['attachments'],$data['body_html']??null);
            $keys=array_values(array_diff($keys,['attachments']));
        }
        sort($keys);
        $reply =''')
    s=replace(s,"trim($data['body']) !== '' && strlen($data['body']) <= 245000","(trim($data['body']) !== '' || !empty($data['attachments'])) && strlen($data['body']) <= 245000")
    s=replace(s,"'canCompose' => $this->composeEnabled($request)])","'canCompose' => $this->composeEnabled($request), 'attachmentsEnabled' => $this->composeEnabled($request) && config('byl_mail_center.greta_attachments_enabled')===true])")
    save(p,erp_download(erp_capabilities(s)))

def main():
    p=argparse.ArgumentParser();p.add_argument("role",choices=["vita","greta","erp"]);p.add_argument("stage",type=Path)
    p.add_argument("--core",type=Path,default=Path(__file__).resolve().parents[1]);a=p.parse_args()
    stage=a.stage.resolve()
    if not stage.is_dir() or not stage.name.endswith("-stage") or "production" in str(stage).lower():raise ValueError("isolated stage directory required")
    if a.role=="erp":erp(stage)
    else:
        core(stage,a.core.resolve())
        (vita if a.role=="vita" else greta)(stage)
if __name__=="__main__":main()
