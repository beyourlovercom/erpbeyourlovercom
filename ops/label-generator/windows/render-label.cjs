'use strict'

const fs = require('fs')
const os = require('os')
const path = require('path')
const { execFileSync } = require('child_process')
const { pathToFileURL } = require('url')
const { buildArtworkHtml, verifyArtworkCoverage, ARTWORK_WIDTH, ARTWORK_HEIGHT, safeLabelSku, writeExactPdfFromPng } = require('./label-core.cjs')

function argument(name) {
  const index = process.argv.indexOf(name)
  return index >= 0 ? process.argv[index + 1] : null
}

const sku = safeLabelSku(argument('--sku'))
const description = String(argument('--description') || sku).trim()
const barcodeValue = argument('--warehouse-barcode')
const pngPath = argument('--png')
const pdfPath = argument('--pdf')
const chrome = argument('--chrome')

if (!pngPath || !pdfPath || !chrome) {
  throw new Error('usage: render-label.cjs --sku X --description Y --png out.png --pdf out.pdf --chrome chrome.exe')
}

for (const output of [pngPath, pdfPath]) {
  fs.mkdirSync(path.dirname(output), { recursive: true })
}

const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'byl-blue-label-'))
const htmlPath = path.join(tempDir, 'label.html')
const html = buildArtworkHtml(sku, description, barcodeValue)

try {
  fs.writeFileSync(htmlPath, html, 'utf8')
  const url = pathToFileURL(htmlPath).href

  execFileSync(chrome, [
    '--headless=new',
    '--user-data-dir=' + path.join(tempDir, 'profile'),
    '--no-first-run',
    '--no-default-browser-check',
    '--disable-background-mode',
    '--disable-gpu',
    '--no-sandbox',
    '--hide-scrollbars',
    '--force-device-scale-factor=1',
    '--window-size=' + ARTWORK_WIDTH + ',' + ARTWORK_HEIGHT,
    `--screenshot=${pngPath}`,
    url,
  ], { stdio: 'pipe', timeout: 60000, windowsHide: true })

  const coverage = verifyArtworkCoverage(pngPath)
  const pdf = writeExactPdfFromPng(pngPath, pdfPath, 50, 30)
  const result = {
    label_sku: sku,
    barcode_value: barcodeValue ?? sku,
    description,
    image_px: pdf.image_px,
    ...coverage,
    page_mm: pdf.page_mm,
    page_pt: pdf.page_pt,
    png_bytes: fs.statSync(pngPath).size,
    pdf_bytes: fs.statSync(pdfPath).size,
  }

  if (result.image_px[0] !== ARTWORK_WIDTH || result.image_px[1] !== ARTWORK_HEIGHT) {
    throw new Error(`unexpected artwork size: ${result.image_px.join('x')}`)
  }

  process.stdout.write(JSON.stringify(result))
} finally {
  try { fs.rmSync(tempDir, { recursive: true, force: true, maxRetries: 5, retryDelay: 300 }) } catch (cleanup) { process.stderr.write('LABEL_RENDER_CLEANUP_WARNING '+cleanup.code+'\n') }
}
