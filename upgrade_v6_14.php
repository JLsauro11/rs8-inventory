<?php
/** Manual, admin-confirmed v6.14 role extension + independent cancellation queue.
 * Never changes on-hand stocks, historical transactions, or existing role assignments.
 */
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
  guard_csrf();
  if(req('upgrade_action',40)!=='v614_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Explicit backup and migration confirmation required.');
  if(!rs8_roles_schema_ready())throw new RuntimeException('Complete v6.13 role consolidation before v6.14.');
  $type=strtolower((string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='role'"));
  if($type==="enum('viewer','admin_officer','admin')"){
   db()->exec("ALTER TABLE users MODIFY COLUMN role ENUM('viewer','admin_officer','warehouse_supervisor','admin') NOT NULL DEFAULT 'viewer'");
   $messages[]='Warehouse Supervisor role added. Existing accounts and assigned warehouses unchanged.';
  }elseif($type!=="enum('viewer','admin_officer','warehouse_supervisor','admin')")throw new RuntimeException('Unknown role schema. Refusing to alter account roles automatically.');
  db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS cancellation_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  record_type ENUM('receiving','outbound','return','audit','adjustment') NOT NULL,
  record_id INT UNSIGNED NOT NULL,
  location_id INT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  active_key VARCHAR(80) NULL,
  requested_by INT UNSIGNED NOT NULL,
  reviewed_by INT UNSIGNED NULL,
  review_note VARCHAR(500) NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY ux_cancel_active(active_key),
  INDEX idx_cancel_location_status(location_id,status,created_at),
  CONSTRAINT fk_cancel_location FOREIGN KEY(location_id) REFERENCES locations(id),
  CONSTRAINT fk_cancel_requester FOREIGN KEY(requested_by) REFERENCES users(id),
  CONSTRAINT fk_cancel_reviewer FOREIGN KEY(reviewed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
  if(!rs8_supervisor_schema_ready())throw new RuntimeException('The supervisor migration did not pass verification; check database permissions and table schema.');
  audit_event('migration_v6_14','user',u_id(),'Warehouse Supervisor role and independent cancellation requests enabled; no stock changes');
  $messages[]='Verified: 4 roles and controlled cancellation queue. Inventory data was not changed.';
 }catch(Throwable $e){error_log('RS8 v6.14 upgrade: '.$e);$errors[]=$e instanceof PDOException?'Database update failed: verify permissions and review MySQL/PHP error logs.':$e->getMessage();}
}
$ready=rs8_supervisor_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v6.14 Supervisor Upgrade</title><link rel="stylesheet" href="assets/app.css"></head><body class="login-body"><main class="login-wrap"><section class="login-panel"><h1>v6.14 · Warehouse Supervisor & Approvals</h1><p>Adds the Supervisor role and an independent cancellation-review queue. Existing users remain in their roles. No stock quantity or historical transaction is modified.</p><?php foreach($messages as $m):?><div class="alert success"><?=h($m)?></div><?php endforeach;?><?php foreach($errors as $e):?><div class="alert error"><?=h($e)?></div><?php endforeach;?><?php if($ready):?><div class="alert success">Four roles and cancellation approval queue verified.</div><?php endif;?><a class="btn secondary" href="index.php?page=system_maintenance&amp;tab=upgrades">Return to System Maintenance</a></section></main></body></html>
