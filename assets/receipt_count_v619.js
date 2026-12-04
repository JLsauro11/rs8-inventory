'use strict';
/* v6.19: Source-column row counting for receipt-assisted intake.
 * The count means NUMBER OF DISTINCT PRODUCT ROWS, never SUM OF QUANTITIES.
 * Product line numbering is NOT needed. Operator still verifies all pages/lines.
 */
(function(root){
 const compact=s=>String(s||'').normalize('NFKC').toLowerCase().replace(/[^a-z0-9]+/g,'').trim();
 const label=s=>String(s||'').normalize('NFKC').toLowerCase().replace(/[^a-z0-9]+/g,' ').trim();
 function asWords(data){
   const raw=Array.isArray(data)?data:(root.RS8ReceiptSpatial?.wordsFromResult(data)||data?.words||[]);
   return raw.map(w=>{
     const b=w.bbox||w.box||{};
     const x0=Number(b.x0??b.left??w.left??w.x0),y0=Number(b.y0??b.top??w.top??w.y0);
     const x1=Number(b.x1??w.x1??(x0+Number(b.width??w.width))),y1=Number(b.y1??w.y1??(y0+Number(b.height??w.height)));
     return {text:String(w.text||w.word||'').trim(),x0,x1,y0,y1,x:(x0+x1)/2,y:(y0+y1)/2,confidence:Number(w.confidence??w.conf??100)};
   }).filter(w=>w.text&&[w.x0,w.y0,w.x1,w.y1].every(Number.isFinite)&&w.x1>w.x0&&w.y1>w.y0&&w.confidence>=35);
 }
 function groupY(words,tolerance){
   const groups=[];
   for(const w of [...words].sort((a,b)=>a.y-b.y||a.x-b.x)){
     let group=groups.find(g=>Math.abs(g.y-w.y)<=tolerance);
     if(!group){group={y:w.y,words:[]};groups.push(group);}
     group.words.push(w);
   }
   return groups;
 }
 function detect(input,type){
   const words=asWords(input);
   if(words.length<6)return null;
   const heights=words.map(w=>w.y1-w.y0).sort((a,b)=>a-b);
   const h=heights[Math.floor(heights.length/2)]||16;
   const threshold=Math.max(8,h*.70);
   if(type==='packing_slip'){
     const alternate=root.RS8ReceiptSpatial?.shippedFirstOcr(input,[]);
     if(alternate)return {count:alternate.rows.length,type:'packing_slip',basis:'Shipped / Units and repeated Item row evidence',confidence:alternate.mayBeIncomplete?'review':'high'};
     const headers={};
     for(const key of ['ordered','units','shipped'])headers[key]=words.filter(w=>compact(w.text)===key).sort((a,b)=>b.confidence-a.confidence)[0];
     if(!headers.units||!headers.shipped||Math.abs(headers.units.y-headers.shipped.y)>Math.max(22,h*2))return null;
     if(headers.units.x>=headers.shipped.x)return null;
     const orderedStart=headers.ordered?.x0??headers.units.x0-160;
     const unitStart=headers.units.x0-Math.max(15,h*.85);
     const shipStart=headers.shipped.x0-Math.max(20,h*1.3);
     const headerY=(headers.units.y+headers.shipped.y)/2;
     const body=words.filter(w=>w.y>headerY+h*.60);
     const leftHeader=words.filter(w=>w.y>headerY && w.x<orderedStart && /^(?:subtotal|total|prepared|signature|received)$/i.test(w.text));
     const footerY=leftHeader.length?Math.min(...leftHeader.map(w=>w.y)):Infinity;
     const unitItems=body.filter(w=>w.y<footerY && w.x>=unitStart && w.x<shipStart && /^(?:bx|box|boxes|pc|pcs|pieces|ea|each)$/i.test(w.text));
     const unitRows=groupY(unitItems,threshold);
     const shipItems=body.filter(w=>w.y<footerY && w.x>=shipStart && (w.x0<headers.shipped.x1+Math.max(100,h*4)) &&
       (/^\d{1,9}$/.test(w.text.replace(/,/g,'')) || /^[sS][oO0]$/.test(w.text)));
     const shippedRows=groupY(shipItems,threshold);
     if(!unitRows.length&&!shippedRows.length)return null;
     // A printed unit cell is primary row evidence. A stray date or page
     // number below the table (often in the rightmost Shipped column) is NOT
     // another item. Pair Shipped with Units by Y, not by total numeric count.
     const tolerance=Math.max(15,h*1.6);
     const shipHasProduct=(y)=>body.some(w=>w.y<footerY &&
       Math.abs(w.y-y)<=tolerance && w.x<orderedStart-Math.max(8,h*.3) &&
       /[a-z]{3}/i.test(w.text) && !/^(?:date|signature|prepared|received|total|page|phone)$/i.test(w.text));
     const extraShipped=shippedRows.filter(row=>
       !unitRows.some(unit=>Math.abs(unit.y-row.y)<=tolerance) && shipHasProduct(row.y));
     const count=unitRows.length+extraShipped.length;
     if(!count||count>250)return null;
     const matched=unitRows.filter(unit=>shippedRows.some(ship=>Math.abs(unit.y-ship.y)<=tolerance)).length;
     const basis=unitRows.length?'Units / verified Shipped rows':'Shipped + Item rows';
     const confidence=unitRows.length>0 && matched===unitRows.length && !extraShipped.length?'high':
       unitRows.length?'review':'low';
     return {count,type:'packing_slip',basis,confidence,unitsRows:unitRows.length,shippedRows:matched+extraShipped.length,
       note:'Count distinct rows with a Units or Shipped cell; NEVER add the Shipped quantities and NEVER use Ordered.'};
   }
   if(type==='invoice'){
     const head=words.filter(w=>/^(?:quantity|qty)$/i.test(compact(w.text)))
       .sort((a,b)=>b.confidence-a.confidence)[0];
     if(!head)return null;
     const near=words.filter(w=>Math.abs(w.y-head.y)<Math.max(22,h*2));
     const allHeaders=near.filter(w=>/^(?:item|description|options|price|amount|unit|rate|product)$/i.test(compact(w.text)));
     if(!allHeaders.length)return null; // Do not guess a Quantity column without a table header.
     const columns=allHeaders.filter(w=>Math.abs(w.x-head.x)>h).map(w=>w.x).sort((a,b)=>a-b);
     const right=columns.find(x=>x>head.x);
     const left=columns.filter(x=>x<head.x).at(-1);
     const minX=left===undefined?Math.max(0,head.x-Math.max(32,h*2)):(head.x+left)/2;
     const maxX=right===undefined?head.x+Math.max(48,h*2.5):(head.x+right)/2;
     const footers=words.filter(w=>w.y>head.y+h && /^(?:subtotal|total|tax|balance|grand)$/i.test(compact(w.text)));
     const stopY=footers.length?Math.min(...footers.map(w=>w.y)):Infinity;
     const values=words.filter(w=>w.y>head.y+h*.65 && w.y<stopY && w.x>=minX && w.x<maxX && /^\d{1,9}$/.test(w.text.replace(/,/g,'')));
     const rows=groupY(values,threshold);
     if(!rows.length||rows.length>250)return null;
     return {count:rows.length,type:'invoice',basis:'Quantity',confidence:'high',quantityRows:rows.length,
       note:'Count product rows with Quantity cells; never sum invoice quantities or use unit prices/amounts.'};
   }
   return null;
 }
 root.RS8ReceiptColumnCount={detect,asWords};
 if(typeof module==='object'&&module.exports)module.exports=root.RS8ReceiptColumnCount;
})(typeof window!=='undefined'?window:globalThis);
