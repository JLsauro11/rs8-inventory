<?php
declare(strict_types=1);
/**
 * Server-side warehouse tenancy; NEVER derive authorization from a browser field.
 * Admins can view all locations or one selected warehouse. Everyone else is
 * restricted to active warehouses explicitly assigned in user_locations.
 */
function warehouse_schema_ready(): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    return $ready = (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('receivings','outbounds') AND COLUMN_NAME='location_id'") === 2
      && (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_locations'") === 1;
}
/**
 * Controlled RS8 company warehouses (display order and exact labels).
 * Historic BULACAN / CALOOCAN records are kept in MySQL for audit and
 * reconciliation, but must never be offered as active warehouse choices.
 */
function approved_warehouse_names(): array {
    return [
        'BULACAN_WH1' => 'Bulacan Warehouse 1',
        'BULACAN_WH2' => 'Bulacan Warehouse 2',
        'CALOOCAN_WH1' => 'Caloocan Warehouse 1',
        'CALOOCAN_WH2' => 'Caloocan Warehouse 2',
        'OPC' => 'Warehouse OPC',
    ];
}
/** Constant SQL list: never assembled from user-supplied input. */
function approved_warehouse_code_sql(): string {
    return "'BULACAN_WH1','BULACAN_WH2','CALOOCAN_WH1','CALOOCAN_WH2','OPC'";
}
function approved_warehouse_id(int $id,bool $activeOnly=true): bool {
    if ($id<1 || !warehouse_schema_ready()) return false;
    $sql='SELECT id FROM locations WHERE id=? AND code IN ('.approved_warehouse_code_sql().')';
    if ($activeOnly) $sql.=' AND is_active=1';
    return one($sql,[$id])!==null;
}
function admin_all_locations(): bool { return is_role('admin') && warehouse_schema_ready() && (int)($_SESSION['location_filter'] ?? 0) === 0; }
function warehouse_options(bool $includeInactive=false): array {
    if (!warehouse_schema_ready()) return [];
    $sql='SELECT id,code,name,is_active FROM locations WHERE code IN ('.approved_warehouse_code_sql().')';
    if (!$includeInactive) $sql.=' AND is_active=1';
    $byCode=[];
    foreach (all($sql) as $row) $byCode[$row['code']]=$row;
    $permitted=is_role('admin') ? null : array_fill_keys(assigned_location_ids(),true);
    $ordered=[];
    foreach(approved_warehouse_names() as $code=>$name) {
        if (!isset($byCode[$code])) continue;
        $row=$byCode[$code];
        if ($permitted!==null && !isset($permitted[(int)$row['id']])) continue;
        // Labels stay canonical even if a legacy database name was edited.
        $row['name']=$name;
        $ordered[]=$row;
    }
    return $ordered;
}
function assigned_location_ids(): array {
    if (!warehouse_schema_ready() || !me()) return [];
    return array_map('intval',array_column(all(
        'SELECT l.id FROM user_locations ul JOIN locations l ON l.id=ul.location_id AND l.is_active=1 WHERE ul.user_id=? AND l.code IN ('.approved_warehouse_code_sql().') ORDER BY l.id',
        [u_id()]
    ),'id'));
}
function visible_location_ids(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    if (!warehouse_schema_ready() || !me()) return [];
    if (!is_role('admin')) return $cache=assigned_location_ids();
    $filtered=(int)($_SESSION['location_filter']??0);
    if ($filtered>0) {
        if (approved_warehouse_id($filtered)) return $cache=[$filtered];
        unset($_SESSION['location_filter']);
    }
    // Include archived locations in All mode to retain historical/legacy records.
    return $cache=array_map('intval',array_column(all('SELECT id FROM locations ORDER BY id'),'id')); 
}
function scope_condition(string $column): string {
    // Only trusted, hard-coded SQL expressions are passed by the application.
    $ids=visible_location_ids();
    return $ids ? $column.' IN ('.implode(',',$ids).')' : '1=0';
}
function scope_document_condition(string $column): string {
    // Unmapped legacy documents are visible to Admin ONLY in All Locations mode.
    return admin_all_locations() ? '1=1' : scope_condition($column);
}
function in_visible_location(int $locationId): bool {
    return $locationId>0 && in_array($locationId,visible_location_ids(),true);
}
/**
 * Authorize a warehouse independently of the Admin's optional UI filter.
 * The filter narrows inventory lists; it must never reduce Admin's global
 * decision rights. Supervisors and other non-admin roles are limited to
 * explicitly assigned, active approved warehouses from user_locations.
 */
function assert_location_visible(int $locationId): void {
    if ($locationId < 1) throw new RuntimeException('Access denied: invalid warehouse.');
    if (is_role('admin')) {
        if (one('SELECT id FROM locations WHERE id=?',[$locationId]) === null)
            throw new RuntimeException('Access denied: warehouse not found.');
        return;
    }
    if (!in_array($locationId,assigned_location_ids(),true))
        throw new RuntimeException('Access denied: this warehouse is not assigned to your account.');
}
/** Approval desk: Admin sees every warehouse, even with a header filter set. */
function approval_scope_condition(string $column): string {
    return is_role('admin') ? '1=1' : scope_condition($column);
}
function scoped_location_from_post(): int {
    $raw=$_POST['location_id']??null;
    // The warehouse is the missing field, not a record identifier. Preserve
    // the approved-warehouse and assigned-location checks below.
    if ((!is_string($raw) && !is_int($raw)) || trim((string)$raw)==='') {
        throw new InvalidArgumentException('Please select a warehouse before continuing.');
    }
    try { $id=valid_id($raw); }
    catch (InvalidArgumentException $e) {
        throw new InvalidArgumentException('Please select a valid warehouse / location.',0,$e);
    }
    if (!approved_warehouse_id($id)) throw new RuntimeException('Only the five approved company warehouses may be selected.');
    assert_location_visible($id);
    return $id;
}
function location_input_html(string $name='location_id',?int $selected=null,bool $requireAdminChoice=false): string {
    $options=[];
    foreach(warehouse_options() as $l) if (in_visible_location((int)$l['id'])) $options[$l['id']]=$l['name'];
    if (!$options) return '<div class="alert warning">No warehouse is available for your account. Ask an Administrator to assign one.</div>';
    // Prechecked entry: Admin must explicitly choose a warehouse; a scoped
    // non-Admin assigned to exactly one warehouse receives it automatically.
    $default=$selected!==null?(string)$selected:((!($requireAdminChoice&&is_role('admin'))&&count($options)===1)?(string)array_key_first($options):null);
    // Admin Officer in exactly one designated warehouse needs no redundant
    // selector. Keep the SELECT (rather than switching to a hidden INPUT):
    // the existing OCR three-condition JS resolves active bins from this SELECT.
    // The value is fixed to that user's server-authorized assignment; the
    // transaction endpoint still calls scoped_location_from_post().
    if (is_role('admin_officer') && count($options)===1) {
        $locked=(string)array_key_first($options);
        $select=select_html($name,$options,$locked,'Select warehouse',true);
        return '<div class="rs8-auto-warehouse-field" data-rs8-assigned-warehouse hidden aria-hidden="true">'.$select.'</div>';
    }
    $select = select_html($name,$options,$default,'Select warehouse',true);
    return '<label class="field"><span>Warehouse / Location</span>'.$select.'</label>';
}
function entity_location_id(string $table,int $id): ?int {
    $sql = match($table) {
        'receivings' => 'SELECT location_id FROM receivings WHERE id=?',
        'outbounds' => 'SELECT location_id FROM outbounds WHERE id=?',
        'return_cases' => 'SELECT o.location_id FROM return_cases r JOIN outbounds o ON o.id=r.outbound_id WHERE r.id=?',
        'audits' => 'SELECT b.location_id FROM audits a JOIN bins b ON b.id=a.bin_id WHERE a.id=?',
        'bins' => 'SELECT location_id FROM bins WHERE id=?',
        'locations' => 'SELECT id AS location_id FROM locations WHERE id=?',
        'transfers' => 'SELECT b.location_id FROM transfers t JOIN bins b ON b.id=t.from_bin_id WHERE t.id=?',
        'inventory_adjustments' => 'SELECT location_id FROM inventory_adjustments WHERE id=?',
        default => null,
    };
    if (!$sql) throw new LogicException('Unknown scoped entity: '.$table);
    $row=one($sql,[$id]);
    if (!$row) throw new RuntimeException('Record not found.');
    return $row['location_id']===null ? null : (int)$row['location_id'];
}
function assert_entity_visible(string $table,int $id): void {
    $loc = entity_location_id($table,$id);
    if ($loc===null) {
        // Historic documents without a determinable location remain Admin-only,
        // and only visible with the All Locations filter.
        if (admin_all_locations()) return;
        throw new RuntimeException('This legacy document has no verified warehouse assignment. Admin review is required.');
    }
    assert_location_visible($loc);
}
function scope_guard_post(string $action): void {
    $entities=[
      'receiving_count'=>'receivings','receiving_post'=>'receivings','receiving_cancel'=>'receivings','legacy_receiving_assign'=>'receivings','legacy_outbound_assign'=>'outbounds',
      'outbound_approve'=>'outbounds','outbound_pick'=>'outbounds','outbound_check'=>'outbounds',
      'outbound_dispatch'=>'outbounds','outbound_deliver'=>'outbounds','outbound_void'=>'outbounds',
      'return_authorize'=>'return_cases','return_receive'=>'return_cases','return_inspect'=>'return_cases',
      'return_post'=>'return_cases','return_cancel'=>'return_cases',
      'audit_add_line'=>'audits','audit_count'=>'audits','audit_submit'=>'audits',
      'audit_approve'=>'audits','audit_close'=>'audits','audit_cancel'=>'audits','audit_remove_line'=>'audits',
      'adjustment_submit'=>'inventory_adjustments','adjustment_approve'=>'inventory_adjustments',
      'adjustment_reject'=>'inventory_adjustments','adjustment_cancel'=>'inventory_adjustments',
      'bin_update'=>'bins','bin_toggle'=>'bins','location_update'=>'locations','location_toggle'=>'locations'
    ];
    if (isset($entities[$action])) {
        $id=valid_id($_POST['id']??null);$table=$entities[$action];assert_entity_visible($table,$id);
        $kind=['receivings'=>'receiving','outbounds'=>'outbound','return_cases'=>'return','audits'=>'audit','inventory_adjustments'=>'adjustment'][$table]??null;
        if($kind!==null && function_exists('rs8_block_pending_cancellation'))rs8_block_pending_cancellation($kind,$id);
    }
}
function scoped_bin_options(?string $type=null,?int $locationId=null): array {
    $sql='SELECT b.id,b.code,b.type,l.name AS location FROM bins b JOIN locations l ON l.id=b.location_id WHERE b.is_active=1 AND l.is_active=1 AND '.scope_condition('b.location_id');
    $params=[];
    if ($type!==null) { $sql.=' AND b.type=?'; $params[]=$type; }
    if ($locationId!==null) {assert_location_visible($locationId);$sql.=' AND b.location_id=?';$params[]=$locationId;}
    $out=[];
    foreach(all($sql.' ORDER BY l.name,b.type,b.code',$params) as $row) $out[$row['id']]=$row['location'].' / '.$row['code'].' ['.rs8_bin_condition_label((string)$row['type']).']';
    return $out;
}
function select_bin_html(string $name,?string $type=null,?int $locationId=null): string {
    $sql='SELECT b.id,b.code,b.type,b.location_id,l.name AS location FROM bins b JOIN locations l ON l.id=b.location_id WHERE b.is_active=1 AND l.is_active=1 AND '.scope_condition('b.location_id');
    $args=[];
    if ($type!==null) { $sql.=' AND b.type=?'; $args[]=$type; }
    if ($locationId!==null) { assert_location_visible($locationId); $sql.=' AND b.location_id=?'; $args[]=$locationId; }
    $html='<select name="'.h($name).'" data-scoped-bin-select required><option value="">Select a storage bin...</option>';
    foreach(all($sql.' ORDER BY l.name,b.code',$args) as $row) {
        $html.='<option data-location-id="'.(int)$row['location_id'].'" value="'.(int)$row['id'].'">'.h($row['location'].' / '.$row['code'].' ['.rs8_bin_condition_label((string)$row['type']).']').'</option>';
    }
    return $html.'</select>';
}
