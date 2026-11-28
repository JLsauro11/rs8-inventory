<?php
/** Manual v6.15 migration: only new draft/request tables. No stock/history edits. */
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth(); require_role('admin'); rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
  guard_csrf();
  if(req('upgrade_action',40)!=='v615_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Confirm verified MySQL/storage backup before the v6.15 upgrade.');
  if(!rs8_supervisor_schema_ready()||!rs8_packaging_schema_ready()||!rs8_catalog_name_schema_ready())throw new RuntimeException('Complete existing through-v6.14 upgrades before v6.15.');
  db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS product_intake_drafts (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 direction ENUM('receiving','outbound') NOT NULL,
 location_id INT UNSIGNED NOT NULL,
 created_by INT UNSIGNED NOT NULL,
 status ENUM('pending_supervisor','pending_admin','needs_revision','ready','completed','cancelled') NOT NULL DEFAULT 'pending_supervisor',
 form_json MEDIUMTEXT NOT NULL,
 ocr_text MEDIUMTEXT NOT NULL,
 document_type ENUM('invoice','packing_slip') NOT NULL,
 document_ref VARCHAR(120) NOT NULL DEFAULT '',
 document_name VARCHAR(240) NOT NULL,
 document_stored VARCHAR(150) NOT NULL,
 document_mime VARCHAR(100) NOT NULL,
 document_sha CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 active_sha CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 active_ref_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 document_size INT UNSIGNED NOT NULL,
 completed_record_id INT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_intake_warehouse_status(location_id,status,created_at),
 KEY idx_intake_requester(created_by,status),
 UNIQUE KEY ux_intake_active_sha(direction,location_id,active_sha),
 UNIQUE KEY ux_intake_active_ref(direction,location_id,active_ref_key),
 KEY idx_intake_sha(direction,location_id,document_sha),
 CONSTRAINT fk_intake_location FOREIGN KEY(location_id) REFERENCES locations(id),
 CONSTRAINT fk_intake_requester FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
  db()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS product_intake_lines (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 draft_id INT UNSIGNED NOT NULL,
 line_no SMALLINT UNSIGNED NOT NULL,
 source_name VARCHAR(240) NOT NULL,
 proposed_name VARCHAR(240) NOT NULL,
 source_qty INT UNSIGNED NULL,
 unit ENUM('box','pcs') NULL,
 pcs_per_box INT UNSIGNED NULL,
 matched_product_id INT UNSIGNED NULL,
 resolved_product_id INT UNSIGNED NULL,
 status ENUM('matched','pending_supervisor','pending_admin','approved','rejected') NOT NULL,
 supervisor_by INT UNSIGNED NULL,
 supervisor_note VARCHAR(500) NULL,
 admin_by INT UNSIGNED NULL,
 admin_note VARCHAR(500) NULL,
 UNIQUE KEY ux_intake_line(draft_id,line_no),
 KEY idx_intake_line_status(status),
 CONSTRAINT fk_intake_line_draft FOREIGN KEY(draft_id) REFERENCES product_intake_drafts(id),
 CONSTRAINT fk_intake_line_matched FOREIGN KEY(matched_product_id) REFERENCES products(id),
 CONSTRAINT fk_intake_line_resolved FOREIGN KEY(resolved_product_id) REFERENCES products(id),
 CONSTRAINT fk_intake_line_supervisor FOREIGN KEY(supervisor_by) REFERENCES users(id),
 CONSTRAINT fk_intake_line_admin FOREIGN KEY(admin_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
  if(!rs8_intake_schema_ready())throw new RuntimeException('v6.15 schema verification failed. Review MySQL logs.');
  audit_event('migration_v6_15','user',u_id(),'Created pending product review and saved document draft tables; physical stock not touched');
  $messages[]='Product verification queue and recoverable document drafts are ready. No stocks were changed.';
 }catch(Throwable $e){error_log('RS8 v6.15 migration: '.$e);$errors[]=$e instanceof PDOException?'Database migration failed. Check MySQL logs and user rights.':$e->getMessage();}
}
$ready=rs8_intake_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v6.15 Product Verification</title><link rel="stylesheet" href="assets/app.css"></head><body class="login-body"><main class="login-wrap"><section class="login-panel"><h1>v6.15 &middot; Pending Product Verification</h1><p>Adds non-posting document drafts, Supervisor review and Admin product approval. Existing stock balances, users and transaction history remain unchanged.</p><?php foreach($messages as $m):?><div class="alert success"><?=h($m)?></div><?php endforeach;?><?php foreach($errors as $e):?><div class="alert error"><?=h($e)?></div><?php endforeach;?><?php if($ready):?><div class="alert success">v6.15 schema ready.</div><?php endif;?><a class="btn secondary" href="index.php?page=system_maintenance&amp;tab=upgrades">Back to System Maintenance</a></section></main></body></html>
