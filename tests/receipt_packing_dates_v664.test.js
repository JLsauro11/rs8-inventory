'use strict';
/** Regression tests for both Packing Slip transfer families, v6.64. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const ref=require('../assets/receipt_reference_v617.js');
const dates=require('../assets/receipt_date_v623.js');
const templates=require('../assets/receipt_templates_v635.js');
let count=0;
function test(name,fn){fn();count++;console.log('PASS '+name);}
const rs8=[
 'Packing Slip', 'IF004869','TO-RS8-000446','10/17/2026',
 'RS8 Moto Corp','Ship To','OPC Santiago Warehouse','Date Phone','10/17/2026',
 'Item Ordered Units Shipped',
 'Rs8 Eco Scooter Synt. Performance 10w-40 1 Liter 1,000 bx (12) 1,000',
 'Rs8 Eco Scooter Synt. Performance 10w-40 800ml 1,630 bx (12) 1,630'
].join('\n');
const rdspd=[
 'Packing Slip','IF004991','TO-RDSPD-000301','10/21/2026',
 'Redspeed Motoworkz OPC','Ship To','Santiago E-Commerce',
 'Date Phone','10/21/2026','Item Ordered Units Shipped',
 'Rs8 Eco Scooter Synt. Performance 10w-40 1 Liter 100 bx (12) 100',
 'Rs8 Eco Scooter Synt. Performance 10w-40 800ml 100 bx (12) 100'
].join('\n');
for(const [name,txt,reference,expected] of [
 ['Image 1 TO-RS8',rs8,'IF004869','2026-10-17'],
 ['Image 2 TO-RDSPD',rdspd,'IF004991','2026-10-21']
]){
 test(name+' official IF code recognized',()=>assert.equal(ref.extractReference(txt,'packing_slip').value,reference));
 test(name+' Upload template is Packing Slip',()=>assert.equal(templates.inspect(txt,'upload').type,'packing_slip'));
 test(name+' Take Photo template is Packing Slip',()=>assert.equal(templates.inspect(txt,'camera').type,'packing_slip'));
 test(name+' exact issue date detected',()=>assert.equal(dates.extractDocumentDate(txt,'packing_slip',reference).value,expected));
 test(name+' no manual fallback required',()=>assert.notEqual(dates.extractDocumentDate(txt,'packing_slip',reference).confidence,'none'));
}
test('OCR spaces around TO-RS8 characters work',()=>assert.equal(
 dates.extractDocumentDate(rs8.replace('TO-RS8-000446','T0 - R S 8 - 000446'),'packing_slip','IF004869').value,'2026-10-17'));
test('OCR B-for-8 in TO-RSB recognized with valid IF',()=>assert.equal(
 dates.extractDocumentDate(rs8.replace('TO-RS8-000446','TO-RSB-000446'),'packing_slip','IF004869').value,'2026-10-17'));
test('Date directly after TO marker on same line is recognized',()=>assert.equal(
 dates.extractDocumentDate(rs8.replace('TO-RS8-000446\n10/17/2026','TO-RS8-000446 10/17/2026'),'packing_slip','IF004869').value,'2026-10-17'));
test('Header-only OCR of TO-RS8 still detects date even without lower table',()=>assert.equal(
 dates.extractDocumentDate('Packing Slip\nIF004869\nTO-RS8-000446\n10/17/2026','packing_slip','IF004869').value,'2026-10-17'));
test('Focused TO-RS8 OCR rescues missing date from full scan',()=>assert.equal(
 dates.extractDocumentDate('PACKING SLIP\nIF004869\nTO-RS8-000446\nDate Phone','packing_slip','IF004869',
 {focusedHeader:'TO-RS8-000446\n10/17/2026'}).value,'2026-10-17'));
test('Labeled Date row rescues header date lost by image compression',()=>{
 const txt=rs8.replace('TO-RS8-000446\n10/17/2026','TO-RS8-000446');
 const result=dates.extractDocumentDate(txt,'packing_slip','IF004869');
 assert.equal(result.value,'2026-10-17');assert.equal(result.confidence,'review');
});
test('Labeled Date row rescues a damaged TO anchor but requires verified Packing Slip evidence',()=>{
 const txt=rs8.replace('TO-RS8-000446\n10/17/2026','Transfer no. obscured');
 assert.equal(dates.extractDocumentDate(txt,'packing_slip','IF004869').value,'2026-10-17');
 assert.equal(dates.extractDocumentDate(txt.replace('Packing Slip','Not a slip').replace('IF004869','???'),'packing_slip','').value,'');
});
test('Mismatched IF code still blocks date',()=>assert.equal(
 dates.extractDocumentDate(rs8,'packing_slip','IF004991').value,''));
test('Header date vs table date conflict blocks guess',()=>{
 const result=dates.extractDocumentDate(rs8.replace('Date Phone\n10/17/2026','Date Phone\n10/18/2026'),'packing_slip','IF004869');
 assert.equal(result.value,'');assert.equal(result.ambiguous,true);
});
test('Main vs focused conflicting dates block guess',()=>{
 const result=dates.extractDocumentDate(rs8,'packing_slip','IF004869',{focusedHeader:'TO-RS8-000446\n10/18/2026'});
 assert.equal(result.value,'');assert.equal(result.ambiguous,true);
});
test('Arbitrary standalone date without TO or labeled Date row rejected',()=>{
 const txt='PACKING SLIP\nIF004869\nIssued recently\n10/17/2026\nItem Ordered Units Shipped';
 assert.equal(dates.extractDocumentDate(txt,'packing_slip','IF004869').value,'');
});
test('Unsupported TO family without Date row rejected',()=>{
 const txt=rs8.replace('TO-RS8-000446','TO-OTHER-000446').replace('Date Phone\n10/17/2026','Date Phone');
 assert.equal(dates.extractDocumentDate(txt,'packing_slip','IF004869').value,'');
});
test('Date source hint explains both accepted TO prefixes',()=>{
 const source=fs.readFileSync(path.join(__dirname,'../app/receipt_v611.php'),'utf8');
 assert(source.includes('Packing Slip: date below TO-RS8 / TO-RDSPD'));
});
test('Focused header retry supports TO-RS8 family',()=>{
 const source=fs.readFileSync(path.join(__dirname,'../assets/receipt_v611.js'),'utf8');
 assert(source.includes('const transferMarker=combined.match'));
 assert(source.includes("?'TO-RDSPD':'TO-RS8'"));
});
console.log(`Completed ${count} Packing Slip family/date checks`);
