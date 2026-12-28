"""Apply narrow outbound-HTML adapters to an isolated copy of the existing
007 worker overlays or ERP Greta controller. Never points at live by default.
The core validator and transport come from the reviewed repository.
"""
import argparse
from pathlib import Path
import shutil

def edit(path,replacements):
    source=path.read_text(encoding="utf-8")
    for old,new in replacements:
        if source.count(old)!=1:
            raise ValueError("unexpected adapter source: "+path.name+" / "+old[:70])
        source=source.replace(old,new)
    path.write_text(source,encoding="utf-8")

def protocols(root,core):
    edit(root/"protocols.py",[
        ('("cc", "bcc", "attachments"))','("cc", "bcc", "attachments", "body_html"))'),
        ('    result["body"] = body\n','    result["body"] = body\n    if "body_html" in data:\n        from mail_outbound_html import validate_outbound_html\n        result["body_html"] = validate_outbound_html(data["body_html"])\n'),
        ('    msg.set_content(validated["body"])\n','    msg.set_content(validated["body"])\n    if "body_html" in validated:\n        from mail_outbound_html import embed_company_signature_assets\n        html_body, signature_assets = embed_company_signature_assets(validated["body_html"])\n        msg.add_alternative(html_body, subtype="html")\n        if signature_assets:\n            html = msg.get_body(preferencelist=("html",))\n            for cid, data in signature_assets:\n                html.add_related(data, maintype="image", subtype="png", cid="<"+cid+">", disposition="inline")\n')])
    shutil.copyfile(core/"mail_outbound_html.py",root/"mail_outbound_html.py")
    # The current validator imports the shared fixed-signature asset registry.
    shutil.copyfile(core/"mail_html.py",root/"mail_html.py")
    shutil.copyfile(core/"signature_icons.json",root/"signature_icons.json")

def vita(root):
    edit(root/"vita_send.py",[
      ('LIMIT=300*1024','LIMIT=1024*1024'),
      ('"to","subject","body","cc","bcc","attachments"','"to","subject","body","body_html","cc","bcc","attachments"'),
      ('only supported text compose/reply fields','only supported compose/reply fields'),
      ('payload=prepare({"to":msg.get("to"),"subject":msg.get("subject"),"body":msg["body"]},None)',
       'intent={"to":msg.get("to"),"subject":msg.get("subject"),"body":msg["body"]}\n        if "body_html" in msg:intent["body_html"]=msg["body_html"]\n        payload=prepare(intent,None)'),
      ('payload=prepare({"to":to,"subject":subject,"body":msg["body"]},original)',
       'intent={"to":to,"subject":subject,"body":msg["body"]}\n                if "body_html" in msg:intent["body_html"]=msg["body_html"]\n                payload=prepare(intent,original)'),
      ('SELECT state FROM send WHERE id=?','SELECT state,created,accepted,sealed FROM send WHERE id=?'),
      ('return {"id":job,"status":row[0]}','data=json.loads(self.unlock_text(job,row[3]))\n                result={"id":job,"status":row[0],"subject":data["subject"],"to":data["to"],"created_at":row[1],"accepted_at":row[2],"format":"html" if "body_html" in data else "plain"}\n                if row[0]=="accepted":\n                    result["text"]=data["body"]\n                    if "body_html" in data:result["body_html"]=data["body_html"]\n                return result'),
      ('"created_at":created,"accepted_at":accepted})','"created_at":created,"accepted_at":accepted,"format":"html" if "body_html" in data else "plain"})'),
      ('if c.execute("UPDATE send SET state=?,accepted=? WHERE id=? AND state=\'sending\'",(state,int(self.clock()) if state=="accepted" else None,job)).rowcount!=1:',
       'if c.execute("UPDATE send SET state=?,accepted=?,sealed=CASE WHEN ?=\'accepted\' THEN ? ELSE sealed END WHERE id=? AND state=\'sending\'",(state,int(self.clock()) if state=="accepted" else None,state,self.lock_text(job,payload) if state=="accepted" else b"",job)).rowcount!=1:')
    ])

def greta(root):
    edit(root/"greta_compose.py",[
      ('strict_fields(data,("idempotency_key","body"),("to","subject","reply_to"))','strict_fields(data,("idempotency_key","body"),("to","subject","reply_to","body_html","signature_token"))\n        if ("body_html" in data)!=("signature_token" in data):raise ValueError("confirmed HTML signature required")'),
      ('if set(data)!={"idempotency_key","body","reply_to"}:','if set(data)-{"body_html","signature_token"}!={"idempotency_key","body","reply_to"}:'),
      ('strict_fields(data,("idempotency_key","to","subject","body"))','strict_fields(data,("idempotency_key","to","subject","body"),("body_html","signature_token"))'),
      ('payload=prepare({"to":to,"subject":subject,"body":body+("\\n\\n"+sig if sig else "")},parent)',
       'intent={"to":to,"subject":subject,"body":body+("\\n\\n"+sig if sig else "")}\n            if "body_html" in data:\n                from mail_outbound_html import text_html_block\n                import base64\n                if data["signature_token"]!="v1:"+base64.b64encode(sig.encode("utf-8")).decode("ascii"):raise ValueError("signature changed; reconfirm")\n                if sig and not data["body_html"].endswith("<hr>"+text_html_block(sig)):raise ValueError("confirmed signature absent")\n                intent["body_html"]=data["body_html"]\n            payload=prepare(intent,parent)'),
      ('item["text"]=data["body"]','item["text"]=data["body"]\n                    item["format"]="html" if "body_html" in data else "plain"\n                    if "body_html" in data:item["body_html"]=data["body_html"]')
    ])

def erp(root):
    p=root/"app/Modules/Identity/Experience/Controllers/GretaAliasController.php"
    edit(p,[
      ('$keys = array_keys($data);\n        sort($keys);',
       '$keys = array_keys($data);\n        if (array_key_exists(\'body_html\',$data) || array_key_exists(\'signature_token\',$data)) {\n            abort_unless(is_string($data[\'body_html\'] ?? null) && strlen($data[\'body_html\']) <= 250000 && is_string($data[\'signature_token\'] ?? null) && strlen($data[\'signature_token\']) <= 5500,422);\n            $keys = array_values(array_diff($keys,[\'body_html\',\'signature_token\']));\n        }\n        sort($keys);')
    ])

def main():
    p=argparse.ArgumentParser()
    p.add_argument("role",choices=["generic","vita","erp"])
    p.add_argument("stage",type=Path)
    p.add_argument("--core",type=Path,default=Path(__file__).resolve().parents[1])
    args=p.parse_args()
    stage=args.stage.resolve()
    if not stage.is_dir() or "stage" not in stage.name.lower():
        raise ValueError("isolated stage directory required")
    if args.role=="erp":erp(stage)
    else:
        protocols(stage,args.core.resolve())
        (greta if args.role=="generic" else vita)(stage)
if __name__=="__main__":main()
