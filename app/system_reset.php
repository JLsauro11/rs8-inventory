<?php
declare(strict_types=1);

/**
 * RS8 v6.33 TEMPORARY administration tool. NEVER call this from installation.
 * Approved schema registry includes cancellation requests and product-intake drafts
 * from v6.14/v6.15. Future unfamiliar tables still fail closed until reviewed.
 * The only permanent records after a reset are Users/Access, Warehouses/Bins,
 * and one administrator reset marker in the action log.
 */
function rs8_reset_preserved_tables(): array {
    return ['users','locations','bins','user_locations'];
}
function rs8_reset_delete_order(): array {
    // Explicit child-before-parent order. Do not disable foreign key checks.
    return [
        // v6.15: item lines reference their draft AND Product Master.
        // Both must be deleted before products; drafts are removed after lines.
        'product_intake_lines','product_intake_drafts',
        // v6.14: cancellation requests reference preserved users/warehouses.
        // Remove the requests before the receiving/releasing records they describe.
        'cancellation_requests',
        'notification_reads','receipt_documents','attachments','activity_log','stock_movements','inventory_adjustments',
        'audit_lines','audits','return_lines','return_cases',
        'outbound_lines','outbounds','receiving_lines','receivings',
        'transfers','stock_balances','opening_balance_lines','opening_balances',
        'product_bulk_import_lines','product_bulk_imports','products',
    ];
}
/** Every deletable table must appear in exactly one impact group. */
function rs8_reset_display_groups(): array {
    return [
        'Catalog & on-hand stock'=>['products','stock_balances'],
        'Receiving, releasing & returns'=>['receivings','receiving_lines','outbounds','outbound_lines','return_cases','return_lines'],
        'Audits, stock correction & transfers'=>['audits','audit_lines','transfers','inventory_adjustments','stock_movements'],
        'Initial stock & Excel import history'=>['opening_balances','opening_balance_lines','product_bulk_imports','product_bulk_import_lines'],
        'Cancellation & product verification requests'=>['cancellation_requests','product_intake_drafts','product_intake_lines'],
        'Source documents, evidence & user activity'=>['receipt_documents','attachments','activity_log','notification_reads'],
    ];
}
/** Validate the exact known schema and child-before-parent delete order, without FK bypasses. */
function rs8_reset_assert_safe_schema(array $actual, array $fks, array $triggers): void {
    $keep=rs8_reset_preserved_tables();
    $order=rs8_reset_delete_order();
    $expected=array_merge($keep,$order);
    if(count($expected)!==count(array_unique($expected))) {
        throw new RuntimeException('Reset disabled: duplicate names in the reviewed reset registry.');
    }
    $unknown=array_diff(array_keys($actual),$expected);
    $missing=array_diff($expected,array_keys($actual));
    if($unknown) throw new RuntimeException('Reset disabled: unexpected tables exist ('.implode(', ',$unknown).'). Update the reviewed reset registry before proceeding; do NOT drop tables manually.');
    if($missing) throw new RuntimeException('Reset disabled: required tables are missing ('.implode(', ',$missing).'). Check all Database Upgrades before resetting.');
    foreach($actual as $table=>$engine) {
        if(strcasecmp($engine,'InnoDB')!==0) throw new RuntimeException('Reset disabled: '.$table.' is not InnoDB. Atomic rollback cannot be guaranteed.');
    }
    if($triggers) throw new RuntimeException('Reset disabled: database triggers need administrator review.');
    foreach($fks as $fk) {
        $child=(string)$fk['TABLE_NAME'];
        $parent=(string)$fk['REFERENCED_TABLE_NAME'];
        if(!in_array($child,$expected,true) || !in_array($parent,$expected,true)
           || (isset($fk['SAME_SCHEMA']) && (int)$fk['SAME_SCHEMA']!==1)) {
            throw new RuntimeException('Reset disabled: an unreviewed foreign-key relationship exists ('.$child.' -> '.$parent.').');
        }
        if(in_array($child,$keep,true) && in_array($parent,$order,true)) {
            throw new RuntimeException('Reset disabled: a protected table references deletable data.');
        }
        if(in_array($child,$order,true) && in_array($parent,$order,true)
            && array_search($child,$order,true) >= array_search($parent,$order,true)) {
            throw new RuntimeException('Reset disabled: foreign-key deletion order needs review ('.$child.' -> '.$parent.').');
        }
    }
}
function rs8_reset_write_lock_name(): string {
    $db=(array)cfg('db',[]);
    return 'rs8_write_'.substr(hash('sha256',(string)($db['name']??'')),0,36);
}
function rs8_acquire_write_lock(): void {
    if (!empty($GLOBALS['rs8_write_lock_acquired'])) return;
    // Serializes all authenticated POST actions, including this reset.
    $v=scalar('SELECT GET_LOCK(?, 15)',[rs8_reset_write_lock_name()]);
    if ((int)$v!==1) throw new RuntimeException('A transaction is still running. Retry after it finishes.');
    $GLOBALS['rs8_write_lock_acquired']=true;
    register_shutdown_function('rs8_release_write_lock');
}
function rs8_release_write_lock(): void {
    if (empty($GLOBALS['rs8_write_lock_acquired'])) return;
    $GLOBALS['rs8_write_lock_acquired']=false;
    try { scalar('SELECT RELEASE_LOCK(?)',[rs8_reset_write_lock_name()]); }
    catch (Throwable $e) { error_log('RS8 reset operation lock release: '.get_class($e)); }
}
function rs8_reset_schema_and_counts(): array {
    require_role('admin');
    $expected=array_merge(rs8_reset_preserved_tables(),rs8_reset_delete_order());
    $actualRows=all('SELECT TABLE_NAME, ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE=? ORDER BY TABLE_NAME',['BASE TABLE']);
    $actual=[];
    foreach ($actualRows as $row) {
        $table=(string)$row['TABLE_NAME'];
        $actual[$table]=(string)$row['ENGINE'];
    }
    $triggers=all('SELECT EVENT_OBJECT_TABLE,TRIGGER_NAME FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()');
    $fks=all('SELECT TABLE_NAME,REFERENCED_TABLE_NAME,IF(REFERENCED_TABLE_SCHEMA=DATABASE(),1,0) AS SAME_SCHEMA FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION');
    rs8_reset_assert_safe_schema($actual,$fks,$triggers);
    $order=rs8_reset_delete_order();
    $counts=[];
    foreach($expected as $table) $counts[$table]=(int)scalar('SELECT COUNT(*) FROM `'.$table.'`');
    $max=[];
    foreach($order as $table) {
        if ($table==='stock_balances') {
            $x=one('SELECT COALESCE(SUM(qty),0) AS total, COALESCE(SUM(product_id),0) AS product_sum, COALESCE(SUM(bin_id),0) AS bin_sum FROM stock_balances');
            $max[$table]=[(string)$x['total'],(string)$x['product_sum'],(string)$x['bin_sum']];
        } elseif ($table==='notification_reads') {
            $max[$table]=(string)scalar("SELECT COALESCE(MAX(read_at),'') FROM notification_reads");
            if(function_exists('rs8_notification_dismiss_ready')&&rs8_notification_dismiss_ready())$max[$table]=[$max[$table],(string)scalar("SELECT COALESCE(MAX(dismissed_at),'') FROM notification_reads")];
        } else $max[$table]=(string)scalar('SELECT COALESCE(MAX(id),0) FROM `'.$table.'`');
    }
    // Include schema metadata so a modified table/relationship invalidates the preview.
    return ['counts'=>$counts,'fingerprint'=>hash('sha256',json_encode([$counts,$max,$actual,$fks],JSON_THROW_ON_ERROR))];
}
/**
 * v6.34: inspect the actual stored filenames, not the number of unrelated
 * database rows. A receipt_documents row has no file path; its attachment is
 * tracked separately. A missing original must be disclosed, never silently
 * treated as present. This inspection is read-only and never creates folders.
 */
function rs8_reset_source_references(): array {
    $sources=[
        ['uploads','attachments','stored_name'],
        ['uploads','product_intake_drafts','document_stored'],
        ['opening_imports','opening_balances','stored_file'],
        ['product_imports','product_bulk_imports','stored_file'],
    ];
    $refs=[];
    foreach($sources as [$dir,$table,$field]) {
        // Identifiers are literals from the reviewed schema, never user input.
        foreach(all('SELECT id, `'.$field.'` AS stored_file FROM `'.$table.'` ORDER BY id') as $row) {
            $refs[]=['directory'=>$dir,'name'=>(string)($row['stored_file']??''),
                     'table'=>$table,'record_id'=>(int)$row['id']];
        }
    }
    // A receipt record MUST have a corresponding attachment. Detect broken
    // metadata separately: receipt_documents itself does not store a filename.
    $orphaned=all("SELECT r.id FROM receipt_documents r WHERE NOT EXISTS (SELECT 1 FROM attachments a WHERE a.record_type=r.direction AND a.record_id=r.record_id) ORDER BY r.id");
    foreach($orphaned as $row) {
        $refs[]=['directory'=>'uploads','name'=>'',
                 'table'=>'receipt_documents','record_id'=>(int)$row['id']];
    }
    return $refs;
}
/** Pure filesystem audit, testable in disposable storage with fake references. */
function rs8_reset_storage_report(array $references, ?string $storageRoot=null): array {
    $root=$storageRoot??dirname(__DIR__).'/storage';
    $allowed=['uploads'=>true,'opening_imports'=>true,'product_imports'=>true];
    if(is_link($root) || (file_exists($root) && !is_dir($root))) {
        throw new RuntimeException('Reset disabled: private storage root is not a regular directory. Review Hostinger file permissions.');
    }
    $refs=[];
    foreach($references as $ref) {
        $dir=(string)($ref['directory']??'');
        $name=(string)($ref['name']??'');
        $table=(string)($ref['table']??'');
        $id=(int)($ref['record_id']??0);
        if(!isset($allowed[$dir]) || $id<1 || !preg_match('/^[a-z_]+$/D',$table)) {
            throw new RuntimeException('Reset disabled: unexpected stored-document reference.');
        }
        if($name!=='' && (!preg_match('/^[A-Za-z0-9_.-]{1,190}$/D',$name)
            || in_array($name,['.','..','.htaccess','index.html'],true))) {
            throw new RuntimeException('Reset disabled: unsafe stored filename in '.$table.' record #'.$id.'.');
        }
        $refs[]=['directory'=>$dir,'name'=>$name,'table'=>$table,'record_id'=>$id];
    }
    usort($refs, static fn($a,$b)=>strcmp(json_encode($a),json_encode($b)));
    $files=[];$uncreated=[];
    foreach(array_keys($allowed) as $dir) {
        $path=$root.'/'.$dir;
        if(is_link($path) || (file_exists($path) && !is_dir($path))) {
            throw new RuntimeException('Reset disabled: unsafe private storage path: '.$dir.'.');
        }
        if(!is_dir($path)) {$uncreated[]=$dir;continue;}
        $entries=scandir($path);
        if($entries===false)throw new RuntimeException('Reset disabled: unable to inspect storage/'.$dir.'.');
        foreach($entries as $name) {
            if(in_array($name,['.','..','.htaccess','index.html'],true)) continue;
            if(!preg_match('/^[A-Za-z0-9_.-]{1,190}$/D',$name)) {
                throw new RuntimeException('Reset disabled: unexpected entry name in storage/'.$dir.'.');
            }
            $file=$path.'/'.$name;
            if(is_link($file) || !is_file($file))throw new RuntimeException('Reset disabled: unsafe entry in storage/'.$dir.'.');
            $extension=strtolower((string)pathinfo($name,PATHINFO_EXTENSION));
            if(!in_array($extension,['xlsx','pdf','jpg','jpeg','png','webp'],true)) {
                throw new RuntimeException('Reset disabled: unreviewed file extension in storage/'.$dir.'.');
            }
            $files[]=['directory'=>$dir,'name'=>$name,'path'=>$file,
                      'size'=>(int)filesize($file),'modified'=>(int)filemtime($file)];
        }
    }
    usort($files,static fn($a,$b)=>strcmp($a['directory'].'/'.$a['name'],$b['directory'].'/'.$b['name']));
    $present=[];
    foreach($files as $file)$present[$file['directory'].'/'.$file['name']]=true;
    $missing=[];
    foreach($refs as $ref) {
        if($ref['name']==='' || !isset($present[$ref['directory'].'/'.$ref['name']])) {
            $missing[]=$ref+['reason'=>$ref['name']===''?'No stored filename / orphaned receipt':'File not found'];
        }
    }
    $fingerprintData=['references'=>$refs,'directories'=>$uncreated,
        'files'=>array_map(static fn($f)=>[$f['directory'],$f['name'],$f['size'],$f['modified']],$files)];
    return ['files'=>$files,'missing'=>$missing,'uncreated'=>$uncreated,
            'fingerprint'=>hash('sha256',json_encode($fingerprintData,JSON_THROW_ON_ERROR))];
}
function rs8_reset_storage_report_live(): array {
    return rs8_reset_storage_report(rs8_reset_source_references());
}
function rs8_reset_uploaded_file_list(array $unused=[]): array {
    return rs8_reset_storage_report_live()['files'];
}
function rs8_reset_file_fingerprint(array $files): string {
    $map=[];
    foreach($files as $f) $map[]=$f['directory'].'/'.$f['name'].':'.$f['size'];
    return hash('sha256',implode("\n",$map));
}
function rs8_reset_protected_digest(): string {
    $output=[];
    foreach(['users'=>'id','locations'=>'id','bins'=>'id','user_locations'=>'user_id,location_id'] as $table=>$cols) {
        $output[$table]=all('SELECT * FROM `'.$table.'` ORDER BY '.$cols);
    }
    return hash('sha256',json_encode($output,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
}
function rs8_reset_prepare(): never {
    require_role('admin');
    if (($_POST['backup_confirmed']??'')!=='yes' || ($_POST['impact_confirmed']??'')!=='yes') {
        throw new RuntimeException('Confirm the database/storage backup and acknowledge that operational records will be erased.');
    }
    $reference=req('backup_reference',160);
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._\/-]{4,159}$/D',$reference)) {
        throw new RuntimeException('Enter a valid backup filename or Hostinger backup reference (5-160 characters).');
    }
    $snapshot=rs8_reset_schema_and_counts();
    $storage=rs8_reset_storage_report_live();
    $files=$storage['files'];
    if ($storage['missing'] && ($_POST['missing_evidence_ack']??'')!=='yes') {
        throw new RuntimeException('Original source documents are missing. Restore them from backup, or explicitly acknowledge the missing evidence before requesting a full reset.');
    }
    $_SESSION['rs8_reset_plan']=[
        'token'=>bin2hex(random_bytes(32)),'expires'=>time()+600,
        'admin_id'=>u_id(),'counts_fingerprint'=>$snapshot['fingerprint'],
        'files_fingerprint'=>rs8_reset_file_fingerprint($files),
        'storage_fingerprint'=>$storage['fingerprint'],
        'missing_evidence_count'=>count($storage['missing']),
        'missing_evidence_ack'=>!$storage['missing'] || ($_POST['missing_evidence_ack']??'')==='yes',
        'backup_reference'=>$reference,
    ];
    jump(url('system_maintenance',['tab'=>'reset','stage'=>'confirm']));
}
function rs8_reset_stage_files(array $files): array {
    // No files means no stage directory is needed. Never accidentally resolve
    // an empty stage name to /uploads or another absolute system path.
    if (!$files) return ['',[]];
    $root=dirname(__DIR__).'/storage';
    if (is_link($root) || !is_dir($root) || !is_writable($root)) {
        throw new RuntimeException('Cannot safely stage documents: private storage is missing or not writable.');
    }
    $stage=$root.'/.rs8-reset-stage-'.bin2hex(random_bytes(12));
    if (!mkdir($stage,0700)) throw new RuntimeException('Cannot reserve private storage for reset.');
    $moved=[];
    try {
        foreach($files as $file){
            $dir=$stage.'/'.$file['directory'];
            if (!is_dir($dir) && !mkdir($dir,0700)) throw new RuntimeException('Cannot stage an uploaded file.');
            $target=$dir.'/'.$file['name'];
            if (!rename($file['path'],$target)) throw new RuntimeException('Cannot stage all uploads. No database rows have been deleted.');
            $moved[]=['original'=>$file['path'],'staged'=>$target];
        }
    } catch(Throwable $e) {rs8_reset_unstage_files($stage,$moved);throw $e;}
    return [$stage,$moved];
}
function rs8_reset_unstage_files(string $stage,array $moved): void {
    if ($stage==='') return;
    foreach(array_reverse($moved) as $file) {
        if (is_file($file['staged']) && !rename($file['staged'],$file['original'])) {
            error_log('RS8 reset: cannot restore quarantined upload '.basename($file['staged']));
        }
    }
    rs8_reset_cleanup_stage($stage,false);
}
function rs8_reset_cleanup_stage(string $stage,bool $deleteFiles): bool {
    if ($stage==='') return true;
    // Defense in depth: clean up only a stage directory directly under our own storage.
    $root=dirname(__DIR__).'/storage';
    if (!preg_match('#^'.preg_quote($root,'#').'\/\.rs8-reset-stage-[a-f0-9]{24}$#D',$stage) || is_link($stage))return false;
    $ok=true;
    foreach(['uploads','opening_imports','product_imports'] as $sub) {
        $dir=$stage.'/'.$sub;
        if (!is_dir($dir)) continue;
        $entries=scandir($dir);
        if ($entries===false) {$ok=false;continue;}
        foreach($entries as $entry) {
            if ($entry==='.' || $entry==='..') continue;
            $path=$dir.'/'.$entry;
            if (!$deleteFiles || !is_file($path) || is_link($path) || !unlink($path)) {$ok=false;continue;}
        }
        if (!rmdir($dir)) $ok=false;
    }
    if (is_dir($stage) && !rmdir($stage)) $ok=false;
    return $ok;
}
function rs8_reset_execute(): never {
    require_role('admin');
    $plan=$_SESSION['rs8_reset_plan']??null;
    // One-use challenge: consume it before any destructive work, even on an error.
    unset($_SESSION['rs8_reset_plan']);
    if (!is_array($plan) || ($plan['admin_id']??0)!==u_id() || ($plan['expires']??0)<time()
        || !isset($_POST['reset_token']) || !is_string($_POST['reset_token'])
        || !hash_equals((string)$plan['token'],$_POST['reset_token'])) {
        throw new RuntimeException('Reset confirmation expired or invalid. Start a fresh preview.');
    }
    if (($_POST['exact_phrase']??'')!=='RESET RS8 INVENTORY') throw new RuntimeException('Typed confirmation phrase does not match. Reset cancelled.');
    if (($_POST['backup_confirmed']??'')!=='yes' || ($_POST['acknowledge']??'')!=='yes') throw new RuntimeException('Backup and irreversible-delete confirmation are required.');
    $password=req('admin_password',256);
    $admin=one('SELECT password_hash,role,is_active FROM users WHERE id=?',[u_id()]);
    if (!$admin || $admin['role']!=='admin' || !(int)$admin['is_active'] || !password_verify($password,(string)$admin['password_hash'])) {
        throw new RuntimeException('Admin password verification failed. Reset cancelled.');
    }
    $snapshot=rs8_reset_schema_and_counts();
    $storage=rs8_reset_storage_report_live();
    $files=$storage['files'];
    if ($storage['missing'] && (empty($plan['missing_evidence_ack']) || ($_POST['missing_evidence_ack']??'')!=='yes')) {
        throw new RuntimeException('Missing source-document acknowledgment is required. No records were deleted.');
    }
    if (!hash_equals((string)$plan['counts_fingerprint'],$snapshot['fingerprint'])
        || !hash_equals((string)$plan['files_fingerprint'],rs8_reset_file_fingerprint($files))
        || !hash_equals((string)($plan['storage_fingerprint']??''),$storage['fingerprint'])
        || (int)($plan['missing_evidence_count']??-1)!==count($storage['missing'])) {
        throw new RuntimeException('Records or uploads changed after preview. No data removed. Review a fresh reset preview.');
    }
    $existingProducts=$snapshot['counts']['products'];
    $missingEvidenceCount=count($storage['missing']);
    $before=rs8_reset_protected_digest();
    [$stage,$moved]=rs8_reset_stage_files($files);
    $done=false;
    try {
        tx(function()use($plan,$before,$missingEvidenceCount) {
            // All statements are transactional InnoDB deletes. Never use TRUNCATE or disable FK checks.
            foreach(rs8_reset_delete_order() as $table) q('DELETE FROM `'.$table.'`');
            if (!hash_equals($before,rs8_reset_protected_digest())) {
                throw new RuntimeException('Protected Users or Warehouse records changed. Rolling back the entire reset.');
            }
            q('INSERT INTO activity_log (user_id,action,entity_type,entity_id,details) VALUES (?,?,?,?,?)',[
                u_id(),'system_data_reset','system',0,
                substr('Full operational reset; preserved Users/Access, Warehouses/Bins. Missing-source references acknowledged: '.$missingEvidenceCount.'. Backup reference: '.(string)$plan['backup_reference'],0,800),
            ]);
        });
        $done=true;
    } finally {
        if (!$done) rs8_reset_unstage_files($stage,$moved);
    }
    $cleaned=rs8_reset_cleanup_stage($stage,true);
    unset($_SESSION['stock_preview'],$_SESSION['opening_preview'],$_SESSION['product_preview']);
    if (!$cleaned) {
        error_log('RS8 reset completed, but quarantined upload cleanup needs manual administrator attention.');
        flash('warning','Database reset completed. Some uploaded files need manual cleanup in private storage.');
    } else {
        flash('success','System data reset completed. Removed '.$existingProducts.' products and all operational history. Users and Warehouses/Bins remain.');
    }
    jump(url('system_maintenance',['tab'=>'reset','result'=>'complete']));
}
