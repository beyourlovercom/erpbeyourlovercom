import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const template = readFileSync(new URL('./nginx-origin.conf.template', import.meta.url), 'utf8')

test('missing assets fail without consuming PHP-FPM', () => {
    assert.match(template, /location \^~ \/assets\/ \{\s*try_files \$uri =404;\s*\}/)
    assert.match(template, /location \^~ \/build\/assets\/ \{\s*try_files \$uri =404;/)
    assert.match(template, /location \/ \{\s*try_files \$uri \$uri\/ \/index\.php\?\$query_string;/)
})
test('only fingerprinted assets get immutable caching, preserving request correlation', () => {
    assert.match(template, /map \$uri \$erp_asset_cache_control \{/)
    assert.match(template, /max-age=31536000, immutable/)
    assert.match(template, /default "";/)
    const location=template.match(/location \^~ \/build\/assets\/ \{([^}]+)\}/)?.[1]??''
    assert.match(location, /add_header X-ERP-Request-ID \$erp_request_id always;/)
    assert.match(location, /add_header Cache-Control \$erp_asset_cache_control;/)
    assert.doesNotMatch(location, /add_header Cache-Control .*always/)
})
