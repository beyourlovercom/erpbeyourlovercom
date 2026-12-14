import {test} from 'node:test'
import assert from 'node:assert/strict'
import {visibleCandidates} from './verify-grid-default-hidden.mjs'
test('new fields with omitted visibility or explicit visible defaults are detected',()=>{
 assert.deepEqual(visibleCandidates("import GlobalGrid from './GlobalGrid.vue'; const cols=[{colId:'new',headerName:'New'},{field:'visible',headerName:'Visible',hide:false},{colId:'hidden',headerName:'Hidden',initialHide:true}]",'Fixture.ts'),['grid:new','grid:visible'])
})
test('native and helper columns require explicit hidden defaults',()=>{
 assert.deepEqual(visibleCandidates("const defs:GridColumnDefinition<string>[]=[{key:'old',label:'Old'},{key:'new',label:'New',defaultVisible:false}]; const cols=[stockCol('new','New',80,r=>r.id),stockCol('hidden','Hidden',80,r=>r.id,{hide:true})]",'Fixture.ts'),['grid:new','native:old'])
})
