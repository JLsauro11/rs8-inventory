'use strict';
/* PDF product-table positions from the reported 13-line invoice, sanitized.
 * Use the actual pdfText() path with mocked PDF.js text-content API. The PDF.js
 * engine itself and Hostinger are not exercised by this offline test. */
const assert=require('node:assert/strict');
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
const parser=require('../assets/receipt_parser_v617.js');
const invoice=require('../assets/receipt_invoice_v657.js');
const counter=require('../assets/receipt_count_v619.js');
const fixture=require('./fixtures/invoice_pdf_product_pages_v700.json');
const names=[
 'Rs8 Pulley Set Adv150 / Pcx150 V4.2',
 'Rs8 Clutch Assy Ultima N-Max/Aerox/Click/Adv/Pcx',
 'Rs8 Center Spring 1000rpm N-Max / Aerox / M3',
 'Rs8 Pulley Set Mio Amore V4.2',
 'Rs8 Manual Tensioner Click125 / 150 - Black',
 'Rs8 Manual Tensioner N-Max / Aerox / S150 - Black',
 'Rs8 Clutch Shoe N-Max / Aerox / Mio I 125 M3',
 'Rs8 Clutch Bell Steel Mio 125/M3 (Red)',
 'Rs8 Clutch Bell Steel Mio 115/Amore (Black)',
 'Nanomoly Shirt Giveaway Large',
 'Rs8 Tarpaulin 44 Inch X 30 Inch',
 'Rs8 Clutch Bell Steel N-Max / Aerox (Black)',
 'Rs8 Clutch Bell Steel Adv/Pcx/Click 150 (Black)'
];
const qty=[10,15,30,5,15,14,10,3,2,3,2,10,10];
const products=names.map((name,i)=>({id:i+1,name}));
const js=fs.readFileSync(path.join(__dirname,'../assets/receipt_v611.js'),'utf8');
const readFn=js.slice(js.indexOf(' async function pdfText('),js.indexOf(' async function ensureOcr('));
assert(readFn.includes('return {text,pageWords,pages,readabilityWarnings}'));
// Use the actual production text-to-position conversion instead of duplicating it.
async function read(pages){
 const pdf={numPages:pages.length,getPage:async n=>({getTextContent:async()=>({items:pages[n-1].items}),getViewport:()=>({height:pages[n-1].height})})};
 const sandbox={loadScript:async()=>{},window:{RS8ReceiptInvoice:invoice,pdfjsLib:{GlobalWorkerOptions:{},getDocument:()=>({promise:Promise.resolve(pdf)})}},Uint8Array};
 const readPdf=vm.runInNewContext(`(()=>{${readFn};return pdfText})()`,sandbox);
 return readPdf({arrayBuffer:async()=>new ArrayBuffer(0)},()=>{},products,'invoice');
}
(async()=>{
 const data=await read(fixture);
 assert.equal(data.pages.length,2);
 assert.equal(parser.getRows(data.text,products,'invoice').rows.length,6,'legacy text fallback reproduces reported six');
 const out=invoice.parsePdfPages(data.pages,products,counter);
 assert.equal(out.parsed.rows.length,13);assert.equal(out.count.count,13);
 assert.deepEqual(out.summaryPages,[2]);assert.deepEqual(out.reviewPages,[]);
 assert.deepEqual(out.parsed.rows.map(r=>r.sourceName),names);
 assert.deepEqual(out.parsed.rows.map(r=>r.qty),qty);
 assert.deepEqual(out.parsed.rows.map(r=>r.productId),names.map((_,i)=>String(i+1)));
 assert.equal(out.parsed.rows.reduce((sum,r)=>sum+r.qty,0),129);
 assert.equal(out.count.confidence,'high');
 console.log('PASS 6-item fallback reproduced; all 13 names, quantities and fixture matches recovered, 129 invoice units, 2 zero-price items retained');
 const repeated=invoice.parsePdfPages([data.pages[0],data.pages[0],data.pages[1]],products,counter);
 assert.equal(repeated.count.count,26);assert.equal(repeated.parsed.rows.length,26);assert.deepEqual(repeated.summaryPages,[3]);
 console.log('PASS 2 product pages preserved; repeated SKU lines remain separate');
 const unmatched=invoice.parsePdfPages(data.pages,products.slice(0,9),counter);
 assert.equal(unmatched.parsed.rows.length,13);assert.equal(unmatched.parsed.unmatched,4);assert.equal(unmatched.count.count,13);
 assert.equal(unmatched.count.confidence,'review');
 console.log('PASS unknown master products retained for review');
 const uncertain={text:'Unclassified continuation page\n3 Product not captured\nSubtotal PHP10.00',words:[],digital:true};
 const partial=invoice.parsePdfPages([data.pages[0],uncertain,data.pages[1]],products,counter);
 assert.equal(partial.parsed.rows.length,13);assert.deepEqual(partial.reviewPages,[2]);assert.deepEqual(partial.summaryPages,[3]);assert.equal(partial.count.confidence,'review');
 console.log('PASS unknown continuation not silently classified as totals');
 const single=invoice.parsePdfPages([data.pages[0]],products,counter);
 assert.equal(single.parsed.rows.length,13);
 assert.equal(invoice.parsePdfPages([data.pages[1]],products,counter),null);
 const layout=fs.readFileSync(path.join(__dirname,'../app/layout.php'),'utf8');
 assert.match(layout,/receipt_invoice_v657\.js\?v=7\.00/);assert.match(layout,/receipt_v611\.js\?v=7\.00/);
 assert.match(js,/parsePdfPages\(pdf\.pages,options,counter\)/);assert.doesNotMatch(js,/positionPages\.every\(/);
 console.log('PASS single page, summary-only input and shared scanner cache bust');
})().catch(e=>{console.error(e);process.exitCode=1;});
