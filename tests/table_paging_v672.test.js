'use strict';
/** Exercise the ACTUAL v6.92 shared paging script in a minimal Node DOM. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../assets/table_paging_v672.js'), 'utf8');
assert.match(source, /\[50, 100, 200\]/);
assert.doesNotMatch(source, /deleteRow\(|\.remove\(\)/);
class CL {
  constructor() {this.keys = new Set();}
  toggle(key,on) {if (on) this.keys.add(key); else this.keys.delete(key);}
  contains(key) {return this.keys.has(key);}
}
function element(tag) {
  return {tag, children: [], value: '', hidden: false, disabled: false, dataset: {}, classList: new CL(),
    appendChild(child) {this.children.push(child);}, append(...children) {this.children.push(...children);},
    setAttribute() {}, addEventListener(event,fn) {(this.listeners??={})[event]=fn;},
    dispatch(event) {this.listeners?.[event]?.();}, scrollIntoView() {}, querySelector() {return null;}};
}
const rows = Array.from({length:123},()=>({...element('tr'),querySelector() {return null;}}));
const wrap = element('div');
const toolbar = element('div');
const table = {dataset: {}, id:'paging-test', tBodies:[{rows}], closest(selector) {return selector==='.table-wrap'?wrap:null;}};
wrap.insertAdjacentElement = (where,value) => {if (where==='afterend') wrap.pager=value; else if(where==='beforebegin')wrap.bar=value;};
// No toolbar available in the simulated parent: the selector goes immediately before the table.
const listeners = {};
const doc = {addEventListener(event,fn) {listeners[event]=fn;},
  querySelectorAll(selector) {return selector==='.table-wrap table'?[table]:[];},
  querySelector(selector) {return selector==='[data-filters-for="paging-test"]'?toolbar:null;},
  createElement: element, dispatchEvent() {}};
vm.runInNewContext(source, {document:doc, CustomEvent:class{}, CSS:{escape:v=>v}, queueMicrotask, Set});
assert.equal(typeof listeners.DOMContentLoaded, 'function'); listeners.DOMContentLoaded();
assert.equal(table.dataset.rs8ClientPagination, 'yes');
assert.equal(wrap.bar.className, 'rs8-pagination-bar rs8-client-rows');
assert.equal(wrap.pager.className, 'rs8-ledger-pager rs8-client-pager');
const [range,label] = wrap.bar.children;
const select=label.children[0];
const [count,back,next] = wrap.pager.children;
const visible=()=>rows.filter(row=>!row.hidden&&!row.classList.contains('rs8-page-hidden')).length;
assert.equal(visible(),50,'Default 50 rows');
assert.equal(range.textContent,'Showing 1-50 of 123');
assert.equal(count.textContent,'Page 1 / 3');
assert.equal(back.hidden,true,'Previous hidden on page 1');
assert.equal(next.hidden,false,'Next visible on page 1');
select.value='100';select.dispatch('change');
assert.equal(visible(),100,'100 rows selected');
assert.equal(count.textContent,'Page 1 / 2');
next.dispatch('click');
assert.equal(visible(),23,'Last page shows 23 rows');
assert.equal(count.textContent,'Page 2 / 2');
assert.equal(next.hidden,true,'Next hidden on last page');
assert.equal(back.hidden,false,'Previous visible on last page');
back.dispatch('click'); assert.equal(visible(),100,'Previous returns to first page');
rows.forEach(row=>row.hidden=true);rows[51].hidden=false;
toolbar.dispatch('input');
queueMicrotask(()=>{
  assert.equal(visible(),1,'Filtering resets paging to show sole match');
  assert.equal(range.textContent,'Showing 1-1 of 1');
  assert.equal(wrap.pager.hidden,true,'Hide footer pager for a single filtered page');
  assert.equal(rows.length,123,'Paging never removes data rows or limits download rows');
  console.log('PASS: Shared pagination uses top rows selector, bottom page navigation, 50/100/200, filtering, and retains all rows.');
});
