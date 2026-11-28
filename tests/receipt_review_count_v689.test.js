'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const counter=require('../assets/receipt_review_line_count_v689.js');
const root=path.join(__dirname,'..');
const read=p=>fs.readFileSync(path.join(root,p),'utf8');
let done=0;
const check=(name,value,before,after,operation,expected)=>{
  const actual=counter.adjust(value,before,after,operation);
  assert.equal(actual,expected,name);
  console.log('PASS '+name);done++;
};
// IF005254 has exactly one real product line: removing a ghost OCR row
// reduces the previously auto-counted TWO to ONE, not "1 missing line".
check('Packing Slip: remove phantom Item 2, 2 -> 1','2',2,1,'remove','1');
check('Invoice: remove duplicated subtitle, 8 -> 7','8',8,7,'remove','7');
check('Confirmed original already counted 1, two OCR cards: keep 1','1',2,1,'remove','1');
check('Missing source row must remain missing after removing extra OCR card','5',3,2,'remove','4');
check('Unknown source count falls back to remaining review rows','',2,1,'remove','1');
check('Removing final card never permits zero-line verified entry','1',1,0,'remove','');
check('Removing last card from confirmed count 2 stays unresolved','2',1,0,'remove','1');
check('Remove cancelled: no count change','2',2,2,'remove','2');
check('Add manually missed original row when no known gap 1 -> 2','1',1,2,'add','2');
check('Add a missing OCR row to known document count 2: remain 2','2',1,2,'add','2');
check('Add when count blank sets visible count','',0,1,'add','1');
check('Do not overwrite pre-existing wrong count after add','1',2,3,'add','1');
check('Invalid manual input cannot be auto-sanitized','999',2,1,'remove','999');
check('Counter refuses counts beyond 250','250',250,251,'add','250');
check('Count cannot go negative','1',1,-1,'remove','1');
const receipt=read('assets/receipt_v611.js'),layout=read('app/layout.php');
const receiving=read('pages/receivings.php'),releasing=read('pages/releasings.php');
assert.match(receiving,/rs8_receipt_widget\('receiving'\)/,'Receiving uses shared review widget');
assert.match(releasing,/rs8_receipt_widget\('outbound'\)/,'Releasing uses same review widget');
assert.match(layout,/receipt_review_line_count_v689\.js\?v=6\.89.*receipt_v611\.js\?v=7\.00/s,'Shared counter loaded ahead of widget');
assert.match(receipt,/syncCountAfterReviewAction\('remove',beforeRows\)/,'Confirmed removals adjust document-line field');
assert.match(receipt,/syncCountAfterReviewAction\('add',beforeRows\)/,'Explicit additions adjust document-line field');
assert.match(receipt,/if\(!accepted \|\| !row\.isConnected\)return/,'Cancelled removal has no side effects');
assert.match(receipt,/row\.remove\(\);enumerate\(\);syncCountAfterReviewAction/,'Update count only after row is really removed');
assert.match(receipt,/countManuallyEdited=true/,'Reparse cannot silently overwrite manually corrected count');
assert.match(receipt,/invalidate\(\);confirmed\.checked=false;updateRequestButton\(\);reconcile\(\);refreshAutomaticBinFeedback\(\);statusAfterReviewAction\(\)/,'Removing invalidates stale verified posting and refreshes UI');
assert.match(receipt,/docLineCount\.value=adjusted/,'Visible source count actually receives updated value');
assert.match(read('app/receipt_v611.php'),/\$expected!==\$actual/,'Server still prevents submitting unmatched source count');
assert.match(read('assets/releasing_entry_v628.js'),/Number\(count\?\.value\)!==rows\.length/,'Releasing still validates row count');
assert.match(read('assets/receiving_entry_v623.js'),/docCount\?\.value/,'Receiving still validates row count');
console.log(`PASS ${done} count cases + Receiving/Releasing wired controls, PHP validation and cache order`);
// Execute the REAL shared counter/UI functions with a simulated OCR-review DOM.
// This covers the path used by both pages (not just the pure arithmetic helper).
const vm=require('node:vm');
const syncStart=receipt.indexOf('  function syncCountAfterReviewAction(action,beforeRows){');
const syncEnd=receipt.indexOf("  docLineCount?.addEventListener('input',()=>{",syncStart);
assert(syncStart>0 && syncEnd>syncStart,'Extract the actual shared OCR review counter functions');
const liveFunctions=receipt.slice(syncStart,syncEnd);
for(const direction of ['receiving','outbound']){
  let rows=2,hasInvalid=true,latestStatus='';
  const docLineCount={value:'2'};
  const countSource={hidden:true,textContent:''};
  const items={querySelectorAll(selector){
    assert.equal(selector,'[data-rs8-review-row]');
    return Array.from({length:rows},()=>({}));
  }};
  const sandbox={items,docLineCount,countSource,
    window:{RS8ReceiptReviewLineCount:counter},
    unresolvedRows:()=>hasInvalid?[{}]:[],
    status:text=>{latestStatus=text;}};
  const live=vm.runInNewContext(`(()=>{let countManuallyEdited=false;${liveFunctions}
    return {syncCountAfterReviewAction,statusAfterReviewAction,manuallyEdited:()=>countManuallyEdited};})()`,sandbox);
  rows=1;
  live.syncCountAfterReviewAction('remove',2);
  live.statusAfterReviewAction();
  assert.equal(docLineCount.value,'1',`${direction}: real DOM count updated after Remove`);
  assert.equal(countSource.hidden,false,`${direction}: a user-visible adjustment message is shown`);
  assert.match(latestStatus,/1 product line\(s\) remaining in review/,`${direction}: stale OCR summary replaced`);
  assert.equal(live.manuallyEdited(),true,`${direction}: reparse cannot clobber edited total`);
  rows=2;
  live.syncCountAfterReviewAction('add',1);
  assert.equal(docLineCount.value,'2',`${direction}: explicit Add line adjusts source count`);
  console.log(`PASS ${direction}: shared Remove/Add controls update visible counter and review summary`);
}
