<?php
/** v6.75 additive storage-condition migration. No inventory record or balance changes. */
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];$ready=false;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
  guard_csrf();
  if(req('upgrade_action',40)!=='v675_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Confirm verified MySQL and storage backups before running v6.75.');
  if(!rs8_prechecked_schema_ready())throw new RuntimeException('Complete the earlier prechecked Receiving and Releasing upgrade first.');
  if(!rs8_bin_packaging_schema_ready()){
   // Append only; never reorder existing ENUM members or reclassify HOLD inventory.
   db()->exec("ALTER TABLE bins MODIFY COLUMN type ENUM('available','hold','damaged','for_packaging') NOT NULL DEFAULT 'available'");
  }
  if(!rs8_bin_packaging_schema_ready())throw new RuntimeException('For Packaging schema verification failed.');
  audit_event('migration_v6_75','user',u_id(),'Added For Packaging as distinct storage condition. No bin was reclassified and no stock movement was posted.');
  $messages[]='For Packaging condition enabled. Existing Good, Hold and Damaged bins and quantities are unchanged.';
 }catch(Throwable $e){error_log('RS8 v6.75 upgrade '.get_class($e));$errors[]=$e instanceof PDOException?'Database upgrade failed; inspect Hostinger MySQL logs, then retry this idempotent migration.':$e->getMessage();}
}
$ready=rs8_bin_packaging_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v6.75 Storage Conditions</title></head><body><main><h1>v6.75 · Storage Conditions</h1><?php foreach($messages as $m):?><p><?=h($m)?></p><?php endforeach;?><?php foreach($errors as $m):?><p><?=h($m)?></p><?php endforeach;?><?php if($ready):?><p>Schema verified. No stock quantities changed.</p><?php endif;?><a href="index.php?page=system_maintenance&amp;tab=upgrades">Back to System Maintenance</a></main></body></html>
