'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const read=name=>fs.readFileSync(path.join(__dirname,'..',name),'utf8');
const widget=read('app/receipt_v611.php');
const ocr=read('assets/receipt_v611.js');
const release=read('assets/releasing_entry_v628.js');
const intake=read('app/product_intake.php');
const detail=read('pages/releasing.php');
const layout=read('app/layout.php');
const date=require('../assets/receipt_date_v623.js');
assert.doesNotMatch(widget,/<\?php if\(\$direction==='receiving'\):\?>\s*<div class="rs8-receiving-doc-date"/,'Date field must not be receiving-only');
assert.match(widget,/<div class="rs8-receiving-doc-date">/,'Shared Document Date field exists');
assert.match(widget,/data-rs8-time-confirm/,'Manual fallback remains explicit');
assert.doesNotMatch(ocr,/if\(!uploadDate\?\.value && direction==='receiving'\)/,'Releasing receives date validation status too');
assert.match(ocr,/legacyUndatedOutboundDraft/,'Legacy approved requests remain available');
assert.match(release,/Verify the original Invoice or Packing Slip Document Date/,'Releasing submit readiness includes date');
assert.match(intake,/: \['expected_date'=>10,'customer'=>180/,'Outbounds store approved source date in product-intake draft');
assert.match(detail,/rs8_receipt_recorded_date\(\$id\)/,'Date visible on saved Releasing details');
assert.match(layout,/receipt_v611\.js\?v=7\.00/,'Shared OCR JS cache-busted');
assert.match(layout,/releasing_entry_v628\.js\?v=6\.90/,'Releasing readiness JS cache-busted');
for(const [reference,type,document,expected] of [
 ['INV-RS8-99667141631','invoice','Sales Invoice\n#INV-RS8-99667141631\n10/20/2026\n10/27/2026\nQuantity Item Unit Price Amount\n20 RS8 Eco Oil 1 Liter', '2026-10-20'],
 ['IF004869','packing_slip','Packing Slip\nIF004869\nTO-RS8-000446\n10/17/2026\nDate Phone\n10/17/2026\nItem Ordered Units Shipped\nRS8 Cutting Fluid 2 pc 2','2026-10-17'],
 ['IF004991','packing_slip','Packing Slip\nIF004991\nTO-RDSPD-000301\n10/21/2026\nDate Phone\n10/21/2026\nItem Ordered Units Shipped\nRS8 Eco Oil 100 bx (12) 100','2026-10-21']
]){
 const result=date.extractDocumentDate(document,type,reference);
 assert.equal(result.value,expected,`${reference}: read issue date, not another date`);
 console.log('PASS '+reference+' recognized document date '+result.value);
}
console.log('PASS 10 integration assertions: Receiving/Releasing date UI, backend draft, cache and display');
