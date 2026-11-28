'use strict';
/* v6.88 - Number of distinct Packing Slip product rows, not OCR lines or shipped PCS. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const parser=require('../assets/receipt_parser_v617.js');
const spatial=require('../assets/receipt_spatial_v618.js');
const column=require('../assets/receipt_count_v619.js');
let checked=0;
const test=(label,cb)=>{cb();checked++;console.log('PASS '+label);};
const products=[{id:13,name:'Rs8 Cutting Fluid'},
 {id:14,name:'Rs8 Eco Scooter Synt. Performance 10w-40 1 Liter'},
 {id:15,name:'Rs8 Eco Scooter Synt. Performance 10w-40 800ml'},
 {id:16,name:'Rs8 Jet Spray Cvt Cleaner Degreaser 650ml x24s'},
 {id:17,name:'Ultra 40 Synthetic Performance 15W-40 1L'}];
const if005254=['RS8 Moto Corp','Packing Slip','IF005254','TO-RS8-000486','11/12/2026',
 'Ship To','OPC Santiago Warehouse','Date Phone','11/12/2026',
 'Item Ordered Units Shipped','Rs8 Cutting Fluid 2 pc 2','Rs8 Cutting Fluid',
 'up n l7 I vy','11/12/26','1 of 1','IF005254'].join('\n');
function word(text,x,y,width,confidence=95){
 return {text:String(text),confidence,bbox:{x0:x,y0:y,x1:x+(width||Math.max(12,text.length*8)),y1:y+15}};
}
function packingWords(rows,addNoise=true){
 const words=[word('Item',55,100),word('Ordered',400,100),word('Units',490,100),word('Shipped',600,100)];
 for(let i=0;i<rows.length;i++){
  const r=rows[i],y=145+i*65;
  words.push(word(r.name,55,y,Math.max(95,r.name.length*6)),
    word(r.ordered,420,y),word(r.unit,500,y,35),word(r.shipped,605,y),
    word(r.name,55,y+19,Math.max(95,r.name.length*6)));
 }
 if(addNoise)words.push(word('JESSA',590,550,75),word('11',610,570,20),word('12',610,590,20),
   word('26',610,610,20),word('1',610,735,20),word('IF005254',40,745,115));
 return {words};
}
test('IF005254: one physical row, 2 PCS, no signature or barcode ghost rows',()=>{
 const parsed=parser.getRows(if005254,products,'packing_slip');
 assert.equal(parsed.rows.length,1);
 assert.equal(parsed.rows[0].sourceName,'Rs8 Cutting Fluid');
 assert.equal(parsed.rows[0].qty,2);
 assert.equal(parsed.rows[0].unit,'pcs');
 assert.equal(parsed.rows[0].factor,1);
});
test('Unknown product with 1 unit row is ONE manually matched product',()=>{
 const t=if005254.replaceAll('Rs8 Cutting Fluid','Example Custom Product Name');
 const parsed=parser.getRows(t,products,'packing_slip');
 assert.equal(parsed.rows.length,1);
 assert.equal(parsed.rows[0].productId,'');
 assert.equal(parsed.rows[0].qty,2);
});
test('Damaged Packing Slip heading AND no complete cell: never fall back to free text products',()=>{
 const text='PACKING SLIP IF005254\nRS8 Cutting Fluid\nup n l7 I vy\n11/12/26\n1 of 1';
 const parsed=parser.getRows(text,products,'packing_slip');
 assert.equal(parsed.rows.length,0);
 assert.equal(parsed.mayBeIncomplete,true);
});
test('No readable Units/Shipped row: do not manufacture product from signature',()=>{
 const parsed=parser.getRows(if005254.replace('Rs8 Cutting Fluid 2 pc 2','').replace('Rs8 Cutting Fluid',''),products,'packing_slip');
 assert.equal(parsed.rows.length,0);
 assert.equal(parsed.mayBeIncomplete,true);
});
test('Ordered and unit with unreadable Shipped stays one row requiring quantity verification',()=>{
 const text=if005254.replace('Rs8 Cutting Fluid 2 pc 2','Rs8 Cutting Fluid 2 pc');
 const parsed=parser.getRows(text,products,'packing_slip');
 assert.equal(parsed.rows.length,1);
 assert.equal(parsed.rows[0].qty,null);
 assert.equal(parsed.rows[0].quantityNeedsReview,true);
});
test('Printed duplicate name is a subtitle, not a distinct Packing Slip product',()=>{
 const parsed=parser.getRows(if005254+'\nRs8 Cutting Fluid',products,'packing_slip');
 assert.equal(parsed.rows.length,1);
});
test('Two identical product rows with actual separate Shipped cells remain TWO',()=>{
 const text=if005254.replace('up n l7 I vy','Rs8 Cutting Fluid 3 pc 3\nRs8 Cutting Fluid\nup n l7 I vy');
 const rows=parser.getRows(text,products,'packing_slip').rows;
 assert.equal(rows.length,2);
 assert.deepEqual(rows.map(r=>r.qty),[2,3]);
});
test('IF004991 multi-product bx(12), bx(24): distinct unit rows, no copied subtitles',()=>{
 const t=['Packing Slip','IF004991','TO-RDSPD-000301','Item Ordered Units Shipped',
  'Rs8 Eco Scooter Synt. Performance 10w-40 1 Liter 100 bx (12) 100',
  'Rs8 Eco Scooter Synt. Performance 10w-40 1 Liter',
  'Rs8 Eco Scooter Synt. Performance 10w-40 800ml 100 bx (12) 100',
  'Rs8 Eco Scooter Synt. Performance 10w-40 800ml',
  'Rs8 Jet Spray Cvt Cleaner Degreaser 650ml x24s 50 bx (24) 50',
  'Rs8 Jet Spray Cvt Cleaner Degreaser 650ml x24s',
  'Ultra 40 Synthetic Performance 15W-40 1L 100 bx (12) 100',
  'Ultra 40 Synthetic Performance 15W-40 1L',
  'JESSA MAE ISLA','1 of 1'].join('\n');
 const parsed=parser.getRows(t,products,'packing_slip');
 assert.equal(parsed.rows.length,4);
 assert.deepEqual(parsed.rows.map(r=>r.qty),[100,100,50,100]);
 assert.deepEqual(parsed.rows.map(r=>r.factor),[12,12,24,12]);
});
test('Positioned table: pc unit = 1 row, signature/date digits do not add rows',()=>{
 const data=packingWords([{name:'Rs8 Cutting Fluid',ordered:'2',unit:'pc',shipped:'2'}]);
 const count=column.detect(data,'packing_slip');
 const parsed=spatial.parseWords(data,products);
 assert.equal(count.count,1);
 assert.equal(parsed.rows.length,1);
 assert.equal(parsed.rows[0].qty,2);
 assert.equal(parsed.rows[0].unit,'pcs');
 assert.equal(parsed.rows[0].sourceName,'Rs8 Cutting Fluid');
});
test('Positioned multi-row pack slips count each unit row, not shipped totals or subtitles',()=>{
 const data=packingWords([
  {name:'Rs8 Eco Scooter Synt. Performance 10w-40 1 Liter',ordered:'100',unit:'bx',shipped:'100'},
  {name:'Rs8 Eco Scooter Synt. Performance 10w-40 800ml',ordered:'100',unit:'bx',shipped:'100'},
  {name:'Rs8 Jet Spray Cvt Cleaner Degreaser 650ml x24s',ordered:'50',unit:'bx',shipped:'50'},
  {name:'Ultra 40 Synthetic Performance 15W-40 1L',ordered:'100',unit:'bx',shipped:'100'}]);
 const count=column.detect(data,'packing_slip');
 const parsed=spatial.parseWords(data,products);
 assert.equal(count.count,4);
 assert.equal(parsed.rows.length,4);
});
test('Cache busters and crop include high-position one-item table on sparse slips',()=>{
 const layout=fs.readFileSync(path.join(__dirname,'../app/layout.php'),'utf8');
 for(const js of ['receipt_parser_v617.js','receipt_spatial_v618.js','receipt_count_v619.js'])
   assert(layout.includes(js+'?v=6.88'),js+' OCR parser cache busting');
 assert(layout.includes('receipt_v611.js?v=7.00'),'receipt widget cache busting');
 const scan=fs.readFileSync(path.join(__dirname,'../assets/receipt_v611.js'),'utf8');
 assert(scan.includes("scanPhotoTable(selected,'packing_slip')"));
 assert(scan.includes('isPacking?.16:.28'));
});
console.log(`Completed ${checked} Packing Slip row regression tests.`);
