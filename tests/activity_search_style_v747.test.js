'use strict';
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const read=p=>fs.readFileSync(path.join(__dirname,'..',p),'utf8');
const page=read('pages/activity.php'),css=read('assets/notifications_v699.css'),layout=read('app/layout.php');
for(const name of ['search','event_search']){
 const pattern=new RegExp('<label class="rs8-filter-search">[\\s\\S]*?<input type="search" name="'+name+'"[^>]*></label>');
 assert.match(page,pattern);
}
assert.equal((page.match(/data-rs8-global-search>/g)||[]).length,2,'Preserve both SQL search forms');
assert.match(css,/\.rs8-global-search>\.rs8-filter-search input\[type=search\][\s\S]*?border-radius:9px/);
assert.match(css,/@media\(max-width:920px\)[\s\S]*?height:46px;font-size:16px/);
assert.match(layout,/notifications_v699\.css\?v=6\.99&amp;rev=7\.47/);
console.log('PASS: shared search wrapper, desktop/mobile input style, and asset cache version.');
