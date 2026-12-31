import assert from 'node:assert/strict'
import fs from 'node:fs'
import {resolve} from 'node:path'
import { fileURLToPath } from 'node:url'
const root=resolve(fileURLToPath(new URL('../apps/web/dist/', import.meta.url)))
const scope=process.argv[2]==='vita'?'/vita/':'/'
const html=fs.readFileSync(resolve(root,'index.html'),'utf8')
for (const m of html.matchAll(/(?:src|href)="(\/[^"]+)"/g)) {
  assert.ok(m[1].startsWith(scope), 'static entry escaped release scope')
  if(scope==='/') assert.ok(!m[1].startsWith('/vita/'),'ordinary release path changed')
  assert.ok(fs.existsSync(resolve(root,m[1].slice(scope.length))), 'referenced dist file missing')
}
const manifest=JSON.parse(fs.readFileSync(resolve(root,'manifest.webmanifest'),'utf8'))
assert.equal(new URL(manifest.start_url,'https://mail.example'+scope+'manifest.webmanifest').pathname,scope)
assert.equal(new URL(manifest.scope,'https://mail.example'+scope+'manifest.webmanifest').pathname,scope)
for(const icon of manifest.icons) assert.equal(new URL(icon.src,'https://mail.example'+scope+'manifest.webmanifest').pathname,scope+'icon.svg')
console.log(scope+' assets and manifest isolated')
