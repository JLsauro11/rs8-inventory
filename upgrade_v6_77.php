<?php
/**
 * v6.77: three active stock conditions. The five original HOLD bins are
 * retired ONLY after proving they contain zero PCS and have no pending
 * operations. Historical foreign keys and posted ledger rows are preserved.
 * No condition type, quantity or stock movement is silently reclassified.
 */
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();
require_role('admin');
rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
 try {
  guard_csrf();
  if (req('upgrade_action',40)!=='v677_confirm' || ($_POST['backup_complete']??'')!=='yes') {
   throw new RuntimeException('Verify complete MySQL and private file backups first.');
  }
  if (!rs8_packaging_bin_seed_ready()) {
   throw new RuntimeException('Run the v6.75 and v6.76 For Packaging upgrades first.');
  }
  // Preflight BEFORE any ALTER TABLE statement (MySQL DDL commits implicitly).
  $checks=[
   ["SELECT COUNT(*) FROM stock_balances s JOIN bins b ON b.id=s.bin_id WHERE b.type='hold' AND s.qty<>0",
    'Legacy storage still has nonzero stock. Physically reconcile and transfer verified quantities before retrying; no stock was changed.'],
   ["SELECT COUNT(*) FROM receiving_lines rl JOIN receivings r ON r.id=rl.receiving_id JOIN bins b ON b.id=rl.bin_id WHERE b.type='hold' AND r.status NOT IN ('posted','cancelled')",
    'An unfinished Receiving document still references legacy storage. Complete or cancel it before retrying.'],
   ["SELECT COUNT(*) FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id LEFT JOIN bins b ON b.id=ol.quarantine_bin_id WHERE o.status NOT IN ('dispatched','delivered','cancelled') AND (ol.quality_disposition='hold' OR b.type='hold')",
    'An unfinished Releasing document still uses an old quality destination. Complete or cancel it before retrying.'],
   ["SELECT COUNT(*) FROM return_lines rl JOIN return_cases r ON r.id=rl.return_id LEFT JOIN bins b ON b.id=rl.bin_id WHERE r.status NOT IN ('posted','cancelled') AND (rl.disposition='hold' OR b.type='hold')",
    'An unfinished Return still uses an old quality destination. Complete or cancel it before retrying.'],
   ["SELECT COUNT(*) FROM audits a JOIN bins b ON b.id=a.bin_id WHERE b.type='hold' AND a.status NOT IN ('approved','closed','cancelled')",
    'An unfinished audit targets legacy storage. Complete or cancel it before retrying.'],
  ];
  if (rs8_adjustments_schema_ready()) $checks[]=[
    "SELECT COUNT(*) FROM inventory_adjustments a JOIN bins b ON b.id=a.bin_id WHERE b.type='hold' AND a.status IN ('draft','pending_approval')",
    'An unfinished inventory adjustment uses legacy storage. Complete or cancel it before retrying.'
  ];
  foreach ($checks as [$sql,$message]) if ((int)scalar($sql)>0) throw new RuntimeException($message);

  // Append required ENUM values; keep old internal values for posted history.
  // Retaining prior ENUM entries avoids coercion or corruption of old rows.
  $enumType=static function(string $table,string $column): string {
      return (string)(scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='".$table."' AND COLUMN_NAME='".$column."' LIMIT 1") ?? '');
  };
  if (!str_contains($enumType('outbound_lines','quality_disposition'),"'for_packaging'")) {
      db()->exec("ALTER TABLE outbound_lines MODIFY COLUMN quality_disposition ENUM('good','hold','damaged','for_packaging') NOT NULL DEFAULT 'good'");
  }
  if (!str_contains($enumType('return_lines','disposition'),"'for_packaging'")) {
      db()->exec("ALTER TABLE return_lines MODIFY COLUMN disposition ENUM('restock','hold','damaged','for_packaging') NULL DEFAULT NULL");
  }
  if (!str_contains($enumType('stock_movements','movement_type'),"'return_packaging'")) {
      db()->exec("ALTER TABLE stock_movements MODIFY COLUMN movement_type ENUM('receipt','dispatch','return_restock','return_hold','return_damaged','audit_adjust','transfer_in','transfer_out','opening_balance','opening_reversal','adjust_short','adjust_over','return_packaging') NOT NULL");
  }
  $retired=tx(static function(): array {
      $rows=all("SELECT id,location_id,code FROM bins WHERE type='hold' AND is_active=1 ORDER BY id FOR UPDATE");
      // Revalidate the most important precondition under row locks.
      if ((int)scalar("SELECT COUNT(*) FROM stock_balances s JOIN bins b ON b.id=s.bin_id WHERE b.type='hold' AND s.qty<>0")>0) {
          throw new RuntimeException('Legacy storage has new stock. No bins were retired.');
      }
      foreach ($rows as $bin) {
          q("UPDATE bins SET is_active=0 WHERE id=? AND type='hold' AND is_active=1",[(int)$bin['id']]);
          audit_event('legacy_bin_retired','bin',(int)$bin['id'],'v6.77: zero-stock legacy bin disabled; code/ID and posted ledger kept for immutable historical audit');
      }
      return $rows;
  });
  if (!rs8_three_conditions_schema_ready()) throw new RuntimeException('Final verification did not pass. Review the migration status and server logs; do not reset stock.');
  audit_event('migration_v6_77','user',u_id(),'Final Good / For Packaging / Damage workflows enabled; '.count($retired).' empty legacy bins archived without stock changes.');
  $messages[]='Three-condition migration complete: Good, For Packaging and Damage only for new transactions and active bins.';
  $messages[]=count($retired).' unused legacy bins retired. Historical references and every stock movement were preserved.';
 } catch(Throwable $e) {
   error_log('RS8 v6.77 migration '.get_class($e).': '.$e->getMessage());
   $errors[]=$e instanceof PDOException?'Database upgrade failed. Check MySQL error logs; your database backup can be restored if necessary.':$e->getMessage();
 }
}
$ready=rs8_three_conditions_schema_ready();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v6.77 Three Storage Conditions</title></head><body><main><h1>v6.77 - Final Three Storage Conditions</h1>
<?php foreach($messages as $m):?><p><?=h($m)?></p><?php endforeach;?>
<?php foreach($errors as $e):?><p><?=h($e)?></p><?php endforeach;?>
<?php if($ready):?><p>Verified: only Good, For Packaging and Damage can be used by active inventory workflows.</p><?php endif;?>
<a href="index.php?page=system_maintenance&amp;tab=upgrades">Back to System Maintenance</a></main></body></html>
