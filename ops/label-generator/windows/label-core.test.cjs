'use strict'

const assert = require('assert')
const fs = require('fs')
const os = require('os')
const path = require('path')
const zlib = require('zlib')
const test = require('node:test')
const {
  buildSvg,
  buildArtworkHtml,
  verifyArtworkCoverage,
  encodeCode128B,
  safeLabelSku,
  writeExactPdfFromPng,
  wrapVisual,
} = require('./label-core.cjs')

test('Code128B emits start, data, checksum and stop', () => {
  assert.deepStrictEqual(encodeCode128B('A'), [104, 33, 34, 106])
  const encoded = encodeCode128B('TEST-001')
  assert.strictEqual(encoded[0], 104)
  assert.strictEqual(encoded.at(-1), 106)
})

test('label sku is filesystem-safe and barcode-safe', () => {
  assert.strictEqual(safeLabelSku('Pillow-grey'), 'Pillow-grey')
  assert.throws(() => safeLabelSku('bad/sku'))
  assert.throws(() => safeLabelSku('蓝标'))
})

test('Chinese description wraps without requiring spaces', () => {
  const lines = wrapVisual('磁吸穿戴裸机玫红色成品APP款用于海外仓蓝标', 16, 2)
  assert.ok(lines.length >= 1)
  assert.ok(lines.length <= 2)
  assert.ok(lines[0].length > 0)
})
test('SVG contract is 50x30 mm and uses system fonts', () => {
  const svg = buildSvg('C549A', '磁吸穿戴裸机玫红色成品 APP款')
  assert.match(svg, /width="50mm"/)
  assert.match(svg, /height="30mm"/)
  assert.match(svg, /Arial,Segoe UI,sans-serif/)
  assert.match(svg, /C549A/)
  assert.match(svg, /<rect x="/)
})

function crc32(buffer) {
  let crc = 0xffffffff
  for (const byte of buffer) {
    crc ^= byte
    for (let bit = 0; bit < 8; bit += 1) crc = (crc >>> 1) ^ (0xedb88320 & -(crc & 1))
  }
  return (crc ^ 0xffffffff) >>> 0
}

function pngChunk(type, data) {
  const typeBuffer = Buffer.from(type, 'ascii')
  const body = Buffer.concat([typeBuffer, data])
  const result = Buffer.alloc(12 + data.length)
  result.writeUInt32BE(data.length, 0)
  typeBuffer.copy(result, 4)
  data.copy(result, 8)
  result.writeUInt32BE(crc32(body), 8 + data.length)
  return result
}

function onePixelRgbPng() {
  const signature = Buffer.from([137, 80, 78, 71, 13, 10, 26, 10])
  const ihdr = Buffer.alloc(13)
  ihdr.writeUInt32BE(1, 0); ihdr.writeUInt32BE(1, 4)
  ihdr[8] = 8; ihdr[9] = 2
  const idat = zlib.deflateSync(Buffer.from([0, 255, 255, 255]))
  return Buffer.concat([signature, pngChunk('IHDR', ihdr), pngChunk('IDAT', idat), pngChunk('IEND', Buffer.alloc(0))])
}

test('exact PDF writes mathematical 50x30 mm MediaBox', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'byl-label-test-'))
  try {
    const png = path.join(dir, 'one.png')
    const pdf = path.join(dir, 'one.pdf')
    fs.writeFileSync(png, onePixelRgbPng())

    const result = writeExactPdfFromPng(png, pdf, 50, 30)
    assert.deepStrictEqual(result.page_mm, [50, 30])
    const body = fs.readFileSync(pdf).toString('latin1')
    assert.match(body, /MediaBox \[0 0 141\.73228346 85\.03937008\]/)
    assert.ok(fs.statSync(pdf).size > 500)
  } finally {
    fs.rmSync(dir, { recursive: true, force: true })
  }
})

test('artwork uses the full pixel viewport rather than CSS millimeters', () => {
  const html = buildArtworkHtml('VX723A', 'LIPPY')
  assert.match(html, /width:591px;height:354px/)
  assert.match(html, /svg\{display:block;width:100%;height:100%\}/)
  assert.match(html, /viewBox="0 0 500 300"/)
})
function barcodeFixture(full) {
  const w=591,h=354, stride=w*3
  const ihdr=Buffer.alloc(13)
  ihdr.writeUInt32BE(w,0);ihdr.writeUInt32BE(h,4);ihdr[8]=8;ihdr[9]=2
  const raw=Buffer.alloc((stride+1)*h,255)
  for(let y=0;y<h;y++)raw[y*(stride+1)]=0
  const left=full?95:20,right=full?495:170
  for(let y=30;y<100;y++)for(let x=left;x<right;x++)if(x%5<3)raw.fill(0,y*(stride+1)+1+x*3,y*(stride+1)+1+x*3+3)
  return Buffer.concat([Buffer.from([137,80,78,71,13,10,26,10]),pngChunk('IHDR',ihdr),pngChunk('IDAT',zlib.deflateSync(raw)),pngChunk('IEND',Buffer.alloc(0))])
}
test('pixel coverage guard rejects shrunken artwork',()=>{
  const dir=fs.mkdtempSync(path.join(os.tmpdir(),'byl-coverage-'))
  try{
    const p=path.join(dir,'label.png')
    fs.writeFileSync(p,barcodeFixture(false))
    assert.throws(()=>verifyArtworkCoverage(p),/not centered/)
    fs.writeFileSync(p,barcodeFixture(true))
    assert.ok(verifyArtworkCoverage(p).barcode_span>0.6)
  }finally{fs.rmSync(dir,{recursive:true,force:true})}
})

test('V2 blue label uses centered, enlarged text in all three lines',()=>{
  const svg=buildSvg('VX723A','LIPPY')
  assert.match(svg,/x="250" y="156" text-anchor="middle"[^>]*font-size="26"/)
  assert.match(svg,/x="250" y="210" text-anchor="middle"[^>]*font-size="44"/)
  assert.match(svg,/x="250" y="260" text-anchor="middle"[^>]*font-size="30"/)
  assert.match(svg,/<tspan x="250" dy="0">LIPPY/)
})
test('V2 long descriptions wrap centrally and do not truncate',()=>{
  const desc='NAUGHTY CLOCK GREEN DIGITAL VERSION WITH EXTRA LONG DESCRIPTION'
  const svg=buildSvg('VA617A-GREEN',desc)
  const lines=Array.from(svg.matchAll(/<tspan x="250" dy="(?:0|32)">(.*?)<\/tspan>/g),m=>m[1])
  assert.equal(lines.length,2)
  assert.equal(lines.join('').replace(/\s/g,''),desc.replace(/\s/g,''))
  assert.match(svg,/y="242" text-anchor="middle"/)
})

test('CA warehouse barcode is distinct from the visible ERP SKU',()=>{
  const svg=buildSvg('SF036C','Label','8000206334')
  assert.match(svg,/y="156"[^>]*>8000206334<\/text>/)
  assert.match(svg,/y="210"[^>]*>SF036C<\/text>/)
  assert.notEqual(svg.match(/<g fill="black">(.*?)<\/g>/)[1],buildSvg('SF036C','Label').match(/<g fill="black">(.*?)<\/g>/)[1])
  assert.throws(()=>buildSvg('SF036C','Label','SF036C'),/unconfirmed/)
})
