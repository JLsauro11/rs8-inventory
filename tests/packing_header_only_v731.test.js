'use strict';
const assert=require('node:assert/strict');
require('../assets/receipt_parser_v617.js');
require('../assets/receipt_reference_v617.js');
const spatial=require('../assets/receipt_spatial_v618.js');
const counter=require('../assets/receipt_count_v619.js');
function fixture(n,total,products,ref='IF987654'){
 const cells=[],words=[],width=612,height=792;
 function cell(text,x,y,w,h=9){
   cells.push({text,x0:x,x1:x+w,y,h});
   for(const m of text.matchAll(/\S+/g))words.push({text:m[0],confidence:100,bbox:{x0:x+w*m.index/text.length,x1:x+w*(m.index+m[0].length)/text.length,y0:y-h/2,y1:y+h/2}});
 }
 cell('Packing Slip',376,69,157,28);cell(ref,376,101,69,16);cell('Example Company',40,118,80);cell('TO-EXAMPLE-001234',376,118,90);
 cell('17 Sample Street',40,134,90);cell('Example City',40,143,60);cell('12/01/2026',376,134,48);
 if(products.length){
   cell('Ship From',40,196,40,8);cell('Ship To',310,196,30,8);
   cell('Item',40,270,19,8);cell('Shipped',474,270,32,8);cell('Units',516,270,22,8);
   products.forEach((r,i)=>{const y=290+i*29;cell(r.name,40,y+2.25,130);cell(r.name,40,y+13.5,125);const q=r.qty.toLocaleString('en-US');cell(q,506-q.length*5,y,q.length*5);cell('pc',516,y,10);});
 }
 cell(n+' of '+total,36,742,21,8);
 const lines=new Map();for(const c of cells){const y=Math.round(c.y/4)*4;if(!lines.has(y))lines.set(y,[]);lines.get(y).push(c);}
 const text=[...lines].sort((a,b)=>a[0]-b[0]).map(([,cs])=>cs.sort((a,b)=>a.x0-b.x0).map(c=>c.text).join(' ')).join('\n');
 return {cells,words,width,height,text,digital:true};
}
function run(){
 const products=[{id:1,name:'Example Product Alpha',qty:125},{id:2,name:'Example Product Beta',qty:9}];
 const first=fixture(1,2,products),last=fixture(2,2,[]);
 assert.throws(()=>spatial.parsePdfPages([first,last],products,counter),/page 2/);
 const candidates=spatial.packingHeaderOnlyCandidates([first,last]);assert.equal(candidates.length,1);assert.equal(candidates[0].index,1);
 const white=()=>new Uint8ClampedArray(first.width*first.height*4).fill(255);
 const a=white(),b=white();a[(100*first.width+100)*4]=b[(100*first.width+100)*4]=0;
 assert.ok(spatial.packingHeaderOnlyRaster(a,b,first.width,first.height,candidates[0]));
 b[(400*first.width+200)*4]=0;
 assert.equal(spatial.packingHeaderOnlyRaster(a,b,first.width,first.height,candidates[0]),false,'image-only product content cannot pass');
 b[(400*first.width+200)*4]=255;b[(100*first.width+100)*4]=50;
 assert.equal(spatial.packingHeaderOnlyRaster(a,b,first.width,first.height,candidates[0]),false,'changed header image cannot pass');
 last.headerOnlyVerified=true;
 const result=spatial.parsePdfPages([first,last],products,counter);
 assert.deepEqual(result.pageCounts,[2,0]);assert.deepEqual(result.headerOnlyPages,[2]);assert.deepEqual(result.countedPages,[1]);
 assert.deepEqual(result.parsed.rows.map(r=>r.qty),[125,9]);
 assert.equal(result.count.count,2);
 const changed=fixture(2,2,[],'IF987655');changed.headerOnlyVerified=true;
 assert.throws(()=>spatial.parsePdfPages([first,changed],products,counter),/Different Packing Slip/);
 const extra={...last,cells:[...last.cells,{text:'Unclassified product',x0:40,x1:180,y:380,h:9}]};
 assert.throws(()=>spatial.parsePdfPages([first,extra],products,counter),/page 2/);
 assert.throws(()=>spatial.parsePdfPages([first,{...last,digital:false}],products,counter),/page 2/);
 assert.throws(()=>spatial.parsePdfPages([first],products,counter),/page numbers/);
 const third=fixture(3,3,products),middle=fixture(2,3,[]);middle.headerOnlyVerified=true;
 assert.equal(spatial.packingHeaderOnlyCandidates([fixture(1,3,products),middle,third]).length,0);
 assert.throws(()=>spatial.parsePdfPages([fixture(1,3,products),middle,third],products,counter),/page 2/);
 console.log('PASS: verified header-only pages, raster content guard, changed reference, unknown cells, scanned and missing pages');
}
run();
