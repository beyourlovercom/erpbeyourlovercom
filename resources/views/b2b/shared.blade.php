<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer"><meta name="csrf-token" content="{{ csrf_token() }}"><title>Partner price list</title>
<style>body{font:14px/1.5 system-ui,sans-serif;color:#243145;background:#f7f8fa;margin:0}main{max-width:1200px;margin:20px auto;padding:18px;background:white;border:1px solid #e1e6ed;border-radius:8px}h1{font-size:21px;margin:0 0 8px}p{color:#64748b}section{overflow:auto}table{border-collapse:collapse;width:100%;font-size:13px}th,td{padding:10px;border-bottom:1px solid #e1e6ed;vertical-align:top;text-align:left;white-space:pre-wrap;min-width:80px}th{background:#f1f4f8}td:nth-child(2){min-width:180px}#fees{margin:15px 0}#status{padding:10px}#meta{font-size:12px}button{border:1px solid #cbd5e1;border-radius:5px;padding:8px 12px;background:white}</style></head>
<body><main><h1 id="title">Partner price list</h1><p id="meta"></p><p id="status">Loading approved prices…</p><section><table id="table" hidden><thead></thead><tbody></tbody></table></section><section id="fees"></section></main>
<script nonce="{{ $nonce }}">
let sequence=0;
async function loadApprovedList(){
 const request=++sequence;
 const token=location.hash.slice(1);
 const table=document.getElementById('table');
 table.hidden=true;table.tHead.replaceChildren();table.tBodies[0].replaceChildren();
 document.getElementById('fees').textContent='';
 document.getElementById('title').textContent='Partner price list';
 document.getElementById('meta').textContent='';
 const status=document.getElementById('status');status.textContent='Loading approved prices…';
 if(!/^[a-f0-9]{64}$/.test(token)){status.textContent='Invalid or expired access link.';return}
 try{
  const response=await fetch('/b2b/shared/data',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify({token}),cache:'no-store',credentials:'same-origin'});
  if(!response.ok)throw Error('Unavailable');
  const d=await response.json();if(request!==sequence)return;document.getElementById('title').textContent=d.title+' · Price list';
  document.getElementById('meta').textContent='Approved version '+d.version+' · USD · '+d.published_at;
  const header=document.createElement('tr');
  function append(row,value,tag='td'){const cell=document.createElement(tag);cell.textContent=value===null||value===undefined||value===''?'—':String(value);row.appendChild(cell)}
  ['SKU','Product','Brand','Unit price (USD)','Specifications','Features',...d.warehouses.map(w=>w.name)].forEach(x=>append(header,x,'th'));table.tHead.appendChild(header);
  for(const r of d.rows){const row=document.createElement('tr');[r.sku,r.name,r.brand,r.unit_price,r.specifications,r.features,...d.warehouses.map(w=>r.stock[String(w.id)])].forEach(x=>append(row,x));table.tBodies[0].appendChild(row)}
  table.hidden=false;status.textContent=d.rows.length?'':'No available approved products.';
  if(d.fees){const f=d.fees;document.getElementById('fees').textContent='Dropshipping standard service fee (USD/order): 1–99 units $'+f.tier_1+'; 100–299 $'+f.tier_2+'; 300–499 $'+f.tier_3+'; 500+ $'+f.tier_4+'. '+(f.promotion_enabled?'Promotional fee $'+f.promotion_price+'/order. ':'')+'Shipping: actual invoiced amount; estimated $'+f.estimated_shipping+'/order if unmatched. Effective month: '+f.effective_month;}
 }catch(e){if(request!==sequence)return;status.textContent='Invalid, expired or revoked access link. Please contact your sales representative.'}
}
window.addEventListener('hashchange',loadApprovedList);void loadApprovedList();
</script></body></html>
