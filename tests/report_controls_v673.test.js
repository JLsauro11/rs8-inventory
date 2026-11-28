'use strict';
/** v6.73 report control placement and shared document validation wiring. */
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const root=path.resolve(__dirname,'..');
const source=name=>fs.readFileSync(path.join(root,name),'utf8');
for(const page of ['pages/inventory.php','pages/activity.php']){
 const s=source(page),pos=s.indexOf('rs8-report-card-head');
 assert(pos>=0,`${page}: in-card report heading`);
 const actions=s.slice(pos,pos+2000);
 assert.match(actions,/rs8-card-table-actions/,`${page}: action group in table header`);
 assert.match(actions,/data-open-dialog="rs8-(inventory|movement)-filter"/,`${page}: filter in table header`);
 assert.match(actions,/class="rs8-export-menu"/,`${page}: Export menu in table header`);
 assert.match(actions,/Excel \(\.xlsx\)/,`${page}: Excel`);
 assert.match(actions,/CSV \(\.csv\)/,`${page}: CSV`);
 assert.match(actions,/rs8-print-button/,`${page}: standalone Print`);
 const between=actions.slice(actions.indexOf('<details'),actions.indexOf('</details>')+10);
 assert.doesNotMatch(between,/Print/,`${page}: Print MUST NOT be inside Export`);
 assert.match(actions,/data-rs8-export-table=/,`${page}: print link still has matching filters`);
}
const activity=source('pages/activity.php');
assert.doesNotMatch(activity,/class="rs8-history-filter-toolbar"/,'No separate movement filter banner');
assert.doesNotMatch(activity,/All matching rows are included in exports/,'Remove misleading/redundant note');
assert.match(activity,/name="rows" onchange="this.form.submit\(\)"/,'SQL-paged history 50/100/200 still active');
const layout=source('app/layout.php');
assert.doesNotMatch(layout,/class="rs8-filter-mobile-action"/,'No duplicate inventory filter above table');
assert.match(layout,/report_table_layout_v673.css\?v=6\.73/,'New responsive card actions stylesheet loaded last');
assert.match(layout,/receipt_image_quality_v620.js\?v=6\.87/,'New shared PDF format message is cache-busted');
const quality=source('assets/receipt_image_quality_v620.js');
const scanner=source('assets/receipt_v611.js');
assert.match(quality,/Unsupported document format\. Upload PDF, JPG, PNG, or WebP/,'Image format checker names PDF');
assert.match(scanner,/Scan a readable PDF, JPG, PNG, or WebP document/,'Receiving and Releasing share new status text');
assert.match(scanner,/const isPdf=selected\.type==='application\/pdf'/,'Existing PDF parser path preserved');
const pager=source('assets/table_paging_v672.js');
assert.match(pager,/\[50,\s*100,\s*200\]/,'All read-only tables offer 50/100/200');
assert.match(pager,/table\.closest\('form,dialog,\.swal2-container'\)/,'Editable stock/count forms not accidentally paginated');
console.log('PASS: v6.73 standalone Print, in-card controls, consistent PDF messages and safe table paging.');
