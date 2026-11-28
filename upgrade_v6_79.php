<?php
/** v6.79: additive category and For Packaging opening-balance audit columns. */
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
  guard_csrf();
  if(req('upgrade_action',40)!=='v679_confirm'||($_POST['backup_complete']??'')!=='yes')
    throw new RuntimeException('Confirm a full MySQL and uploaded-document backup before continuing.');
  if(!rs8_three_conditions_schema_ready())throw new RuntimeException('Run the v6.77 three-condition migration before v6.79.');
  $columns=[
    ['products','category',"ALTER TABLE products ADD COLUMN category ENUM('oils','parts') NULL DEFAULT NULL AFTER pcs_per_box"],
    ['opening_balances','total_packaging',"ALTER TABLE opening_balances ADD COLUMN total_packaging BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER total_good"],
    ['opening_balance_lines','packaging_qty',"ALTER TABLE opening_balance_lines ADD COLUMN packaging_qty INT UNSIGNED NOT NULL DEFAULT 0 AFTER good_qty"],
  ];
  foreach($columns as [$table,$column,$ddl]){
    if((int)scalar('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',[$table,$column])===0){
      db()->exec($ddl);$messages[]='Added '.$table.'.'.$column.' (no historical values changed).';
    }
  }
  if(!rs8_product_category_schema_ready())throw new RuntimeException('v6.79 columns could not be verified. Review MySQL logs.');
  audit_event('migration_v6_79','user',u_id(),'Product Categories Oils/Parts and auditable For Packaging beginning balances enabled; no stock altered.');
  $messages[]='Ready. Existing products remain Unassigned until an Admin reviews the Category. No stock quantities or ledger entries were changed.';
 }catch(Throwable $e){
  error_log('RS8 v6.79 upgrade: '.get_class($e).': '.$e->getMessage());
  $errors[]=$e instanceof PDOException?'Database upgrade failed. Inspect Hostinger MySQL logs and verify the backup.':$e->getMessage();
 }
}
$ready=rs8_product_category_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v6.79 Product Category / Opening Stock</title></head><body><main><h1>v6.79 - Product Categories and For Packaging Opening Stock</h1>
<?php foreach($messages as $message):?><p><?=h($message)?></p><?php endforeach;?>
<?php foreach($errors as $message):?><p><?=h($message)?></p><?php endforeach;?>
<?php if($ready):?><p>Database is ready. No product category was guessed, and no inventory was changed by this upgrade.</p><?php endif;?>
<a href="index.php?page=system_maintenance&amp;tab=upgrades">Back to System Maintenance</a></main></body></html>
