<?php
declare(strict_types=1);

function cfg(string $key, mixed $default = null): mixed {
    global $config;
    return $config[$key] ?? $default;
}
/**
 * Ensure private upload storage is protected before saving user documents.
 * This is used ONLY for authorized write actions, never on GET/reset preview.
 * It does not modify or overwrite any pre-existing uploaded files.
 */
function rs8_private_storage_dir(string $subdir): string {
    if (!in_array($subdir,['uploads','opening_imports','product_imports','ai_vision'],true)) {
        throw new RuntimeException('Unrecognized private storage directory.');
    }
    $root=dirname(__DIR__).'/storage';
    if(is_link($root) || (file_exists($root) && !is_dir($root))) {
        throw new RuntimeException('Private storage root is unsafe.');
    }
    if(!is_dir($root) && !mkdir($root,0750) && !is_dir($root)) {
        throw new RuntimeException('Private storage root cannot be created. Check Hostinger permissions.');
    }
    $protection=$root.'/.htaccess';
    if(is_link($protection) || (file_exists($protection) && !is_file($protection))) {
        throw new RuntimeException('Private storage access protection is unsafe.');
    }
    if(!is_file($protection)) {
        $handle=@fopen($protection,'x');
        if($handle!==false) {
            fwrite($handle,"Options -Indexes\n<IfModule mod_authz_core.c>\n Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n Deny from all\n</IfModule>\n");
            fclose($handle);
            @chmod($protection,0640);
        }
        if(!is_file($protection)) throw new RuntimeException('Private upload access protection could not be installed.');
    }
    $directory=$root.'/'.$subdir;
    if(is_link($directory) || (file_exists($directory) && !is_dir($directory))) {
        throw new RuntimeException('Private upload directory is unsafe.');
    }
    if(!is_dir($directory) && !mkdir($directory,0750) && !is_dir($directory)) {
        throw new RuntimeException('Private upload folder is not writable. Check Hostinger permissions.');
    }
    return $directory;
}

/**
 * MySQL DATETIME / CURRENT_TIMESTAMP / NOW() use the connection's session timezone.
 * PHP's date_default_timezone_set() does not change MySQL's timezone. Resolve the
 * configured PHP timezone to an offset because shared hosting may not have the
 * MySQL named-timezone tables installed (Asia/Manila is UTC+08:00 year-round).
 */
function rs8_mysql_timezone_offset(): string {
    $zone = new DateTimeZone((string)cfg('timezone', 'Asia/Manila'));
    return (new DateTimeImmutable('now', $zone))->format('P');
}
function rs8_apply_mysql_timezone(PDO $pdo): void {
    $quotedOffset = $pdo->quote(rs8_mysql_timezone_offset());
    if ($quotedOffset === false) throw new RuntimeException('Could not prepare MySQL timezone.');
    $pdo->exec('SET SESSION time_zone = ' . $quotedOffset);
}

function db(): PDO {
    static $pdo;
    if ($pdo instanceof PDO) return $pdo;
    $c = cfg('db');
    $dsn = 'mysql:host=' . $c['host'] . ';port=' . ($c['port'] ?? 3306) . ';dbname=' . $c['name'] . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    // All transactions, audit timestamps, reports and date filters now use PHT.
    // This changes only this MySQL connection, never the shared server timezone.
    rs8_apply_mysql_timezone($pdo);
    // Per-statement snapshots prevent stale reads in multi-user return/dispatch workflows.
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return $pdo;
}
function q(string $sql, array $values = []): PDOStatement {
    $stmt = db()->prepare($sql);
    $stmt->execute($values);
    return $stmt;
}
function one(string $sql, array $values = []): ?array {
    $x = q($sql,$values)->fetch();
    return $x === false ? null : $x;
}
function all(string $sql, array $values = []): array { return q($sql,$values)->fetchAll(); }
function scalar(string $sql, array $values = []): mixed { return q($sql,$values)->fetchColumn(); }
function h(mixed $v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function url(string $page, array $more=[]): string { return 'index.php?' . http_build_query(['page'=>$page] + $more); }
function jump(string $url): never {
    if (!preg_match('~^(?:index\.php(?:\?|$)|setup\.php$)~', $url)) $url='index.php';
    header('Location: ' . $url, true, 303);
    exit;
}
function token(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function csrf(): string { return '<input type="hidden" name="csrf" value="'.h(token()).'">'; }
function guard_csrf(): void {
    if (!isset($_POST['csrf']) || !hash_equals(token(), (string)$_POST['csrf'])) throw new RuntimeException('Security token expired. Reload the page and retry.');
}
function flash(string $kind, string $message): void { $_SESSION['flash'][] = ['kind'=>$kind,'message'=>$message]; }
function flashes(): array { $f=$_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f; }
function me(): ?array {
    static $cache = [];
    $id=(int)($_SESSION['uid'] ?? 0);
    if (!$id) return null;
    // Do not silently trust a pre-upgrade session that lacks the new security
    // fingerprint: it might have survived an Admin password reset. Re-login is
    // required once after this release, then each reset revokes old sessions.
    if (!isset($_SESSION['auth_fingerprint'])) {
        unset($_SESSION['uid'],$_SESSION['auth_fingerprint']);
        return null;
    }
    if (!array_key_exists($id,$cache)) $cache[$id] = one('SELECT id,full_name,username,role,is_active,password_hash FROM users WHERE id=?',[$id]);
    if (!$cache[$id] || !$cache[$id]['is_active']) {
        unset($_SESSION['uid'],$_SESSION['auth_fingerprint']);
        return null;
    }
    // Password resets invalidate prior authenticated sessions without a
    // schema migration. Legacy sessions without fingerprints are revoked.
    $fingerprint=hash('sha256',(string)$cache[$id]['password_hash']);
    if (!hash_equals((string)$_SESSION['auth_fingerprint'],$fingerprint)) {
        unset($_SESSION['uid'],$_SESSION['auth_fingerprint']);
        return null;
    }
    $view=$cache[$id];unset($view['password_hash']);
    return $view;
}
function is_role(string ...$roles): bool { $u=me(); return $u && in_array($u['role'],$roles,true); }
/** v6.14: operational roles. UI visibility is never the only permission check. */
function can_transact(): bool { return is_role('admin','warehouse_supervisor','admin_officer'); }
function can_supervise(): bool { return is_role('admin','warehouse_supervisor'); }
/** v6.13 remains a prerequisite even after upgrading to v6.14. */
function rs8_roles_schema_ready(): bool {
    try {
        $type=strtolower((string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='role'"));
        $allowed=["enum('viewer','admin_officer','admin')", "enum('viewer','admin_officer','warehouse_supervisor','admin')"];
        return in_array($type,$allowed,true)
            && (int)scalar("SELECT COUNT(*) FROM users WHERE role NOT IN ('viewer','admin_officer','warehouse_supervisor','admin')")===0;
    } catch (Throwable $e) { return false; }
}
function rs8_supervisor_schema_ready(): bool {
    try {
        $type=strtolower((string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='role'"));
        if($type!=="enum('viewer','admin_officer','warehouse_supervisor','admin')")return false;
        $cols=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cancellation_requests' AND COLUMN_NAME IN ('record_type','record_id','location_id','reason','status','active_key','requested_by','reviewed_by','review_note','reviewed_at')");
        return $cols===10 && (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cancellation_requests' AND INDEX_NAME='ux_cancel_active'")>=1;
    } catch(Throwable $e) {return false;}
}
function require_role(string ...$roles): void {
    if (!is_role(...$roles)) throw new RuntimeException('You do not have permission to perform this action.');
}
function needs_auth(): void { if (!me()) jump(url('login')); }
/** v5.5: Import rows must support catalog deletion without deleting import audit evidence. */
function product_delete_schema_ready(): bool {
    try {
        $snapshots=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product_bulk_import_lines' AND COLUMN_NAME IN ('sku_snapshot','name_snapshot','unit_snapshot')");
        $nullable=(string)scalar("SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product_bulk_import_lines' AND COLUMN_NAME='product_id'");
        $fkCount=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product_bulk_import_lines' AND COLUMN_NAME='product_id' AND REFERENCED_TABLE_NAME='products'");
        return $snapshots===3 && $nullable==='YES' && $fkCount===1;
    } catch(Throwable $e) { return false; }
}
function installed(): bool {
    try { return (int)scalar('SELECT COUNT(*) FROM users') > 0; }
    catch (Throwable) { return false; }
}
/**
 * A safe, read-only login diagnostic. Never create, reset or migrate a database
 * merely because an existing Hostinger config or connection is unavailable.
 * The notice contains no credentials, connection string or database identifiers.
 */
function login_readiness_notice(): ?string {
    $c=cfg('db');
    if (!is_array($c)
        || trim((string)($c['host'] ?? '')) === ''
        || trim((string)($c['name'] ?? '')) === ''
        || trim((string)($c['user'] ?? '')) === '') {
        return 'Database connection is not configured. If this is an existing Hostinger website, restore the original live config.php (not the blank template). Your existing inventory data is not a new installation.';
    }
    if (!extension_loaded('pdo_mysql')) {
        return 'The PHP MySQL extension (pdo_mysql) is not enabled. Enable it in hosting PHP settings. Do not run setup.php on an existing system.';
    }
    try {
        $number=(int)scalar('SELECT COUNT(*) FROM users');
        if ($number===0) {
            return 'No user accounts were found in the connected database. For an existing site, verify config.php points to your original inventory database. For a genuinely new, empty database, an administrator may run setup.php manually.';
        }
    } catch (Throwable $e) {
        error_log('RS8 inventory login health check failed: '.get_class($e));
        return 'Unable to read the existing inventory database. Ask your administrator to check or restore the live config.php, database availability and database user permissions. Do not reinstall or delete existing stock records.';
    }
    return null;
}

function valid_id(mixed $value): int {
    $num = filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($num === false) throw new InvalidArgumentException('Invalid record ID.');
    return (int)$num;
}
function count_qty(mixed $value, bool $allowZero=false): int {
    if (!is_string($value) && !is_int($value)) throw new InvalidArgumentException('Invalid quantity.');
    $s=trim((string)$value);
    if (!preg_match('/^\d{1,9}$/D',$s)) throw new InvalidArgumentException('Whole-number quantity lang ang supported.');
    $n=(int)$s;
    if ((!$allowZero && $n<1) || $n > 999999999) throw new InvalidArgumentException('Invalid quantity.');
    return $n;
}
function req(string $key, int $max=255): string {
    $v = $_POST[$key] ?? '';
    if (!is_string($v)) throw new InvalidArgumentException('Invalid ' . $key . '.');
    $v = trim($v);
    if ($v === '' || strlen($v)>$max) throw new InvalidArgumentException('Required field: ' . $key . ' (max ' . $max . ' characters).');
    return $v;
}
function opt(string $key, int $max=255): string {
    $v = $_POST[$key] ?? '';
    if (!is_string($v)) throw new InvalidArgumentException('Invalid ' . $key . '.');
    $v=trim($v);
    if (strlen($v)>$max) throw new InvalidArgumentException($key . ' is too long.');
    return $v;
}
function u_id(): int { return (int)(me()['id'] ?? 0); }
function audit_event(string $action,string $entity,int $id,string $details=''): void {
    q('INSERT INTO activity_log (user_id,action,entity_type,entity_id,details) VALUES (?,?,?,?,?)', [u_id(),$action,$entity,$id,substr($details,0,800)]);
}
function docno(string $prefix,int $id): string { return $prefix . '-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT); }
function nice_status(string $x): string { return ucwords(str_replace('_',' ',$x)); }
function badge(string $status): string {
    if ($status==='for_packaging') return '<span class="pill warning rs8-packaging-badge">For Packaging</span>';
    if ($status==='hold' || $status==='return_hold') return '<span class="pill neutral">Archived legacy</span>';
    if ($status==='damaged') return '<span class="pill danger">Damage</span>';
    if ($status==='restock') return '<span class="pill success">Good</span>';
    $ok=['posted','approved','closed','delivered','available','restock','active','over','healthy'];
    $bad=['cancelled','damaged','voided','rejected','short','out_of_stock'];
    $warn=['expected','requested','hold','investigating','pending_approval','dispatched','received','counting','opening_reversal','low_stock'];
    $type=in_array($status,$ok,true)?'success':(in_array($status,$bad,true)?'danger':(in_array($status,$warn,true)?'warning':'neutral'));
    return '<span class="pill '.$type.'">'.h(nice_status($status)).'</span>';
}
function fmt_date(?string $v): string {
    if (!$v) return '—';
    $t=strtotime($v);
    return $t===false ? h($v) : date('M d, Y · h:i A',$t);
}
function field(string $label,string $name,string $type='text',string $value='',bool $required=true,string $extra=''): string {
    return '<label class="field"><span>'.h($label).'</span><input name="'.h($name).'" type="'.h($type).'" value="'.h($value).'" '.($required?'required':'').' '.$extra.'></label>';
}
function select_html(string $name,array $options,?string $selected=null,string $placeholder='Select...',bool $required=true): string {
    $html='<select name="'.h($name).'" '.($required?'required':'').'><option value="">'.h($placeholder).'</option>';
    foreach ($options as $k=>$label) $html.='<option value="'.h((string)$k).'"'.((string)$selected===(string)$k?' selected':'').'>'.h((string)$label).'</option>';
    return $html.'</select>';
}
function product_options(): array {
    $data=[];
    foreach (all('SELECT id,name FROM products WHERE is_active=1 AND '.rs8_product_visible_sql('products').' ORDER BY name') as $p) $data[$p['id']]=$p['name'];
    return $data;
}
function bin_options(?string $type=null): array {
    $sql='SELECT b.id,b.code,b.name,b.type,l.name AS location FROM bins b JOIN locations l ON l.id=b.location_id WHERE b.is_active=1 AND l.is_active=1 AND '.scope_condition('b.location_id');
    $params=[];
    if ($type!==null) { $sql.=' AND b.type=?'; $params[]=$type; }
    $data=[];
    foreach (all($sql.' ORDER BY l.name,b.type,b.code',$params) as $b) $data[$b['id']]=$b['location'].' / '.$b['code'].' ['.rs8_bin_condition_label((string)$b['type']).']';
    return $data;
}
function require_exists(string $table,int $id): array {
    $allowed=['receivings','outbounds','return_cases','audits','transfers','products','bins','locations','users','inventory_adjustments'];
    if (!in_array($table,$allowed,true)) throw new RuntimeException('Invalid table.');
    $record=one('SELECT * FROM '.$table.' WHERE id=?',[$id]) ?? throw new RuntimeException('Record not found.');
    if (in_array($table,['receivings','outbounds','return_cases','audits','bins','locations','transfers','inventory_adjustments'],true)) assert_entity_visible($table,$id);
    return $record;
}
function attachment_count(string $type,int $id): int {
    assert_entity_visible(['receiving'=>'receivings','outbound'=>'outbounds','return'=>'return_cases','audit'=>'audits','adjustment'=>'inventory_adjustments'][$type]??throw new RuntimeException('Invalid attachment type.'),$id);
    return (int)scalar('SELECT COUNT(*) FROM attachments WHERE record_type=? AND record_id=?',[$type,$id]);
}
function entity_attachments(string $type,int $id): array {
    assert_entity_visible(['receiving'=>'receivings','outbound'=>'outbounds','return'=>'return_cases','audit'=>'audits','adjustment'=>'inventory_adjustments'][$type]??throw new RuntimeException('Invalid attachment type.'),$id);
    return all('SELECT a.*,u.full_name FROM attachments a JOIN users u ON u.id=a.uploaded_by WHERE record_type=? AND record_id=? ORDER BY a.id DESC',[$type,$id]);
}
function upload_slot(string $type,int $id): string {
    $out='<section class="card"><div class="card-head"><h3>Supporting documents</h3><span class="small muted">PDF / JPG / PNG / WEBP, max 10 MB</span></div>';
    $canUpload = is_role('admin','warehouse_supervisor','admin_officer');
    if ($type==='adjustment') {
        $a=rs8_adjustment_visible($id);
        $canUpload=$canUpload && $a['status']==='draft' && ((int)$a['created_by']===u_id() || is_role('admin','warehouse_supervisor','admin_officer'));
    }
    if ($canUpload) $out.='<form method="post" action="index.php" enctype="multipart/form-data" class="inline-form" data-modal-form data-modal-title="Upload supporting document">'.csrf().here_field().'<input type="hidden" name="action" value="attachment_upload"><input type="hidden" name="kind" value="'.h($type).'"><input type="hidden" name="id" value="'.$id.'"><input type="file" name="proof" accept="application/pdf,image/jpeg,image/png,image/webp" required><button class="btn secondary">Upload evidence</button></form>';
    $a=entity_attachments($type,$id);
    if (!$a) $out.='<p class="small muted">No supporting documents uploaded yet.</p>';
    foreach($a as $f) $out.='<div class="attachment"><div class="rs8-attachment-ident"><strong>'.h($f['original_name']).'</strong><small class="muted">'.h($f['full_name']).' · '.fmt_date($f['created_at']).'</small></div><div class="rs8-attachment-actions"><a class="btn secondary small-btn" target="_blank" rel="noopener" href="download.php?id='.(int)$f['id'].'&amp;view=1">View source</a><a class="btn light small-btn" href="download.php?id='.(int)$f['id'].'">Download</a></div></div>';
    return $out.'</section>';
}
function form_open(string $action, string $class='', bool $useGenericConfirm=true, bool $useModal=true): string {
    $labels=[
        'product_save'=>'Create / edit product','location_create'=>'Add warehouse',
        'location_update'=>'Edit warehouse','bin_create'=>'Add storage bin','bin_update'=>'Edit storage bin',
        'user_create'=>'Create employee account','user_edit'=>'Edit employee account',
        'user_password'=>'Reset user password','account_profile'=>'Edit my profile',
        'account_password'=>'Change my password',
        'receiving_create'=>'Create receiving entry','receiving_count'=>'Physical receiving count',
        'receiving_post'=>'Post verified Item Receipt',
        'outbound_create'=>'Create release request','outbound_pick'=>'Record physical picking',
        'outbound_check'=>'Verify quantity and DR','outbound_dispatch'=>'Dispatch approved items',
        'return_create'=>'Create tracked return case','return_receive'=>'Record physically received return',
        'return_inspect'=>'Inspect & classify returned stock','outbound_void'=>'Void / cancel Delivery Receipt',
        'return_cancel'=>'Cancel return case','audit_create'=>'Start physical inventory count',
        'audit_add_line'=>'Add unexpected SKU','audit_count'=>'Save physical count',
        'audit_approve'=>'Approve audit adjustments','transfer_create'=>'Post bin stock transfer',
        'adjustment_create'=>'Create Short / Over adjustment',
        'legacy_receiving_assign'=>'Assign verified warehouse to legacy receipt',
        'legacy_outbound_assign'=>'Verify legacy outbound warehouse',
    ];
    $confirm=[
        'logout'=>'Log out of your account?',
        'product_toggle'=>'Confirm this product status change?',
        'product_delete'=>'PERMANENTLY DELETE this unused SKU? This cannot be undone. If any inventory document, stock or movement exists, the system will block deletion; use Archive instead. The import Excel history will remain.',
        'user_toggle'=>'Confirm this account status change?',
        'location_toggle'=>'Confirm this warehouse status change? Active stock and reservations will be checked.',
        'bin_toggle'=>'Confirm this bin status change? Active stock and reservations will be checked.',
        'receiving_cancel'=>'Cancel this unposted receiving document? No stock will change.',
        'outbound_approve'=>'Approve and reserve inventory for this request?',
        'outbound_deliver'=>'Confirm this shipment delivered? Check the proof of delivery first.',
        'return_authorize'=>'Authorize this customer return?',
        'return_post'=>'Approve disposition and post only the physically received return quantities?',
        'audit_remove_line'=>'Remove this manually added zero-stock SKU from the audit count? The product and physical stock will not change.',
        'audit_submit'=>'Submit this inventory count for independent approval?',
        'audit_close'=>'Close this approved inventory audit?',
        'adjustment_submit'=>'Submit this request for independent approval? No stock changes yet.',
        'adjustment_approve'=>'Approve and POST this Short / Over stock movement? It cannot be undone except by a separately authorized correction.',
        'adjustment_reject'=>'Reject this adjustment? No stock will be changed.',
        'adjustment_cancel'=>'Cancel this unposted request? No stock will be changed.',
    ];
    $extra='';
    if ($useModal && isset($labels[$action])) {
        $extra=' data-modal-form data-modal-action="'.h($action).'" data-modal-title="'.h($labels[$action]).'"';
        if (in_array($action,['receiving_count','outbound_pick','outbound_check','return_inspect','audit_count','adjustment_create'],true)) $extra.=' data-modal-wide="1"';
    }
    // Dedicated prechecked approval forms already show their own single final confirmation.
    // Legacy requests keep the generic confirmation to preserve their separate reserve-only flow.
    if ($useGenericConfirm && isset($confirm[$action])) $extra.=' data-confirm="'.h($confirm[$action]).'"';
    return '<form action="index.php" method="post"'.(in_array($action,['receiving_create','outbound_create','attachment_upload','adjustment_create'],true)?' enctype="multipart/form-data"':'').' class="'.h($class).'"'.$extra.'>'.csrf().here_field().'<input type="hidden" name="action" value="'.h($action).'">';
}
function open_link(string $page,int $id,string $label='Open'): string { return '<a class="table-link" href="'.h(url($page,['id'=>$id])).'">'.h($label).' →</a>'; }
function safe_return_path(): string {
    $url=$_POST['return_to'] ?? 'index.php';
    if (!is_string($url) || !preg_match('/^index\.php(?:\?[a-zA-Z0-9_=&%+.-]*)?$/D',$url)) return 'index.php';
    return $url;
}
function tx(callable $fn): mixed {
    db()->beginTransaction();
    try { $result=$fn(); db()->commit(); return $result; }
    catch(Throwable $e) { if(db()->inTransaction()) db()->rollBack(); throw $e; }
}
function next_page(string $page,int $id): never { flash('success','Na-save ang transaction.'); jump(url($page,['id'=>$id])); }
function current_url(): string {
    $params=[];
    foreach ($_GET as $key=>$value) if (is_string($key) && is_string($value)) $params[$key]=$value;
    return 'index.php'.($params?'?'.http_build_query($params):'');
}
function here_field(): string { return '<input type="hidden" name="return_to" value="'.h(current_url()).'">'; }

/** Consistent client-side filters for rendered, scoped inventory tables (v5.6). */
function rs8_table_filters(string $id, array $filters=[], string $placeholder='Search records...',array $dateFields=[],bool $structured=false): string {
    $out='<div class="rs8-table-filters'.($structured?' rs8-adjustment-filter-bar':'').'" data-filters-for="'.h($id).'"'.($structured?' role="search" aria-label="Inventory adjustment filters"':'').'>';
    if($structured)$out.='<div class="rs8-adjustment-filter-main">';
    $out.='<label class="rs8-filter-search"><span'.($structured?'':' class="sr-only"').'>'.($structured?'Search':'Search '.h($id)).'</span><input type="search" placeholder="'.h($placeholder).'" data-table-search="'.h($id).'" autocomplete="off"></label>';
    foreach($filters as $filter) {
        $key=(string)$filter['key'];$title=(string)$filter['label'];$values=(array)($filter['values']??[]);
        if (!$values) continue;
        $out.='<label class="rs8-filter-select"><span'.($structured?'':' class="sr-only"').'>'.h($title).'</span><select'.($structured?' data-rs8-no-search':'').' data-filter-table="'.h($id).'" data-filter-key="'.h($key).'"><option value="">All '.h($title).'</option>';
        foreach($values as $value=>$label) $out.='<option value="'.h((string)$value).'">'.h((string)$label).'</option>';
        $out.='</select></label>';
    }
    if($structured)$out.='</div>';
    if($dateFields){
        $out.='<div class="rs8-filter-date-range" role="group" aria-label="Date range filters">';
        if(count($dateFields)>1){
            $out.='<label class="rs8-filter-basis"><span>Date basis</span><select data-filter-date-basis'.($structured?' data-rs8-no-search':'').' aria-label="Choose date column">';
            foreach($dateFields as $key=>$title)$out.='<option value="'.h((string)$key).'">'.h((string)$title).'</option>';
            $out.='</select></label>';
        }
        $out.='<label class="rs8-filter-date"><span>'.($structured?'From date':'From').'</span><input type="date" data-filter-date-from aria-label="From date"></label>';
        $out.='<label class="rs8-filter-date"><span>'.($structured?'To date':'To').'</span><input type="date" data-filter-date-to aria-label="To date"></label></div>';
    }
    if($structured)$out.='<div class="rs8-adjustment-filter-footer">';
    $out.='<button type="button" class="btn light small-btn" data-filter-reset="'.h($id).'">Clear filters</button><span class="rs8-filter-count" data-filter-count="'.h($id).'" aria-live="polite"></span>';
    if($structured)$out.='</div>';
    $out.='</div>';
    return $out;
}
/** Transaction ledgers: consistently labelled fields, even when there are zero records. */
function rs8_document_table_filters(string $id, array $statuses, array $warehouses, string $placeholder, array $dateFields): string {
    $out='<div class="rs8-table-filters rs8-document-filter-bar" data-filters-for="'.h($id).'" role="search" aria-label="Transaction table filters">';
    $out.='<label class="rs8-document-search"><span>Search</span><input type="search" data-table-search="'.h($id).'" placeholder="'.h($placeholder).'" autocomplete="off"></label>';
    foreach (['status'=>['Status',$statuses],'warehouse'=>['Warehouse',$warehouses]] as $key=>$info) {
        $out.='<label class="rs8-filter-select rs8-document-select"><span>'.h($info[0]).'</span><select data-filter-table="'.h($id).'" data-filter-key="'.h($key).'" aria-label="Filter by '.h(strtolower($info[0])).'"><option value="">All '.h($info[0]).'</option>';
        foreach ($info[1] as $value=>$name) $out.='<option value="'.h((string)$value).'">'.h((string)$name).'</option>';
        $out.='</select></label>';
    }
    $out.='<div class="rs8-document-dates'.(count($dateFields)>1?'':' rs8-document-dates-two').'" role="group" aria-label="Date range">';
    if(count($dateFields)>1) {
        $out.='<label><span>Date basis</span><select data-filter-date-basis aria-label="Date column">';
        foreach($dateFields as $key=>$name) $out.='<option value="'.h((string)$key).'">'.h((string)$name).'</option>';
        $out.='</select></label>';
    }
    $out.='<label><span>From date</span><input type="date" data-filter-date-from aria-label="From date"></label>';
    $out.='<label><span>To date</span><input type="date" data-filter-date-to aria-label="To date"></label></div>';
    $out.='<div class="rs8-document-filter-footer"><button type="button" class="btn light small-btn" data-filter-reset="'.h($id).'">Clear filters</button><span class="rs8-filter-count" data-filter-count="'.h($id).'" aria-live="polite"></span></div></div>';
    return $out;
}
function rs8_document_warehouse_filter_options(array $rows): array {
    $out=[];
    foreach(warehouse_options() as $warehouse) $out[(string)$warehouse['name']]=(string)$warehouse['name'];
    foreach($rows as $row) {
        $label=trim((string)($row['warehouse_name']??''));
        if($label!=='')$out[$label]=$label;
    }
    natcasesort($out);
    return $out;
}
function rs8_filter_options(array $rows,string $field): array {
    $out=[];
    foreach($rows as $row) {
        $value=trim((string)($row[$field]??''));
        if ($value!=='') $out[$value]=nice_status($value);
    }
    natcasesort($out);
    return $out;
}
