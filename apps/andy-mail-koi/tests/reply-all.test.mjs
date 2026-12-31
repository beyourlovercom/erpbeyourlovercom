import {test} from 'node:test'
import assert from 'node:assert/strict'
import { canonicalReplyAll, hasAdditionalReplyRecipients, missingReplyAllCc } from '../apps/web/src/lib/reply-all.ts'
const account={id:'a'.repeat(32),email:'generic@example.invalid',bylSenderAddress:'sender@example.invalid',access:{canSend:true},bylComposeCapabilities:{multipleRecipients:true}}
const email={id:account.id+'~'+'b'.repeat(32)+'~inbox',accountId:account.id,bylReplyTarget:'buyer@example.invalid',bylReplyAll:['buyer@example.invalid','CC@example.invalid','cc@example.invalid','generic@example.invalid','SENDER@example.invalid']}
test('canonical target and distinct additional only, no self or BCC inference',()=>{
 const result=canonicalReplyAll(email,account)
 assert.deepEqual(result,{sourceId:email.id,accountId:account.id,to:'buyer@example.invalid',cc:['CC@example.invalid']})
})
test('Vita, Greta, no permission, wrong source/account and malformed evidence fail closed',()=>{
 for(const a of [{...account,bylComposeCapabilities:{multipleRecipients:false}},{...account,bylComposeCapabilities:{multipleRecipients:true,aliasOnly:true}},{...account,access:{canSend:false}},{...account,id:'c'.repeat(32)}])assert.equal(canonicalReplyAll(email,a),null)
 for(const e of [{...email,bylReplyTarget:null},{...email,bylReplyTarget:'generic@example.invalid'},{...email,bylReplyAll:['buyer@example.invalid','not-valid']},{...email,bylReplyAll:['buyer@example.invalid']},{...email,id:email.id.replace('inbox','sent')},{...email,id:'c'.repeat(32)+'~'+'b'.repeat(32)+'~inbox'}])assert.equal(canonicalReplyAll(e,account),null)
})
test('existing extra recipient or BCC protected against quick overwrite',()=>{
 assert.equal(hasAdditionalReplyRecipients({to:'buyer@example.invalid'},'buyer@example.invalid'),false)
 for(const d of [{to:'buyer@example.invalid,CC@example.invalid'},{to:'buyer@example.invalid',cc:'CC@example.invalid'},{to:'buyer@example.invalid',bcc:'hidden@example.invalid'}])assert.equal(hasAdditionalReplyRecipients(d,'buyer@example.invalid'),true)
})
test('explicit merge preserves existing To/CC/BCC and adds only missing verified CC',()=>{
 const p=canonicalReplyAll(email,account)
 assert.deepEqual(missingReplyAllCc(p,{to:'buyer@example.invalid',cc:'old@example.invalid',bcc:'hidden@example.invalid'}),['CC@example.invalid'])
 assert.deepEqual(missingReplyAllCc(p,{to:'buyer@example.invalid',bcc:'cc@example.invalid'}),[])
 assert.deepEqual(missingReplyAllCc(p,{to:'other@example.invalid'}),[])
})
