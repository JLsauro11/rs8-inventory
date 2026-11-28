'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const root=path.resolve(__dirname,'..');
const src=file=>fs.readFileSync(path.join(root,file),'utf8');
for(const file of ['pages/receiving.php','pages/receivings.php','pages/releasings.php','pages/releasing.php','app/actions.php','app/receipt_v611.php','schema.sql']){
 assert.doesNotMatch(src(file),/external_ir_ref|External NetSuite IR|External NetSuite Item Receipt/i,`No removed IR dependency in ${file}`);
}
const receipt=src('app/receipt_v611.php');
const review=src('assets/receipt_v611.js');
const release=src('pages/releasings.php');
const releaseJS=src('assets/releasing_entry_v628.js');
// v6.69 scanned Releasing now mirrors Receiving (no visible source-bin editor).
assert.doesNotMatch(receipt,/data-rs8-review-source-bin|rs8-review-pick-bin|review_source_bin\[\]/,'No OCR source-bin picker in Releasing');
assert.match(review,/function automaticReleaseBin\(\)/,'Canonical bin assigned invisibly');
assert.match(review,/validAutomaticSourceBin\(\)/,'Missing/ambiguous warehouse source fails review');
assert.match(review,/line\.querySelector\('select\[name="bin_id\[\]"\]'\)\.value=assignedSourceBin/,'POST uses warehouse source selection');
assert.match(release,/data-rs8-good-bin-map/,'Server exposes configured source bin read-only');
assert.match(src('app/actions.php'),/if\(\$mode==='upload'\)\{[\s\S]*?rs8_prechecked_default_good_bin\(\$warehouse\)/,'Server derives source bin for uploaded releases inside transaction');
assert.match(release,/select_bin_html\('bin_id\[\]','available'\)/,'Manual releasing retains physical source choice');
assert.match(release,/data-rs8-upload-verified-lines hidden aria-hidden="true"/,'Duplicate output stays hidden');
assert.doesNotMatch(release,/Pick bins for verified products|Source bins for dispatch/,'No duplicate editable product section');
assert.match(releaseJS,/uploadLines\.hidden=true/,'JS also keeps duplicate rows hidden');
assert.match(releaseJS,/validLine\(row\)/,'Server payload validation still uses source bin');
const users=src('pages/users.php');const actions=src('app/actions.php');const helpers=src('app/helpers.php');
assert.match(users,/data-rs8-user-reset/,'Each user has Reset Password action');
assert.match(users,/name="confirm_password"/,'Confirm new password');
assert.match(users,/name="confirm_admin_reset"/,'Mandatory reset acknowledgement');
assert.match(actions,/function action_user_password\(\): void \{\s*require_role\('admin'\)/,'Admin-only password reset');
assert.match(actions,/password_hash\(\$pw,PASSWORD_DEFAULT\)/,'Secure password hashing');
assert.match(actions,/audit_event\('password_reset'/,'Audit trail, no password');
assert.match(helpers,/hash_equals\(\(string\)\$_SESSION\['auth_fingerprint'\],\$fingerprint\)/,'Sessions invalid after reset');
assert.match(helpers,/if \(!isset\(\$_SESSION\['auth_fingerprint'\]\)\)/,'Pre-upgrade sessions cannot bypass reset invalidation');
for(const page of ['pages/inventory.php','pages/activity.php']){
 const content=src(page);
 assert.match(content,/http_build_query/,'Export links preserve active filters');
 assert.match(content,/format'=>'xlsx/,'Excel report available');
 assert.match(content,/format'=>'csv/,'CSV report available');
 assert.match(content,/class="btn secondary rs8-print-button"/,"Full print report available as a separate button");
}
const reports=src('app/reports_v668.php');
assert.match(reports,/rs8_export_portable_zip/,'XLSX works without PHP ZipArchive');
assert.match(reports,/autoFilter ref=/,'XLSX autofilter');
assert.match(reports,/pane ySplit="6"/,'Frozen Excel header');
assert.match(reports,/rs8_export_report_rows/,'Export all matching records');
assert.doesNotMatch(reports,/LIMIT 10000/,'No 10000-record truncation');
assert.match(src('app/layout.php'),/print_reports_v668\.css/,'Global print improvements loaded');
assert.match(src('assets/print_reports_v668.css'),/thead,table\.mobile-cards thead\{display:table-header-group/,'Repeat table heading for multi-page print');
console.log('PASS: v6.69 source-bin auto-selection, OCR review, password reset, and export/print wiring.');
