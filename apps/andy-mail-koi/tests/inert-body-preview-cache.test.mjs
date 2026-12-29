import assert from 'node:assert/strict'
import test from 'node:test'
import { InertBodyPreviewCache, bodyPreviewScope } from '../apps/web/src/lib/inert-body-preview-cache.ts'
const a='a'.repeat(32), b='b'.repeat(32), id=a+'~'+b+'~inbox'
test('opaque source and actor scoped exactly',()=>{
 assert.equal(bodyPreviewScope('18',id),JSON.stringify(['18',a]))
 assert.notEqual(bodyPreviewScope('19',id),bodyPreviewScope('18',id))
 assert.notEqual(bodyPreviewScope('18',b+'~'+a+'~inbox'),bodyPreviewScope('18',id))
 assert.equal(bodyPreviewScope(null,id),null)
 assert.equal(bodyPreviewScope('18',id+'evil'),null)
})
test('LRU is bounded and reads do not extend expiry',()=>{
 const c=new InertBodyPreviewCache(60,2,100)
 c.put('a','A',0);c.put('b','B',1);assert.equal(c.get('a',20)?.html,'A')
 c.put('c','C',21);assert.equal(c.get('b',21),null)
 assert.equal(c.get('a',59)?.expiresAt,60)
 assert.equal(c.get('a',60),null)
 assert.equal(c.get('c',60)?.html,'C')
 c.clear();assert.equal(c.get('c',60),null)
})
test('strict byte budget and replacement eviction, oversize not cached',()=>{
 const c=new InertBodyPreviewCache(100,12,12)
 c.put('a','123',0);c.put('b','456',0);c.put('c','789',0)
 assert.equal(c.get('a',1),null)
 c.put('b','1234567',1);assert.equal(c.get('b',1),null)
 assert.equal(c.get('c',1)?.html,'789')
 c.put('d','',1);assert.equal(c.get('d',1),null)
})
