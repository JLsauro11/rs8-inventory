'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const read=p=>fs.readFileSync(path.join(__dirname,'..',p),'utf8');
const helpers=read('app/helpers.php'),js=read('assets/app.js'),css=read('assets/layout_spacing_v713.css'),layout=read('app/layout.php');
for(const [page,action] of [['receiving','receiving_post'],['releasing','outbound_approve']]){
 const src=read('pages/'+page+'.php');
 assert.ok(src.includes("form_open('"+action+"','stack-form rs8-pending-approve',false,false)"),page+' must explicitly opt out of generic modal and confirmation');
 assert.match(src,/name="confirm_prechecked" value="yes" required/);
 assert.match(src,/button type="submit" class="btn primary" disabled>Approve &amp;/);
 assert.match(src,/\$cancelPanel/);
}
assert.match(helpers,/bool \$useModal=true/);
assert.match(helpers,/if \(\$useModal && isset\(\$labels\[\$action\]\)\)/);
assert.ok(js.includes('form[data-modal-form]:not([data-rs8-approval-form])'));
assert.match(css,/\.rs8-v659-decision\.rs8-pending-decision\{display:flex;flex-wrap:wrap/);
assert.match(css,/\.rs8-pending-decision \.rs8-pending-approve>button\[type=submit\][^{]*\{flex:0 0 auto;/);
assert.match(css,/\.rs8-pending-decision>\.rs8-modal-trigger\{flex:0 0 auto;align-self:flex-start/);
assert.ok(layout.includes('assets/app.js?v=7.19')&&layout.includes('assets/layout_spacing_v713.css?v=7.19'));
console.log('PASS: inline approvals, required confirmation, compact buttons, responsive wrapping and cache busting.');
