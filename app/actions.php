<?php
declare(strict_types=1);

function do_post(): never {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jump('index.php');
    $adjustmentAjax=function_exists('rs8_adjustment_ajax_requested')&&rs8_adjustment_ajax_requested();
    try {
        // An expired AJAX session must never redirect a draft request to an HTML login page.
        if($adjustmentAjax&&!me())rs8_adjustment_json_response(['ok'=>false,'message'=>'Your session expired. Sign in in another tab, then reload the adjustment page before saving. No drafts were created by this request.'],401);
        guard_csrf();
        $action=req('action',80);
        if ($action==='login') { action_login(); jump(url('dashboard')); }
        if ($action==='location_scope') { action_location_scope(); jump(url('inventory')); }
        if ($action==='logout') {
            $_SESSION=[];
            session_regenerate_id(true);
            flash('success','Logged out.');
            jump(url('login'));
        }
        needs_auth();
        if ($action==='notification_mark') { rs8_acquire_write_lock(); rs8_notifications_mark(); }
        // Protect even newly added or forgotten POST handlers: Viewer is read-only.
        // Self-service profile and password changes are personal security, not stock operations.
        if (!in_array($action,['account_profile','account_password','maintenance_migration_run'],true)) {
            require_role('admin','warehouse_supervisor','admin_officer');
        }
        if ($action==='maintenance_migration_run') {
            require_role('admin');
            rs8_acquire_write_lock();
            rs8_maintenance_run_migration();
            jump(url('system_maintenance',['tab'=>'upgrades']));
        }
        if (!warehouse_schema_ready()) throw new RuntimeException('Admin must open System Maintenance and complete the v5 warehouse upgrade before inventory operations.');
        // Every operational POST takes this lock, so a full reset cannot race
        // with receiving, dispatch, stock adjustments, users or uploads.
        rs8_acquire_write_lock();
        scope_guard_post($action);
        $handlers=[
            'product_save'=>'action_product_save', 'packaging_seed_apply'=>'rs8_packaging_seed_apply', 'packaging_update'=>'action_packaging_update', 'product_toggle'=>'action_product_toggle', 'product_delete'=>'action_product_delete',
            'product_bulk_direct'=>'action_product_bulk_direct', 'products_bulk_delete'=>'action_products_bulk_delete',
            'opening_item_date_assign'=>'action_opening_item_date_assign',
            // v5.6 retires legacy multi-step/catalog-only and separate beginning-balance POST actions.
            'location_create'=>'action_location_create', 'bin_create'=>'action_bin_create',
            'user_create'=>'action_user_create', 'user_toggle'=>'action_user_toggle',
            'user_password'=>'action_user_password', 'user_edit'=>'action_user_edit',
            'account_profile'=>'action_account_profile','account_password'=>'action_account_password',
            'location_update'=>'action_location_update','location_toggle'=>'action_location_toggle',
            'bin_update'=>'action_bin_update','bin_toggle'=>'action_bin_toggle',
            'receiving_create'=>'action_receiving_create','receiving_count'=>'action_receiving_count',
            'legacy_receiving_assign'=>'action_legacy_receiving_assign', 'legacy_outbound_assign'=>'action_legacy_outbound_assign',
            'receiving_post'=>'action_receiving_post','receiving_cancel'=>'action_receiving_cancel',
            'outbound_create'=>'action_outbound_create','outbound_approve'=>'action_outbound_approve',
            'outbound_pick'=>'action_outbound_pick','outbound_check'=>'action_outbound_check',
            'outbound_dispatch'=>'action_outbound_dispatch','outbound_deliver'=>'action_outbound_deliver',
            'outbound_void'=>'action_outbound_void',
            'return_create'=>'action_return_create','return_authorize'=>'action_return_authorize',
            'return_receive'=>'action_return_receive','return_inspect'=>'action_return_inspect',
            'return_post'=>'action_return_post','return_cancel'=>'action_return_cancel',
            'audit_create'=>'action_audit_create','audit_add_line'=>'action_audit_add_line',
            'audit_count'=>'action_audit_count','audit_submit'=>'action_audit_submit',
            'audit_approve'=>'action_audit_approve','audit_close'=>'action_audit_close',
            'audit_cancel'=>'action_audit_cancel','audit_remove_line'=>'action_audit_remove_line',
            'transfer_create'=>'action_transfer_create', 'attachment_upload'=>'action_attachment_upload',
            'adjustment_create'=>'action_adjustment_create', 'adjustment_batch'=>'action_adjustment_batch', 'adjustment_submit'=>'action_adjustment_submit',
            'adjustment_approve'=>'action_adjustment_approve','adjustment_reject'=>'action_adjustment_reject',
            'adjustment_cancel'=>'action_adjustment_cancel',
            'cancellation_request'=>'action_cancellation_request', 'cancellation_review'=>'action_cancellation_review',
            'product_intake_submit'=>'rs8_intake_submit', 'product_intake_supervisor'=>'rs8_intake_supervisor_review',
            'product_intake_cancel'=>'rs8_intake_cancel_draft','product_intake_admin'=>'rs8_intake_admin_review', 'product_intake_approver'=>'rs8_intake_approver_review', 'product_intake_revise'=>'rs8_intake_revise',
            'system_reset_prepare'=>'rs8_reset_prepare',
            'system_reset_execute'=>'rs8_reset_execute',
        ];
        if (!isset($handlers[$action])) throw new RuntimeException('Unknown action.');
        $handlers[$action]();
        flash('success','Transaction successfully saved.');
        jump(safe_return_path());
    } catch (Throwable $e) {
        $friendly = ($e instanceof PDOException)
            ? (($_POST['action'] ?? null)==='login'
                ? 'Cannot reach the inventory user database. Restore the original live config.php and verify the database is available; do not rerun Setup on an existing installation.'
                : 'Database error. Check duplicate references, database configuration, and required fields.')
            : $e->getMessage();
        if($adjustmentAjax){
            if($e instanceof PDOException){
                error_log('RS8 adjustment create database error: '.$e->getMessage());
                rs8_adjustment_json_response(['ok'=>false,'message'=>'Database error while creating adjustment drafts. Check the adjustment list before retrying. Ask your administrator to check the PHP/MySQL error log.'],500);
            }
            if(!($e instanceof RuntimeException)&&!($e instanceof InvalidArgumentException)){
                error_log('RS8 adjustment create error: '.get_class($e).' '.$e->getMessage());
                rs8_adjustment_json_response(['ok'=>false,'message'=>'The server could not complete the adjustment request. Check the adjustment list before retrying. Ask your administrator to check the PHP error log.'],500);
            }
            rs8_adjustment_json_response(['ok'=>false,'message'=>$friendly],422);
        }
        // Reviewed Excel imports must stay inside the open modal after any
        // server-side validation error. Return structured JSON instead of
        // flashing and redirecting (which loses the uploaded file and choices).
        if (rs8_bulk_import_ajax_requested()) {
            $row=null;
            if (preg_match('/\bRow\s+(\d+)\s*:/i',$friendly,$match)) $row=(int)$match[1];
            rs8_bulk_import_json_response(['ok'=>false,'message'=>$friendly,'row'=>$row,
                'field'=>str_starts_with($friendly,'Please select a warehouse')?'location_id':null],
                $e instanceof PDOException ? 500 : 422);
        }
        flash('error',$friendly);
        if (in_array((string)($_POST['action']??''),['system_reset_prepare','system_reset_execute'],true)) {
            jump(url('system_maintenance',['tab'=>'reset']));
        }
        if (($_POST['action']??'')==='maintenance_migration_run') {
            jump(url('system_maintenance',['tab'=>'upgrades']));
        }
        // All product creation and initial-stock handling now return to Manage Products.
        jump(safe_return_path());
    }
}

function action_location_scope(): void {
    require_role('admin');
    if (!warehouse_schema_ready()) throw new RuntimeException('Run warehouse upgrade first.');
    $raw=(string)($_POST['location_filter']??'0');
    if ($raw!=='0') {
        $id=valid_id($raw);
        if (!approved_warehouse_id($id)) throw new RuntimeException('Select one of the five approved warehouses.');
        $_SESSION['location_filter']=$id;
    } else unset($_SESSION['location_filter']);
}
function posted_user_locations(string $role): array {
    if ($role==='admin') return [];
    $raw=$_POST['location_ids']??[];
    if (!is_array($raw) || count($raw)<1 || count($raw)>5) throw new RuntimeException('Assign at least one warehouse to this account.');
    $ids=array_values(array_unique(array_map('valid_id',$raw)));
    foreach($ids as $id) {
        if (!approved_warehouse_id($id)) throw new RuntimeException('Only the five approved warehouses can be assigned.');
    }
    return $ids;
}
function set_user_locations(int $userId,array $ids): void {
    q('DELETE FROM user_locations WHERE user_id=?',[$userId]);
    foreach($ids as $id) q('INSERT INTO user_locations(user_id,location_id) VALUES (?,?)',[$userId,$id]);
}
function action_login(): void {
    if (($_SESSION['fail_count'] ?? 0)>=7 && time()-(int)($_SESSION['last_fail'] ?? 0)<600) throw new RuntimeException('Too many login attempts. Try again in 10 minutes.');
    $name=req('username',80); $pass=req('password',256);
    $u=one('SELECT * FROM users WHERE username=? AND is_active=1',[$name]);
    if (!$u || !password_verify($pass,$u['password_hash'])) {
        $_SESSION['fail_count']=($_SESSION['fail_count']??0)+1;
        $_SESSION['last_fail']=time();
        throw new RuntimeException('Invalid username or password.');
    }
    session_regenerate_id(true);
    $_SESSION['uid']=(int)$u['id'];
    $_SESSION['auth_fingerprint']=hash('sha256',(string)$u['password_hash']);
    $_SESSION['fail_count']=0;
    q('UPDATE users SET last_login=NOW() WHERE id=?',[$u['id']]);
    audit_event('login','user',(int)$u['id'],'Successful login');
    flash('success','Welcome back, '.$u['full_name'].'.');
}
function action_opening_item_date_assign(): never {
    require_role('admin');
    if(($_POST['confirmed']??'')!=='yes')throw new RuntimeException('Confirm the original count date for this item.');
    $productId=valid_id($_POST['product_id']??null);
    rs8_assign_opening_item_date($productId,valid_id($_POST['opening_line_id']??null),
        valid_id($_POST['location_id']??null),req('document_date',10));
    flash('success','Beginning Balance Document Date saved for this item. Stock quantities are unchanged.');
    jump(url('products',['begbal_product_id'=>$productId]));
}
function action_product_save(): void {
    require_role('admin');
    if (!initial_stock_schema_ready()) throw new RuntimeException('Run required database upgrades through v5.4 before registering opening stocks.');
    $id=(int)($_POST['id']??0);
    if ($id<0) throw new RuntimeException('Invalid product ID.');
    $entryMode=$_POST['entry_mode']??'new';
    if(!is_string($entryMode)||!in_array($entryMode,['new','existing'],true))
        throw new RuntimeException('Choose a valid product entry type.');
    if($entryMode==='existing'){
        if($id!==0 || ($_POST['post_initial']??'')==='yes')
            throw new RuntimeException('Existing-product Beginning Balance is separate from Edit Product.');
        $result=rs8_post_existing_warehouse_opening_from_post();
        flash('success','Beginning Balance for “'.$result['name'].'” saved in the selected warehouse. Existing product details and other warehouse stocks are unchanged.');
        jump(url('products',['product_id'=>$result['product_id']]));
    }
    // Edit Product is metadata-only. Reject stale or forged initial-stock edits.
    if ($id>0 && ($_POST['post_initial']??'')==='yes') throw new RuntimeException('Edit Product cannot post inventory. Use an authorized stock transaction instead.');
    // Allow an Admin to RENAME an existing conflicting description before the
    // index migration. Creation and stock posting remain locked until verified.
    $nameIndexReady=rs8_catalog_name_schema_ready();
    if (!$nameIndexReady && $id===0) rs8_require_catalog_name_schema();
    $name=rs8_clean_item_description(req('name',240));
    rs8_require_packaging();
    if(!rs8_product_category_schema_ready())throw new RuntimeException('Run System Maintenance database upgrade v6.79 before changing Product Categories or starting stock.');
    $category=rs8_valid_product_category($_POST['category']??null);
    $unit='pcs';
    $pcsPerBox=rs8_packaging_qty($_POST['pcs_per_box']??null);
    $reorder=count_qty($_POST['reorder_level']??'0',true);
    $initialize=$id===0;
    $location=0;$good=0;$forPackaging=0;$damaged=0;$ref='';$notes='';$documentDate=null;
    if ($initialize) {
        $documentDate=rs8_opening_document_date($_POST['document_date']??null);
        $location=scoped_location_from_post();
        $good=count_qty($_POST['good']??'',true);
        $forPackaging=count_qty($_POST['for_packaging']??'0',true);
        $damaged=count_qty($_POST['damaged']??'',true);
        $ref=rs8_required_ref($location);
        $notes=opt('opening_notes',500);
        if (($_POST['confirmed']??'')!=='yes') throw new RuntimeException('Confirm the physical stock count and selected warehouse before saving.');
    }
    [$productId,$sku,$opened]=rs8_product_mutex(function()use($id,$name,$unit,$pcsPerBox,$reorder,$initialize,$location,$good,$forPackaging,$damaged,$ref,$notes,$nameIndexReady,$category,$documentDate) {
        return tx(function()use($id,$name,$unit,$pcsPerBox,$reorder,$initialize,$location,$good,$forPackaging,$damaged,$ref,$notes,$nameIndexReady,$category,$documentDate) {
            // Preview is not authority: recheck the signed manual review while
            // both catalog mutex and inventory transaction are held.
            $manualIssue=null;
            if($initialize) {
                $fields=rs8_manual_review_fields($name,$category,$pcsPerBox,$reorder,$location,$good,$forPackaging,$damaged,$notes,$documentDate);
                $manualIssue=rs8_manual_review_authorize($fields,rs8_catalog_name_candidates());
            } else rs8_check_catalog_name($name,$id);
            if ($id>0) {
                $p=one('SELECT * FROM products WHERE id=? FOR UPDATE',[$id]);
                if (!$p || !empty($p['deleted_at'])) throw new RuntimeException('Product not found/removed; refresh the page.');
                // Do not silently relabel a legacy non-PCS product with stock history.
                // Admin must reconcile old quantities first; brand-new products always use PCS.
                $unit=(string)$p['unit'];
                $sku=$p['sku'];$pid=$id;
                if ($nameIndexReady) q('UPDATE products SET name=?,name_identity=?,unit=?,pcs_per_box=?,reorder_level=?,category=? WHERE id=?',[$name,rs8_name_identity($name),$unit,$pcsPerBox,$reorder,$category,$id]);
                else q('UPDATE products SET name=?,unit=?,pcs_per_box=?,reorder_level=?,category=? WHERE id=?',[$name,$unit,$pcsPerBox,$reorder,$category,$id]);
                audit_event('product_updated','product',$id,'Item Description: '.(string)$p['name'].' => '.$name.'; UOM: '.(string)$p['unit'].' => '.$unit.'; PCS/Box: '.($p['pcs_per_box']??'none').' => '.($pcsPerBox??'none').'; Category: '.($p['category']??'Unassigned').' => '.$category.'; Reorder: '.(int)$p['reorder_level'].' => '.$reorder);
            } else {
                $sku=rs8_new_sku();
                q('INSERT INTO products(sku,name,name_identity,unit,pcs_per_box,reorder_level,category) VALUES (?,?,?,?,?,?,?)',[$sku,$name,rs8_name_identity($name),$unit,$pcsPerBox,$reorder,$category]);
                $pid=(int)db()->lastInsertId();
                audit_event('product_created','product',$pid,$name);
                if($manualIssue!==null) audit_event('product_manual_duplicate_verified','product',$pid,'Admin verified distinct product. Existing similar description: '.(string)$manualIssue['other']);
            }
            $openId=0;
            if ($initialize) {
                [$availableBin,$damagedBin]=rs8_initial_bins($location);
                $openId=stock_post_opening_batch($location,$availableBin,$damagedBin,$ref,
                    'Product Master single-product opening stock; '.$notes,
                    [['excel_row'=>0,'product_id'=>$pid,'sku'=>$sku,'good'=>$good,'for_packaging'=>$forPackaging,'damaged'=>$damaged]],
                    'Single-product entry','',hash('sha256','single|'.$location.'|'.$pid.'|'.$good.'|'.$forPackaging.'|'.$damaged.'|'.$ref),$documentDate);
            }
            return [$pid,$sku,$openId];
        });
    });
    flash('success',$id>0?('Product “'.$name.'” updated'.($opened?' with verified opening stock.':'.')):'Product “'.$name.'” created with Good/For Packaging/Damage beginning stock recorded in the selected warehouse.');
    jump(url('products',['product_id'=>$productId]));
}
function action_packaging_update(): void {
    require_role('admin');
    $id=valid_id($_POST['id']??null);
    rs8_packaging_update($id,rs8_packaging_qty($_POST['pcs_per_box']??null));
    flash('success','Packaging mapping saved. Invoice imports can now reuse this PCS per Box value.');
}
function action_product_toggle(): void {
    require_role('admin');
    $id=valid_id($_POST['id']??null);
    tx(function()use($id){
        $p=require_exists('products',$id);
        if (!empty($p['deleted_at'])) throw new RuntimeException('Removed products cannot be reactivated.');
        q('UPDATE products SET is_active=? WHERE id=?',[$p['is_active']?0:1,$id]);
        audit_event('product_toggle','product',$id,$p['name']);
    });
}
/** Delete unused products OR opening-balance-only products with ledger reversal. */
function action_product_delete(): void {
    require_role('admin');
    $id=valid_id($_POST['id']??null);
    $expected=req('expected_sku',80);
    $result=rs8_remove_products([$id],[$id=>$expected]);
    flash('success','Product removed from Manage Products. Opening stock reversed: '.number_format($result['good']).' Good / '.number_format($result['for_packaging']).' For Packaging / '.number_format($result['damaged']).' Damage. Audit ref: '.$result['reference']);
    jump(url('products'));
}

function action_location_create(): void {
    require_role('admin');
    throw new RuntimeException('Company warehouse master is fixed to five locations. Please use the existing warehouses.');
}
function action_bin_create(): void {
    require_role('admin');
    $loc=scoped_location_from_post();
    $name=req('name',160);
    $type=req('type',20);
    // Only the three supported conditions can be used for new stock bins.
    if(!in_array($type,['available','for_packaging','damaged'],true)) throw new RuntimeException('Choose Good, For Packaging, or Damage as the storage condition.');
    if($type==='for_packaging' && !rs8_bin_packaging_schema_ready()) throw new RuntimeException('For Packaging is not enabled yet. Admin must run the v6.75 upgrade under System Maintenance > Database Upgrades.');
    tx(function()use($loc,$name,$type){
        // Serialize creation per warehouse, including across different bin types.
        $location=one('SELECT id FROM locations WHERE id=? AND is_active=1 FOR UPDATE',[$loc]);
        if(!$location || !approved_warehouse_id($loc)) throw new RuntimeException('Select an active approved company warehouse.');
        $codes=array_column(all('SELECT code FROM bins WHERE location_id=?',[$loc]),'code');
        $code=rs8_generated_bin_code($codes,$type);
        q('INSERT INTO bins(location_id,code,name,type) VALUES (?,?,?,?)',[$loc,$code,$name,$type]);
        audit_event('bin_created','bin',(int)db()->lastInsertId(),$code.' / '.rs8_bin_condition_label($type).' (automatically generated)');
    });
}
function action_user_create(): void {
    require_role('admin');
    if (!rs8_supervisor_schema_ready()) throw new RuntimeException('Run System Maintenance > Database Upgrades > v6.14 Warehouse Supervisor Roles before creating or changing a role.');
    $fullname=req('full_name',160); $username=account_username(); $pass=req('password',256); $role=req('role',20);
    if (!in_array($role,['viewer','admin_officer','warehouse_supervisor','admin'],true)) throw new RuntimeException('Invalid role.');
    if (strlen($pass)<6) throw new RuntimeException('Password must be at least 6 characters.');
    $warehouses=posted_user_locations($role);
    tx(function()use($fullname,$username,$pass,$role,$warehouses) {
        q('INSERT INTO users(full_name,username,password_hash,role) VALUES (?,?,?,?)',[$fullname,$username,password_hash($pass,PASSWORD_DEFAULT),$role]);
        $newId=(int)db()->lastInsertId();
        set_user_locations($newId,$warehouses);
        audit_event('user_created','user',$newId,$username.' / '.$role.' / warehouses='.implode(',',$warehouses));
    });
}
function action_user_toggle(): void {
    require_role('admin'); $id=valid_id($_POST['id']??null);
    if ($id===u_id()) throw new RuntimeException('Cannot deactivate your own account.');
    tx(function()use($id){
        $u=require_exists('users',$id);
        if ($u['role']==='admin' && $u['is_active'] && (int)scalar("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")<=1) throw new RuntimeException('At least one active administrator must remain.');
        q('UPDATE users SET is_active=? WHERE id=?',[$u['is_active']?0:1,$id]);
        audit_event('user_toggle','user',$id,$u['username']);
    });
}
function action_user_password(): void {
    require_role('admin');
    $id=valid_id($_POST['id']??null);
    $pw=req('new_password',256);
    $confirm=req('confirm_password',256);
    if (strlen($pw)<8) throw new RuntimeException('New employee password must contain at least 8 characters.');
    if (!hash_equals($pw,$confirm)) throw new RuntimeException('The two password entries do not match.');
    if (($_POST['confirm_admin_reset']??'')!=='yes') throw new RuntimeException('Confirm the employee password reset before submitting.');
    $newHash=tx(static function()use($id,$pw){
        $account=one('SELECT id,username,password_hash FROM users WHERE id=? FOR UPDATE',[$id]);
        if (!$account) throw new RuntimeException('Employee account not found.');
        if (password_verify($pw,(string)$account['password_hash'])) throw new RuntimeException('Choose a different password from the current one.');
        $newHash=password_hash($pw,PASSWORD_DEFAULT);
        q('UPDATE users SET password_hash=? WHERE id=?',[$newHash,$id]);
        audit_event('password_reset','user',$id,'Admin #'.u_id().' reset employee @'.$account['username'].' password; sessions invalidated');
        return $newHash;
    });
    // This also supports the Admin choosing their own account.
    if ($id===u_id()) $_SESSION['auth_fingerprint']=hash('sha256',$newHash);
}


function account_username(): string {
    $value=req('username',80);
    if (!preg_match('/^[A-Za-z0-9._-]{3,80}$/D',$value)) {
        throw new RuntimeException('Username must be 3–80 characters; letters, numbers, periods, underscore and hyphen only.');
    }
    return $value;
}
function action_account_profile(): void {
    $id=u_id();
    $fullname=req('full_name',160);
    $username=account_username();
    $password=req('current_password',256);
    tx(function()use($id,$fullname,$username,$password){
        $u=one('SELECT * FROM users WHERE id=? AND is_active=1 FOR UPDATE',[$id]);
        if (!$u || !password_verify($password,$u['password_hash'])) throw new RuntimeException('Incorrect current password. Profile was not changed.');
        if (one('SELECT id FROM users WHERE username=? AND id<>?',[$username,$id])) throw new RuntimeException('This username is already being used.');
        q('UPDATE users SET full_name=?,username=? WHERE id=?',[$fullname,$username,$id]);
        audit_event('account_profile_updated','user',$id,'Self-service profile / username update');
    });
    session_regenerate_id(true);
}
function action_account_password(): void {
    $id=u_id();
    $old=req('current_password',256);
    $new=req('new_password',256);
    $confirm=req('confirm_password',256);
    if (strlen($new)<6) throw new RuntimeException('Your new password must have at least 6 characters.');
    if (!hash_equals($new,$confirm)) throw new RuntimeException('The new passwords do not match.');
    if (hash_equals($new,$old)) throw new RuntimeException('Choose a new password different from your current one.');
    $newHash=tx(function()use($id,$old,$new){
        $u=one('SELECT * FROM users WHERE id=? AND is_active=1 FOR UPDATE',[$id]);
        if (!$u || !password_verify($old,$u['password_hash'])) throw new RuntimeException('Incorrect current password. Password was not changed.');
        $newHash=password_hash($new,PASSWORD_DEFAULT);
        q('UPDATE users SET password_hash=? WHERE id=?',[$newHash,$id]);
        audit_event('account_password_changed','user',$id,'Self-service password change');
        return $newHash;
    });
    $_SESSION['auth_fingerprint']=hash('sha256',$newHash);
    session_regenerate_id(true);
}
function action_user_edit(): void {
    require_role('admin');
    if (!rs8_supervisor_schema_ready()) throw new RuntimeException('Run System Maintenance > Database Upgrades > v6.14 Warehouse Supervisor Roles before creating or changing a role.');
    $id=valid_id($_POST['id']??null);
    $fullname=req('full_name',160);$username=account_username();$role=req('role',20);
    if (!in_array($role,['viewer','admin_officer','warehouse_supervisor','admin'],true)) throw new RuntimeException('Invalid role.');
    $warehouses=posted_user_locations($role);
    tx(function()use($id,$fullname,$username,$role,$warehouses){
        $u=one('SELECT * FROM users WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('User not found.');
        if ($id===u_id() && $role!=='admin') throw new RuntimeException('You cannot demote your own administrator account.');
        if ($u['role']==='admin' && $role!=='admin' && $u['is_active'] && (int)scalar("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")<=1) throw new RuntimeException('At least one active admin must remain.');
        if (one('SELECT id FROM users WHERE username=? AND id<>?',[$username,$id])) throw new RuntimeException('This username is already being used.');
        q('UPDATE users SET full_name=?,username=?,role=? WHERE id=?',[$fullname,$username,$role,$id]);
        set_user_locations($id,$warehouses);
        audit_event('user_updated','user',$id,'Role: '.$u['role'].' -> '.$role.'; account: '.$u['username'].' -> '.$username.'; warehouses='.implode(',',$warehouses));
    });
}
function action_location_update(): void {
    require_role('admin');
    throw new RuntimeException('Approved company warehouse names and codes are fixed and cannot be renamed.');
}
function action_location_toggle(): void {
    require_role('admin');
    $id=valid_id($_POST['id']??null);
    tx(function() use($id) {
        $loc=one('SELECT * FROM locations WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Warehouse not found.');
        if (!approved_warehouse_id($id,false)) throw new RuntimeException('Legacy warehouse records are historical and cannot be changed from this action.');
        if ((int)$loc['is_active']===1) throw new RuntimeException('The five approved warehouses are fixed. They cannot be archived from this system.');
        q('UPDATE locations SET is_active=1 WHERE id=?',[$id]);
        audit_event('location_reactivated','location',$id,$loc['code']);
    });
}
function action_bin_update(): void {
    require_role('admin');$id=valid_id($_POST['id']??null);
    $name=req('name',160);
    tx(function()use($id,$name){
        $bin=require_exists('bins',$id);
        // Bin identity, storage condition and warehouse are immutable. Do not
        // allow an older form or crafted POST to change the permanent bin code.
        q('UPDATE bins SET name=? WHERE id=?',[$name,$id]);
        audit_event('bin_updated','bin',$id,(string)$bin['code'].' (description only; code and stock condition unchanged)');
    });
}
function action_bin_toggle(): void {
    require_role('admin');$id=valid_id($_POST['id']??null);
    tx(function()use($id){
        $bin=one('SELECT * FROM bins WHERE id=? FOR UPDATE',[$id])??throw new RuntimeException('Bin not found.');
        if ((int)$bin['is_active']===1) {
            $stocks=(int)scalar('SELECT COALESCE(SUM(qty),0) FROM stock_balances WHERE bin_id=?',[$id]);
            $active=(int)scalar("SELECT COUNT(*) FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id WHERE ol.bin_id=? AND o.status IN ('approved','picking','checked')",[$id]);
            if ($stocks>0 || $active>0) throw new RuntimeException('Cannot archive a bin containing stock or active reservations. Use a controlled transfer first.');
        }
        q('UPDATE bins SET is_active=? WHERE id=?',[$bin['is_active']?0:1,$id]);
        audit_event('bin_toggle','bin',$id,$bin['is_active']?'Archived':'Reactivated');
    });
}

function posted_lines(string $field,int $limit=250): array {
    $items=$_POST[$field]??null;
    if (!is_array($items) || count($items)<1 || count($items)>$limit) throw new RuntimeException('At least one line is required (maximum '.$limit.').');
    return array_values($items);
}
function action_receiving_create(): void {
    require_role('admin','warehouse_supervisor','admin_officer');
    rs8_prechecked_require_schema();
    $warehouse=scoped_location_from_post();
    $mode=(string)($_POST['receiving_input_mode']??'');
    if(!in_array($mode,['upload','manual'],true))throw new RuntimeException('Choose Upload Invoice / Packing Slip or Single Manual Input.');
    // Database compatibility: expected_date now holds the verified DOCUMENT date;
    // Supplier is required for new Receiving entries; the existing column is reused without migration.
    $date=$mode==='upload'?req('expected_date',10):req('manual_document_date',10);
    $dateObj=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if(!$dateObj || $dateObj->format('Y-m-d')!==$date)throw new RuntimeException('Provide the valid original document date (YYYY-MM-DD).');
    $notes=$mode==='upload'?opt('notes',2000):opt('manual_notes',2000);
    if($mode==='manual'){
        if(($_POST['manual_verified']??'')!=='yes')throw new RuntimeException('Verify the manual products, quantities and document details before submitting.');
        $ref=req('manual_ref',120);
        if((int)($_POST['receipt_draft_id']??0)>0)throw new RuntimeException('An approved scanned-product request must resume through Document Upload.');
        if(($_POST['receipt_verified']??'')==='yes')throw new RuntimeException('Manual entry cannot submit OCR-verified receipt metadata.');
        $file=$_FILES['receipt_file']??null;
        if(is_array($file)&&($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE)throw new RuntimeException('Switch to Document Upload to attach a source file.');
    }else{
        if(!empty($_POST['manual_verified']))throw new RuntimeException('Document Upload cannot submit a manual-entry verification.');
        $ref=''; // The authoritative reference comes from the reviewed source document.
    }
    $supplier=req('supplier',180);
    $products=posted_lines('product_id',$mode==='upload'?750:250); $qtys=posted_lines('qty',$mode==='upload'?750:250);
    if (count($products)!==count($qtys)) throw new RuntimeException('Incomplete receiving lines.');
    $dispositions=rs8_prechecked_posted_dispositions(count($products),$warehouse,true,$mode==='upload'?750:250);
    $draftId=(int)($_POST['receipt_draft_id']??0);
    $receipt=$mode==='upload'?rs8_receipt_prepare('receiving',$warehouse,$products,$qtys):null;
    if($mode==='upload'){
        if($receipt===null)throw new RuntimeException('Upload an Invoice/Packing Slip and verify all product lines before creating this delivery.');
        $ref=(string)$receipt['ref'];
    }
    try {
    $id=tx(function()use($ref,$supplier,$date,$notes,$products,$qtys,$dispositions,$warehouse,$receipt,$draftId,$mode){
        $target=rs8_replacement_assert_context('receiving',$warehouse,$mode,$ref,$receipt);
        $manualOriginal=$receipt?0:rs8_v718_assert_reference('receiving',$warehouse,$ref,null,0,0,$target,true);
        q("INSERT INTO receivings(location_id,expected_ref,supplier,expected_date,notes,created_by,status,workflow_mode,counted_by) VALUES(?,?,?,?,?,?,'counted','prechecked',?)",[$warehouse,$ref,$supplier,$date?:null,$notes,u_id(),u_id()]);
        $id=(int)db()->lastInsertId();
        q('UPDATE receivings SET doc_no=? WHERE id=?',[docno('INB',$id),$id]);
        if($manualOriginal)audit_event('manual_replacement_v718','receiving',$id,'Corrected manual replacement of cancelled receiving #'.$manualOriginal);
        foreach($products as $i=>$p) {
            $pid=valid_id($p); assert_active_product($pid);
            $n=count_qty($qtys[$i]);
            $quality=$dispositions[$i];
            $reason=$quality['condition']==='good'?'':'Quality: '.$quality['condition'].($quality['note']!==''?' - '.$quality['note']:'');
            q('INSERT INTO receiving_lines(receiving_id,product_id,expected_qty,counted_qty,bin_id,variance_note) VALUES (?,?,?,?,?,?)',[$id,$pid,$n,$n,$quality['bin_id'],$reason]);
        }
        rs8_receipt_commit($receipt,$id);
        if($draftId)rs8_intake_complete($draftId,'receiving',$id);
        audit_event('prechecked_receiving_created','receiving',$id,$ref.' / physical check recorded; creator #'.u_id());
        if(rs8_prechecked_auto_post_allowed($warehouse)){
            // One atomic write: document, OCR audit, physical bin movements, posting.
            rs8_prechecked_post_receiving_locked($id,true);
        }else{
            audit_event('prechecked_receiving_submitted','receiving',$id,$ref.' / Admin Officer entry pending Admin or assigned Supervisor approval; stock unchanged');
        }
        return $id;
    });
    } catch(Throwable $e) {rs8_receipt_abort($receipt);throw $e;}
    next_page('receiving',$id);
}
function action_legacy_receiving_assign(): void {
    require_role('admin');
    $id=valid_id($_POST['id']??null);
    $location=scoped_location_from_post();
    tx(function()use($id,$location){
        $r=one('SELECT * FROM receivings WHERE id=? FOR UPDATE',[$id])??throw new RuntimeException('Document not found.');
        if ($r['location_id']) throw new RuntimeException('Document warehouse is already set. Use documented relocation, not editing warehouse.');
        $bins=all('SELECT DISTINCT b.location_id FROM receiving_lines x JOIN bins b ON b.id=x.bin_id WHERE x.receiving_id=? AND x.bin_id IS NOT NULL',[$id]);
        foreach($bins as $b) if((int)$b['location_id']!==$location) throw new RuntimeException('Existing counted bins belong to a different warehouse. Review this legacy document first.');
        q('UPDATE receivings SET location_id=? WHERE id=?',[$location,$id]);
        audit_event('legacy_receiving_warehouse_assigned','receiving',$id,'Verified location ID '.$location);
    });
    next_page('receiving',$id);
}
function action_receiving_count(): void {
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null);
    $notes=opt('count_notes',2000);
    tx(function()use($id,$notes){
        $r=require_exists('receivings',$id);
        if(($r['workflow_mode']??'legacy')==='prechecked')throw new RuntimeException('Physical check was already recorded when this document was created. This document requires an authorized approval, not recounting.');
        if (!$r['location_id']) throw new RuntimeException('Assign verified warehouse to this legacy receipt first.');
        if (!in_array($r['status'],['expected','counted'],true)) throw new RuntimeException('Receiving already posted/cancelled.');
        $lines=all('SELECT * FROM receiving_lines WHERE receiving_id=? ORDER BY id FOR UPDATE',[$id]);
        foreach ($lines as $line) {
            $lid=(int)$line['id'];
            $value=$_POST['counted'][$lid]??null;
            $actual=count_qty($value,true);
            $bin=valid_id($_POST['bins'][$lid]??null); $storage=assert_bin($bin);
            if ((int)$storage['location_id']!==(int)$r['location_id']) throw new RuntimeException('Receiving destination must belong to the document warehouse.');
            $diff=$actual-(int)$line['expected_qty'];
            $why=trim((string)($_POST['variance_note'][$lid]??''));
            if (strlen($why)>500) throw new RuntimeException('Variance explanation too long.');
            if ($diff!==0 && !$why) throw new RuntimeException('Variance explanation required for each discrepancy.');
            q('UPDATE receiving_lines SET counted_qty=?,bin_id=?,variance_note=? WHERE id=?',[$actual,$bin,$why,$lid]);
        }
        q("UPDATE receivings SET status='counted',count_notes=?,counted_by=? WHERE id=?",[$notes,u_id(),$id]);
        audit_event('receiving_counted','receiving',$id,'Actual count checked; stock still unchanged');
    });
    next_page('receiving',$id);
}
/** Posts into exact verified bins in the caller's open database transaction.
 * Only new prechecked records from Admin/assigned Supervisor auto-post; older
 * documents continue to use their existing manual posting flow. */
function rs8_prechecked_post_receiving_locked(int $id,bool $automatic=false): void {
        $r=one('SELECT * FROM receivings WHERE id=? FOR UPDATE',[$id])??throw new RuntimeException('Receiving not found.');
        if(($r['workflow_mode']??'legacy')==='prechecked')rs8_prechecked_assert_approver($r,$automatic);
        elseif($automatic)throw new RuntimeException('Automatic posting is limited to newly prechecked receiving documents.');
        assert_location_visible((int)($r['location_id']??0));
        if (!$r['location_id']) throw new RuntimeException('Legacy receiving needs warehouse assignment.');
        if ($r['status']!=='counted') throw new RuntimeException('Record actual counts before posting the Item Receipt.');
        $lines=all('SELECT * FROM receiving_lines WHERE receiving_id=? ORDER BY id',[$id]);
        if (!$lines) throw new RuntimeException('Missing receiving lines.');
        rs8_v718_require_unique_posting('receiving',$r);
        rs8_v718_require_receipt_source('receiving',$id);
        foreach($lines as $line) {
            if ($line['counted_qty']===null || !$line['bin_id']) throw new RuntimeException('Every line must be checked and assigned storage.');
            if ((int)$line['counted_qty']!==(int)$line['expected_qty'] && !$line['variance_note']) throw new RuntimeException('Variance note required.');
            $b=assert_bin((int)$line['bin_id']);
            if ((int)$b['location_id']!==(int)$r['location_id']) throw new RuntimeException('Receiving line bin belongs to another warehouse.');
            move_stock((int)$line['product_id'],(int)$line['bin_id'],(int)$line['counted_qty'],'receipt','receiving',$id,(int)$line['id'],docno('IR',$id),(string)$line['variance_note']);
        }
        q("UPDATE receivings SET status='posted',posted_by=?,posted_at=NOW() WHERE id=?",[u_id(),$id]);
        audit_event($automatic?'prechecked_receiving_auto_posted':(($r['workflow_mode']??'legacy')==='prechecked'?'prechecked_receiving_approved_posted':'item_receipt_posted'),
          'receiving',$id,'Internal Item Receipt '.docno('IR',$id).($automatic?' auto-approved and posted at creation':' approved and posted').' to verified physical bins; actor #'.u_id());
}
function action_receiving_post(): void {
    require_role('admin','warehouse_supervisor'); $id=valid_id($_POST['id']??null);
    tx(static function()use($id){rs8_prechecked_post_receiving_locked($id,false);});
    next_page('receiving',$id);
}
function action_receiving_cancel(): void {
    // Retired legacy direct-cancel route. Admin also uses the approval queue.
    // No direct POST may bypass the pending request, reason, review and audit steps.
    require_role('admin');
    throw new RuntimeException('Direct Receiving cancellation is disabled. Submit a cancellation request on the Receiving record, then approve it in Supervisor Approvals.');
}
function action_legacy_outbound_assign(): void {
    require_role('admin');
    $id=valid_id($_POST['id']??null);
    $location=scoped_location_from_post();
    tx(function()use($id,$location){
        $out=one('SELECT * FROM outbounds WHERE id=? FOR UPDATE',[$id])??throw new RuntimeException('Outbound record not found.');
        if ($out['location_id']) throw new RuntimeException('Document already has a warehouse; changing it is not permitted.');
        $bins=all('SELECT DISTINCT b.location_id FROM outbound_lines x JOIN bins b ON b.id=x.bin_id WHERE x.outbound_id=?',[$id]);
        if (count($bins)!==1 || (int)$bins[0]['location_id']!==$location)
            throw new RuntimeException('Cannot reconcile this record: original pick bins are empty or span different warehouses. Investigate the original dispatch first.');
        q('UPDATE outbounds SET location_id=? WHERE id=?',[$location,$id]);
        audit_event('legacy_outbound_warehouse_assigned','outbound',$id,'Verified original pick bins belong to location ID '.$location);
    });
    next_page('releasing',$id);
}
function action_outbound_create(): void {
    require_role('admin','warehouse_supervisor','admin_officer');
    rs8_prechecked_require_schema();
    // Entry mode controls the source of checked items. Admin/Supervisor records
    // dispatch atomically; Admin Officer records await authorized approval.
    $mode=(string)($_POST['outbound_input_mode']??'');
    if(!in_array($mode,['manual','upload'],true))throw new RuntimeException('Choose one releasing input method.');
    if($mode==='manual'){
        if((int)($_POST['receipt_draft_id']??0)>0)throw new RuntimeException('Resume an approved Product Verification request using Document Upload.');
        if(($_POST['release_manual_verified']??'')!=='yes')
            throw new RuntimeException('Confirm the manual release items, quantities and pick bins.');
        if(($_POST['receipt_verified']??'')==='yes')throw new RuntimeException('Manual releasing cannot include verified uploaded items.');
        $file=$_FILES['receipt_file']??null;
        if(is_array($file)&&($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE)
            throw new RuntimeException('Reset and choose Document Upload to attach a source document.');
    }else{
        if(($_POST['release_manual_verified']??'')==='yes')throw new RuntimeException('Document Upload cannot submit manual verification.');
        if(($_POST['receipt_verified']??'')!=='yes')throw new RuntimeException('Verify the uploaded products before submitting a release request.');
    }
    $warehouse=scoped_location_from_post();
    $customer=req('customer',180); $ref=$mode==='manual'?req('manual_ref',120):''; $notes=opt('notes',2000);
    if($mode==='manual' && strlen($ref)<3)throw new RuntimeException('Enter the Document / PO / DR Reference (at least 3 characters).');
    // Normal new Upload requires fresh OCR. An APPROVED RESUMED draft has
    // its OCR and source attachment stored on the server, not posted again
    // from the browser. rs8_receipt_prepare verifies that saved draft.
    $draftId=(int)($_POST['receipt_draft_id']??0);
    if($mode==='upload' && $draftId<=0 && trim((string)($_POST['receipt_ocr_snapshot']??''))==='')
        throw new RuntimeException('The uploaded document is missing its reviewed OCR text. Re-scan the original, verify the Ship To recipient, and apply the items again.');
    $prods=posted_lines('product_id',$mode==='upload'?750:250); $bins=posted_lines('bin_id',$mode==='upload'?750:250); $qtys=posted_lines('qty',$mode==='upload'?750:250);
    if (count($prods)!==count($bins)||count($bins)!==count($qtys)) throw new RuntimeException('Incomplete releasing lines.');
    $dispositions=rs8_prechecked_posted_dispositions(count($prods),$warehouse,false,$mode==='upload'?750:250);
    $goodCount=0; foreach($dispositions as $i=>$d){if($d['condition']==='good')$goodCount+=count_qty($qtys[$i]);}
    if($goodCount<1)throw new RuntimeException('At least one GOOD line is required for a release. Use a controlled transfer if all items are For Packaging / Damage.');
    $receipt=$mode==='upload'?rs8_receipt_prepare('outbound',$warehouse,$prods,$qtys):null;
    if($mode==='upload'&&$receipt===null)throw new RuntimeException('Upload and verify the Invoice or Packing Slip before submitting the release request.');
    if($mode==='upload')$ref=(string)$receipt['ref'];
    try {
    $id=tx(function()use($customer,$ref,$notes,$prods,$bins,$qtys,$dispositions,$warehouse,$receipt,$draftId,$mode){
        $target=rs8_replacement_assert_context('outbound',$warehouse,$mode,$ref,$receipt);
        $manualOriginal=$receipt?0:rs8_v718_assert_reference('outbound',$warehouse,$ref,null,0,0,$target,true);
        // A scanned release MUST use the configured warehouse source. Re-check
        // inside this transaction so client-tampered or stale bin IDs cannot
        // direct a release from another bin. Manual picks are explicitly selected.
        if($mode==='upload'){
            $sourceBin=rs8_prechecked_default_good_bin($warehouse);
            foreach($bins as $binId){
                if(valid_id($binId)!==(int)$sourceBin['id'])
                    throw new RuntimeException("Scanned release source bin differs from the warehouse's configured MAIN / Available bin. Verify again.");
            }
        }
        q("INSERT INTO outbounds(location_id,customer,request_ref,notes,created_by,workflow_mode) VALUES(?,?,?,?,?,'prechecked')",[$warehouse,$customer,$ref?:null,$notes,u_id()]);
        $id=(int)db()->lastInsertId();
        q('UPDATE outbounds SET doc_no=? WHERE id=?',[docno('REQ',$id),$id]);
        if($manualOriginal)audit_event('manual_replacement_v718','outbound',$id,'Corrected manual replacement of cancelled outbound #'.$manualOriginal);
        foreach($prods as $i=>$p){
            $product=valid_id($p); assert_active_product($product);
            $bin=valid_id($bins[$i]); $slot=assert_bin($bin,'available');
            if ((int)$slot['location_id']!==$warehouse) throw new RuntimeException('All release source bins must belong to the selected warehouse.');
            $qty=count_qty($qtys[$i]);
            $quality=$dispositions[$i];
            $sendable=$quality['condition']==='good'?$qty:0;
            q('INSERT INTO outbound_lines(outbound_id,product_id,bin_id,qty_requested,quality_disposition,quarantine_bin_id,quality_note,qty_picked,qty_checked) VALUES (?,?,?,?,?,?,?,?,?)',[$id,$product,$bin,$qty,$quality['condition'],$quality['condition']==='good'?null:$quality['bin_id'],$quality['note'],$sendable,$sendable]);
        }
        rs8_receipt_commit($receipt,$id);
        if($draftId)rs8_intake_complete($draftId,'outbound',$id);
        audit_event('prechecked_release_created','outbound',$id,$customer.' / verified physical handover recorded; creator #'.u_id());
        if(rs8_prechecked_auto_post_allowed($warehouse)){
            // Prevent a half-saved request or partial inventory deduction on failure.
            rs8_prechecked_dispatch_outbound_locked($id,true);
        }else{
            audit_event('prechecked_release_submitted','outbound',$id,$customer.' / Admin Officer entry awaiting Admin or assigned Supervisor approval and physical handover; stock unchanged');
        }
        return $id;
    });
    } catch(Throwable $e) {rs8_receipt_abort($receipt);throw $e;}
    next_page('releasing',$id);
}
function action_outbound_approve(): void {
    require_role('admin','warehouse_supervisor'); $id=valid_id($_POST['id']??null);
    $workflow=one('SELECT workflow_mode FROM outbounds WHERE id=?',[$id]);
    if(($workflow['workflow_mode']??'legacy')==='prechecked'){rs8_prechecked_approve_outbound($id);next_page('releasing',$id);}
    tx(function()use($id){
        $o=one('SELECT * FROM outbounds WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Request not found.');
        if ($o['status']!=='requested') throw new RuntimeException('Only pending requests can be approved.');
        rs8_v718_require_unique_posting('outbound',$o);
        rs8_v718_require_receipt_source('outbound',$id);
        $lines=all('SELECT product_id,bin_id,SUM(qty_requested) AS needed FROM outbound_lines WHERE outbound_id=? GROUP BY product_id,bin_id ORDER BY product_id,bin_id',[$id]);
        if (!$lines) throw new RuntimeException('No items in request.');
        if (!$o['location_id']) throw new RuntimeException('This legacy release needs manual warehouse reconciliation.');
        foreach($lines as $l) {
            $slot=assert_bin((int)$l['bin_id'],'available');
            if ((int)$slot['location_id']!==(int)$o['location_id']) throw new RuntimeException('Release includes a bin outside the document warehouse.');
            $onhand=lock_stock((int)$l['product_id'],(int)$l['bin_id']);
            $reserved=reservation((int)$l['product_id'],(int)$l['bin_id']);
            if ($onhand-$reserved<(int)$l['needed']) throw new RuntimeException('Insufficient available (unreserved) stock for product #'.$l['product_id'].' in '.bin_label((int)$l['bin_id']).'.');
        }
        q("UPDATE outbounds SET status='approved',approved_by=? WHERE id=?",[u_id(),$id]);
        audit_event('outbound_approved','outbound',$id,'Requested quantity reserved, no stock deducted');
    });
    next_page('releasing',$id);
}
function action_outbound_pick(): void {
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null);
    $note=opt('picking_note',2000);
    tx(function()use($id,$note){
        $o=one('SELECT * FROM outbounds WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Request not found.');
        if(($o['workflow_mode']??'legacy')==='prechecked')throw new RuntimeException('This physically prechecked release uses authorized posting and direct handover; repeat picking/checking is disabled.');
        if (!$o['location_id']) throw new RuntimeException('Legacy release requires warehouse reconciliation.');
        if ($o['status']!=='approved') throw new RuntimeException('Request must be approved first.');
        $lines=all('SELECT * FROM outbound_lines WHERE outbound_id=?',[$id]);
        $partial=false; $total=0;
        foreach($lines as $l){
            $qty=count_qty($_POST['picked'][(int)$l['id']]??null,true);
            if ($qty>(int)$l['qty_requested']) throw new RuntimeException('Picked exceeds approved quantity.');
            if ($qty<(int)$l['qty_requested']) $partial=true;
            $total+=$qty;
            q('UPDATE outbound_lines SET qty_picked=? WHERE id=?',[$qty,$l['id']]);
        }
        if (!$total) throw new RuntimeException('Cannot proceed: zero items picked.');
        if ($partial && $note==='') throw new RuntimeException('Add picking explanation for shortages.');
        q("UPDATE outbounds SET status='picking',picked_by=?,picking_note=? WHERE id=?",[u_id(),$note,$id]);
        audit_event('outbound_picked','outbound',$id,'Actual pick recorded; no stock deducted');
    });
    next_page('releasing',$id);
}
function action_outbound_check(): void {
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null);
    $dr=req('dr_ref',120); $note=opt('checking_note',2000);
    tx(function()use($id,$dr,$note){
        $o=one('SELECT * FROM outbounds WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Request not found.');
        if(($o['workflow_mode']??'legacy')==='prechecked')throw new RuntimeException('This physically prechecked release uses authorized posting and direct handover; repeat picking/checking is disabled.');
        if ($o['status']!=='picking') throw new RuntimeException('Complete picking first.');
        $lines=all('SELECT * FROM outbound_lines WHERE outbound_id=?',[$id]);
        $total=0; $partial=false;
        foreach($lines as $l){
            $qty=count_qty($_POST['checked'][(int)$l['id']]??null,true);
            if ($qty>(int)$l['qty_picked']) throw new RuntimeException('Checked qty cannot exceed picked qty.');
            if ($qty<(int)$l['qty_picked']) $partial=true;
            $total+=$qty;
            q('UPDATE outbound_lines SET qty_checked=? WHERE id=?',[$qty,$l['id']]);
        }
        if (!$total) throw new RuntimeException('Cannot dispatch zero checked items.');
        if ($partial && !$note) throw new RuntimeException('Checking discrepancy note is required.');
        q("UPDATE outbounds SET status='checked',checked_by=?,checking_note=?,dr_ref=? WHERE id=?",[u_id(),$note,$dr,$id]);
        audit_event('outbound_checked','outbound',$id,'DR reference '.$dr.'; ready to dispatch');
    });
    next_page('releasing',$id);
}
function action_outbound_dispatch(): void {
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null);
    $track=opt('tracking_ref',120); $external=opt('external_if_ref',120);
    tx(function()use($id,$track,$external){
        $o=one('SELECT * FROM outbounds WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Request not found.');
        if(($o['workflow_mode']??'legacy')==='prechecked')throw new RuntimeException('This physically prechecked release uses authorized posting and direct handover; repeat picking/checking is disabled.');
        if ($o['status']!=='checked'||!$o['dr_ref']||$o['dr_voided']) throw new RuntimeException('Checked non-void DR required before dispatch.');
        rs8_v718_require_unique_posting('outbound',$o);
        rs8_v718_require_receipt_source('outbound',$id);
        $lines=all('SELECT * FROM outbound_lines WHERE outbound_id=? ORDER BY product_id,bin_id',[$id]);
        $ref=docno('IF',$id); $total=0;
        if (!$o['location_id']) throw new RuntimeException('Legacy release requires warehouse reconciliation.');
        foreach($lines as $l){
            if ((int)entity_location_id('bins',(int)$l['bin_id'])!==(int)$o['location_id']) throw new RuntimeException('Dispatch bin differs from document warehouse.');
            $qty=(int)$l['qty_checked'];
            if ($qty>0) {
                move_stock((int)$l['product_id'],(int)$l['bin_id'],-$qty,'dispatch','outbound',$id,(int)$l['id'],$ref,'Physical dispatch / DR: '.$o['dr_ref'],$id);
                $total+=$qty;
            }
            q('UPDATE outbound_lines SET qty_shipped=? WHERE id=?',[$qty,$l['id']]);
        }
        if (!$total) throw new RuntimeException('Zero dispatch not allowed.');
        q("UPDATE outbounds SET status='dispatched',fulfillment_ref=?,external_if_ref=?,tracking_ref=?,dispatched_by=?,dispatched_at=NOW() WHERE id=?",[$ref,$external?:null,$track?:null,u_id(),$id]);
        audit_event('item_fulfillment_dispatched','outbound',$id,$ref.' / DR '.$o['dr_ref'].' physical stock reduced');
    });
    next_page('releasing',$id);
}
function action_outbound_deliver(): void {
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null);
    tx(function()use($id){
        $o=one('SELECT * FROM outbounds WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Record not found.');
        if ($o['status']!=='dispatched'||$o['dr_voided']) throw new RuntimeException('Only dispatched non-void DR can be marked delivered.');
        $podId=rs8_v718_pod_id($id);
        if(!$podId)throw new RuntimeException('Upload a readable signed DR or delivery photo using Upload Proof of Delivery. The original invoice and generic attachments do not qualify.');
        q("UPDATE outbounds SET status='delivered',pod_by=?,delivered_at=NOW() WHERE id=?",[u_id(),$id]);
        audit_event('pod_confirmed','outbound',$id,'POD attachment #'.$podId.' confirmed');
    });
    next_page('releasing',$id);
}
function action_outbound_void(): void {
    require_role('admin');throw new RuntimeException('Use the Releasing document to request document void or stock void in Supervisor Approvals.');
}
function action_return_create(): void {
    require_role('admin','warehouse_supervisor','admin_officer');
    $kind=req('kind',20); if (!in_array($kind,['failed','customer'],true)) throw new RuntimeException('Invalid return type.');
    $outbound=valid_id($_POST['outbound_id']??null);
    $tracking=opt('tracking_ref',120); $claim=opt('claim_notes',2000);
    if ($kind==='failed' && !$tracking) throw new RuntimeException('Failed delivery requires return tracking reference.');
    $id=tx(function()use($kind,$outbound,$tracking,$claim){
        $o=require_exists('outbounds',$outbound);
        rs8_block_pending_cancellation('outbound',$outbound);
        if (!$o['location_id']) throw new RuntimeException('Verify the original outbound warehouse before creating a physical return.');
        if ($kind==='failed' && $o['status']!=='dispatched') throw new RuntimeException('Failed delivery requires a dispatched (not delivered) record.');
        if ($kind==='customer' && $o['status']!=='delivered') throw new RuntimeException('Customer RA requires a delivered record.');
        if(one("SELECT id FROM return_cases WHERE outbound_id=? AND status NOT IN ('posted','cancelled') LIMIT 1",[$outbound]))throw new RuntimeException('An active return case already exists for this dispatch. Complete or cancel it before creating another.');
        $lines=all('SELECT * FROM outbound_lines WHERE outbound_id=? AND qty_shipped>0 ORDER BY id',[$outbound]);
        $eligible=[];
        foreach($lines as $l){
            $remaining=(int)$l['qty_shipped']-completed_return_qty((int)$l['id']);
            if ($remaining>0) $eligible[]=[$l,$remaining];
        }
        if (!$eligible) throw new RuntimeException('All dispatched items already returned; cannot create another case.');
        $status=$kind==='failed'?'in_transit':'requested';
        q('INSERT INTO return_cases(kind,outbound_id,tracking_ref,status,claim_notes,created_by) VALUES(?,?,?,?,?,?)',[$kind,$outbound,$tracking?:null,$status,$claim,u_id()]);
        $id=(int)db()->lastInsertId();
        $ref=docno($kind==='failed'?'FD':'RA',$id);
        q('UPDATE return_cases SET doc_no=? WHERE id=?',[$ref,$id]);
        foreach ($eligible as [$l,$remaining]) {
            q('INSERT INTO return_lines(return_id,outbound_line_id,qty_expected) VALUES(?,?,?)',[$id,$l['id'],$remaining]);
        }
        audit_event('return_created','return',$id,$ref.' from '.$o['doc_no'].'; no stock movement');
        return $id;
    });
    next_page('returns',$id);
}
function action_return_authorize(): void {
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null);
    tx(function()use($id){
        $r=one('SELECT * FROM return_cases WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Case not found.');
        if ($r['kind']!=='customer'||$r['status']!=='requested') throw new RuntimeException('Only a pending Customer Return Authorization can be approved.');
        q("UPDATE return_cases SET status='authorized',authorized_by=? WHERE id=?",[u_id(),$id]);
        audit_event('return_authorized','return',$id,$r['doc_no']);
    });
    next_page('returns',$id);
}
function action_return_receive(): void {
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null); $note=opt('receiving_note',2000);
    tx(function()use($id,$note){
        $r=one('SELECT * FROM return_cases WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Case not found.');
        $allowed=($r['kind']==='failed' && $r['status']==='in_transit') || ($r['kind']==='customer' && $r['status']==='authorized');
        if (!$allowed) throw new RuntimeException('Case is not ready for physical return receiving.');
        $lines=all('SELECT rl.*,ol.qty_shipped FROM return_lines rl JOIN outbound_lines ol ON ol.id=rl.outbound_line_id WHERE rl.return_id=? ORDER BY rl.id',[$id]); $total=0;
        foreach($lines as $line){
            $qty=count_qty($_POST['received'][(int)$line['id']]??null,true);
            if ($qty>(int)$line['qty_expected'] || $qty>rs8_v718_return_remaining((int)$line['outbound_line_id'],(int)$line['qty_shipped'],$id)) throw new RuntimeException('Received qty exceeds remaining shipped quantity after other received/inspected/posted returns. Resolve the overlapping case first.');
            $total+=$qty;
            q('UPDATE return_lines SET qty_received=? WHERE id=?',[$qty,$line['id']]);
        }
        if ($total===0) throw new RuntimeException('A physical receipt requires at least one unit actually received.');
        q("UPDATE return_cases SET status='received',receiving_note=?,received_by=?,received_at=NOW() WHERE id=?",[$note,u_id(),$id]);
        audit_event('return_physically_received','return',$id,'Actual qty recorded but NOT added to stock yet');
    });
    next_page('returns',$id);
}
function action_return_inspect(): void {
    rs8_three_conditions_require_ready();
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null);
    $overall=opt('inspection_note',2000);
    tx(function()use($id,$overall){
        $r=one('SELECT * FROM return_cases WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Case not found.');
        if ($r['status']!=='received') throw new RuntimeException('Physical return must be received before inspection.');
        $outboundLocation=entity_location_id('outbounds',(int)$r['outbound_id']);
        if (!$outboundLocation) throw new RuntimeException('Return source warehouse must be verified.');
        $lines=all('SELECT * FROM return_lines WHERE return_id=?',[$id]);
        foreach($lines as $line){
            $lid=(int)$line['id']; $n=(int)$line['qty_received'];
            if ($n===0) continue;
            $status=trim((string)($_POST['disposition'][$lid]??''));
            $bin=valid_id($_POST['bins'][$lid]??null);
            $types=['restock'=>'available','for_packaging'=>'for_packaging','damaged'=>'damaged'];
            if (!isset($types[$status])) throw new RuntimeException('Select a disposition for each received item.');
            $destination=assert_bin($bin,$types[$status]);
            if ((int)$destination['location_id']!==$outboundLocation) throw new RuntimeException('Return disposition bin must be in the originating warehouse. Use documented transfers for subsequent relocation.');
            $note=trim((string)($_POST['notes'][$lid]??''));
            if (strlen($note)>500) throw new RuntimeException('Inspection note too long.');
            if ($status!=='restock' && !$note) throw new RuntimeException('For Packaging and Damage dispositions need inspection notes.');
            q('UPDATE return_lines SET disposition=?,bin_id=?,inspection_note=? WHERE id=?',[$status,$bin,$note,$lid]);
        }
        q("UPDATE return_cases SET status='inspected',inspection_note=?,inspected_by=? WHERE id=?",[$overall,u_id(),$id]);
        audit_event('return_inspected','return',$id,'Disposition recorded; stock pending posting');
    });
    next_page('returns',$id);
}
function action_return_post(): void {
    rs8_three_conditions_require_ready();
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null);
    tx(function()use($id){
        $r=one('SELECT * FROM return_cases WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Return case not found.');
        if ($r['status']!=='inspected') throw new RuntimeException('Inspect the physical return first.');
        rs8_v718_require_evidence('return',$id,'Upload or restore readable return waybill/photo/receiving evidence before posting Item Receipt.');
        $sourceWarehouse=entity_location_id('outbounds',(int)$r['outbound_id']);
        if (!$sourceWarehouse) throw new RuntimeException('Return source warehouse must be verified.');
        $lines=all('SELECT rl.*, ol.qty_shipped,ol.product_id FROM return_lines rl JOIN outbound_lines ol ON ol.id=rl.outbound_line_id WHERE rl.return_id=? ORDER BY rl.outbound_line_id',[$id]);
        if (!$lines) throw new RuntimeException('Return case has no lines.');
        foreach ($lines as $line) {
            // Serializes multiple return cases against a single shipped line.
            q('SELECT id FROM outbound_lines WHERE id=? FOR UPDATE',[$line['outbound_line_id']]);
        }
        foreach($lines as $line){
            $qty=(int)$line['qty_received']; if ($qty===0) continue;
            if (!$line['bin_id']||!$line['disposition']) throw new RuntimeException('All received return lines require disposition.');
            $prior=completed_return_qty((int)$line['outbound_line_id']);
            if ($prior+$qty>(int)$line['qty_shipped']) throw new RuntimeException('Double return blocked: total verified returns exceed physical dispatched quantity.');
            $map=['restock'=>['available','return_restock'],'for_packaging'=>['for_packaging','return_packaging'],'damaged'=>['damaged','return_damaged']];
            [$type,$mov]=$map[$line['disposition']];
            $destination=assert_bin((int)$line['bin_id'],$type);
            if ((int)$destination['location_id']!==$sourceWarehouse) throw new RuntimeException('Return bin belongs to another warehouse.');
            move_stock((int)$line['product_id'],(int)$line['bin_id'],$qty,$mov,'return',$id,(int)$line['id'],docno('IR-RET',$id),(string)$line['inspection_note']);
        }
        q("UPDATE return_cases SET status='posted',posted_by=?,posted_at=NOW(),item_receipt_ref=? WHERE id=?",[u_id(),docno('IR-RET',$id),$id]);
        audit_event('return_item_receipt_posted','return',$id,'Physical received and inspected; disposition stock posted');
    });
    next_page('returns',$id);
}
function action_return_cancel(): void {
    require_role('admin');throw new RuntimeException('Use the Return document to request cancellation or stock void in Supervisor Approvals.');
}
function action_audit_create(): void {
    require_role('admin','warehouse_supervisor','admin_officer');
    $bin=valid_id($_POST['bin_id']??null); assert_bin($bin);
    $note=opt('notes',2000);
    $id=tx(function()use($bin,$note){
        one('SELECT id FROM bins WHERE id=? FOR UPDATE',[$bin]);
        rs8_v718_assert_single_audit($bin);
        if (rs8_adjustments_schema_ready()) {
            one('SELECT id FROM bins WHERE id=? FOR UPDATE',[$bin]);
            if (one("SELECT id FROM inventory_adjustments WHERE bin_id=? AND status IN ('draft','pending_approval') LIMIT 1",[$bin])) {
                throw new RuntimeException('This bin has an unposted Short / Over adjustment. Complete or cancel the adjustment before starting a physical audit.');
            }
        }
        q('INSERT INTO audits(bin_id,notes,created_by) VALUES(?,?,?)',[$bin,$note,u_id()]);
        $id=(int)db()->lastInsertId();
        q('UPDATE audits SET audit_no=? WHERE id=?',[docno('AUD',$id),$id]);
        $rows=all('SELECT product_id,qty FROM stock_balances WHERE bin_id=? AND qty>0 ORDER BY product_id',[$bin]);
        foreach($rows as $row) q('INSERT INTO audit_lines (audit_id,product_id,system_qty) VALUES (?,?,?)',[$id,$row['product_id'],$row['qty']]);
        rs8_v718_save_snapshot('audit',$id,$bin);
        audit_event('audit_opened','audit',$id,'Snapshot for '.bin_label($bin).' / '.$note);
        return $id;
    });
    next_page('audit',$id);
}
function action_audit_add_line(): void {
    require_role('admin','warehouse_supervisor','admin_officer');
    $id=valid_id($_POST['id']??null); $product=valid_id($_POST['product_id']??null); assert_active_product($product);
    tx(function()use($id,$product){
        $a=require_exists('audits',$id);
        if (!in_array($a['status'],['counting','investigating'],true)) throw new RuntimeException('Audit is already submitted.');
        $qty=(int)(scalar('SELECT qty FROM stock_balances WHERE product_id=? AND bin_id=?',[$product,$a['bin_id']])?:0);
        if (!rs8_audit_controls_schema_ready()) throw new RuntimeException('Admin must run System Maintenance (v5.9) to add manually entered audit items safely.');
        if ($qty!==0) throw new RuntimeException('This SKU has recorded physical stock in the selected bin. Existing stock lines cannot be added or removed as unexpected.');
        q('INSERT INTO audit_lines (audit_id,product_id,system_qty,is_unexpected) VALUES (?,?,?,1)',[$id,$product,$qty]);
        audit_event('audit_item_added','audit',$id,'Unexpected/missing item added for physical count');
    });
    next_page('audit',$id);
}
function action_audit_remove_line(): void {
    require_role('admin','warehouse_supervisor','admin_officer');
    if (!rs8_audit_controls_schema_ready()) throw new RuntimeException('Run System Maintenance (v5.9) before removing audit items.');
    $id=valid_id($_POST['id']??null); $lineId=valid_id($_POST['line_id']??null);
    tx(function() use ($id,$lineId) {
        $audit=one('SELECT * FROM audits WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Audit not found.');
        if (!is_role('admin','warehouse_supervisor','admin_officer') && (int)$audit['created_by']!==u_id() && (int)$audit['counted_by']!==u_id()) throw new RuntimeException('Only an authorized warehouse operator can remove an unexpected item.');
        $line=one('SELECT * FROM audit_lines WHERE id=? AND audit_id=? FOR UPDATE',[$lineId,$id]) ?? throw new RuntimeException('Audit item not found.');
        if (!rs8_audit_can_remove_line((string)$audit['status'],(bool)$line['is_unexpected'],(int)$line['system_qty'])) throw new RuntimeException('Only manually added zero-stock items can be removed before audit submission. Original snapshot items cannot be removed.');
        q('DELETE FROM audit_lines WHERE id=? AND audit_id=?',[$lineId,$id]);
        audit_event('audit_item_removed','audit',$id,'Removed manually added zero-stock audit line ID '.$lineId.' / product ID '.(int)$line['product_id'].'; no stock movement');
    });
    flash('success','Manually added item removed from this audit. Inventory stock was not changed.');
    jump(url('audit',['id'=>$id]));
}
function action_audit_cancel(): void {
    require_role('admin');throw new RuntimeException('Use the Audit record to request cancellation or stock void in Supervisor Approvals.');
}
function action_audit_count(): void {
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null);
    $summary=opt('investigation_summary',2000);
    tx(function()use($id,$summary){
        $a=one('SELECT * FROM audits WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Audit not found.');
        if (!in_array($a['status'],['counting','investigating'],true)) throw new RuntimeException('Audit cannot be recounted at this stage.');
        rs8_v718_assert_single_audit((int)$a['bin_id'],$id);
        rs8_v718_require_snapshot('audit',$a,(int)$a['bin_id']);
        $lines=all('SELECT * FROM audit_lines WHERE audit_id=?',[$id]);
        if (!$lines) throw new RuntimeException('Add at least one item to the audit count.');
        foreach($lines as $l){
            $lid=(int)$l['id']; $qty=count_qty($_POST['counted'][$lid]??null,true);
            $why=trim((string)($_POST['investigation_note'][$lid]??''));
            if (strlen($why)>500) throw new RuntimeException('Investigation note too long.');
            q('UPDATE audit_lines SET counted_qty=?,investigation_note=? WHERE id=?',[$qty,$why,$lid]);
        }
        q("UPDATE audits SET status='investigating',investigation_summary=?,counted_by=? WHERE id=?",[$summary,u_id(),$id]);
        audit_event('audit_count_recorded','audit',$id,'Physical count recorded; discrepancy analysis required; no stock adjusted');
    });
    next_page('audit',$id);
}
function action_audit_submit(): void {
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null);
    tx(function()use($id){
        $a=one('SELECT * FROM audits WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Audit missing.');
        if ($a['status']!=='investigating') throw new RuntimeException('Complete physical count and investigation first.');
        rs8_v718_assert_single_audit((int)$a['bin_id'],$id);
        rs8_v718_require_snapshot('audit',$a,(int)$a['bin_id']);
        $rows=all('SELECT * FROM audit_lines WHERE audit_id=?',[$id]);
        $diff=false;
        foreach($rows as $l){
            if ($l['counted_qty']===null) throw new RuntimeException('Enter count for every item.');
            if ((int)$l['counted_qty']!==(int)$l['system_qty']){
                $diff=true;
                if (!trim((string)$l['investigation_note'])) throw new RuntimeException('Each variance requires investigation notes.');
            }
        }
        if ($diff)rs8_v718_require_evidence('audit',$id,'Upload or restore readable count sheet / supporting evidence before requesting variance approval.');
        q("UPDATE audits SET status='pending_approval' WHERE id=?",[$id]);
        audit_event('audit_submitted','audit',$id,'Submitted for independent approval, no movement yet');
    });
    next_page('audit',$id);
}
function action_audit_approve(): void {
    require_role('admin','warehouse_supervisor'); $id=valid_id($_POST['id']??null); $note=opt('approval_note',2000);
    tx(function()use($id,$note){
        $a=one('SELECT * FROM audits WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Audit missing.');
        if ($a['status']!=='pending_approval') throw new RuntimeException('Audit must be submitted first.');
        rs8_v718_assert_single_audit((int)$a['bin_id'],$id);
        rs8_v718_require_snapshot('audit',$a,(int)$a['bin_id']);
        if ((int)$a['counted_by']===u_id()) throw new RuntimeException('Separation of duties: approver must be DIFFERENT from person who submitted count.');
        $lines=all('SELECT * FROM audit_lines WHERE audit_id=? ORDER BY product_id',[$id]);
        $diff=false;
        foreach($lines as $l){if($l['counted_qty']===null)throw new RuntimeException('Audit has an uncounted line.');if((int)$l['counted_qty']!==(int)$l['system_qty'])$diff=true;}
        if($diff)rs8_v718_require_evidence('audit',$id,'Restore readable count evidence before approval.');
        foreach($lines as $l){
            $now=lock_stock((int)$l['product_id'],(int)$a['bin_id']);
            if ($now!==(int)$l['system_qty']) throw new RuntimeException('Stock changed after audit snapshot for product #'.$l['product_id'].'. Start a fresh count before approval; stale correction blocked.');
        }
        foreach($lines as $l){
            $delta=(int)$l['counted_qty']-(int)$l['system_qty'];
            if ($delta!==0) move_stock((int)$l['product_id'],(int)$a['bin_id'],$delta,'audit_adjust','audit',$id,(int)$l['id'],$a['audit_no'],(string)$l['investigation_note']);
        }
        q("UPDATE audits SET status='approved',approval_note=?,approved_by=?,approved_at=NOW() WHERE id=?",[$note,u_id(),$id]);
        audit_event('audit_approved_adjusted','audit',$id,'Approved variances posted to ledger');
    });
    next_page('audit',$id);
}
function action_audit_close(): void {
    require_role('admin','warehouse_supervisor','admin_officer'); $id=valid_id($_POST['id']??null);
    tx(function()use($id){
        $a=one('SELECT * FROM audits WHERE id=? FOR UPDATE',[$id]) ?? throw new RuntimeException('Audit missing.');
        if ($a['status']!=='approved') throw new RuntimeException('Only an approved audit can close.');
        q("UPDATE audits SET status='closed',closed_by=?,closed_at=NOW() WHERE id=?",[u_id(),$id]);
        audit_event('audit_closed','audit',$id,'Evidence retained; correction already posted');
    });
    next_page('audit',$id);
}
function action_transfer_create(): void {
    require_role('admin','warehouse_supervisor','admin_officer');
    $product=valid_id($_POST['product_id']??null); assert_active_product($product);
    $from=valid_id($_POST['from_bin_id']??null); $to=valid_id($_POST['to_bin_id']??null);
    if ($from===$to) throw new RuntimeException('Source and destination must be different bins.');
    assert_bin($from); assert_bin($to);
    $qty=count_qty($_POST['qty']??null); $reason=req('reason',500);
    $id=tx(function()use($product,$from,$to,$qty,$reason){
        // Lock both balances in stable order to prevent concurrent transfer deadlocks.
        $b=[$from,$to]; sort($b,SORT_NUMERIC);
        foreach($b as $bin) lock_stock($product,$bin);
        q('INSERT INTO transfers(product_id,from_bin_id,to_bin_id,qty,reason,created_by) VALUES(?,?,?,?,?,?)',[$product,$from,$to,$qty,$reason,u_id()]);
        $id=(int)db()->lastInsertId();
        $ref=docno('TRF',$id);
        q('UPDATE transfers SET transfer_no=? WHERE id=?',[$ref,$id]);
        move_stock($product,$from,-$qty,'transfer_out','transfer',$id,null,$ref,$reason);
        move_stock($product,$to,$qty,'transfer_in','transfer',$id,null,$ref,$reason);
        audit_event('stock_transferred','transfer',$id,bin_label($from).' to '.bin_label($to).' / '.$qty.' / '.$reason);
        return $id;
    });
    flash('success','Physical location/condition transfer posted: '.docno('TRF',$id).'.');
    jump(url('transfer',['id'=>$id]));
}
function action_attachment_upload(): void {
    require_role('admin','warehouse_supervisor','admin_officer');
    $type=req('kind',20);
    if($type==='adjustment')throw new RuntimeException('Supporting evidence upload is no longer part of Inventory Adjustment.');
    $table=['receiving'=>'receivings','outbound'=>'outbounds','return'=>'return_cases','audit'=>'audits','adjustment'=>'inventory_adjustments'][$type]??null;
    if (!$table) throw new RuntimeException('Invalid attachment entity.');
    $id=valid_id($_POST['id']??null); $record=require_exists($table,$id);
    $purpose=(string)($_POST['attachment_purpose']??'supporting');
    if(!in_array($purpose,['supporting','pod'],true))throw new RuntimeException('Invalid evidence purpose.');
    if($purpose==='pod'){
        if($type!=='outbound'||$record['status']!=='dispatched'||!empty($record['dr_voided']))throw new RuntimeException('POD may only be uploaded for an active dispatched delivery.');
        rs8_block_pending_cancellation('outbound',$id);
        if(($_POST['confirm_pod_evidence']??'')!=='yes')throw new RuntimeException('Confirm that this file is actual proof of delivery.');
    }
    if ($type==='adjustment') {
        rs8_require_adjustments();
        $a=rs8_adjustment_visible($id);
        if ($a['status']!=='draft') throw new RuntimeException('Evidence is locked after submission. Cancel/recreate a request if a new count is needed.');
        if ((int)$a['created_by']!==u_id() && !is_role('admin','warehouse_supervisor','admin_officer')) throw new RuntimeException('Only the requester or an authorized operator may upload this adjustment evidence.');
    }
    $file=$_FILES['proof']??null;
    if (!$file || !isset($file['error']) || is_array($file['error']) || $file['error']!==UPLOAD_ERR_OK) throw new RuntimeException('Unable to upload file. Check file size and PHP upload limits.');
    $size=(int)$file['size'];
    if ($size<1 || $size>cfg('max_upload_bytes',10485760)) throw new RuntimeException('File size must be between 1 byte and 10 MB.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $allowed=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
    if (!isset($allowed[$mime])) throw new RuntimeException('Only PDF, JPG, PNG or WEBP files allowed.');
    $podSha=null;
    if($purpose==='pod'){
        $podSha=hash_file('sha256',(string)$file['tmp_name']);
        if(!is_string($podSha))throw new RuntimeException('Could not verify POD file.');
        $source=one("SELECT sha256 FROM receipt_documents WHERE direction='outbound' AND record_id=? ORDER BY id DESC LIMIT 1",[$id]);
        if($source&&hash_equals((string)$source['sha256'],$podSha))throw new RuntimeException('The original uploaded invoice is not proof of delivery. Attach the actual signed DR or delivery evidence.');
    }
    $original=basename((string)$file['name']);
    $original=substr(preg_replace('/[\x00-\x1F\x7F]/','',$original),0,240);
    if (!$original) $original='uploaded-file.'.$allowed[$mime];
    $stored=bin2hex(random_bytes(24)).'.'.$allowed[$mime];
    // The private uploads folder is intentionally absent from deployment ZIPs.
    // Initialize it on an authorized upload, never during a read-only reset preview.
    $dir=rs8_private_storage_dir('uploads');
    $path=$dir.'/'.$stored;
    if (!move_uploaded_file($file['tmp_name'],$path)) throw new RuntimeException('Failed saving uploaded file. Check storage/uploads permissions.');
    if(rs8_source_inspect('uploads',$stored,$podSha,$size,$mime)['state']!=='ready'){@unlink($path);throw new RuntimeException('Uploaded evidence could not be verified in private storage.');}
    try {
        tx(function()use($id,$type,$original,$stored,$mime,$size,$purpose,$podSha){
            if ($type==='adjustment') {
                $a=rs8_adjustment_visible($id,true);
                if ($a['status']!=='draft' || ((int)$a['created_by']!==u_id() && !is_role('admin','warehouse_supervisor','admin_officer'))) {
                    throw new RuntimeException('Adjustment evidence is no longer editable.');
                }
            }
            q('INSERT INTO attachments(record_type,record_id,original_name,stored_name,mime_type,byte_size,uploaded_by) VALUES(?,?,?,?,?,?,?)',[$type,$id,$original,$stored,$mime,$size,u_id()]);
            $attachmentId=(int)db()->lastInsertId();
            if($purpose==='pod')audit_event('pod_evidence_attached_v718','outbound',$id,'attachment='.$attachmentId.'; sha='.$podSha);
            audit_event('evidence_uploaded',$type,$id,$original);
        });
    } catch (Throwable $e) { @unlink($path); throw $e; }
    $target=['receiving'=>'receiving','outbound'=>'releasing','return'=>'returns','audit'=>'audit','adjustment'=>'adjustment'][$type];
    next_page($target,$id);
}



/** MANAGE PRODUCTS > BULK UPLOAD: catalog items only; never post stock. */
function action_catalog_preview(): never {
    require_role('admin');
    opening_preview_clear();
    if (!bulk_schema_ready()) throw new RuntimeException('Run v5.2 and v5.3 database upgrades first.');
    $f=$_FILES['inventory_file']??null;
    if (!$f || !isset($f['error']) || is_array($f['error']) || $f['error']!==UPLOAD_ERR_OK || !is_uploaded_file((string)($f['tmp_name']??''))) {
        throw new RuntimeException('Select an .xlsx file to validate.');
    }
    if ((int)$f['size']<1 || (int)$f['size']>5242880 || strtolower(pathinfo((string)$f['name'],PATHINFO_EXTENSION))!=='xlsx') {
        throw new RuntimeException('Only real .xlsx files up to 5 MB are supported.');
    }
    $data=catalog_parse_excel((string)$f['tmp_name']);
    $errors=$data['errors'];$rows=$data['rows'];
    if (!$errors) {
        try {$rows=catalog_map_products($rows);} catch(RuntimeException $e) {$errors[]=$e->getMessage();}
    }
    // Legacy catalog upload endpoints remain for backwards compatibility, but
    // new Product Master records must never be saved with BOX/BOTTLE UOM.
    if (!$errors) foreach ($rows as $r) {
        if (empty($r['existing']) && strtolower(trim((string)($r['unit']??'pcs')))!=='pcs') {
            $errors[]='Row '.$r['excel_row'].': legacy UOM is not PCS. All new stock is PCS. Use the official five-column Product Master template instead.';
        }
    }
    $stored='';
    if (!$errors) {
        $dir=rs8_private_storage_dir('opening_imports');
        opening_prune_old_previews();
        $stored='opening-preview-'.bin2hex(random_bytes(16)).'.xlsx';
        if (!move_uploaded_file((string)$f['tmp_name'],$dir.'/'.$stored)) throw new RuntimeException('Cannot save temporary Excel file. Check storage permissions.');
    }
    $_SESSION['opening_preview']=[
      'mode'=>'products','format'=>$data['format']??'catalog','token'=>bin2hex(random_bytes(20)),'created_at'=>time(),
      'location_id'=>0,'filename'=>substr(preg_replace('/[\x00-\x1F\x7F]/','',basename((string)$f['name'])),0,240),
      'stored_file'=>$stored,'sha256'=>$stored?hash_file('sha256',dirname(__DIR__).'/storage/opening_imports/'.$stored):'',
      'rows'=>$rows,'errors'=>$errors,'total_good'=>$data['total_good'],'total_damaged'=>$data['total_damaged']
    ];
    flash($errors?'error':'success',$errors?'Excel has '.count($errors).' validation error(s); nothing was saved.':'Products validated for review. No warehouse stock has been posted.');
    jump(url('products',['tab'=>'bulk']));
}
function action_catalog_discard(): never {
    require_role('admin');opening_preview_clear();
    flash('success','Product Excel preview discarded. No data was saved.');
    jump(url('products',['tab'=>'bulk']));
}
function action_catalog_post(): never {
    require_role('admin');
    $preview=$_SESSION['opening_preview']??null;
    if (!is_array($preview) || ($preview['mode']??null)!=='products' || !empty($preview['errors']) || empty($preview['stored_file'])) throw new RuntimeException('No validated Product Master preview. Please upload again.');
    if (time()-(int)$preview['created_at']>1800) {opening_preview_clear();throw new RuntimeException('Preview expired after 30 minutes; re-upload the Excel file.');}
    if (!is_string($_POST['preview_token']??null) || !hash_equals((string)$preview['token'],$_POST['preview_token'])) throw new RuntimeException('Preview confirmation expired.');
    if (($_POST['confirmed']??null)!=='yes') throw new RuntimeException('Please confirm the product list before importing.');
    if (($preview['format']??'catalog')==='legacy') {
        // No legacy per-row UOM selector in the PCS-only application.
        foreach($preview['rows'] as &$r) {
            if (!empty($r['existing'])) continue;
            if (strtolower(trim((string)($r['unit']??'pcs')))!=='pcs') {
                throw new RuntimeException('Legacy Product Master row '.$r['excel_row'].' has non-PCS UOM. Use the official five-column stock template.');
            }
            $r['unit']='pcs';
        }
        unset($r);
    }
    action_product_bulk_post($preview);
}
function action_product_bulk_post(array $preview): never {
    if (($preview['mode']??null)!=='products') throw new RuntimeException('Invalid Product Master import type.');
    $file=dirname(__DIR__).'/storage/opening_imports/'.$preview['stored_file'];
    if (!is_file($file) || !hash_equals((string)$preview['sha256'],hash_file('sha256',$file))) throw new RuntimeException('Validated source Excel is missing/changed. Re-upload.');
    $current=catalog_map_products($preview['rows']);
    foreach($current as $i=>$r) {
        $was=$preview['rows'][$i];
        if ((bool)$was['existing']!==(bool)$r['existing'] || (int)$was['product_id']!==(int)$r['product_id']) throw new RuntimeException('Product Master changed since preview; upload again.');
        if ($r['existing'] && $was['unit']!==$r['unit']) throw new RuntimeException('Existing product UOM changed; upload again.');
    }
    if(array_filter($current,static fn($row)=>empty($row['existing'])))throw new RuntimeException('Legacy Product Master Excel cannot register new products without Category. Use the official eight-column Oils / Parts Excel Upload template in Manage Products.');
    $dir=rs8_private_storage_dir('product_imports');
    $stored='products-'.bin2hex(random_bytes(16)).'.xlsx';$permanent=$dir.'/'.$stored;
    if (!rename($file,$permanent)) throw new RuntimeException('Could not archive the uploaded Excel file.');
    try {
        $id=tx(function()use($current,$preview,$stored){
            $fresh=catalog_map_products($current);
            foreach($fresh as $i=>$r) if ((bool)$r['existing']!==(bool)$current[$i]['existing'] || (int)$r['product_id']!==(int)$current[$i]['product_id']) throw new RuntimeException('Catalog changed during import; re-upload.');
            $created=count(array_filter($current,fn($r)=>!$r['existing']));
            q('INSERT INTO product_bulk_imports(source_filename,stored_file,source_sha256,row_count,created_count,matched_count,created_by) VALUES (?,?,?,?,?,?,?)',[
                $preview['filename'],$stored,$preview['sha256'],count($current),$created,count($current)-$created,u_id()]);
            $batch=(int)db()->lastInsertId();$doc=docno('PBULK',$batch);
            q('UPDATE product_bulk_imports SET doc_no=? WHERE id=?',[$doc,$batch]);
            foreach($current as $r){
                $pid=$r['product_id'];
                if (!$r['existing']) {
                    if (strtolower(trim((string)$r['unit']))!=='pcs') throw new RuntimeException('New Product Master items must have PCS inventory units.');
                    q('INSERT INTO products(sku,name,unit,reorder_level) VALUES (?,?,?,?)',[$r['sku'],$r['name'],$r['unit'],$r['reorder_level']]);
                    $pid=(int)db()->lastInsertId();
                    audit_event('product_created','product',$pid,$r['sku'].' from '.$doc);
                }
                if (product_delete_schema_ready()) {
                    q('INSERT INTO product_bulk_import_lines(import_id,product_id,excel_row,was_existing,sku_snapshot,name_snapshot,unit_snapshot) VALUES (?,?,?,?,?,?,?)',[$batch,$pid,$r['excel_row'],$r['existing']?1:0,$r['sku'],$r['name'],$r['unit']]);
                } else {
                    // Backward compatible catalog import before the authenticated v5.5 migration.
                    q('INSERT INTO product_bulk_import_lines(import_id,product_id,excel_row,was_existing) VALUES (?,?,?,?)',[$batch,$pid,$r['excel_row'],$r['existing']?1:0]);
                }
            }
            audit_event('product_bulk_imported','product_bulk_import',$batch,$doc.' / created '.$created.' / matched '.(count($current)-$created));
            return $batch;
        });
    } catch(Throwable $e) {if(is_file($permanent)) @rename($permanent,$file);throw $e;}
    unset($_SESSION['opening_preview']);
    flash('success','Products uploaded successfully. Next: go to Current Stocks > Set Beginning Balance to enter physical quantities.');
    jump(url('products',['tab'=>'bulk','id'=>$id]));
}
/** CURRENT STOCKS > BEGINNING BALANCE: manual single-SKU opening. */
function action_stock_manual(): never {
    require_role('admin');
    if (!initial_stock_schema_ready()) throw new RuntimeException('Run System Maintenance (v5.4) after v5.3 before setting Beginning Balance.');
    $location=scoped_location_from_post();
    $pid=valid_id($_POST['product_id']??null);
    $good=count_qty($_POST['good']??'',true);$damaged=count_qty($_POST['damaged']??'',true);
    $goodBin=valid_id($_POST['available_bin_id']??null);$damagedBin=valid_id($_POST['damaged_bin_id']??null);
    $ref=req('reconciliation_ref',120);$notes=opt('opening_notes',500);
    if (($_POST['confirmed']??null)!=='yes') throw new RuntimeException('Please confirm the verified physical count before posting.');
    $id=tx(fn()=>stock_post_opening_batch($location,$goodBin,$damagedBin,$ref,$notes,[
        ['excel_row'=>0,'product_id'=>$pid,'good'=>$good,'damaged'=>$damaged]],
        'Manual entry','',''.hash('sha256','Manual|'.$location.'|'.$pid.'|'.$good.'|'.$damaged.'|'.$ref)));
    flash('success','Beginning Balance posted for one product in the selected warehouse.');
    jump(url('inventory',['tab'=>'beginning','warehouse_id'=>$location,'id'=>$id]));
}
/** CURRENT STOCKS > BEGINNING BALANCE: bulk file is uploaded only for existing SKUs. */
function action_stock_preview(): never {
    require_role('admin');
    stock_preview_clear();
    if (!initial_stock_schema_ready()) throw new RuntimeException('Run System Maintenance (v5.4) first.');
    $location=scoped_location_from_post();
    $f=$_FILES['inventory_file']??null;
    if (!$f || !isset($f['error']) || is_array($f['error']) || $f['error']!==UPLOAD_ERR_OK || !is_uploaded_file((string)($f['tmp_name']??''))) throw new RuntimeException('Select an .xlsx Beginning Balance file.');
    if ((int)$f['size']<1 || (int)$f['size']>5242880 || strtolower(pathinfo((string)$f['name'],PATHINFO_EXTENSION))!=='xlsx') throw new RuntimeException('Only .xlsx files under 5 MB are accepted.');
    $parsed=stock_parse_excel((string)$f['tmp_name']);
    $errors=$parsed['errors'];
    if (!$errors) foreach($parsed['rows'] as $r) if(stock_product_has_activity($r['product_id'],$location)) $errors[]='Row '.$r['excel_row'].': '.$r['sku'].' already has opening balance/stock activity in this warehouse. Use Receiving or Audit & Count.';
    $stored='';
    if (!$errors) {
        $dir=rs8_private_storage_dir('opening_imports');
        stock_prune_old_previews();
        $stored='stock-preview-'.bin2hex(random_bytes(16)).'.xlsx';
        if(!move_uploaded_file((string)$f['tmp_name'],$dir.'/'.$stored)) throw new RuntimeException('Cannot save temporary stock count workbook.');
    }
    $_SESSION['stock_preview']=['token'=>bin2hex(random_bytes(20)),'created_at'=>time(),'location_id'=>$location,
        'filename'=>substr(preg_replace('/[\x00-\x1F\x7F]/','',basename((string)$f['name'])),0,240),
        'stored_file'=>$stored,'sha256'=>$stored?hash_file('sha256',dirname(__DIR__).'/storage/opening_imports/'.$stored):'',
        'rows'=>$parsed['rows'],'errors'=>$errors,'total_good'=>$parsed['total_good'],'total_damaged'=>$parsed['total_damaged'],'format'=>$parsed['format']];
    flash($errors?'error':'success',$errors?'Found '.count($errors).' errors. No beginning stock was posted.':'Beginning Balance Excel validated. Check the summary and post only after verified physical count.');
    jump(url('inventory',['tab'=>'beginning','warehouse_id'=>$location]));
}
function action_stock_discard(): never {
    require_role('admin');stock_preview_clear();flash('success','Unposted stock preview discarded.');
    jump(url('inventory',['tab'=>'beginning']));
}
function action_stock_post(): never {
    require_role('admin');
    if (!initial_stock_schema_ready()) throw new RuntimeException('Run System Maintenance (v5.4) first.');
    $preview=$_SESSION['stock_preview']??null;
    if (!is_array($preview) || !empty($preview['errors']) || empty($preview['stored_file'])) throw new RuntimeException('No validated Beginning Balance preview.');
    if (time()-(int)$preview['created_at']>1800) {stock_preview_clear();throw new RuntimeException('Stock preview expired. Upload Excel again.');}
    if (!is_string($_POST['preview_token']??null) || !hash_equals((string)$preview['token'],$_POST['preview_token']) || ($_POST['confirmed']??null)!=='yes') throw new RuntimeException('Confirm the reviewed stock count before posting.');
    $location=scoped_location_from_post();
    if ($location!==(int)$preview['location_id']) throw new RuntimeException('Warehouse changed. Re-upload Excel.');
    $goodBin=valid_id($_POST['available_bin_id']??null);$damagedBin=valid_id($_POST['damaged_bin_id']??null);
    $ref=req('reconciliation_ref',120);$notes=opt('opening_notes',500);
    $file=dirname(__DIR__).'/storage/opening_imports/'.$preview['stored_file'];
    if (!is_file($file) || !hash_equals((string)$preview['sha256'],hash_file('sha256',$file))) throw new RuntimeException('Original opening stock Excel proof changed or disappeared.');
    $fresh=stock_parse_excel($file);
    if ($fresh['errors'] || $fresh['rows']!==$preview['rows']) throw new RuntimeException('Product Master or spreadsheet changed since preview. Re-upload and validate.');
    $permanentName='opening-'.bin2hex(random_bytes(16)).'.xlsx';
    $permanent=dirname($file).'/'.$permanentName;
    if (!rename($file,$permanent)) throw new RuntimeException('Unable to archive stock Excel evidence.');
    try {
        $id=tx(fn()=>stock_post_opening_batch($location,$goodBin,$damagedBin,$ref,$notes,$preview['rows'],$preview['filename'],$permanentName,$preview['sha256']));
    } catch(Throwable $e) {if(is_file($permanent)) @rename($permanent,$file);throw $e;}
    unset($_SESSION['stock_preview']);
    flash('success','Beginning Balance successfully posted in Current Stocks. No product records were created or edited.');
    jump(url('inventory',['tab'=>'beginning','warehouse_id'=>$location,'id'=>$id]));
}
