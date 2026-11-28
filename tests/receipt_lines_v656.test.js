'use strict';
/** RS8 6.56: quantity-anchored Invoice scanning. Run from any directory with node. */
const assert=require('node:assert/strict');
const parser=require('../assets/receipt_parser_v617.js');
const invoice=require('../assets/receipt_invoice_v656.js');
let checked=0;
function test(label,fn){fn();checked++;console.log('PASS '+label);}
const names=[
  'Rs8 Scooter Ultra Fully Synthetic Equipped With Nanomoly 10w - 1 Liter',
  'Rs8 Eco Line Synthetic Performance 20w-50 1 Liter',
  'Rs8 Eco Line Synthetic Performance 20w-50 800ml',
  'Rs8 Eco Scooter Synt. Performance 10w-40 1 Liter',
  'Rs8 Eco Scooter Synt. Performance 10w-40 800ml',
  'Nanomoly Shirt Giveaway Medium',
  'Nanomoly Shirt Giveaway Large',
  'Nanomoly Shirt Giveaway XL',
  'Rs8 Coolant 1L x15s New',
  'Redspeed Tire Sealant 500ml X30',
  'Rs8 Jet Spray Cvt Cleaner Degreaser 450ml x24s',
  'Ultra 40 Synthetic Performance 15W-40 1L',
  'Rs8 Tarpaulin 44 Inch x 30 Inch'];
const products=names.map((name,i)=>({name,id:i+1}));
const eight=names.slice(0,8).map((name,i)=>({name,qty:[20,25,30,20,20,5,5,4][i]}));
const eleven=[2,3,4,8,9,10,11,6,7,5,12].map((idx,i)=>({name:names[idx],qty:[10,10,10,10,10,50,100,6,4,4,6][i]}));
function asText(rows){
 return ['Bill To','Ship To','Quantity Item Options Unit Price Amount',
  ...rows.flatMap(r=>[`${r.qty} ${r.name} PHP1,200.00 PHP12,000.00`,r.name]),
  'Subtotal PHP240,000.00','Tax Total PHP0.00','Total PHP240,000.00'].join('\n');
}
function word(t,x,y,confidence=95){const w=x>=100 && x<340?Math.min(150,Math.max(13,String(t).length*3)):Math.max(10,String(t).length*4);return {text:String(t),bbox:{x0:x,y0:y,x1:x+w,y1:y+10},confidence};}
function asWords(rows,fuzzyHeader=false,damage=[]){
 const words=[word(fuzzyHeader?'uantcy':'Quantity',43,95,fuzzyHeader?0:95),word(fuzzyHeader?'tem':'Item',100,95),
  word('Options',345,95),word('Price',460,95),word('Amount',530,95)];
 rows.forEach((r,i)=>{
  const y=120+i*36;
  words.push(word(damage[i]||r.qty,55,y,damage[i]?0:98));
  words.push(word(r.name,100,y));
  words.push(word(r.name,100,y+14)); // same printed SKU again as a subtitle
 });
 words.push(word('Subtotal',430,120+rows.length*36+15));
 return {text:asText(rows),words};
}
test('INV-RS8 text: eight distinct Quantity cells, not 16 titles/subtitles',()=>{
 const rows=invoice.parseText(asText(eight),products).rows;
 assert.equal(rows.length,8);assert.deepEqual(rows.map(r=>r.qty),[20,25,30,20,20,5,5,4]);
});
test('Main shared parser uses new invoice quantity anchors',()=>assert.equal(parser.getRows(asText(eight),products,'invoice').rows.length,8));
test('INV-RDSPD text: 11 physical rows',()=>assert.equal(invoice.parseText(asText(eleven),products).rows.length,11));
test('Positioned OCR: first quantity corrupted: keep 8 rows but qty null',()=>{
 const rows=invoice.parseWords(asWords(eight,false,{0:'20st'}),products).rows;
 assert.equal(rows.length,8);assert.equal(rows[0].qty,null);assert.equal(rows[0].quantityNeedsReview,true);
 assert.deepEqual(rows.slice(1).map(r=>r.qty),[25,30,20,20,5,5,4]);
});
test('Damaged heading and symbolic quantities: 11 rows, two manual-review qtys',()=>{
 const rows=invoice.parseWords(asWords(eleven,true,{7:'\u00a9',10:'\u00a9'}),products).rows;
 assert.equal(rows.length,11);assert.equal(rows[7].qty,null);assert.equal(rows[10].qty,null);
 assert.equal(rows.filter(r=>r.quantityNeedsReview).length,2);
});
test('Two real invoice lines for identical SKU must stay separate',()=>{
 const duplicate=[{name:names[0],qty:7},{name:names[0],qty:3}];
 assert.deepEqual(invoice.parseText(asText(duplicate),products).rows.map(r=>r.qty),[7,3]);
 assert.equal(invoice.parseWords(asWords(duplicate),products).rows.length,2);
});
test('Invoice numeric pricing, dates and subtitles are not distinct items',()=>{
 const list=invoice.parseText(asText(eight),products).rows;
 assert(!list.some(r=>/Subtotal|PHP|Tax/i.test(r.sourceName)));
 assert.equal(list.length,8);
});
test('No visible Quantity Item heading means no ungrounded row inference',()=>assert.equal(invoice.parseText('Bill To\nShip To\n20 Rs8 Scooter\nSubtotal 200',products),null));
test('Packing Slip parser unchanged',()=>{
 const parsed=parser.getRows('PACKING SLIP\nItem Ordered Units Shipped\nRs8 Eco Line Synthetic Performance 20w-50 1 Liter 20 PCS 20',products,'packing_slip');
 assert(parsed && Array.isArray(parsed.rows));
});
test('Frontend search helper is dependency-free and retains original select as submitted value',()=>{
 const js=require('node:fs').readFileSync(require('node:path').join(__dirname,'../assets/searchable_select_v656.js'),'utf8');
 assert(js.includes("wrapper.append(trigger,select,panel)"));
 assert(js.includes("new Event('change',{bubbles:true})"));
 assert(js.includes('MutationObserver'));assert(js.includes("inputType")===false);
});
console.log(`Completed ${checked} invoice and searchable select checks`);
