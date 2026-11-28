'use strict';
/* v6.70: The blue OCR result strip cannot be overwritten by an outbound source
 * bin warning. Exercise the real refreshRow() and source-bin hint methods in a
 * minimal DOM model for both document directions and warehouse states. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const root=path.resolve(__dirname,'..');
const js=fs.readFileSync(path.join(root,'assets/receipt_v611.js'),'utf8');
const php=fs.readFileSync(path.join(root,'app/receipt_v611.php'),'utf8');
const css=fs.readFileSync(path.join(root,'assets/receipt_ui_v614.css'),'utf8');
const layout=fs.readFileSync(path.join(root,'app/layout.php'),'utf8');
const source=js.slice(js.indexOf('  function automaticReleaseBin(){'),js.indexOf('  function addRow(values={})'));
assert.ok(source.startsWith('  function automaticReleaseBin(){')&&source.includes('function refreshRow(row)'), 'Extract actual OCR review renderer');

function inspect(direction,warehouse,configured,matched){
  const model={};
  const makeClasses=()=>{
    const entries=new Set();
    return {toggle:(name,enabled)=>enabled?entries.add(name):entries.delete(name),remove:(...names)=>names.forEach(n=>entries.delete(n)),has:name=>entries.has(name)};
  };
  const feedback={hidden:true,textContent:'',classList:makeClasses()};
  const productOption={value:matched?'12':'',dataset:{pcsBox:'12'}};
  const controls={
    '[data-rs8-review-product]':{selectedOptions:[productOption]},
    '[data-rs8-review-unit]':{value:'box'},
    '[data-rs8-review-factor]':{value:'12',disabled:false},
    '[data-rs8-review-source-qty]':{value:'1000'},
    '[data-rs8-review-total]':{textContent:''},
    '[data-rs8-review-note]':{textContent:''},
    '[data-rs8-review-mapping]':{hidden:true},
    '[data-rs8-unknown-warning]':{hidden:true},
  };
  const row={dataset:{},querySelector:selector=>controls[selector]||null};
  const items={querySelector:selector=>selector==='[data-rs8-review-row]'?row:null};
  const config={4:{ready:configured,id:configured?7:null,label:configured?'BULACAN_WH1 / MAIN':'Configure MAIN or a sole Available bin'}};
  const form={querySelector:selector=>selector==='select[name="location_id"]'?{value:warehouse}:selector==='[data-rs8-good-bin-map]'?{textContent:JSON.stringify(config)}:null};
  const widget={querySelector:selector=>selector==='[data-rs8-source-bin-feedback]'&&direction==='outbound'?feedback:null};
  const sandbox={direction,form,widget,items,docType:{value:'invoice'},
    integer:v=>{const n=Number(v);return Number.isSafeInteger(n)&&n>0?n:null;},
    invalidate:()=>{},updateRequestButton:()=>{},reconcile:()=>{},renderSuggestions:()=>{},
    window:{RS8ReceiptQuality:{summary:()=>({error:''})}},
  };
  const methods=vm.runInNewContext(`(()=>{${source};return {refreshRow,validAutomaticSourceBin,refreshAutomaticBinFeedback,automaticReleaseBin};})()`,sandbox);
  methods.refreshRow(row);
  return {result:controls['[data-rs8-review-total]'].textContent,
    note:controls['[data-rs8-review-note]'].textContent,
    invalid:row.dataset.invalid,feedback,sourceReady:methods.validAutomaticSourceBin(),
    sourceId:methods.automaticReleaseBin(),};
}
const receivedUnmatched=inspect('receiving','',false,false);
const releasedUnmatched=inspect('outbound','',false,false);
assert.equal(releasedUnmatched.result,receivedUnmatched.result);
assert.equal(releasedUnmatched.note,'Match exact Item Description');
assert.equal(releasedUnmatched.invalid,'yes');
assert.equal(releasedUnmatched.feedback.hidden,true,'No premature bin warning before selecting a warehouse');
const receivedMatched=inspect('receiving','4',false,true);
const releasedNoBin=inspect('outbound','4',false,true);
assert.equal(releasedNoBin.result,receivedMatched.result);
assert.equal(releasedNoBin.note,receivedMatched.note,'BIN configuration must not replace OCR quantity result');
assert.equal(releasedNoBin.result,'12,000 PCS');
assert.equal(releasedNoBin.invalid,'no','Valid OCR item is not mislabeled as a quantity problem');
assert.equal(releasedNoBin.sourceReady,false);
assert.equal(releasedNoBin.feedback.hidden,false);
assert.equal(releasedNoBin.feedback.classList.has('is-warning'),true);
assert.match(releasedNoBin.feedback.textContent,/configure|MAIN/i);
const releasedReady=inspect('outbound','4',true,true);
assert.equal(releasedReady.note,receivedMatched.note);
assert.equal(releasedReady.sourceReady,true);
assert.equal(releasedReady.sourceId,'7');
assert.equal(releasedReady.feedback.classList.has('is-ready'),true);
assert.match(releasedReady.feedback.textContent,/BULACAN_WH1 \/ MAIN/);
assert.equal(inspect('outbound','',false,true).feedback.hidden,true);
const verificationStart=js.indexOf('  function verifyItemsForTransaction(){');
const verificationEnd=js.indexOf("  if(direction==='outbound')form.querySelector",verificationStart);
const verification=js.slice(verificationStart,verificationEnd);
assert.match(verification,/if\(direction==='outbound'&&!validAutomaticSourceBin\(\)\)\{/,'Invalid default bin blocks dispatch at verification');
assert.match(verification,/select\[name="bin_id\[\]"\]'\)\.value=assignedSourceBin/,'Hidden outbound stock lines retain canonical source ID');
assert.match(php,/data-rs8-review-rows[\s\S]*?if\(\$direction==='outbound'\)[\s\S]*?data-rs8-source-bin-feedback[\s\S]*?<template data-rs8-review-template>/,'Source status is outside the shared product item template');
assert.match(css,/\.rs8-review-source-bin-feedback\[hidden\]\{display:none!important\}/);
assert.match(layout,/assets\/receipt_v611\.js\?v=(?:6\.(?:70|72|73|77|79|82|88|89|90)|7\.00)/);
assert.match(layout,/assets\/receipt_ui_v614\.css\?v=6\.70/);
console.log('PASS: Receiving/Releasing identical unmatched and PCS result text; source-bin validation separate and blocking.');
