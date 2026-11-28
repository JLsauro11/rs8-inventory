<?php
/** Additive v6.59 migration. Existing records remain 'legacy'; no stock movement. */
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];$ready=false;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 try{
  guard_csrf();
  if(req('upgrade_action',40)!=='v659_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Admin must confirm database and uploads backup before v6.59.');
  if(!rs8_intake_schema_ready()||!rs8_supervisor_schema_ready())throw new RuntimeException('Complete previously listed upgrades before v6.59.');
  $columns=[
   ['receivings','workflow_mode',"ALTER TABLE receivings ADD COLUMN workflow_mode ENUM('legacy','prechecked') NOT NULL DEFAULT 'legacy' AFTER status"],
   ['outbounds','workflow_mode',"ALTER TABLE outbounds ADD COLUMN workflow_mode ENUM('legacy','prechecked') NOT NULL DEFAULT 'legacy' AFTER status"],
   ['outbound_lines','quality_disposition',"ALTER TABLE outbound_lines ADD COLUMN quality_disposition ENUM('good','hold','damaged') NOT NULL DEFAULT 'good' AFTER qty_requested"],
   ['outbound_lines','quarantine_bin_id',"ALTER TABLE outbound_lines ADD COLUMN quarantine_bin_id INT UNSIGNED NULL AFTER quality_disposition"],
   ['outbound_lines','quality_note',"ALTER TABLE outbound_lines ADD COLUMN quality_note VARCHAR(500) NULL AFTER quarantine_bin_id"],
  ];
  // MySQL DDL autocommits: each statement is separately safe to rerun.
  foreach($columns as [$table,$column,$sql]){
   $present=(int)scalar('SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',[$table,$column]);
   if(!$present)db()->exec($sql);
  }
  if((int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='outbound_lines' AND COLUMN_NAME='quarantine_bin_id' AND REFERENCED_TABLE_NAME='bins'")===0){
   db()->exec('ALTER TABLE outbound_lines ADD CONSTRAINT fk_outl_quarantine_bin FOREIGN KEY (quarantine_bin_id) REFERENCES bins(id)');
  }
  if(!rs8_prechecked_schema_ready())throw new RuntimeException('New workflow columns could not be confirmed.');
  audit_event('migration_v6_59','user',u_id(),'Installed prechecked workflows and quality-disposition fields. Existing stock and statuses unchanged.');
  $messages[]='Prechecked workflows enabled. Historical documents stay on their original processes; no stock quantity changed.';
 }catch(Throwable $e){error_log('RS8 v6.59 upgrade '.get_class($e));$errors[]=$e instanceof PDOException?'Migration failed. Check Hostinger MySQL error log, then retry this idempotent upgrade.':$e->getMessage();}
}
$ready=rs8_prechecked_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v6.59 Prechecked Flow</title></head><body><main><h1>v6.59 · Prechecked Receiving & Releasing</h1><?php foreach($messages as $m):?><p><?=h($m)?></p><?php endforeach;?><?php foreach($errors as $m):?><p><?=h($m)?></p><?php endforeach;?><?php if($ready):?><p>Schema verified.</p><?php endif;?><a href="index.php?page=system_maintenance&amp;tab=upgrades">Back to System Maintenance</a></main></body></html>
