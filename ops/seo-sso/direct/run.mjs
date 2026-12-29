import { readFileSync } from 'node:fs';
import { serve } from './direct-gateway.mjs';
if(process.argv.length!==3)throw Error('Usage: node run.mjs PRIVATE_CONFIG_JSON');
serve(JSON.parse(readFileSync(process.argv[2],'utf8')));
