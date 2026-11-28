'use strict';
/** v6.65 Receiving Upload shows OCR cards once and posts hidden allocations. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const root=path.resolve(__dirname,'..');
const read=file=>fs.readFileSync(path.join(root,file),'utf8');
const page=read('pages/receivings.php');
const ui=read('assets/receiving_entry_v623.js');
const receipt=read('assets/receipt_v611.js');
const css=read('assets/prechecked_v659.css');
const backend=read('app/actions.php');
const validation=read('app/receipt_v611.php');
const layout=read('app/layout.php');
assert.ok(!page.includes('Checked product lines <small>'),'Duplicate visible review label must be removed');
assert.ok(!page.includes('rs8-v659-upload-hint'),'Second quality review instructions must be removed');
const upload=page.match(/<section class="rs8-receiving-panel" id="rs8-receive-upload-panel"[\s\S]*?<\/section>/);
assert.ok(upload,'Receiving Upload panel still exists');
assert.match(upload[0],/id="receiving-upload-lines"[^>]*hidden aria-hidden="true"/,'Posted form rows initially hidden');
assert.ok(!upload[0].includes('rs8_prechecked_line_summary_html'),'No second Good/For Packaging/Damage summary in OCR Upload');
assert.ok(page.includes('id="receiving-lines"'),'Manual entry still present');
assert.ok(page.includes('rs8_prechecked_line_summary_html()'),'Manual entry retains quality count summary');
assert.match(ui,/function keepUploadPayloadHidden\(\)/);
assert.match(ui,/uploadLines\.hidden=true/);
assert.ok(!ui.includes('uploadLines.hidden=false'),'Verification must not reveal redundant list');
assert.ok(!ui.includes("setAttribute('aria-hidden','false')"),'Submission-only rows must not be exposed');
assert.match(ui,/rs8:receipt-applied[\s\S]*?keepUploadPayloadHidden\(\)/);
assert.match(ui,/posted\.length!==records\.length/,'Keep count reconciliation');
assert.match(css,/#receiving-upload-lines\{display:none!important\}/,'CSS must enforce hidden submission fields');
assert.match(receipt,/RS8ReceiptQuality\.allocations\(row,pcs\)/,'OCR remains the source for condition allocations');
assert.match(receipt,/source_total_pcs:pcs,allocated_pcs:allocation\.qty/,'Audit values retained');
assert.match(receipt,/lines\.replaceChildren\(\.\.\.lineNodes\)/,'Normal form lines still generated');
assert.match(receipt,/if\(direction!==\'receiving\'\)/,'Releasing keeps internal allocation audit state');
assert.match(backend,/rs8_prechecked_posted_dispositions\(count\(\$products\),\$warehouse,true,\$mode===\'upload\'\?750:250\)/,'Server quality validation remains');
assert.match(backend,/rs8_receipt_prepare\(\'receiving\',\$warehouse,\$products,\$qtys\)/,'Server receipt reconciliation remains');
assert.match(validation,/rs8_receipt_validate_lines/,'Server still validates split source rows');
assert.match(layout,/assets\/receiving_entry_v623\.js\?v=6\.(?:67|72|73|77)/);
assert.match(layout,/assets\/receipt_v611\.js\?v=(?:6\.(?:70|72|73|77|79|82|88|89|90)|7\.00)/);
assert.ok(layout.includes('assets/prechecked_v659.css?v=6.77'));
console.log('PASS: v6.65 hides duplicate Receiving Upload cards while preserving verified allocations and independent approval.');

// Lightweight runtime event test: real Receiving script, simulated DOM.
// This verifies that a successful OCR Apply does not expose the duplicate
// fields AND that valid upload lines remain enabled for form submission.
const vm=require('node:vm');
const listeners={};
const fakeField=(value='')=>({value,disabled:false,files:[],addEventListener(){},setAttribute(){}});
const product=fakeField('301'),quantity=fakeField('11990'),condition=fakeField('good'),bin=fakeField('');
const postedRow={querySelector(sel){
  if(sel==='select[name="product_id[]"]')return product;
  if(sel==='input[name="qty[]"]')return quantity;
  if(sel==='[data-rs8-condition]')return condition;
  if(sel==='select[name="quality_bin_id[]"]')return bin;
  return null;
}};
const uploadLines={hidden:true,attrs:{'aria-hidden':'true'},setAttribute(k,v){this.attrs[k]=v;},
  querySelectorAll(sel){
    if(sel==='.item-line')return [postedRow];
    if(sel==='select[name="product_id[]"],input[name="qty[]"]')return [product,quantity];
    return [];
  }};
const supplier=fakeField('Original Supplier'),location=fakeField('1');
const file=fakeField();file.files=[{name:'invoice.jpg'}];
const audit=fakeField(JSON.stringify([{source_line:1,product_id:'301',total_pcs:11990}]));
const verified=fakeField('yes'),pagesVerified=fakeField('yes');
const confirmed={checked:true},docCount=fakeField('1');
const reviewRow={dataset:{invalid:'no'}};
const receiptWidget={querySelector(sel){
  return ({'[data-rs8-receipt-file]':file,'[data-rs8-receipt-verified]':verified,
    '[data-rs8-pages-verified]':pagesVerified,'[data-rs8-review-confirm]':confirmed,
    '[data-rs8-receipt-audit]':audit,'[data-rs8-document-line-count]':docCount,
    '[data-rs8-receipt-type]':fakeField('invoice'),
    '[data-rs8-receipt-ref]':fakeField('INV-RS8-99667141631'),
    '[data-rs8-upload-document-date]':fakeField('2026-11-05')})[sel]||null;
},querySelectorAll(sel){return sel==='[data-rs8-review-row]'?[reviewRow]:[];}};
const notice={hidden:true,textContent:'',classList:{toggle(){}},insertAdjacentElement(){}};
const makePanel=which=>({hidden:which!=='upload',querySelector(sel){
  if(sel==='[data-rs8-submit-readiness]')return notice;
  if(sel==='[name="supplier"]')return supplier;
  if(which==='upload'&&sel==='[data-rs8-receipt-widget]')return receiptWidget;
  return null;
},querySelectorAll(){return [];}});
const panels={upload:makePanel('upload'),manual:makePanel('manual')};
const modeField=fakeField('upload');
const feedback={hidden:true,textContent:''};
const btn=which=>({disabled:true,setAttribute(){},closest(sel){return sel===`[data-rs8-receiving-panel="${which}"]`?panels[which]:null;}});
const buttons=[btn('upload'),btn('manual')];
const form={querySelector(sel){if(sel==='select[name="location_id"]')return location;return null;},addEventListener(){}};
const handlers={};
const rootElement={closest(sel){return sel==='form'?form:null;},querySelector(sel){
  if(sel==='[data-rs8-receiving-mode]')return modeField;
  if(sel==='[data-rs8-receiving-panel="upload"]')return panels.upload;
  if(sel==='[data-rs8-receiving-panel="manual"]')return panels.manual;
  if(sel==='#receiving-upload-lines')return uploadLines;
  if(sel==='[data-rs8-upload-lines-feedback]')return feedback;
  if(sel==='[data-rs8-receiving-panel="upload"] [data-rs8-submit-readiness]')return notice;
  return null;
},querySelectorAll(sel){return sel==='.rs8-receiving-submit'?buttons:[];},
  addEventListener(name,fn){handlers[name]=fn;},dispatchEvent(){} };
let refreshes=0;
const doc={addEventListener(name,fn){listeners[name]=fn;},
  querySelector(sel){return sel==='[data-rs8-receiving-entry]'?rootElement:null;},
  createElement(){return {hidden:true,addEventListener(){},setAttribute(){}};}};
vm.runInNewContext(ui,{document:doc,window:{RS8QualityUI:{validateRow(){return '';},refresh(){refreshes++;}}},
  queueMicrotask(){},CustomEvent:class {constructor(type,init){this.type=type;this.detail=init?.detail;} }},
  {filename:'receiving_entry_v623.js'});
assert.equal(typeof listeners.DOMContentLoaded,'function');
listeners.DOMContentLoaded();
assert.equal(uploadLines.hidden,true,'No redundant product cards on initialization');
assert.equal(uploadLines.attrs['aria-hidden'],'true');
handlers['rs8:receipt-applied']({detail:{lines:1}});
assert.equal(uploadLines.hidden,true,'No duplicate product cards after OCR verification');
assert.equal(uploadLines.attrs['aria-hidden'],'true','Verification does not expose the cloned rows');
assert.equal(buttons[0].disabled,false,'Verified Receiving can still submit');
assert.equal(product.disabled,false,'Product input is still submitted');
assert.equal(quantity.disabled,false,'Quantity input is still submitted');
assert.equal(bin.disabled,false,'Quality destination field is preserved');
assert.ok(refreshes>0,'Automatic bin routing refreshes after OCR Apply');
assert.match(feedback.textContent,/1 scanned product line verified/);
assert.equal(feedback.hidden,false);
verified.value='';audit.value='';confirmed.checked=false;
handlers['rs8:receipt-invalidated']();
assert.equal(uploadLines.hidden,true,'Invalidation never reveals stale rows');
assert.equal(product.disabled,true,'Invalidated OCR product cannot be submitted');
assert.equal(quantity.disabled,true,'Invalidated OCR quantity cannot be submitted');
console.log('PASS: v6.65 runtime confirmation keeps upload lines invisible but submitted, and invalidation disables stale products.');
