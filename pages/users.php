<?php
require_role('admin');
$users=all('SELECT id,full_name,username,role,is_active,last_login,created_at FROM users ORDER BY id');
$rolesReady=rs8_supervisor_schema_ready();
$locations=warehouse_options();
$assigned=all('SELECT ul.user_id,ul.location_id,l.code FROM user_locations ul JOIN locations l ON l.id=ul.location_id WHERE l.is_active=1 AND l.code IN ('.approved_warehouse_code_sql().') ORDER BY l.code');
$mapping=[]; $labels=[]; $approvedNames=approved_warehouse_names();
foreach($assigned as $row) { $mapping[(int)$row['user_id']][]=(int)$row['location_id']; $labels[(int)$row['user_id']][]=$approvedNames[$row['code']]??$row['code']; }
function location_checks(array $locations): void { ?>
  <fieldset class="location-assignments" data-location-role-container><legend>Authorized warehouses / locations</legend>
    <p class="note">Select one or more locations. Non-admin accounts can access ONLY the selected warehouses. Admin can access all.</p>
    <div class="location-check-grid">
      <?php foreach($locations as $loc): ?><label class="location-check"><input type="checkbox" name="location_ids[]" value="<?=$loc['id']?>"><span><?=h($loc['name'])?></span></label><?php endforeach; ?>
    </div>
  </fieldset>
<?php }
?>
<?php if(!$rolesReady):?><div class="alert warning"><strong>Action required:</strong> Run the v6.14 Warehouse Supervisor & Approvals upgrade in <a class="table-link" href="<?=h(url('system_maintenance',['tab'=>'upgrades']))?>">System Maintenance</a> before creating users or changing permission roles. Existing accounts, passwords, warehouse assignments and stock records will be preserved.</div><?php endif;?>
<section class="rs8-role-permissions" aria-label="Access levels">
  <div><strong>Viewer</strong><span>Browse all operational pages, search, filter and export. Cannot create, edit, upload, approve or post transactions.</span></div>
  <div><strong>Admin Officer</strong><span>Assigned-warehouse transactions and submissions. Sensitive stock corrections require Warehouse Supervisor/Admin approval; cancellations and voids require Admin approval. No administration controls.</span></div>
  <div><strong>Warehouse Supervisor</strong><span>Assigned warehouses only: warehouse operations and existing audit/adjustment/receiving posting approvals. May directly cancel unposted Receiving/Releasing in assigned warehouses; posted voids and other queued decisions require Admin approval. Cannot administer users, catalogs, warehouses or upgrades.</span></div>
  <div><strong>Admin</strong><span>Full global access to all warehouses and approvals, including warehouses without a Supervisor; sole approver of posted voids and other queued cancellation decisions, with automatic approval of own valid submissions; account administration, master data, upgrades and protected reset.</span></div>
</section>
<div class="grid-2"><section class="card"><div class="card-head"><div><h3>User accounts &amp; warehouse access</h3><p>Four clear permission levels, enforced by the server. Warehouse assignments are retained.</p></div><span class="tag">ADMIN ONLY</span></div>
<?=rs8_table_filters('rs8-users',[
 ['key'=>'role','label'=>'Role','values'=>rs8_filter_options($users,'role')],
 ['key'=>'status','label'=>'Status','values'=>['active'=>'Active','inactive'=>'Inactive']]
],'Search employee or username...')?>
<div class="table-wrap"><table id="rs8-users" class="rs8-list-table"><thead><tr><th>Employee</th><th>Role</th><th>Authorized location(s)</th><th>Status</th><th class="actions-head">Actions</th></tr></thead><tbody>
<?php foreach($users as $u):$ids=$mapping[(int)$u['id']]??[]; ?>
<tr data-filter-role="<?=h($u['role'])?>" data-filter-status="<?=$u['is_active']?'active':'inactive'?>"><td><b><?=h($u['full_name'])?></b><div class="ref-line">@<?=h($u['username'])?></div></td>
<td><?=badge($u['role'])?></td><td><span class="small"><?=h($u['role']==='admin'?'All location':(implode(' · ',$labels[(int)$u['id']]??[])?:'NOT ASSIGNED'))?></span></td>
<td><?=badge($u['is_active']?'active':'inactive')?></td><td class="actions-cell"><div class="rs8-row-actions">
<?php if($rolesReady):?><button type="button" class="btn light small-btn" data-edit-form="user_edit" data-edit-title="Edit employee warehouse access" data-record="<?=h(json_encode(['id'=>$u['id'],'full_name'=>$u['full_name'],'username'=>$u['username'],'role'=>$u['role'],'location_ids'=>$ids],JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT))?>">Edit</button><?php endif;?>
<button type="button" class="btn secondary small-btn rs8-user-reset-action" data-rs8-user-reset data-user-id="<?=(int)$u['id']?>" data-user-name="<?=h($u['full_name'])?>" aria-label="Reset password for <?=h($u['full_name'])?>">Reset Password</button>
<?php if((int)$u['id']!==u_id()):?><?=form_open('user_toggle','inline-form')?><input type="hidden" name="id" value="<?=$u['id']?>"><button class="btn light small-btn"><?=$u['is_active']?'Disable':'Enable'?></button></form><?php endif;?></div></td></tr>
<?php endforeach;?></tbody></table></div></section>
<div><?php if($rolesReady):?><section class="card crud-cta-card rs8-inline-action-card" data-rs8-inline-action="user_create"><h3>Create employee account</h3>
<?=form_open('user_create','stack-form')?>
<?=field('Full name','full_name')?><?=field('Login username','username')?>
<label class="field"><span>Permission role</span><select name="role" data-location-role-select required><option value="viewer">Viewer — read-only, all operations pages</option><option value="admin_officer">Admin Officer — transactions and submissions</option><option value="warehouse_supervisor">Warehouse Supervisor — operations & approvals</option><option value="admin">Admin — complete system control</option></select></label>
<?php location_checks($locations); ?>
<?=field('Temporary password (minimum 6 characters)','password','password','',true,'minlength="6" autocomplete="new-password"')?>
<button class="btn primary" type="submit">Create account →</button></form></section><?php endif;?>
<section class="card crud-cta-card rs8-inline-action-card" data-rs8-inline-action="user_password"><h3>Reset employee password</h3><p class="note">Admin only. Choose the employee from the Actions column or the selector below. Passwords are never emailed, displayed in audit logs, or exported. Current sessions will be signed out after a reset.</p>
<?=form_open('user_password','stack-form')?>
<label class="field"><span>Employee account</span><select name="id" required><?php foreach($users as $u):?><option value="<?=$u['id']?>"><?=h($u['full_name'].' / @'.$u['username'])?></option><?php endforeach;?></select></label>
<label class="field"><span>New password (minimum 8 characters)</span><input type="password" name="new_password" minlength="8" maxlength="256" autocomplete="new-password" required></label>
<label class="field"><span>Confirm new password</span><input type="password" name="confirm_password" minlength="8" maxlength="256" autocomplete="new-password" required></label>
<div class="rs8-user-reset-tools"><button class="btn light" type="button" data-rs8-generate-password>Generate strong password</button><button class="btn light" type="button" data-rs8-show-password>Show password</button></div>
<label class="opening-attestation"><input type="checkbox" name="confirm_admin_reset" value="yes" required><span>I confirm that the selected employee needs a password reset. The previous password will stop working and existing sessions will be signed out.</span></label>
<button class="btn primary" type="submit">Reset employee password →</button></form></section>
</div></div>
<?php if($rolesReady):?><section class="card admin-edit-launch"><h3>Edit existing account</h3>
<?=form_open('user_edit','stack-form')?><input type="hidden" name="id" value="0">
<?=field('Employee full name','full_name')?><?=field('Login username','username','text','',true,'pattern="[A-Za-z0-9._-]{3,80}" minlength="3"')?>
<label class="field"><span>Permission role</span><select name="role" data-location-role-select required><option value="viewer">Viewer — Read only</option><option value="admin_officer">Admin Officer — Transactions</option><option value="warehouse_supervisor">Warehouse Supervisor — Approver</option><option value="admin">Admin — Full access</option></select></label>
<?php location_checks($locations); ?><button type="submit" class="btn primary">Save account and authorized warehouse(s) →</button></form></section><?php endif;?>
