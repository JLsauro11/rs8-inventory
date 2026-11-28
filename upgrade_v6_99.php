<?php
/** v6.99 additive personal notification read-state table. */
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
try {
    guard_csrf();
    if(req('upgrade_action',40)!=='v699_confirm'||($_POST['backup_complete']??'')!=='yes')throw new RuntimeException('Confirm the full database and document backup first.');
    if(!rs8_product_category_schema_ready())throw new RuntimeException('Complete the preceding database upgrades first.');
    db()->exec(rs8_notification_ddl());
    if(!rs8_notifications_schema_ready())throw new RuntimeException('Notification read-state table failed schema verification.');
    $messages[]='Personal notification read state installed. No inventory records, quantities or historical timestamps changed.';
} catch(Throwable $e){error_log('RS8 v6.99 notification upgrade: '.get_class($e).': '.$e->getMessage());$errors[]=$e instanceof PDOException?'Database upgrade failed. Review MySQL logs and verify backup.':$e->getMessage();}
$ready=rs8_notifications_schema_ready();
?>
