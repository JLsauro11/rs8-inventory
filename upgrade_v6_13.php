<?php
/**
 * RS8 v6.13: administrator-confirmed, non-destructive role consolidation.
 * Use System Maintenance > Database Upgrades. This file is not a public POST endpoint.
 */
declare(strict_types=1);
require_once __DIR__.'/app/bootstrap.php';
header('Cache-Control: private, no-store');
needs_auth();
require_role('admin');
rs8_maintenance_gate_upgrade_direct();
$messages=[];
$errors=[];
if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    try {
        guard_csrf();
        if (req('upgrade_action',40)!=='v613_confirm' || ($_POST['backup_complete']??'')!=='yes') {
            throw new RuntimeException('Verify the external MySQL and storage backups and authorize the migration first.');
        }
        if (!rs8_packaging_schema_ready()) {
            throw new RuntimeException('Run earlier System Maintenance upgrades through v6.11 first.');
        }
        if (!rs8_roles_schema_ready()) {
            // Use a temporary superset to avoid ENUM coercion or truncation of
            // existing warehouse, dispatcher, auditor, or manager accounts.
            $raw=(string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='role'");
            if (!str_starts_with(strtolower($raw),'enum(') || !str_contains($raw,"'admin'") || !str_contains($raw,"'viewer'")) {
                throw new RuntimeException('Unexpected user role schema. No automated account conversion was attempted.');
            }
            // Explicitly refuse unrecognized live roles; never silently demote a person.
            $known=['viewer','admin','admin_officer','manager','warehouse','dispatcher','auditor'];
            $existing=all('SELECT DISTINCT role FROM users');
            foreach($existing as $row) {
                if (!in_array((string)$row['role'],$known,true)) {
                    throw new RuntimeException('Unexpected account role detected. Ask an administrator to review the role database before migration.');
                }
            }
            db()->exec("ALTER TABLE users MODIFY COLUMN role ENUM('viewer','admin_officer','admin','manager','warehouse','dispatcher','auditor') NOT NULL DEFAULT 'viewer'");
            // Preserve usernames, password hashes, login activity, warehouse links and IDs.
            $converted=(int)q("UPDATE users SET role='admin_officer' WHERE role IN ('manager','warehouse','dispatcher','auditor')")->rowCount();
            if ((int)scalar("SELECT COUNT(*) FROM users WHERE role NOT IN ('viewer','admin_officer','admin')")!==0) {
                throw new RuntimeException('Account role conversion was not fully verified. The safe temporary ENUM remains; retry after reviewing errors.');
            }
            // The final database constraint prevents new legacy role values entirely.
            db()->exec("ALTER TABLE users MODIFY COLUMN role ENUM('viewer','admin_officer','admin') NOT NULL DEFAULT 'viewer'");
            $messages[]='Converted '.$converted.' existing operational account(s) to Admin Officer; Admin and Viewer accounts unchanged.';
        }
        if (!rs8_roles_schema_ready()) throw new RuntimeException('The new role constraint could not be verified.');
        $messages[]='Verified three permitted roles. Account passwords, warehouse assignments, transactions, stock and audit history were preserved.';
        audit_event('migration_v6_13','user',u_id(),'Approved role consolidation to Viewer, Admin Officer, Admin; operational role assignments converted without stock changes');
    } catch(Throwable $e) {
        error_log('RS8 v6.13 roles upgrade: '.$e);
        $errors[]=$e instanceof PDOException
            ? 'Database role upgrade failed. Confirm ALTER permissions and backups, review the PHP error log, and retry from System Maintenance.'
            : $e->getMessage();
    }
}
$ready=rs8_roles_schema_ready();
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RS8 v6.13 Roles Upgrade</title><link rel="stylesheet" href="assets/app.css?v=6.13"></head><body class="login-body"><main class="login-wrap"><section class="login-panel"><h1>v6.13 · Three-Tier Account Roles</h1><p>This upgrade converts previous Manager / Warehouse / Dispatcher / Auditor account roles into Admin Officer. It keeps every account, warehouse assignment, password, inventory quantity and transaction history. No reset occurs.</p>
<?php foreach($messages as $message):?><div class="alert success"><?=h($message)?></div><?php endforeach;?>
<?php foreach($errors as $error):?><div class="alert error"><?=h($error)?></div><?php endforeach;?>
<?php if($ready):?><div class="alert success">Verified: Viewer / Admin Officer / Admin.</div><?php endif;?>
<a class="btn secondary" href="<?=h(url('system_maintenance',['tab'=>'upgrades']))?>">Back to System Maintenance</a></section></main></body></html>
