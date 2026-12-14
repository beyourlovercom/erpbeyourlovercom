import fs from 'node:fs'
import path from 'node:path'
import ts from 'typescript'
import {fileURLToPath} from 'node:url'

const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..')
const baselineFile=path.join(root,'ops/production/grid-default-visible-baseline.json')
const helperNames=new Set(['stockCol','costCol','clearanceCol','shipmentCol','warehouseDomainCol'])
const property=(object,name)=>object.properties.find(p=>ts.isPropertyAssignment(p)&&(p.name.getText().replace(/^['"]|['"]$/g,'')===name))?.initializer
const literal=(node)=>node&&(ts.isStringLiteral(node)||ts.isNoSubstitutionTemplateLiteral(node))?node.text:null
const hidden=(obj)=>obj&&ts.isObjectLiteralExpression(obj)&&(
 property(obj,'hide')?.kind===ts.SyntaxKind.TrueKeyword ||
 property(obj,'initialHide')?.kind===ts.SyntaxKind.TrueKeyword ||
 property(obj,'defaultVisible')?.kind===ts.SyntaxKind.FalseKeyword
)

export function visibleCandidates(source,filename){
 const found=new Set()
 const native=source.includes('useAccountGridPreferences')||source.includes('GridColumnDefinition')
 const isGrid=native||/\b(?:GlobalGrid|OmsGrid|GlobalGridTemplates|KolModuleGrid|ColDef|GridFieldMeta)\b/.test(source)
 if(!isGrid)return []
 const scripts=filename.endsWith('.vue')?[...source.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/gi)].map(m=>m[1]):[source]
 for(const code of scripts){
  const tree=ts.createSourceFile(filename+'.ts',code,ts.ScriptTarget.Latest,true,ts.ScriptKind.TS)
  function visit(n){
   if(ts.isObjectLiteralExpression(n)&&!hidden(n)){
    const id=property(n,'colId')??property(n,'field')
    if(id&&property(n,'headerName'))found.add('grid:'+(literal(id)??id.getText().replace(/\s+/g,' ')))
    if(native&&property(n,'key')&&property(n,'label')){
     const key=property(n,'key')
     found.add('native:'+(literal(key)??key.getText().replace(/\s+/g,' ')))
    }
   }
   if(ts.isCallExpression(n)&&ts.isIdentifier(n.expression)&&helperNames.has(n.expression.text)&&!hidden(n.arguments[4])){
    const id=literal(n.arguments[0])
    if(id!==null)found.add('grid:'+id)
   }
   ts.forEachChild(n,visit)
  }
  visit(tree)
 }
 return [...found].sort()
}

function files(dir){
 return fs.readdirSync(dir,{withFileTypes:true}).flatMap(e=>{
  const p=path.join(dir,e.name)
  return e.isDirectory()?files(p):e.isFile()&&/\.(vue|ts)$/.test(e.name)&&!/(\.test|\.spec|\.d)\.ts$/.test(e.name)?[p]:[]
 })
}
function inventory(){
 const out={}
 for(const file of [...files(path.join(root,'resources/js/Pages')),...files(path.join(root,'resources/js/Components'))].sort()){
  const rel=path.relative(root,file).split(path.sep).join('/')
  const fields=visibleCandidates(fs.readFileSync(file,'utf8'),rel)
  if(fields.length)out[rel]=fields
 }
 return out
}
if(process.argv[1]&&path.resolve(process.argv[1])===fileURLToPath(import.meta.url)){
 const current=inventory()
 if(process.argv.includes('--initial-baseline')){
  if(fs.existsSync(baselineFile))throw Error('Refusing to overwrite the approved baseline')
  fs.writeFileSync(baselineFile,JSON.stringify(current,null,2)+'\n',{flag:'wx'})
 }
 const baseline=JSON.parse(fs.readFileSync(baselineFile,'utf8'))
 const changes=Object.entries(current).flatMap(([file,ids])=>ids.filter(id=>!baseline[file]?.includes(id)).map(id=>file+' '+id))
 if(changes.length){console.error('New potentially default-visible grid fields. Declare hide:true / initialHide:true / defaultVisible:false, or obtain explicit Owner approval for a baseline change.\n'+changes.join('\n'));process.exitCode=1}
 else console.log('GRID_DEFAULT_VISIBLE_GUARD_PASS '+Object.values(current).reduce((n,ids)=>n+ids.length,0)+' declarations across '+Object.keys(current).length+' files')
}
