'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const read=p=>fs.readFileSync(path.join(__dirname,'..',p),'utf8');
for(const [page,heading,action] of [['receiving','Posting summary','Approve &amp; post'],['releasing','Dispatch summary','Approve &amp; dispatch']]){
 const src=read('pages/'+page+'.php');
 const start=src.indexOf('class="rs8-approval-summary"'),end=src.indexOf('</form>',start);
 assert.ok(start>=0&&end>start);
 const block=src.slice(start,end);
 assert.ok(block.includes(heading));
 assert.match(block,/<div class="rs8-approval-action-row"><label class="rs8-v659-confirm"><input type="checkbox" name="confirm_prechecked" value="yes" required>/);
 assert.ok(block.includes('disabled>'+action+'</button></div>'));
}
const h=read('app/helpers.php'),page=read('pages/adjustments.php'),css=read('assets/layout_spacing_v713.css'),mobile=read('assets/mobile_v63.js');
assert.ok(h.includes('bool $structured=false'));
assert.ok(h.includes('rs8-adjustment-filter-main')&&h.includes('rs8-adjustment-filter-footer'));
assert.ok(page.includes("'created'=>'Recorded in system'],true)"));
for(const hook of ['data-table-search','data-filter-key','data-filter-date-basis','data-filter-date-from','data-filter-date-to','data-filter-reset','data-filter-count'])assert.ok(h.includes(hook),hook);
assert.ok(mobile.includes("toolbar.matches('.rs8-document-filter-bar,.rs8-adjustment-filter-bar')"));
assert.match(css,/\.rs8-approval-action-row\{display:flex;flex-wrap:wrap/);
assert.match(css,/container-name:rs8-adjustment-filters/);
assert.match(css,/@container rs8-adjustment-filters \(max-width:510px\)/);
assert.match(css,/@container rs8-adjustment-filters \(max-width:340px\)/);
console.log('PASS: approval summary, required adjacent confirmation, labelled date layout, existing filter hooks and responsive wrapping.');
