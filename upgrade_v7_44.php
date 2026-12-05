<?php
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();require_role('admin');rs8_maintenance_gate_upgrade_direct();
$messages=[];$errors=[];
try{
    guard_csrf();
    if(req('upgrade_action',40)!=='v744_confirm'||($_POST['backup_complete']??'')!=='yes')
        throw new RuntimeException('Confirm the verified backup and authorize the November 1, 2026 legacy cutoff.');
    $result=rs8_apply_legacy_begbal_cutoff_v744();
    $messages[]='November 1, 2026 BEGBAL cutoff: '.$result['items'].' missing item dates and '.$result['movements'].' missing original movement dates populated. Quantities and other dates were preserved.';
    if(!rs8_legacy_begbal_cutoff_ready())throw new RuntimeException('Cutoff completion verification failed.');
}catch(Throwable $e){
    error_log('RS8 v7.44: '.$e->getMessage());
    $errors[]=$e instanceof PDOException?'Database update failed. Check MySQL logs and verified backups before retrying.':$e->getMessage();
}
$ready=!$errors && rs8_legacy_begbal_cutoff_ready();
