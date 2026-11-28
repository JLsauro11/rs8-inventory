'use strict';
/** Pure regression tests. Run: node tests/receipt_invoice_families_v655.test.js */
const assert=require('node:assert/strict');
const references=require('../assets/receipt_reference_v617.js');
const templates=require('../assets/receipt_templates_v635.js');
const dates=require('../assets/receipt_date_v623.js');
let checked=0;
function test(name,fn){fn();checked++;console.log('PASS '+name);}
const core=prefix=>[
 '#'+prefix, '10/20/2026', '12/27/2026',
 'Bill To', 'Viswamathan Viray', 'Ship To', 'KYM Motorcycle Parts And Accessories',
 'Terms Prepared By PO # Sales Rep Shipping Method Partner',
 'Quantity Item Options Unit Price Amount',
 '20 Rs8 Scooter Ultra Fully Synthetic PHP2,784.00 PHP55,680.00',
 '25 Rs8 Eco Line Synthetic Performance PHP1,872.00 PHP46,800.00',
 '30 Rs8 Eco Line Synthetic Performance PHP1,752.00 PHP52,560.00',
 'Subtotal PHP230,880.00'
].join('\n');
const one=core('INV-RS8-99667141631');
const two=core('INV-RDSPD-003041');
for(const [name,sample,expected] of [
 ['Image 1 INV-RS8',one,'INV-RS8-99667141631'],
 ['Image 2 INV-RDSPD',two,'INV-RDSPD-003041']
]){
 test(name+' exact reference',()=>assert.equal(references.extractReference(sample,'invoice').value,expected));
 test(name+' no suffix rewriting',()=>assert.equal(references.extractReference(sample,'invoice').suffix,expected.split('-').at(-1)));
 test(name+' type classification',()=>assert.equal(references.guessDocumentType(sample),'invoice'));
 test(name+' Upload layout',()=>assert.equal(templates.inspect(sample,'upload').variant,'digital_invoice'));
 test(name+' Take Photo layout',()=>assert.equal(templates.inspect(sample,'camera').variant,'digital_invoice'));
 test(name+' first issue date',()=>assert.equal(dates.extractDocumentDate(sample,'invoice',expected).value,'2026-10-20'));
 test(name+' first date even if reference argument absent',()=>assert.equal(dates.extractDocumentDate(sample,'invoice','').value,'2026-10-20'));
 test(name+' front-end format allowed',()=>assert(references.isInvoiceReference(expected)));
}
test('RS8 is not converted into RDSPD',()=>assert.notEqual(references.extractReference(one,'invoice').value,'INV-RDSPD-99667141631'));
test('Both invoice families can be repeated with same ID',()=>assert.equal(references.extractReference(one+'\n'+one,'invoice').ambiguous,false));
test('Conflicting invoice IDs rejected',()=>assert.equal(references.extractReference(one+'\n'+two,'invoice').ambiguous,true));
test('Conflicting invoice IDs fail layout',()=>assert.equal(templates.inspect(one+'\n'+two,'upload').allowed,false));
test('Explicit foreign invoice family rejected, even with proper table',()=>assert.equal(templates.inspect(core('INV-OTHER-004422'),'upload').allowed,false));
test('Explicit foreign and accepted family mixed rejected',()=>assert.equal(templates.inspect(one+'\nINV-OTHER-004422','camera').allowed,false));
test('Unrelated invoice prefix not recognized',()=>assert.equal(references.extractReference(core('INV-OTHER-004422'),'invoice').value,''));
for(const bad of ['INV-RS8-','INV-RS8-123','INV-RS8-1234567890123','INV-SR8-99991','INV-OTHER-1234','INV-RDSPD-12A45','INV-RS8-12 345']){
 test('Reject incomplete/malformed/unknown: '+bad,()=>assert.equal(references.isInvoiceReference(bad),false));
}
test('Leading zeros preserved',()=>assert.equal(references.extractReference(core('INV-RS8-00001234'),'invoice').value,'INV-RS8-00001234'));
test('Case-insensitive OCR family reads as canonical',()=>assert.equal(references.extractReference(one.toLowerCase(),'invoice').value,'INV-RS8-99667141631'));
test('No issue date: do not substitute later DUE DATE',()=>assert.equal(dates.extractDocumentDate('#INV-RS8-99667141631\nDUE DATE 12/27/2026\nQuantity Item Options Unit Price Amount','invoice','INV-RS8-99667141631').value,''));
test('Damaged issue date: do not use the later due date',()=>assert.equal(dates.extractDocumentDate('#INV-RS8-99667141631\n1Or202026\n12/27/2026\nBill To','invoice','INV-RS8-99667141631').value,''));
const printed='DELIVERY FORM\nDELIVERY RECEIPT NO.\n#INV-RDSPD-003041\nDUE DATE 12/27/2026\nTIME 10/20/2026\nBill To\nQuantity Item Unit Price Amount';
test('RDSPD printed Delivery Form camera allowed',()=>assert.equal(templates.inspect(printed,'camera').variant,'printed_delivery'));
test('RDSPD printed Delivery Form Upload forbidden',()=>assert.equal(templates.inspect(printed,'upload').allowed,false));
test('Printed Delivery Form TIME date, not DUE',()=>assert.equal(dates.extractDocumentDate(printed,'invoice','INV-RDSPD-003041').value,'2026-10-20'));
test('RS8 family cannot pretend to be printed Delivery Form',()=>assert.equal(templates.inspect(printed.replace('INV-RDSPD-','INV-RS8-'),'camera').allowed,false));
test('Printed Delivery Form ref validates RDSPD only',()=>{assert(references.isInvoiceReference('INV-RDSPD-003041',{printed:true}));assert.equal(references.isInvoiceReference('INV-RS8-99667141631',{printed:true}),false);});
const packing='PACKING SLIP\nIF004991\nTO-RDSPD-000301\n10/21/2026\nShip To Customer\nOrdered Units Shipped\n20 20 Rs8 Product';
test('Packing Slip type unchanged',()=>assert.equal(references.guessDocumentType(packing),'packing_slip'));
test('Packing Slip reference unchanged',()=>assert.equal(references.extractReference(packing,'packing_slip').value,'IF004991'));
test('Packing Slip template unchanged',()=>assert.equal(templates.inspect(packing,'upload').type,'packing_slip'));
test('Packing Slip TO-anchored date unchanged',()=>assert.equal(dates.extractDocumentDate(packing,'packing_slip','IF004991').value,'2026-10-21'));
console.log(`Completed ${checked} JS regression tests`);
