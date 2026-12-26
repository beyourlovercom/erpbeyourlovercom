"""Prepare (never install) two exact-version 007 source overlays in a NEW directory."""
import argparse
import hashlib
import json
from pathlib import Path

BASE={
    "support":{
        "mailbox_workspace.py":"dcf0420eb08d05ab751e1c8d9602f65e2f627b9ce7c54b0aa94e59228dc473f6",
        "service_api.py":"b3217303a39a20627dc6cd9d97c71f0b54074fcd327c733e20f97ed6bba2ba05",
    },
    "generic":{
        "mailbox_workspace.py":"d2a631b77fb110f45c4b8d7ed4485a3a88c30fec42d57a0ea71518571a1b1097",
        "service_api.py":"bddcec2f173a0699e0c18e46035cf4c8bf6692c7bdefacaec105cbfca388e9e7",
    }
}
def sha(data):return hashlib.sha256(data).hexdigest()
def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--kind",choices=BASE,required=True)
    parser.add_argument("--source",required=True,type=Path)
    parser.add_argument("--output",required=True,type=Path)
    options=parser.parse_args()
    source=options.source.resolve(strict=True);output=options.output.resolve()
    # Refuse source trees, descendants, existing paths and symlink inputs.
    if output.exists() or output.is_symlink() or output==source or source in output.parents:
        raise SystemExit("Output must be a new independent candidate directory.")
    files={}
    for fn,expected in BASE[options.kind].items():
        p=source/fn
        if not p.is_file() or p.is_symlink():raise SystemExit("Expected regular source file missing.")
        raw=p.read_bytes()
        if sha(raw)!=expected:raise SystemExit("Source changed; re-audit overlay compatibility before preparing.")
        files[fn]=raw.decode("utf-8").replace("\r\n","\n")
    canonical=(Path(__file__).resolve().parents[1]/"mailbox_workspace.py").read_text(encoding="utf-8")
    start=canonical.index("# This metadata cache")
    function=canonical[start:canonical.index("def outbox_page(",start)]
    s=files["mailbox_workspace.py"]
    s=s.replace("from protocols import message_preview","from protocols import message_preview, address",1)
    s=s.replace("from mail_store import checked_id","from mail_store import checked_id, MID, exact_mid\nfrom collections import OrderedDict\nfrom threading import Lock",1)
    predicate=" or include_ids is not None or has_attachments" if options.kind=="support" else ""
    old="read_ids=None, include_ids=None, has_attachments=False):" if options.kind=="support" else "read_ids=None):"
    new=old[:-2]+", conversation_anchor=None, reply_jobs=None, customer_context=None):"
    if s.count(old)!=1:raise SystemExit("Signature mismatch.")
    s=s.replace(old,new,1)
    marker="    query=query.strip().casefold()\n"
    body=f'''    if customer_context is not None:
        if folder!='all_mail' or query or read_ids is not None{predicate} or conversation_anchor is not None or reply_jobs is not None or sort!='desc':
            raise ValueError("customer query cannot mix folder predicates")
        return customer_search(store,actor,mailbox,customer_context,page,limit)
    if conversation_anchor is not None:
        if folder!='all_mail' or query or read_ids is not None{predicate} or sort!='desc':
            raise ValueError("conversation query cannot mix folder predicates")
        return conversation_search(store,actor,mailbox,conversation_anchor,page,limit,reply_jobs)
    if reply_jobs is not None:raise ValueError("receipt links require a conversation anchor")
'''
    if s.count(marker)!=1:raise SystemExit("Search marker mismatch.")
    s=s.replace(marker,body+marker,1);i=s.index("def outbox_page(");files["mailbox_workspace.py"]=s[:i]+function+s[i:]
    s=files["service_api.py"];old='("read_ids","include_ids","has_attachments"))' if options.kind=="support" else '("read_ids",))'
    new=old[:-2]+(',"conversation_anchor","reply_jobs","customer_context"))' if options.kind=="support" else '"conversation_anchor","reply_jobs","customer_context"))')
    if s.count(old)!=1:raise SystemExit("Signed API marker mismatch.")
    files["service_api.py"]=s.replace(old,new,1)
    for fn,s in files.items():compile(s,fn,"exec")
    output.mkdir(parents=False,exist_ok=False)
    hashes={}
    for fn,s in files.items():
        p=output/fn;p.write_text(s,encoding="utf-8");hashes[fn]=sha(p.read_bytes())
    manifest={"kind":options.kind,"base_sha256":BASE[options.kind],"candidate_sha256":hashes,"installed":False}
    (output/"candidate-manifest.json").write_text(json.dumps(manifest,indent=2),encoding="utf-8")
    print(json.dumps(manifest))
if __name__=="__main__":main()
