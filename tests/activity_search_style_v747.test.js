'use strict';
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const read=p=>fs.readFileSync(path.join(__dirname,'..',p),'utf8');
const page=read('pages/activity.php'),css=read('assets/app.css'),globalCss=read('assets/notifications_v699.css'),layout=read('app/layout.php');
const forms=[...page.matchAll(/<form[^>]*data-rs8-global-search>[\s\S]*?<\/form>/g)].map(x=>x[0]);
assert.equal(forms.length,2);
for(const form of forms){
 const markup=form.replace(/<\?(?:php|=)[\s\S]*?\?>/g,'PHP');
 assert.match(markup,/<label class="rs8-filter-search"><span class="sr-only">[^<]+<\/span><input type="search" name="(?:search|event_search)" value="PHP"[^>]*><\/label>/);
 assert.match(markup,/<button class="btn primary" type="submit">Search<\/button>/);
 assert.match(markup,/>Clear search<\/a>/);
 assert.match(markup,/PHP matching records/);
}
assert.doesNotMatch(forms[0],/<select\b/,'No new movement dropdown');
assert.match(forms[1],/<select name="event_action"/,'Retain original action filter');
assert.match(page,/rs8_activity_hidden\(\['p','search'\]\)/);
assert.match(css,/\.rs8-filter-search input,\.rs8-filter-select select \{[^}]*height:40px[^}]*border-radius:9px/);
assert.match(globalCss,/\.rs8-global-search>\.rs8-filter-search\{display:block;flex:2 1 185px/);
assert.match(layout,/notifications_v699\.css\?v=6\.99&amp;rev=7\.50/);
assert.match(forms[1],/<label class="rs8-filter-select rs8-event-action-filter"><span class="sr-only">Action<\/span><select name="event_action" aria-label="Action" onchange="this\.form\.submit\(\)">/);
assert.match(globalCss,/\.rs8-global-search>\.rs8-event-action-filter\{\s*flex:0 1 230px;min-width:180px;max-width:230px/);
assert.match(globalCss,/\.rs8-event-action-filter \.rs8-lookup-trigger\{[^}]*height:40px;min-height:40px[^}]*border-radius:9px/);
assert.match(globalCss,/\.rs8-event-action-filter \.rs8-lookup-trigger \.rs8-lookup-arrow\{display:none\}/);
assert.doesNotMatch(forms[0],/rs8-event-action-filter/);
console.log('PASS: original search toolbar controls retained; shared rounded input styling.');
