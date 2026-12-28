"""No real DB or native credentials: CLI fixture for PHP dispatch boundaries."""
import os, pathlib, tempfile, shutil, subprocess
from pathlib import Path
root=Path(__file__).resolve().parent
with tempfile.TemporaryDirectory(prefix='andy-seo-r9-fixture-') as temp:
    fixture=Path(temp)
    shutil.copytree(root/'fixture',fixture,dirs_exist_ok=True)
    shutil.copy(root/'dispatcher.r9.php',fixture/'__andy_dispatch.php')
    (fixture/'sessions').mkdir()
    for route in ('index','dashboard','andy-content','seo-plugins','keywords','alerts'):
        (fixture/f'{route}.php').write_text("<?php echo 'ROUTE:"+route+"';",encoding='utf8')
    base=dict(os.environ,URI='/',HOST_NAME='seo.beyourlover.com',ACTOR='17',BINDING='d'*64,PROOF='b'*64,ANDY_R9_UPSTREAM_PROOF='b'*64,MAP='1',NATIVE='1',METHOD='GET',ORIGIN='https://seo.beyourlover.com',POST_DATA='{}')
    checks=[
        ('first',{'NATIVE':'0'},'|HTTP=303|UID=7|BOUND=1'),
        ('page',{'URI':'/dashboard.php'},'ROUTE:dashboard|HTTP=200|UID=7|BOUND=1'),
        ('other-grant',{'NATIVE':'other-grant'},'|HTTP=303|UID=7|BOUND=1'),
        ('wrong-native',{'NATIVE':'wrong'},'|HTTP=303|UID=7|BOUND=1'),
        ('unsigned',{'PROOF':'c'*64},'|HTTP=403'),
        ('unmapped',{'ACTOR':'99'},'|HTTP=403'),
        ('duplicate',{'MAP':'2'},'|HTTP=403'),
        ('unexpected-real-site',{'EXTRA_SITE':'1'},'|HTTP=403'),
        ('site',{'URI':'/andy-content.php?andy_website_id=999999'},'|HTTP=403'),
        ('array',{'URI':'/andy-content.php?website_id%5B%5D=2'},'|HTTP=403'),
        ('valid-site',{'URI':'/andy-content.php?andy_website_id=2&section=keywords'},'ROUTE:andy-content|HTTP=200'),
        ('get-mutation',{'URI':'/keywords.php?sec=deleteall'},'|HTTP=403'),
        ('file',{'URI':'/config/sp-config.php'},'|HTTP=403'),
        ('post',{'URI':'/andy-content.php','METHOD':'POST','POST_DATA':'{"andy_action":"save_research","andy_website_id":"2"}'},'ROUTE:andy-content|HTTP=200'),
        ('read-alerts',{'URI':'/alerts.php','METHOD':'POST','POST_DATA':'{"sec":"fetch_alerts","view":"0"}'},'ROUTE:alerts|HTTP=200'),
        ('mutate-alerts',{'URI':'/alerts.php','METHOD':'POST','POST_DATA':'{"sec":"fetch_alerts","view":"1"}'},'|HTTP=403'),
        ('cross-origin',{'URI':'/andy-content.php','METHOD':'POST','POST_DATA':'{"andy_action":"save_research"}','ORIGIN':'https://untrusted.example'},'|HTTP=403'),
        ('first-post',{'URI':'/andy-content.php','METHOD':'POST','POST_DATA':'{"andy_action":"save_research"}','NATIVE':'0'},'|HTTP=409'),
        ('wrong-host',{'HOST_NAME':'erp.beyourlover.com'},'|HTTP=403'),
        ('plugin',{'URI':'/seo-plugins.php?pid=5&section=keywords'},'ROUTE:seo-plugins|HTTP=200'),
        ('unsafe-plugin-action',{'URI':'/seo-plugins.php?pid=5&action=get_plugin_object'},'|HTTP=403'),
        ('unsafe-dom-id',{'URI':'/index.php?sec=showdiv&div_id=%22bad'},'|HTTP=403'),
        ('plugin-other',{'URI':'/seo-plugins.php?pid=4'},'|HTTP=403'),
    ]
    for name,env,expected in checks:
        p=subprocess.run(['php','-d',f'session.save_path={fixture}/sessions',str(fixture/'harness.php')],env=base|env,capture_output=True,text=True)
        assert p.returncode==0 and expected in p.stdout,(name,p.returncode,p.stdout,p.stderr)
    print(f'R9 native PHP boundary: {len(checks)}/{len(checks)} PASS')
