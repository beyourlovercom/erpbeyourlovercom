import test from 'node:test';
import assert from 'node:assert/strict';
import https from 'node:https';
import { createHash, createHmac, randomUUID, timingSafeEqual } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { AndyAppAccessClient } from './client.mjs';

test('private client validates exact HMAC, identity, TLS, response scope and expiry', async t => {
    const dir = mkdtempSync(path.join(tmpdir(), 'andy-policy-test-'));
    const key = path.join(dir, 'test-key.pem');
    const cert = path.join(dir, 'test-ca.pem');
    execFileSync('openssl', ['req','-x509','-newkey','rsa:2048','-nodes','-keyout',key,'-out',cert,'-days','1','-subj','/CN=localhost','-addext','subjectAltName=IP:127.0.0.1,DNS:localhost'], { stdio: 'ignore' });
    const ca = readFileSync(cert);
    const keys = {seo:'12'.repeat(32), analytics:'34'.repeat(32)};
    const seen = new Set();
    let mode='allow';
    let calls=0;
    const server = https.createServer({key:readFileSync(key),cert:ca}, (req,res) => {
        let raw=[];
        req.on('data', c=>raw.push(c));
        req.on('end',()=> {
            try{
                calls++;
                const bytes=Buffer.concat(raw),body=JSON.parse(bytes);
                assert.equal(req.method,'POST');
                assert.equal(req.url,'/internal/andy-app-access/check');
                assert.equal(req.headers.cookie,undefined);
                assert.equal(req.headers.authorization,undefined);
                assert.equal(body.identity,'owner@example.invalid');
                assert.equal(body.erp_user_id,7);
                assert(/^[a-f0-9]{32}$/.test(body.nonce));
                assert(!seen.has(body.nonce));
                seen.add(body.nonce);
                const canonical=['andy-app-access-v1','POST',req.url,body.app,String(body.issued_at),body.nonce,createHash('sha256').update(bytes).digest('hex')].join('\n');
                const expected=createHmac('sha256',Buffer.from(keys[body.app],'hex')).update(canonical).digest();
                const got=Buffer.from(req.headers['x-andy-app-signature'],'hex');
                assert.equal(expected.length,got.length);
                assert(timingSafeEqual(expected,got));
                if(mode==='timeout')return;
                if(mode==='redirect'){res.writeHead(302,{location:'https://outside.invalid/'});return res.end();}
                if(mode==='server-failure'){res.writeHead(503);return res.end();}
                if(mode==='overlong'){res.writeHead(200);return res.end('x'.repeat(9000));}
                if(mode==='malformed'){res.writeHead(200);return res.end('{broken');}
                const out={allow:mode!=='deny',app:mode==='wrong-app'?'analytics':body.app,erp_user_id:mode==='wrong-id'?8:body.erp_user_id,decision_id:randomUUID(),expires_at:new Date(Date.now()+(mode==='expired'?-1000:mode==='long-lived'?60000:5000)).toISOString()};
                res.writeHead(200,{'content-type':'application/json'});res.end(JSON.stringify(out));
            }catch(e){res.writeHead(500);res.end();t.diagnostic(e.message);}
        });
    });
    await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
    const origin='https://127.0.0.1:'+server.address().port;
    t.after(()=>{server.closeAllConnections();server.close();rmSync(dir,{recursive:true,force:true});});
    const client=(app='seo',trust=ca)=>new AndyAppAccessClient({origin,app,erpUserId:7,identity:'owner@example.invalid',keyHex:keys[app],ca:trust,timeoutMs:300});
    assert.equal((await client().check()).allow,true);
    assert.equal((await client('analytics').check()).allow,true);
    for(const n of ['deny','wrong-app','wrong-id','expired','long-lived','malformed','overlong','redirect','server-failure','timeout']){
        mode=n;
        assert.equal((await client().check()).allow,false,n);
    }
    mode='allow';
    assert.equal((await client('seo',undefined).check()).allow,true); // default argument deliberately selects the test CA.
    const untrusted=new AndyAppAccessClient({origin,app:'seo',erpUserId:7,identity:'owner@example.invalid',keyHex:keys.seo,timeoutMs:300});
    assert.equal((await untrusted.check()).allow,false);
    assert(calls>=13);
    assert.throws(()=>new AndyAppAccessClient({origin:'http://127.0.0.1',app:'seo',erpUserId:7,identity:'owner@example.invalid',keyHex:keys.seo}));
    assert.throws(()=>new AndyAppAccessClient({origin:origin+'/user-supplied',app:'seo',erpUserId:7,identity:'owner@example.invalid',keyHex:keys.seo}));
});
