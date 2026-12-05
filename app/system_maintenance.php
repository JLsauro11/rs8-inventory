<?php
declare(strict_types=1);
/**
 * v6.12: an explicit, reviewed migration registry. Future migrations must be
 * added here; arbitrary filename requests and glob-driven execution are forbidden.
 */
function rs8_maintenance_migrations(): array {
    return [
        'v5'=>['version'=>'v5.0','title'=>'Warehouse Access & Locations','description'=>'Warehouse assignments and scoped Receiving / Releasing records.','script'=>'upgrade_v5.php','post'=>'run_location_upgrade','checker'=>'warehouse_schema_ready'],
        'v5_2'=>['version'=>'v5.2','title'=>'Opening Balances','description'=>'Opening-balance documents, item lines and ledger movement type.','script'=>'upgrade_v5_2.php','post'=>'run_opening_upgrade','checker'=>'opening_schema_ready'],
        'v5_3'=>['version'=>'v5.3','title'=>'Product Bulk Import','description'=>'Excel-import records and item-level import history.','script'=>'upgrade_v5_3.php','post'=>'run_bulk_upgrade','checker'=>'bulk_schema_ready'],
        'v5_4'=>['version'=>'v5.4','title'=>'Beginning Stock Controls','description'=>'Warehouse beginning-balance safeguards and indexes.','script'=>'upgrade_v5_4.php','post'=>'run_v5_4','checker'=>'initial_stock_schema_ready'],
        'v5_5'=>['version'=>'v5.5','title'=>'Product Deletion Safeguards','description'=>'Preserved import snapshots for controlled catalog deletion.','script'=>'upgrade_v5_5.php','post'=>'run_v5_5','checker'=>'product_delete_schema_ready'],
        'v5_8'=>['version'=>'v5.8','title'=>'Opening Balance Product Deletion','description'=>'Safe product deletion and historical ledger safeguards.','script'=>'upgrade_v5_8.php','post'=>'run_v5_8','checker'=>'product_opening_delete_schema_ready'],
        'v5_9'=>['version'=>'v5.9','title'=>'Inventory Audit Controls','description'=>'Cancellation and manually discovered stock items.','script'=>'upgrade_v5_9.php','post'=>'run_v5_9','checker'=>'rs8_audit_controls_schema_ready'],
        'v6_6'=>['version'=>'v6.6','title'=>'Item Description Duplicate Protection','description'=>'Product-name identity and a unique-index constraint.','script'=>'upgrade_v6_6.php','post'=>'run_v6_6','checker'=>'rs8_catalog_name_schema_ready'],
        'v6_7'=>['version'=>'v6.7','title'=>'Inventory Adjustments','description'=>'Short/Over correction requests and approval audit trail.','script'=>'upgrade_v6_7.php','post'=>'run_v6_7','checker'=>'rs8_adjustments_schema_ready'],
        'v6_11'=>['version'=>'v6.11','title'=>'Receipt & Packaging Mapping','description'=>'PCS-per-box field, receipt evidence and historical stock indexes.','script'=>'upgrade_v6_11.php','post'=>'v611_confirm','checker'=>'rs8_packaging_schema_ready'],
        'v6_13'=>['version'=>'v6.13','title'=>'Three-Tier User Roles','description'=>'Convert legacy operational roles to Admin Officer, retain Viewer and Admin, preserve user accounts and warehouse assignments.','script'=>'upgrade_v6_13.php','post'=>'v613_confirm','checker'=>'rs8_roles_schema_ready'],
        'v6_14'=>['version'=>'v6.14','title'=>'Warehouse Supervisor & Cancellation Approvals','description'=>'Add the Warehouse Supervisor role and a documented approval queue without changing inventory quantities.','script'=>'upgrade_v6_14.php','post'=>'v614_confirm','checker'=>'rs8_supervisor_schema_ready'],
        'v6_15'=>['version'=>'v6.15','title'=>'Pending Product Verification & Saved Drafts','description'=>'Create a non-posting product request workflow: document line review, independent Supervisor endorsement, Admin-only product verification, then resume Receiving/Releasing.','script'=>'upgrade_v6_15.php','post'=>'v615_confirm','checker'=>'rs8_intake_schema_ready'],
        'v6_59'=>['version'=>'v6.59','title'=>'Prechecked Receiving & Releasing','description'=>'Preserve existing records; add opt-in prechecked workflow and audited quarantine disposition without moving stock during upgrade.','script'=>'upgrade_v6_59.php','post'=>'v659_confirm','checker'=>'rs8_prechecked_schema_ready'],
        'v6_75'=>['version'=>'v6.75','title'=>'For Packaging Storage Condition','description'=>'Add an independent For Packaging condition without reclassifying existing storage records or changing stock balances.','script'=>'upgrade_v6_75.php','post'=>'v675_confirm','checker'=>'rs8_bin_packaging_schema_ready'],
        'v6_76'=>['version'=>'v6.76','title'=>'For Packaging Bins in All Warehouses','description'=>'Create a dedicated active For Packaging bin wherever an approved warehouse does not have one. Keep existing stock quantities and historical movement records unchanged.','script'=>'upgrade_v6_76.php','post'=>'v676_confirm','checker'=>'rs8_packaging_bin_seed_ready'],
        'v6_77'=>['version'=>'v6.77','title'=>'Final Three Storage Conditions (Good / For Packaging / Damage)','description'=>'Enable three-condition Receiving, Releasing and Returns; archive zero-stock legacy bins after checking pending workflows. Never alter stock balances or historical ledger.','script'=>'upgrade_v6_77.php','post'=>'v677_confirm','checker'=>'rs8_three_conditions_schema_ready'],
        'v6_79'=>['version'=>'v6.79','title'=>'Eight-Column Excel and Product Categories (Oils / Parts)','description'=>'Add optional Category metadata and auditable For Packaging beginning stock columns. Do not guess categories or change historical stock.','script'=>'upgrade_v6_79.php','post'=>'v679_confirm','checker'=>'rs8_product_category_schema_ready'],
        'v6_99'=>['version'=>'v6.99','title'=>'Personal Workflow Notifications','description'=>'Add only per-user notification read state; pending tasks and committed decisions are derived from existing records. No stock or historical timestamp is changed.','script'=>'upgrade_v6_99.php','post'=>'v699_confirm','checker'=>'rs8_notifications_schema_ready'],
        'v7_01'=>['version'=>'v7.01','title'=>'Controlled stock voids and notification deletion','description'=>'Add approved compensating stock movements, transfer cancellation and per-user inbox dismissal. No existing stock or history is changed.','script'=>'upgrade_v7_01.php','post'=>'v701_confirm','checker'=>'rs8_v701_schema_ready'],
        'v7_08'=>['version'=>'v7.08','title'=>'Controlled receipt replacements','description'=>'Preserve original scan identities and allow one linked Admin replacement after a verified cancellation. No stock or ledger change during upgrade.','script'=>'upgrade_v7_08.php','post'=>'v708_confirm','checker'=>'rs8_replacement_schema_ready'],
        'v7_17'=>['version'=>'v7.17','title'=>'Inventory Adjustment Dates','description'=>'Add editable-on-entry Document Date and Creation Date metadata. Preserve all existing adjustment records, timestamps, stock balances and ledger history.','script'=>'upgrade_v7_17.php','post'=>'v717_confirm','checker'=>'rs8_adjustment_dates_schema_ready'],
        'v7_21'=>['version'=>'v7.21','title'=>'Inventory Adjustment Document #','description'=>'Add an optional external document number shared by selected adjustment items. Preserve existing ADJ references, timestamps, stock balances and ledger history.','script'=>'upgrade_v7_21.php','post'=>'v721_confirm','checker'=>'rs8_adjustment_document_schema_ready'],
        'v7_26'=>['version'=>'v7.26','title'=>'Inventory Adjustment Batches','description'=>'Add a stable batch anchor. Preserve all legacy records, files, stocks and ledger movements.','script'=>'upgrade_v7_26.php','post'=>'v726_confirm','checker'=>'rs8_adjustment_batch_schema_ready'],
        'v7_41'=>['version'=>'v7.41','title'=>'Beginning Balance and Movement Document Dates','description'=>'Add verified document dates to opening counts and movement metadata. Preserve existing stock quantities and posting timestamps.','script'=>'upgrade_v7_41.php','post'=>'v741_confirm','checker'=>'rs8_document_dates_schema_ready'],
        'v7_43'=>['version'=>'v7.43','title'=>'Per-item Beginning Balance Document Dates','description'=>'Add independent dates to original opening-balance item lines. Existing quantities, original batch records and posting times remain intact.','script'=>'upgrade_v7_43.php','post'=>'v743_confirm','checker'=>'rs8_opening_item_dates_schema_ready'],
        'v7_44'=>['version'=>'v7.44','title'=>'Set Existing OPC BEGBAL Dates — November 1, 2026','description'=>'One-time backfill of the 534 original legacy item dates and 333 linked opening movements using the designated November 1 cutoff. Verify current ledger before writing. Do not change stock quantities or other document dates.','script'=>'upgrade_v7_44.php','post'=>'v744_confirm','checker'=>'rs8_legacy_begbal_cutoff_ready'],
    ];
}

/** Read-only status checks. A failed connection is never interpreted as a fresh installation. */
function rs8_maintenance_statuses(): array {
    require_role('admin');
    $states=[];
    $priorInstalled=true;
    foreach(rs8_maintenance_migrations() as $key=>$migration) {
        $ready=false;$error=false;
        try {
            $checker=$migration['checker'];
            if(!function_exists($checker)) throw new RuntimeException('Missing schema checker');
            $ready=(bool)$checker();
        } catch(Throwable $e) {
            $error=true;
            error_log('RS8 maintenance migration status '.$key.': '.get_class($e));
        }
        $state=$error?'unavailable':($ready?'installed':($priorInstalled?'pending':'blocked'));
        $states[$key]=['ready'=>$ready,'state'=>$state]+$migration;
        $priorInstalled=$priorInstalled && $ready && !$error;
    }
    return $states;
}

/** Legacy URLs are entrypoint guards only; the maintenance workspace owns execution. */
function rs8_maintenance_gate_upgrade_direct(): void {
    if (!empty($GLOBALS['rs8_maintenance_internal_run'])) return;
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        http_response_code(403);
        exit('Direct migration execution is disabled. Open Administration > System Maintenance > Database Upgrades.');
    }
    jump(url('system_maintenance',['tab'=>'upgrades']));
}

/**
 * Run exactly one allowlisted legacy migration through the existing, unmodified
 * SQL handler. Index routes this action BEFORE the warehouse-v5 readiness guard.
 */
function rs8_maintenance_run_migration(): void {
    require_role('admin');
    $key=req('migration_key',40);
    $registry=rs8_maintenance_migrations();
    if (!isset($registry[$key])) throw new RuntimeException('Unknown database migration. No action was performed.');
    if (($_POST['backup_complete']??'')!=='yes') throw new RuntimeException('Verify MySQL and storage backups before running an upgrade.');
    if (($_POST['migration_authorized']??'')!=='yes') throw new RuntimeException('Explicit migration authorization is required.');
    $failures=(int)($_SESSION['rs8_migration_password_failures']??0);
    $last=(int)($_SESSION['rs8_migration_password_last']??0);
    if ($failures>=5 && time()-$last<600) throw new RuntimeException('Too many incorrect password attempts. Retry in 10 minutes.');
    $password=req('admin_password',256);
    $admin=one('SELECT password_hash,role,is_active FROM users WHERE id=?',[u_id()]);
    if (!$admin || $admin['role']!=='admin' || !(int)$admin['is_active'] || !password_verify($password,(string)$admin['password_hash'])) {
        $_SESSION['rs8_migration_password_failures']=$failures+1;
        $_SESSION['rs8_migration_password_last']=time();
        throw new RuntimeException('Administrator password is incorrect. Migration was not run.');
    }
    unset($_SESSION['rs8_migration_password_failures'],$_SESSION['rs8_migration_password_last']);

    $states=rs8_maintenance_statuses();
    if (($states[$key]['state']??'')!=='pending') throw new RuntimeException('This migration is already installed, blocked by an earlier version, or unavailable. No action was performed.');
    $migration=$registry[$key];
    // Only literal paths from the reviewed registry are ever included.
    $filename=$migration['script'];
    if (!preg_match('/\Aupgrade_v[0-9_]+\.php\z/D',$filename)) throw new RuntimeException('Unexpected upgrade registry file name.');
    $path=dirname(__DIR__).'/'.$filename;
    if (!is_file($path) || is_link($path)) throw new RuntimeException('Required upgrade script is missing. Reupload the complete project.');
    $previousPost=$_POST;
    $previousFlag=$GLOBALS['rs8_maintenance_internal_run']??null;
    $startLevel=ob_get_level();
    $_POST['upgrade_action']=$migration['post'];
    $_POST['backup_complete']='yes';
    $GLOBALS['rs8_maintenance_internal_run']=true;
    $errors=[]; $ready=false;
    $details=[];
    ob_start();
    try {
        require $path;
        if (isset($done) && is_array($done)) $details=$done;
        elseif (isset($completed) && is_array($completed)) $details=$completed;
        elseif (isset($results) && is_array($results)) $details=$results;
        elseif (isset($notes) && is_array($notes)) $details=$notes;
        elseif (isset($messages) && is_array($messages)) $details=$messages;
        $failureMessages=$errors;
        $verified=(bool)$ready;
    } finally {
        while(ob_get_level()>$startLevel) ob_end_clean();
        $_POST=$previousPost;
        if ($previousFlag===null) unset($GLOBALS['rs8_maintenance_internal_run']);
        else $GLOBALS['rs8_maintenance_internal_run']=$previousFlag;
    }
    if ($failureMessages) {
        $first=(string)reset($failureMessages);
        throw new RuntimeException('Upgrade '.$migration['version'].' did not complete: '.$first);
    }
    if (!$verified) throw new RuntimeException('Upgrade '.$migration['version'].' did not pass schema verification. Inspect Hostinger logs before retrying.');
    flash('success','Database upgrade '.$migration['version'].' verified successfully. All inventory quantities were preserved.');
    if ($details) {
        // Keep the status notice brief and never reveal SQL or credentials.
        flash('success',substr((string)$details[0],0,320));
    }
}
