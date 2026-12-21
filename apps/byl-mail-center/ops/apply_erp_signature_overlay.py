"""Preserve Greta's existing authorized sender/queue; switch new UI drafts to
the single ERP-managed signature. Only explicit isolated stage paths accepted.
"""
import argparse
from pathlib import Path

def edit(path,replacements):
    source=path.read_text(encoding="utf-8")
    for old,new in replacements:
        if source.count(old)!=1:raise ValueError("unexpected overlay source "+path.name+" / "+old[:60])
        source=source.replace(old,new)
    path.write_text(source,encoding="utf-8")

def generic(stage):
    edit(stage/"greta_compose.py",[
        ('("to","subject","reply_to","body_html","signature_token"))','("to","subject","reply_to","body_html","signature_token","erp_signature"))'),
        ('if ("body_html" in data)!=("signature_token" in data):raise ValueError("confirmed HTML signature required")',
         'erp_signature=data.get("erp_signature",False)\n        if "erp_signature" in data and (erp_signature is not True or "body_html" not in data or "signature_token" in data):raise ValueError("invalid ERP signature intent")\n        if not erp_signature and (("body_html" in data)!=("signature_token" in data)):raise ValueError("confirmed HTML signature required")'),
        ('set(data)-{"body_html","signature_token"}','set(data)-{"body_html","signature_token","erp_signature"}'),
        ('("body_html","signature_token"))','("body_html","signature_token","erp_signature"))'),
        ('sig=self._signature(c)\n            intent={"to":to,"subject":subject,"body":body+("\\n\\n"+sig if sig else "")}\n            if "body_html" in data:',
         'sig="" if erp_signature else self._signature(c)\n            intent={"to":to,"subject":subject,"body":body+("\\n\\n"+sig if sig else "")}\n            if erp_signature:\n                intent["body_html"]=data["body_html"]\n            elif "body_html" in data:'),
    ])

def erp(stage):
    path=stage/"app/Modules/Identity/Experience/Controllers/GretaAliasController.php"
    edit(path,[
        ("        if (array_key_exists('body_html',$data) || array_key_exists('signature_token',$data)) {",
         "        if (array_key_exists('erp_signature',$data)) {\n            abort_unless($data['erp_signature'] === true && is_string($data['body_html'] ?? null) && strlen($data['body_html']) <= 250000 && !array_key_exists('signature_token',$data),422);\n            $keys = array_values(array_diff($keys,['body_html','erp_signature']));\n        } elseif (array_key_exists('body_html',$data) || array_key_exists('signature_token',$data)) {"),
        ('''        $post = $request->isMethod('POST');
        $data = $post ? $request->json()->all() : [];
        if ($post) {
            if (array_key_exists('signature', $data) && $data['signature'] === null) {
                $data['signature'] = '';
            }
            abort_unless(array_keys($data) === ['signature'] && is_string($data['signature'])
                && strlen($data['signature']) <= 4096 && ! str_contains($data['signature'], "\\0"), 422);
        }

        return response()->json($this->query($request, 'signature', $post ? 'POST' : 'GET', $data))
            ->header('Cache-Control', 'private, no-store');''',
         '''        // Legacy route is no longer a separate signature writer.
        abort_if($request->isMethod('POST'),409,'请在邮箱配置中统一管理签名。');
        $signature=app(\\App\\Modules\\Identity\\Application\\MailSignatureService::class)->current($request->user(),'greta');
        return response()->json(['signature'=>$signature['text']])->header('Cache-Control','private, no-store');''')
    ])

if __name__=="__main__":
    p=argparse.ArgumentParser();p.add_argument("role",choices=["generic","erp"]);p.add_argument("stage",type=Path)
    a=p.parse_args();stage=a.stage.resolve()
    if not stage.is_dir() or "stage" not in stage.name.lower():raise ValueError("isolated stage directory required")
    (generic if a.role=="generic" else erp)(stage)
