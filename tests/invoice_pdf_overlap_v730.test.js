'use strict';
const assert=require('node:assert/strict');
require('../assets/receipt_parser_v617.js');
const invoice=require('../assets/receipt_invoice_v657.js');
const counter=require('../assets/receipt_count_v619.js');
function fixture(names,qty,{overlap=[],conflict=false,missing=false,offset=0}={}){
 const words=[],cells=[],header=145+offset;
 function cell(text,x,y,w,h=9){
   cells.push({text:String(text),x0:x,x1:x+w,y,h});
   for(const m of String(text).matchAll(/\S+/g))words.push({text:m[0],confidence:100,bbox:{x0:x+w*m.index/String(text).length,x1:x+w*(m.index+m[0].length)/String(text).length,y0:y-h/2,y1:y+h/2}});
 }
 cell('Quantity',45+offset,header,36,8);cell('Item',103+offset,header,20,8);
 cell('Options',350+offset,header,32,8);cell('Unit Price',440+offset,header,40,8);cell('Amount',538+offset,header,32,8);
 names.forEach((name,i)=>{
   const y=header+20+i*33;
   if(!missing||i!==1)cell(qty[i],64+offset,y,Math.max(5,String(qty[i]).length*5));
   cell(name,103+offset,y+2.25,Math.min(220,name.length*4.5));
   cell(conflict&&i===0?names[1]:name,103+offset,y+13.5,Math.min(215,name.length*4.2));
   cell('PHP9.00',450+offset,y,40);cell('PHP999.00',530+offset,y,48);
   if(overlap.includes(i)){
     cell('City warehouse address 1400',103+offset,y+2.45,130);
     cell('Philippines',103+offset,y+7,48);
   }
 });
 return {digital:true,words,cells,text:'Quantity Item Options Unit Price Amount\n'+names.map((n,i)=>qty[i]+' '+n+'\n'+n).join('\n')};
}
function run(){
 const names=['Example Engine Filter Large','Example Engine Filter Small','Example Belt Model 9','Example Engine Filter Large'];
 const qty=[7,250,3,14];
 const products=names.slice(0,3).map((name,i)=>({id:i+10,name}));
 const clean=fixture(names,qty);
 const baseline=invoice.parsePdfPages([clean],products,counter);
 assert.deepEqual(baseline.parsed.rows.map(r=>r.sourceName),names);
 const noisy=fixture(names,qty,{overlap:[0,2],offset:14});
 const out=invoice.parsePdfPages([clean,noisy],products,counter);
 assert.equal(out.count.count,8);assert.equal(out.parsed.rows.length,8);
 assert.deepEqual(out.parsed.rows.map(r=>r.sourceName),[...names,...names]);
 assert.deepEqual(out.parsed.rows.map(r=>r.qty),[...qty,...qty]);
 assert.deepEqual(out.parsed.rows.map(r=>r.productId),['10','11','12','10','10','11','12','10']);
 assert.equal(out.parsed.overlapRows,2);
 assert.ok(out.parsed.rows.every(r=>r.unit===''&&r.factor===null&&r.extractedFactor===null));
 assert.deepEqual(out.reviewPages,[]);
 const unknown=invoice.parsePdfPages([noisy],products.slice(1),counter);
 assert.equal(unknown.parsed.rows[0].sourceName,names[0]);assert.equal(unknown.parsed.rows[0].productId,'');
 assert.deepEqual(unknown.reviewPages,[1]);
 const conflict=invoice.parsePdfPages([fixture(names,qty,{overlap:[0],conflict:true})],products,counter);
 assert.equal(conflict.parsed.rows[0].productId,'');assert.equal(conflict.parsed.rows[0].productNeedsReview,true);
 assert.equal(conflict.parsed.rows[0].qty,7);assert.equal(conflict.parsed.rows.length,4);
 const absent=invoice.parsePdfPages([fixture(names,qty,{overlap:[0],missing:true})],products,counter);
 assert.equal(absent.parsed.rows.length,4);assert.equal(absent.parsed.rows[1].qty,null);
 assert.equal(absent.parsed.rows[1].quantityNeedsReview,true);
 const other=fixture(['Other Product Alpha','Other Product Beta'],[61,8],{overlap:[0],offset:38});
 const variant=invoice.parsePdfPages([other],[{id:91,name:'Other Product Alpha'},{id:92,name:'Other Product Beta'}],counter);
 assert.deepEqual(variant.parsed.rows.map(r=>r.qty),[61,8]);assert.deepEqual(variant.parsed.rows.map(r=>r.productId),['91','92']);
 const camera=invoice.parsePdfPages([{...noisy,digital:false}],products,counter);
 assert.equal(camera.parsed.overlapRows,0,'scanned images do not use digital raw-cell recovery');
 console.log('PASS: digital invoice overlap, repeated SKU rows, conflicting/unknown titles, missing quantity, shifted layout, packaging unchanged, OCR path unchanged');
}
run();
