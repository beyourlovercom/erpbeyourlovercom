import test from 'node:test';
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {versionedStaticCode,privateStaticHeaders,STATIC_CODE} from './static-cache.mjs';
const bytes=Buffer.from('/* native code */'), hash=createHash('sha256').update(bytes).digest('hex');
test('exact static code, GET status and MIME only',()=>{
 for(const path of STATIC_CODE){
  const h={'content-type':path.endsWith('css')?'text/css':'application/javascript'};
  assert.equal(versionedStaticCode(path+'?av='+hash,'GET',200,h),hash);
  for(const url of [path,path+'?v1',path+'?av='+hash+'&extra=1',path+'?av='+hash+'?other',path+'?av=bad'])assert.equal(versionedStaticCode(url,'GET',200,h),null);
  for(const method of ['HEAD','POST'])assert.equal(versionedStaticCode(path+'?av='+hash,method,200,h),null);
  for(const status of [302,304,401,403,404,500])assert.equal(versionedStaticCode(path+'?av='+hash,'GET',status,h),null);
  for(const headers of [{...h,'content-type':'text/html'},{...h,'set-cookie':['private']},{...h,'content-encoding':'gzip'}])assert.equal(versionedStaticCode(path+'?av='+hash,'GET',200,headers),null);
 }
 for(const path of ['/manifest.json','/custom_style.php','/custom_js.php','/andy-content.php','/api/data.json','/images/private.jpg','/themes/andy/uploads/a.css','/js/unknown.js'])assert.equal(versionedStaticCode(path+'?av='+hash,'GET',200,{'content-type':'text/css'}),null);
});
test('verified content only, private browser cache and explicit no CDN cache',()=>{
 const h=privateStaticHeaders(hash,bytes);
 assert.equal(h['cache-control'],'private, max-age=300, immutable');
 assert.equal(h['cdn-cache-control'],'no-store');
 assert.equal(h['cloudflare-cdn-cache-control'],'no-store');
 assert.equal(h.vary,'Cookie');
 assert.equal(h.etag,'"sha256-'+hash+'"');
 assert.deepEqual(privateStaticHeaders(hash,Buffer.from('changed')), {});
});
