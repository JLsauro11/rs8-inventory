'use strict';
const assert=require('node:assert/strict');
const parser=require('../assets/receipt_parser_v617.js');
const spatial=require('../assets/receipt_spatial_v618.js');
const counter=require('../assets/receipt_count_v619.js');
require('../assets/receipt_reference_v617.js');
function fixture(page,quantities,overlap=false){
  const header=page===1?270.1:129.6,first=header+20.05,cells=[],words=[],names=[];
  function cell(text,x,y,w,h=9){cells.push({text,x0:x,x1:x+w,y,h});for(const m of text.matchAll(/\S+/g))words.push({text:m[0],confidence:100,bbox:{x0:x+w*m.index/text.length,x1:x+w*(m.index+m[0].length)/text.length,y0:y-h/2,y1:y+h/2}});}
  cell('Item',40.8,header,19,8);cell('Shipped',474.32,header,31.98,8);cell('Units',516,header,21.18,8);
  quantities.forEach((qty,i)=>{const name='Example part model '+page+'-'+(i+1),y=first+i*28.95;
    names.push(name);cell(name,40.8,y+2.25,172);cell(name,40.8,y+13.5,165);
    const q=qty.toLocaleString('en-US');cell(q,506.3-q.length*5.1,y,q.length*5.1);cell('pc',516,y,9.85);});
  if(overlap){cell('Example City address 1400',40.8,first+2.45,106);cell('Philippines',40.8,first+11.45,46);}
  return {page:{text:'Packing Slip\nIF000001\nItem Shipped Units\n'+page+' of 2',cells,words,digital:true},names};
}
function run(){
  const a=fixture(1,[165,165,88,198,544,550,550,100,198,165,198,22,22,22,22]);
  const b=fixture(2,[220,533,64,5,110,1320,1430,110,308,308,308],true);
  const products=[...a.names,...b.names].map((name,i)=>({id:i+1,name}));
  const result=spatial.parsePdfPages([a.page,b.page],products,counter);
  assert.deepEqual(result.pageCounts,[15,11]);
  assert.equal(result.parsed.rows.length,26);
  assert.equal(result.parsed.rows.reduce((n,r)=>n+r.qty,0),7725);
  assert.deepEqual(result.parsed.rows.map(r=>r.sourceName),products.map(p=>p.name));
  assert.deepEqual(result.parsed.rows.map(r=>r.productId),products.map(p=>String(p.id)));
  assert.equal(result.parsed.rows[15].qty,220);
  assert.equal(result.parsed.rows[15].sourceName,b.names[0]);
  const unmatched=spatial.parsePdfPages([a.page,b.page],products.slice(0,15),counter);
  assert.equal(unmatched.parsed.rows.length,26);assert.equal(unmatched.parsed.unmatched,11);
  const missing={...b.page,cells:b.page.cells.filter(c=>c.text!=='220')};
  const partial=spatial.parsePdfPages([a.page,missing],products,counter);
  assert.equal(partial.parsed.rows.length,26);assert.equal(partial.parsed.rows[15].qty,null);assert.deepEqual(partial.reviewPages,[2]);
  assert.throws(()=>spatial.parsePdfPages([a.page],products,counter),/page numbers/);
  assert.throws(()=>spatial.parsePdfPages([a.page,{...b.page,text:b.page.text.replace('IF000001','IF000002')}],products,counter),/Different Packing Slip/);
  assert.throws(()=>spatial.parsePdfPages([a.page,{...b.page,cells:[],words:[]}],products,counter),/page 2/);
  const legacy={text:'Packing Slip\nIF000003\nItem Ordered Units Shipped\nExample legacy part 9 pc 4\nExample legacy part\n1 of 2',words:[],digital:true};
  const legacy2={...legacy,text:legacy.text.replace('1 of 2','2 of 2')};
  const old=spatial.parsePdfPages([legacy,legacy2],[{id:1,name:'Example legacy part'}],counter);
  assert.equal(old.parsed.rows.length,2);assert.deepEqual(old.parsed.rows.map(r=>r.qty),[4,4]);
  assert.equal(spatial.parsePdfPages([{...legacy,text:legacy.text.replace('1 of 2','1 of 1')}],[],counter),null);
  console.log('PASS: 26 rows, 7,725 PCS, overlap recovery, missing quantities, complete pages, different refs and legacy multi-page');
}
run();
