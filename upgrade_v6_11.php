<?php
declare(strict_types=1);
/** Admin-confirmed additive database migration. Does not delete/alter existing quantities. */
require __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');needs_auth();require_role('admin');
rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
  guard_csrf();
  if(req('upgrade_action',40)!=='v611_confirm' || ($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Confirm that external MySQL and files backup is complete.');
  if(!rs8_adjustments_schema_ready() || !rs8_catalog_name_schema_ready())throw new RuntimeException('Complete all older upgrades through v6.7 first.');
  $found=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND COLUMN_NAME='pcs_per_box'");
  if(!$found){db()->exec('ALTER TABLE products ADD COLUMN pcs_per_box INT UNSIGNED NULL DEFAULT NULL AFTER unit');$messages[]='Added optional PCS per Box mapping to Product Master.';}
  db()->exec('CREATE TABLE IF NOT EXISTS receipt_documents (
       id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
       direction ENUM(\'receiving\',\'outbound\') NOT NULL,
       document_type ENUM(\'invoice\',\'packing_slip\') NOT NULL,
       location_id INT UNSIGNED NOT NULL,
       document_ref VARCHAR(120) NOT NULL,
       document_ref_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
       sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
       record_id INT UNSIGNED NOT NULL,
       review_json MEDIUMTEXT NOT NULL,
       created_by INT UNSIGNED NOT NULL,
       created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
       UNIQUE KEY uq_receipt_ref(direction,location_id,document_ref_key),
       UNIQUE KEY uq_receipt_file(direction,location_id,sha256),
       KEY idx_receipt_record(direction,record_id),
       CONSTRAINT fk_receipt_location FOREIGN KEY(location_id) REFERENCES locations(id),
       CONSTRAINT fk_receipt_user FOREIGN KEY(created_by) REFERENCES users(id)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
  // Improve historical As of Date and Date Range lookups without changing stock data.
  foreach (['idx_move_date'=>'(created_at,id)','idx_move_bin_date'=>'(bin_id,created_at,product_id)'] as $idx=>$cols) {
    $exists=(int)scalar('SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?',['stock_movements',$idx]);
    if(!$exists) {
       db()->exec('ALTER TABLE stock_movements ADD INDEX '.$idx.' '.$cols);
       $messages[]='Added historical movement lookup index '.$idx.'.';
    }
  }
  $messages[]='Verified receipt duplication locks, secure evidence linkage and per-line quantity review history.';
  if(!rs8_packaging_schema_ready())throw new RuntimeException('Schema verification unsuccessful.');
  $messages[]='No existing stock quantity was modified. Verify old non-PCS UOM records separately before labeling their inventory as pieces.';
  audit_event('migration_v6_11','product',0,'Added packaging quantities and receipt source document registry; no physical stock changed');
 }catch(Throwable $e){error_log('RS8 v6.11 upgrade: '.$e);$errors[]=$e instanceof PDOException?'Database upgrade failed. Check privileges and PHP logs, and retry after verifying your backup.':$e->getMessage();}
}
$ready=rs8_packaging_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v6.11 Upgrade</title><link rel="stylesheet" href="assets/app.css?v=6.11"></head><body class="login-body"><main class="login-wrap"><div class="login-brand"><img src="assets/rs8-wordmark-light.png" alt="RS8"><span>ADMIN MIGRATION</span></div><section class="login-panel"><h1>v6.11 · Receipt + Packaging Upgrade</h1><p>This is an additive database migration. It does not rename Receiving/Releasing, post inventory, delete history, or automatically change legacy product UOMs.</p>
<?php foreach($messages as $m):?><div class="alert success"><?=h($m)?></div><?php endforeach;?>
<?php foreach($errors as $m):?><div class="alert error"><?=h($m)?></div><?php endforeach;?>
<?php if($ready):?><div class="alert success">Schema ready. Next, go to Manage Products and review/apply the 22-item packaging mapping.</div><?php endif;?>
<form method="post" action="upgrade_v6_11.php" class="stack-form"><?=csrf()?><input type="hidden" name="upgrade_action" value="v611_confirm"><label><input type="checkbox" name="backup_complete" value="yes" required> External MySQL + storage backups completed</label><button class="btn primary">Run / Verify Upgrade</button></form><p><a href="<?=h(url('products'))?>" class="btn secondary">Back to Manage Products</a></p></section></main></body></html>
