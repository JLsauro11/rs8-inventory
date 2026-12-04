'use strict';
const assert=require('node:assert/strict');
const parser=require('../assets/receipt_parser_v617.js');
const spatial=require('../assets/receipt_spatial_v618.js');
const counter=require('../assets/receipt_count_v619.js');
const names=['Example Part 1000 Red','Example Part 1200 Red','Example Part 1200 Blue','Example Part 1000 Black','Example Part 1500 Black','Example Part 1000 Green','Example Part 1200 Green','Example Part 1500 Green','Example Part 1800 Green','Example Part 1200 White'];
const qty=[110,110,1190,550,550,1656,1430,1430,220,33];
const products=names.map((name,i)=>({id:i+1,name}));
function sample({missingFirst=false,omitFirst=false,missingQuantity=-1,conflict=-1,scale=1,shift=0}={}){
 const words=[];
 function w(text,x,y,width){words.push({text:String(text),confidence:95,bbox:{x0:x*scale+shift,x1:(x+width)*scale+shift,y0:y*scale,y1:(y+9)*scale}});}
 w('Item',48,311,21);w('Shipped',556,311,38);w('Units',606,311,22);
 for(let i=0;i<names.length;i++){
   if(omitFirst&&i===0)continue;
   const y=336+i*34;
   w(names[i],48,y+3,160);w(names[i],48,y+16,155);
   if(!(missingFirst&&i===0)){
     const q=(conflict===i?qty[i]+1:qty[i]).toLocaleString('en-US');
     if(i!==missingQuantity)w(q,594-q.length*5,y,q.length*5);
     w('pc',606,y,10);
   }
 }
 w('2 of 2',48,733,25);
 return {words,text:'Packing Slip\nIF123456\nItem Shipped Units\n'+names.map((n,i)=>n+' '+qty[i].toLocaleString('en-US')+' pc\n'+n).join('\n')};
}
function run(){
 const full=sample();
 const expected=spatial.parseWords(full,products);
 assert.equal(expected.rows.length,10);assert.deepEqual(expected.rows.map(r=>r.qty),qty);
 assert.deepEqual(expected.rows.map(r=>r.productId),products.map(p=>String(p.id)));
 assert.equal(expected.rows.reduce((n,r)=>n+r.qty,0),7279);
 assert.equal(expected.rows[0].sourceName,names[0]);assert.equal(expected.rows[0].qty,110);
 assert.equal(counter.detect(full,'packing_slip').count,10);
 const plain=parser.getRows(full.text,products,'packing_slip');
 assert.deepEqual(plain.rows.map(r=>r.qty),qty);assert.equal(plain.rows.length,10);
 const missing=spatial.parseWords(sample({missingFirst:true}),products);
 assert.equal(missing.rows.length,10);assert.equal(missing.rows[0].qty,null);assert.equal(missing.rows[0].sourceName,names[0]);assert.equal(missing.recoveredRows,1);
 assert.equal(spatial.parseWords(sample({missingQuantity:0}),products).rows[0].qty,null);
 const chosen=spatial.chooseShippedFirstScan([{name:'enhanced',data:sample({omitFirst:true})},{name:'focused',data:sample({scale:2.5,shift:13})}],products);
 assert.equal(chosen.parsed.rows.length,10);assert.deepEqual(chosen.parsed.rows.map(r=>r.qty),qty);
 const recovered=spatial.chooseShippedFirstScan([{name:'original',data:sample({missingFirst:true})},{name:'focused',data:full}],products);
 assert.equal(recovered.parsed.rows.length,10);assert.equal(recovered.parsed.rows[0].qty,110);
 const disputed=spatial.chooseShippedFirstScan([{name:'original',data:full},{name:'enhanced',data:sample({conflict:0})}],products);
 assert.equal(disputed.parsed.rows[0].qty,null);assert.equal(disputed.parsed.rows[0].quantityNeedsReview,true);
 const old=parser.getRows('Packing Slip\nItem Ordered Units Shipped\nExample Part 1000 Red 100 pc 4\nExample Part 1000 Red',products,'packing_slip');
 assert.equal(old.rows[0].qty,4);
 console.log('PASS: 10 rows / 7,279 PCS; first-row recovery, scale/offset, missing and conflicting values, existing column order');
}
run();
