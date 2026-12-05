'use strict';
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const read=p=>fs.readFileSync(path.join(__dirname,'..',p),'utf8');
const page=read('pages/activity.php'),css=read('assets/app.css'),globalCss=read('assets/notifications_v699.css'),layout=read('app/layout.php');
const forms=[...page.matchAll(/<form[^>]*data-rs8-global-search>[\s\S]*?<\/form>/g)].map(x=>x[0]);
assert.equal(forms.length,2,'Preserve both server-side search forms');
// Strip PHP blocks before checking actual HTML tag boundaries.
for(const [i,form] of forms.entries()){
 const markup=form.replace(/<\?(?:php|=)[\s\S]*?\?>/g,'PHP');
 assert.match(markup,/<label class="rs8-filter-search"><span class="sr-only">[^<]+<\/span><input type="search" name="(?:search|event_search)" value="PHP"[^>]*><\/label>/);
 assert.match(markup,/<label class="rs8-filter-select"><span class="sr-only">[^<]+<\/span><select name="(?:movement_type|event_action)"[^>]*>/);
 assert.match(markup,/<button type="submit" hidden>Search<\/button>/);
 assert.match(markup,/>Clear filters<\/a>/);
 assert.match(markup,/PHP of PHP records/);
 assert.doesNotMatch(markup,/<button class="btn primary" type="submit">Search/);
}
assert.match(page,/rs8_activity_hidden\(\['p','search','movement_type'\]\)/);
assert.match(page,/rs8_activity_hidden\(\['ep','event_search','event_action'\]\)/);
assert.match(page,/WHERE '\.scope_condition\('b\.location_id'\)/);
assert.match(css,/\.rs8-filter-search input,\.rs8-filter-select select \{[^}]*height:40px[^}]*border-radius:9px/);
assert.match(globalCss,/\.rs8-global-search>button\[hidden\]\{display:none!important\}/);
assert.match(layout,/notifications_v699\.css\?v=6\.99&amp;rev=7\.48/);
console.log('PASS: correct search markup, common filter style, implicit submit, scoped counts, server filter parameters.');
