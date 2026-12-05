'use strict';
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),vm=require('node:vm');
const read=p=>fs.readFileSync(path.join(__dirname,'..',p),'utf8');
const layout=read('app/layout.php'),css=read('assets/app.css'),guard=read('assets/modal_backdrop_v610.js');
const critical=layout.match(/<!-- RS8_FIRST_PAINT_BEGIN -->([\s\S]*?)<!-- RS8_FIRST_PAINT_END -->/)[1];
assert.doesNotMatch(layout,/Preparing module|rs8-ui-boot/);
assert.doesNotMatch(critical,/\.main-content[^{]*\{|visibility\s*:\s*hidden|opacity\s*:\s*0/);
assert.match(critical,/form\[data-modal-form\]:not\(\[data-rs8-approval-form\]\):not\(\.rs8-dialog-form\)/);
assert.match(layout,/<script id="rs8-sweetalert-library"[^>]* async>/);
assert.match(layout,/fonts\.googleapis\.com[^>]*media="print" onload="this\.media='all'"/);
assert.doesNotMatch(css,/@import\s+url\(['"]?https:\/\/fonts\.googleapis\.com/);
assert.match(layout,/rel="preload" as="script" href="assets\/app\.js\?v=7\.46"/);
// Run the actual backdrop guard in a small DOM fixture: a late async library
// must not interrupt a native popup or weaken its backdrop protection.
let nativeOpen=true,load,close,opts;
const doc={
  getElementById(){return {addEventListener(type,fn){if(type==='load')load=fn;}}},
  querySelector(sel){assert.equal(sel,'dialog[open]');return nativeOpen?{}:null;},
  querySelectorAll(){return [];},
  addEventListener(type,fn){if(type==='close')close=fn;},
  removeEventListener(type,fn){if(type==='close'&&fn===close)close=null;},
  documentElement:{}
};
const window={};
vm.runInNewContext(guard,{window,document:doc,MutationObserver:class{observe(){}},HTMLDialogElement:class{},Element:class{}});
assert.equal(typeof load,'function');
window.Swal={mixin(defaults){assert.equal(defaults.allowOutsideClick,false);return {fire(options){opts=options;}};}};
load();
assert.equal(window.Swal,undefined,'Keep native backend while a native dialog is open');
nativeOpen=false;close();
assert.equal(typeof window.Swal.fire,'function');
window.Swal.fire({allowOutsideClick:true});
assert.equal(opts.allowOutsideClick,false);
console.log('PASS: module not gated, nonblocking fonts/CDN, async modal guard.');
