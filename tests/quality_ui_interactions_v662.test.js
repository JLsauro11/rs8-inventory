'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');const vm=require('node:vm');const path=require('node:path');
const source=fs.readFileSync(path.resolve(__dirname,'../assets/receipt_quality_allocation_v661.js'),'utf8');
const notices=[];const win={RS8EntryFeedback:{error:(text)=>{notices.push(text);return Promise.resolve(false);}}};
vm.runInNewContext(source,{window:win,document:{},queueMicrotask}, {filename:'receipt_quality_allocation_v661.js'});
const quality=win.RS8ReceiptQuality;
const toggles=()=>({toggle(){}});
const elem=(extra={})=>({textContent:'',value:'',hidden:false,dataset:{},classList:toggles(),...extra});
const warehouse=elem({value:''});
const map={1:{for_packaging:{ready:true,id:102,label:'WH1 / PACK-0001'},damaged:{ready:true,id:103,label:'WH1 / DAMAGED'}},2:{for_packaging:{ready:true,id:202,label:'WH2 / PACK-0001'},damaged:{ready:false,id:null,label:'No unique DAMAGED bin'}}};
const form={events:{},querySelector(s){if(s==='select[name="location_id"]')return warehouse;if(s==='[data-rs8-quality-bin-map]')return {textContent:JSON.stringify(map)};return null;},addEventListener(kind,cb){this.events[kind]=cb;}};
const total=elem({value:'20'}),unit=elem({value:'box'}),factor=elem({value:'12'});
const section={for_packaging:elem({hidden:true,dataset:{}}),damaged:elem({hidden:true,dataset:{}})};
const bin={for_packaging:elem(),damaged:elem()},note={for_packaging:elem(),damaged:elem()};
const badge={good:elem(),for_packaging:elem(),damaged:elem()};
const names={for_packaging:elem(),damaged:elem()},labels={for_packaging:elem(),damaged:elem()};
const stepper={for_packaging:elem(),damaged:elem()};
const hint=elem(),error=elem();
const panel={querySelector(s){
 if(s==='[data-rs8-review-warehouse-hint]')return hint;
 if(s==='[data-rs8-quality-good]')return badge.good;
 if(s==='[data-rs8-quality-for_packaging]')return badge.for_packaging;
 if(s==='[data-rs8-quality-damaged]')return badge.damaged;
 if(s==='[data-rs8-review-quality-error]')return error;
 for(const type of ['for_packaging','damaged']){
  if(s===`[data-rs8-review-exception="${type}"]`)return section[type];
  if(s===`[data-rs8-review-exception-label="${type}"]`)return names[type];
  if(s===`[data-rs8-review-auto-bin-label="${type}"]`)return labels[type];
  if(s===`[data-rs8-quality-stepper="${type}"]`)return stepper[type];
 }
 return null;
 },classList:toggles()};
const row={closest(selector){if(selector==='form')return form;return null;},querySelector(s){
 if(s==='[data-rs8-review-quality]')return panel;
 if(s==='[data-rs8-review-source-qty]')return total;
 if(s==='[data-rs8-review-unit]')return unit;
 if(s==='[data-rs8-review-factor]')return factor;
 for(const type of ['for_packaging','damaged']){
  if(s===`[data-rs8-review-exception="${type}"]`)return section[type];
  if(s===`[data-rs8-review-exception-bin="${type}"]`)return bin[type];
  if(s===`[data-rs8-review-exception-note="${type}"]`)return note[type];
  if(s===`[data-rs8-review-exception-label="${type}"]`)return names[type];
  if(s===`[data-rs8-review-auto-bin-label="${type}"]`)return labels[type];
 }
 return null;
 }};
const list={handlers:{},addEventListener(type,fn){this.handlers[type]=fn;},querySelectorAll(sel){return sel==='[data-rs8-review-row]'?[row]:[];}};
const widget={querySelector(sel){return sel==='[data-rs8-review-rows]'?list:null;},closest(sel){return sel==='form'?form:null;}};
quality.bind(widget,()=>{});quality.mount(row);
function click(type,delta){const button={dataset:{rs8ReviewAdjustQuality:type,rs8Delta:String(delta)},closest(selector){return selector==='[data-rs8-review-row]'?row:this;},matches(s){return s==='[data-rs8-review-reset-quality]'?false:false;}};list.handlers.click({target:button,preventDefault(){}});}
function reset(){const button={dataset:{},closest(selector){return selector==='[data-rs8-review-row]'?row:this;},matches(s){return s==='[data-rs8-review-reset-quality]';}};list.handlers.click({target:button,preventDefault(){}});}
click('for_packaging',1);
assert.equal(notices.length,1,'Missing warehouse displays themed error dialog');
assert.equal(section.for_packaging.hidden,true,'For Packaging unmodified before selection');
warehouse.value='1';quality.mount(row);
click('for_packaging',1);click('damaged',1);click('damaged',1);
assert.equal(badge.good.textContent,'237','Remaining Good updates immediately');
assert.equal(badge.for_packaging.textContent,'1','For Packaging badge increments');
assert.equal(badge.damaged.textContent,'2','Damaged badge increments');
assert.equal(bin.for_packaging.value,'102','For Packaging bin automatically assigned');
assert.equal(bin.damaged.value,'103','DAMAGED bin automatically assigned');
note.for_packaging.value='';note.damaged.value=''; // No free-text reason required in v6.63.
const allocation=quality.allocations(row);
assert.equal(allocation.length,3,'One invoice item splits into 3 condition stock allocations');
assert.ok(section.for_packaging.hidden && section.damaged.hidden,'For Packaging/Damage allocation state is always hidden; no expanding panels');
assert.ok(allocation.every(a=>a.note===''),'No reason field is required for submitted allocations');
assert.equal(allocation.reduce((n,l)=>n+l.qty,0),240,'Allocation conserves verified PCS');
click('for_packaging',-1);
assert.equal(badge.good.textContent,'238','Minus restores one Good PCS');
assert.equal(badge.for_packaging.textContent,'0','For Packaging badge returns to zero');
warehouse.value='2';quality.summary(row);
assert.equal(bin.damaged.value,'','Warehouse change clears stale destination');
assert.equal(quality.allocations(row),null,'Ambiguous bin blocks final verification');
click('damaged',1);
assert.equal(notices.length,2,'Unconfigured warehouse triggers themed error');
reset();
assert.equal(badge.good.textContent,'240','All Good resets allocations');
console.log('PASS: v6.63 UI event delegation, warehouse gating, +/- badges, auto-bin routing, conservation, changing warehouse, invalid-bin blocking and All Good reset.');
