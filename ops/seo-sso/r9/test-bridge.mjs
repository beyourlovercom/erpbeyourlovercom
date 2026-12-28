import {verify,nonceStore,createHandler} from './bridge.mjs';import {createHash,createHmac} from 'node:crypto';import assert from 'node:assert/strict';import http from 'node:http';import {once} from 'node:events';
let key=Buffer.from('a'.repeat(64),'hex'),proof='b'.repeat(64),now=1798423200,store=nonceStore();
function signed(method,url,body,actor='17',nonce='c'.repeat(32),stamp=String(now)){
 const binding='d'.repeat(64),h=createHmac('sha256',key).update(['andy-seo-sso-r9',method,url,actor,binding,stamp,nonce,createHash('sha256').update(body).digest('hex')].join('\n')).digest('hex');
 return {'x-andy-seo-actor':actor,'x-andy-seo-binding':binding,'x-andy-seo-timestamp':stamp,'x-andy-seo-nonce':nonce,'x-andy-seo-signature':h};
}
const base={method:'GET',url:'/andy-content.php?section=keywords',body:Buffer.alloc(0),peer:'100.64.1.1',expectedPeer:'100.64.1.1',key,nonces:store,now};
let headers=signed(base.method,base.url,base.body);assert.equal(verify({...base,headers}).actor,'17');assert.equal(verify({...base,headers}),null); // replay
for(const [i,ch] of [{peer:'100.64.2.2'},{url:'/../config'},{url:'/a%2fb.php'},{url:'//bad'},{body:Buffer.from('x')},{method:'PUT'},{headers:{...headers,'x-andy-seo-actor':'99'}},{now:now+31}].entries())assert.equal(verify({...base,headers:signed(base.method,base.url,base.body,'17',i.toString(16).repeat(32)),...ch}),null);
let b=Buffer.from('andy_action=save_research');assert.equal(verify({...base,method:'POST',body:b,headers:signed('POST',base.url,b,'17','e'.repeat(32))}).actor,'17');
let captured;
const native=http.createServer((q,r)=>{captured=q.headers;r.writeHead(200,{'content-type':'text/plain','set-cookie':['ANDYSEO_NATIVE=abcdefghijklmnopqrstuv; Path=/; Secure']});r.end('native-ok')});native.listen(0,'127.0.0.1');await once(native,'listening');
const gw=http.createServer(createHandler({key,proof,expectedPeer:'127.0.0.1',nonces:nonceStore(),upstream:native.address().port}));gw.listen(0,'127.0.0.1');await once(gw,'listening');
const url='/andy-content.php?section=keywords',origin='http://127.0.0.1:'+gw.address().port;
let good=signed('GET',url,Buffer.alloc(0),'17','f'.repeat(32),String(Math.floor(Date.now()/1000)));
let r=await fetch(origin+url,{headers:{...good,'cookie':'ANDYSEO_NATIVE=abcdefghijklmnopqrstuv','X-Andy-R9-Actor':'9999','X-Andy-R9-Proof':'other'}});assert.equal(r.status,200);assert.equal(await r.text(),'native-ok');assert.equal(captured['x-andy-r9-actor'],'17');assert.equal(captured['x-andy-r9-proof'],proof);
assert.equal((await fetch(origin+url,{headers:good})).status,403);
assert.equal((await fetch(origin+url)).status,403);
gw.close();native.close();store.close();console.log('R9 signed bridge tests: PASS (valid, replay, peer, malformed, method, body, timestamp, identity spoof, private upstream headers)');
