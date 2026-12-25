"""Patch only an isolated copy of the known production Greta overlay. Never runs the service."""
from pathlib import Path
import argparse, json, py_compile
def once(text, old, new):
    if text.count(old)!=1: raise ValueError('overlay anchor mismatch')
    return text.replace(old,new,1)
def transform_runtime(text):
    text=once(text,'from greta_alias_view import GretaReadView\n','from greta_alias_view import GretaReadView\nfrom greta_andy_read import GretaAndyRead\n')
    text=once(text,'        self.greta_smtp=smtp\n',"""        self.greta_andy_read = GretaAndyRead(store,w.mailbox,w.actor,delegate,enabled=True) if config.get('greta_andy_read_enabled') is True and self.greta is not None else None
        self.greta_smtp=smtp
""")
    return once(text,'                suffix=path[len(prefix):]\n',"""                suffix=path[len(prefix):]
                if suffix.startswith('andy-read/'):
                    if method != 'GET' or self.greta_andy_read is None or actor != self.greta.actor:
                        raise PermissionError()
                    return 200,self.greta_andy_read.get(actor,suffix[len('andy-read/'):])
""")
def transform_validator(text):
    return once(text,'def validate_config(c):\n',"""def validate_config(c):
    if 'greta_andy_read_enabled' in c:
        if (c['greta_andy_read_enabled'] is not True or c.get('mode') != 'workspace'
            or c.get('approved_address') != 'andy@beyourlover.com' or 'greta_actor' not in c):
            raise ValueError('explicit Greta Andy archive read permission required')
        validate_config({k:v for k,v in c.items() if k != 'greta_andy_read_enabled'})
        return c
""")
def stage(src,dest,module):
    dest.mkdir(parents=True,exist_ok=False)
    for name, transform in [('workspace_runtime.py',transform_runtime),('windows_service_simple.py',transform_validator)]:
        p=dest/name;p.write_text(transform((src/name).read_text(encoding='utf-8-sig')),encoding='utf-8')
        py_compile.compile(str(p),doraise=True)
    p=dest/'greta_andy_read.py';p.write_bytes(module.read_bytes());py_compile.compile(str(p),doraise=True)
if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('source',type=Path);parser.add_argument('destination',type=Path)
    parser.add_argument('module',type=Path);a=parser.parse_args()
    if a.destination.resolve()==a.source.resolve() or a.source.resolve() in a.destination.resolve().parents:
        raise ValueError('isolated output required')
    stage(a.source,a.destination,a.module)
