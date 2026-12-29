import {createHash} from 'node:crypto';

// Exact audited SEO Panel code files only. Never include uploaded files, custom
// PHP/JSON, API, HTML, session data or an extension/prefix wildcard.
export const STATIC_CODE = Object.freeze([
 '/css/bootstrap.min.css','/jquery-ui/jquery-ui.min.css','/themes/andy/css/datepicker.css',
 '/css/fontawesome/css/all.min.css','/css/simplemde.min.css','/themes/andy/css/screen.css',
 '/themes/andy/css/screen_rtl.css','/js/jquery-3.3.1.min.js','/js/popper.min.js',
 '/js/bootstrap.min.js','/js/datepicker.js','/jquery-ui/jquery-ui.min.js','/js/loader.js',
 '/js/jquery.tablesorter.min.js','/js/simplemde.min.js','/js/tinymce/tinymce.min.js',
 '/js/common.js','/js/popup.js','/themes/andy/css/andy-native.css','/themes/andy/js/andy-native.js'
]);
const allowed = new Set(STATIC_CODE);
const VERSION = /^[a-f0-9]{64}$/;
export function versionedStaticCode(uri,method,status,headers){
 if(method!=='GET'||status!==200||headers['set-cookie']||headers['content-encoding'])return null;
 const [path,query,...extra]=uri.split('?');
 if(extra.length||!allowed.has(path)||!query?.startsWith('av=')||!VERSION.test(query.slice(3)))return null;
 const type=headers['content-type']??'';
 if(path.endsWith('.css')?!/^text\/css(?:;|$)/i.test(type):!/^(?:application|text)\/(?:javascript|x-javascript)(?:;|$)/i.test(type))return null;
 return query.slice(3);
}
export function privateStaticHeaders(digest,bytes){
 if(createHash('sha256').update(bytes).digest('hex')!==digest)return {};
 return {'cache-control':'private, max-age=300, immutable','cdn-cache-control':'no-store',
  'cloudflare-cdn-cache-control':'no-store','vary':'Cookie','etag':'"sha256-'+digest+'"'};
}
