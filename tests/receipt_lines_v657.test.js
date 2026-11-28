'use strict';
/** v6.57: Quantity-row numbering and primary (bold) title alignment. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const parser=require('../assets/receipt_parser_v617.js');
const invoice=require('../assets/receipt_invoice_v657.js');
const counter=require('../assets/receipt_count_v619.js');
let checks=0;
function test(label,fn){fn();checks++;console.log('PASS '+label);}
const names=[
 'Rs8 Scooter Ultra Fully Synthetic Equipped With Nanomoly 10w - 1 Liter',
 'Rs8 Eco Line Synthetic Performance 20w-50 1 Liter',
 'Rs8 Eco Line Synthetic Performance 20w-50 800ml',
 'Rs8 Eco Scooter Synt. Performance 10w-40 1 Liter',
 'Rs8 Eco Scooter Synt. Performance 10w-40 800ml',
 'Nanomoly Shirt Giveaway Medium',
 'Nanomoly Shirt Giveaway Large',
 'Nanomoly Shirt Giveaway XL'
];
const products=names.map((name,i)=>({name,id:i+1}));
const qty=[20,25,30,20,20,5,5,4];
function word(text,x,y,confidence=96){const w=Math.max(8,Math.min(210,String(text).length*4));return {text:String(text),bbox:{x0:x,x1:x+w,y0:y,y1:y+10},confidence};}
function fixture(){
 const words=[word('Quantity',43,95),word('Item',100,95),word('Options',345,95),word('Price',460,95),word('Amount',530,95)];
 for(let k=0;k<8;k++){
   const y=120+k*36;
   words.push(word(qty[k],55,y));
   words.push(word(names[k],100,y));      // bold printed title
   words.push(word(names[k],100,y+13));   // regular duplicate subtitle
   words.push(word('PHP12,000.00',505,y));
 }
 words.push(word('Subtotal',430,431));
 return {words,text:'Quantity Item Options Unit Price Amount\n'+qty.map((v,i)=>`${v} ${names[i]}\n${names[i]}`).join('\n')+'\nSubtotal PHP230880'};
}
const expected=fixture();
test('8 visually numbered Quantity cells produce exactly 8 review rows',()=>{
 const result=invoice.parseWords(expected,products);
 assert.equal(result.rows.length,8);assert.equal(result.quantityCellsObserved,8);
 assert.equal(result.quantityCellsRecovered,0);
 assert.deepEqual(result.rows.map(r=>r.qty),qty);
 assert.deepEqual(result.rows.map(r=>r.sourceName),names);
});
test('Repeated plain subtitle never creates an extra SKU or overrides bold name',()=>{
 const result=invoice.parseWords(expected,products);
 assert.deepEqual(result.rows.map(r=>r.sourceName),names);
 assert(result.rows.every(r=>!r.sourceName.includes('PHP')));
});
test('Single bold title with different subtitle uses bold name only',()=>{
 const first=invoice.selectName([names[3],names[4]],products);
 assert.equal(first.name,names[3]);assert.equal(first.product.id,4);
});
test('Wrapped bold title combines its first two physical lines once',()=>{
 const a=word('Rs8 Scooter Ultra Fully Synthetic Equipped With',100,120);
 const b=word('Nanomoly 10w - 1 Liter',100,135);
 const c=word('Rs8 Scooter Ultra Fully Synthetic Equipped With',100,148);
 const data={words:[word('Quantity',43,95),word('Item',100,95),word('Options',345,95),
   word('20',55,120),a,b,c,word('Subtotal',430,185)]};
 const rows=invoice.parseWords(data,products).rows;
 assert.equal(rows.length,1);assert.equal(rows[0].sourceName,names[0]);
});
test('A damaged quantity glyph still marks its product row but quantity needs review',()=>{
 const sample=fixture();const number=sample.words.find(w=>w.text==='20'&&w.bbox.y0===120);
 number.text='20st';number.confidence=0;
 const result=invoice.parseWords(sample,products);
 assert.equal(result.rows.length,8);assert.equal(result.rows[0].qty,null);
 assert.equal(result.rows[0].quantityNeedsReview,true);
 assert.equal(result.rows[1].sourceName,names[1]);
});
test('All eight cells can be unreadable without losing eight review positions',()=>{
 const sample=fixture();sample.words.filter(w=>w.bbox.x0===55).forEach(w=>{w.text='?';w.confidence=0;});
 const result=invoice.parseWords(sample,products);
 assert.equal(result.rows.length,8);assert(result.rows.every(r=>r.qty===null));
});
test('If one numeric cell is completely missing, Item + Amount row baseline recovers an empty-quantity review row',()=>{
 for(const missing of [0,1,3,5,7]){
   const sample=fixture();const y=120+missing*36;
   sample.words=sample.words.filter(w=>!(w.bbox.x0===55&&w.bbox.y0===y));
   const result=invoice.parseWords(sample,products);
   assert.equal(result.rows.length,8,`missing row ${missing+1}`);
   assert.equal(result.rows[missing].qty,null);
   assert.equal(result.rows[missing].sourceName,names[missing]);
   assert.equal(result.quantityCellsRecovered,1);
 }
});
test('Without a Quantity cell AND without matching amount evidence, do not invent a row',()=>{
 const sample=fixture(),y=120+5*36;
 sample.words=sample.words.filter(w=>!(w.bbox.y0===y &&(w.bbox.x0===55||w.bbox.x0===505)));
 const result=invoice.parseWords(sample,products);
 assert.equal(result.rows.length,7);assert.equal(result.quantityCellsRecovered,0);
});
test('OCR pass with 8 quantity rows wins over a cleaner pass with 7',()=>{
 const original=fixture(),enhanced=fixture();
 enhanced.words=enhanced.words.filter(w=>w.bbox.y0!==120+5*36 || w.bbox.x0!==55);
 enhanced.words=enhanced.words.filter(w=>w.bbox.y0!==120+5*36 || w.bbox.x0!==505);
 const chosen=invoice.chooseBestScan([{name:'enhanced',data:enhanced},{name:'original',data:original}],products,counter);
 assert.equal(chosen.name,'original');assert.equal(chosen.parsed.rows.length,8);
 assert.equal(chosen.count.count,8);
});
test('When two different SKUs have the same description, distinct Quantity cells remain distinct',()=>{
 const sample=fixture();sample.words=sample.words.filter(w=>w.bbox.y0!==120+7*36 || w.bbox.x0!==100);
 sample.words.push(word(names[6],100,120+7*36));
 const result=invoice.parseWords(sample,products);
 assert.equal(result.rows.length,8);
 assert.equal(result.rows[6].sourceName,names[6]);assert.equal(result.rows[7].sourceName,names[6]);
});
test('Plain OCR text with eight Quantity-prefixed lines returns eight, not sixteen',()=>{
 const result=invoice.parseText(expected.text,products);
 assert.equal(result.rows.length,8);assert.deepEqual(result.rows.map(r=>r.qty),qty);
});
test('Damaged text-only quantity marker becomes blank, not an invented number',()=>{
 const src='Quantity Item Options Unit Price Amount\n20st '+names[0]+'\n'+names[0]+'\n25 '+names[1]+'\nSubtotal PHP1';
 const result=invoice.parseText(src,products);
 assert.equal(result.rows.length,2);assert.equal(result.rows[0].qty,null);
});
test('Real OCR table-only fixture preserves eight Quantity anchors and bold title order',()=>{
 const real=JSON.parse(fs.readFileSync(path.join(__dirname,'fixtures/invoice_rs8_table_ocr_v657.json'),'utf8'));
 const result=invoice.parseWords(real,products);
 assert.equal(result.rows.length,8);assert.equal(result.quantityCellsRecovered,0);
 assert.deepEqual(result.rows.map(r=>r.qty),[null,25,30,20,20,5,5,4]);
 assert(result.rows[5].sourceName.toLowerCase().includes('medium'));
 assert(result.rows[6].sourceName.toLowerCase().includes('large'));
 assert(result.rows[7].sourceName.toLowerCase().includes('xl'));
});
test('One real OCR quantity glyph removed: recovered from Item and Amount, 8 remain',()=>{
 const real=JSON.parse(fs.readFileSync(path.join(__dirname,'fixtures/invoice_rs8_table_ocr_v657.json'),'utf8'));
 real.words=real.words.filter(w=>!(w.bbox.x0===59&&w.bbox.y0===488));
 const result=invoice.parseWords(real,products);
 assert.equal(result.rows.length,8);assert.equal(result.quantityCellsRecovered,1);
 assert.equal(result.rows[5].qty,null);
});
test('Existing INV-RDSPD OCR table stays at 11 rows, without title/subtitle double-count',()=>{
 const sample=JSON.parse(fs.readFileSync(path.join(__dirname,'fixtures/invoice_rdspd_table_ocr_v657.json'),'utf8'));
 const result=invoice.parseWords(sample,products);
 assert.equal(result.rows.length,11);
 assert.equal(result.quantityCellsObserved,11);
});
test('Packing slip row extraction remains independent',()=>{
 const text='PACKING SLIP\nItem Ordered Units Shipped\n'+names[1]+' 20 PCS 20';
 assert(Array.isArray(parser.getRows(text,products,'packing_slip').rows));
});
console.log(`Completed ${checks} v6.57 invoice tests`);
