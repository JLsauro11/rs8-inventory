<?php
declare(strict_types=1);
/**
 * v6.59: Physical inspection is completed BEFORE creating new documents.
 * Legacy documents keep their original workflow. For new verified documents,
 * Admin / assigned Supervisor creations post atomically at creation; Admin
 * Officer creations stay pending until authorized approval.
 */
function rs8_prechecked_schema_ready(): bool {
    try {
        return (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='receivings' AND COLUMN_NAME='workflow_mode') OR (TABLE_NAME='outbounds' AND COLUMN_NAME='workflow_mode') OR (TABLE_NAME='outbound_lines' AND COLUMN_NAME IN ('quality_disposition','quarantine_bin_id','quality_note')))")===5
            && (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='outbound_lines' AND COLUMN_NAME='quarantine_bin_id' AND REFERENCED_TABLE_NAME='bins'")===1;
    } catch(Throwable) {return false;}
}
function rs8_prechecked_require_schema(): void {
    if(!rs8_prechecked_schema_ready())throw new RuntimeException('Run System Maintenance > Database Upgrades > v6.59 Prechecked Receiving & Releasing before entering new documents. Existing records remain accessible.');
}
function rs8_prechecked_condition(mixed $value): string {
    $s=trim((string)$value);
    if(!in_array($s,['good','for_packaging','damaged'],true))throw new RuntimeException('Each item needs a valid Good, For Packaging or Damaged condition.');
    return $s;
}
/** A default GOOD bin must be unambiguous. MAIN is the configured warehouse default;
 * otherwise a sole AVAILABLE bin can be used. Never silently select a random bin. */
function rs8_prechecked_default_from_rows(array $bins): ?int {
    $available=array_values(array_filter($bins,static fn($b)=>(string)$b['type']==='available'));
    $main=array_values(array_filter($available,static fn($b)=>strtoupper(trim((string)$b['code']))==='MAIN'));
    if(count($main)===1)return (int)$main[0]['id'];
    return count($available)===1?(int)$available[0]['id']:null;
}
function rs8_prechecked_default_good_bin(int $location): array {
    $bins=all('SELECT id,code,type FROM bins WHERE is_active=1 AND location_id=? ORDER BY code',[$location]);
    $id=rs8_prechecked_default_from_rows($bins);
    if(!$id)throw new RuntimeException('Cannot auto-assign GOOD stock in this warehouse. Set one active Available bin with code MAIN, or keep exactly one active Available bin; do not guess a storage location.');
    return assert_bin($id,'available');
}
/** Read-only UI hint. The server revalidates the default during the write transaction. */
function rs8_prechecked_good_bin_map(): array {
    $map=[];
    foreach(warehouse_options() as $warehouse) {
        $id=(int)$warehouse['id'];
        $bins=all('SELECT id,code,type FROM bins WHERE is_active=1 AND location_id=? ORDER BY code',[$id]);
        $good=rs8_prechecked_default_from_rows($bins);
        $selected=$good?array_values(array_filter($bins,static fn($b)=>(int)$b['id']===$good)):[];
        $map[(string)$id]=['ready'=>$good!==null,'id'=>$good,'label'=>$selected?(string)$selected[0]['code']:'Configure MAIN or a sole Available bin'];
    }
    return $map;
}
/** Deterministic destination per warehouse/quality. Prefer the canonical code
 * FOR PACKAGING / DAMAGE (DAMAGE is an accepted legacy damaged code). A sole active bin
 * of the requested type is otherwise safe. Never pick a random bin. */
function rs8_prechecked_default_quality_from_rows(array $bins,string $type): ?int {
    if(!in_array($type,['for_packaging','damaged'],true))throw new InvalidArgumentException('Invalid quality bin type.');
    $matching=array_values(array_filter($bins,static fn($b)=>(string)($b['type']??'')===$type));
    $canonical=$type==='for_packaging'?['PACK-0001','PACK']:['DAMAGED','DAMAGE'];
    $named=array_values(array_filter($matching,static fn($b)=>in_array(strtoupper(trim((string)($b['code']??''))),$canonical,true)));
    if(count($named)===1)return (int)$named[0]['id'];
    if(count($named)>1)return null;
    return count($matching)===1?(int)$matching[0]['id']:null;
}
function rs8_prechecked_default_quality_bin(int $location,string $type): array {
    $bins=all('SELECT id,code,type FROM bins WHERE is_active=1 AND location_id=? ORDER BY code',[$location]);
    $id=rs8_prechecked_default_quality_from_rows($bins,$type);
    if(!$id)throw new RuntimeException('Automatic '.($type==='for_packaging'?'FOR PACKAGING':'DAMAGED').' bin is missing or ambiguous in the selected warehouse. Admin must configure an active canonical bin or exactly one bin of that condition.');
    $bin=assert_bin($id,$type);
    if((int)$bin['location_id']!==$location)throw new RuntimeException('Auto destination belongs to a different warehouse.');
    return $bin;
}
/** UI hints only; POST is revalidated using the authoritative database. */
function rs8_prechecked_quality_bin_map(): array {
    $map=[];
    foreach(warehouse_options() as $warehouse){
        $id=(int)$warehouse['id'];
        $bins=all('SELECT id,code,type FROM bins WHERE is_active=1 AND location_id=? ORDER BY code',[$id]);
        foreach(['for_packaging','damaged'] as $type){
            $chosen=rs8_prechecked_default_quality_from_rows($bins,$type);
            $row=$chosen?array_values(array_filter($bins,static fn($b)=>(int)$b['id']===$chosen)):[];
            $map[(string)$id][$type]=['ready'=>$chosen!==null,'id'=>$chosen,
                'label'=>$row?($warehouse['name'].' / '.$row[0]['code']):'No unambiguous '.strtoupper($type).' bin'];
        }
    }
    return $map;
}
function rs8_prechecked_quality_options_html(): string {
    $html='<select name="quality_bin_id[]" data-scoped-bin-select data-rs8-no-search data-rs8-quality-bin aria-label="Auto-assigned For Packaging or Damage storage bin"><option value="">Select For Packaging / Damage bin...</option>';
    $sql='SELECT b.id,b.type,b.code,b.location_id,l.name AS location FROM bins b JOIN locations l ON l.id=b.location_id WHERE b.is_active=1 AND l.is_active=1 AND b.type IN (\'for_packaging\',\'damaged\') AND '.scope_condition('b.location_id').' ORDER BY l.name,b.type,b.code';
    foreach(all($sql) as $bin){
        $html.='<option data-location-id="'.(int)$bin['location_id'].'" data-bin-type="'.h($bin['type']).'" value="'.(int)$bin['id'].'">'.h($bin['location'].' / '.$bin['code'].' ['.strtoupper($bin['type']).']').'</option>';
    }
    return $html.'</select>';
}
function rs8_prechecked_quality_controls(string $direction='receiving'): string {
    $goodHint=$direction==='receiving'
        ?'GOOD stock automatically uses the warehouse MAIN Available bin.'
        :'GOOD items ship from the selected Available pick bin.';
    return '<div class="rs8-quality-fields" data-rs8-quality-fields>'
        .'<div class="rs8-quality-shortcuts" data-rs8-quality-shortcuts>'
          .'<div class="rs8-quality-shortcuts-head"><strong>Condition quick actions</strong><small>Default is Good. Use For Packaging or Damage to allocate separate PCS; the remaining quantity stays Good automatically.</small></div>'
          .'<div class="rs8-quality-shortcuts-buttons">'
            .'<button type="button" class="rs8-quality-chip is-good" data-rs8-quick-condition="good">Good</button>'
            .'<button type="button" class="rs8-quality-chip is-for_packaging" data-rs8-quick-split="for_packaging">+ For Packaging</button>'
            .'<button type="button" class="rs8-quality-chip is-damaged" data-rs8-quick-split="damaged">+ Damage</button>'
          .'</div>'
        .'</div>'
        .'<div class="rs8-quality-split-editor" data-rs8-split-editor hidden>'
          .'<input type="hidden" data-rs8-split-kind value="">'
          .'<div class="rs8-quality-split-head"><strong data-rs8-split-title>Add exception quantity</strong><button type="button" class="rs8-quality-inline-cancel" data-rs8-split-cancel aria-label="Cancel exception quantity editor">&times;</button></div>'
          .'<div class="rs8-quality-split-grid">'
            .'<label class="field"><span>Exception qty (PCS)</span><input type="number" min="1" step="1" inputmode="numeric" data-rs8-split-qty placeholder="Enter PCS"></label>'
            .'<div class="rs8-quality-split-help" data-rs8-split-help>Enter the number of PCS that should go to For Packaging / Damage. The remaining PCS will stay Good automatically.</div>'
          .'</div>'
          .'<div class="rs8-quality-split-actions">'
            .'<button type="button" class="btn light small-btn" data-rs8-split-cancel>Cancel</button>'
            .'<button type="button" class="btn primary small-btn" data-rs8-split-apply>Apply</button>'
          .'</div>'
        .'</div>'
        .'<label class="field rs8-quality-native-condition"><span>Checked condition</span><select name="condition[]" data-rs8-condition><option value="good">Good — ready / healthy</option><option value="for_packaging">For Packaging - separate stock</option><option value="damaged">Damage - non-sellable</option></select></label>'
        .'<p class="rs8-good-bin-hint" data-rs8-good-hint>'.$goodHint.'</p>'
        .'<div class="rs8-v662-hidden-quality-select">'.rs8_prechecked_quality_options_html().'</div>'
        .'<input type="hidden" name="quality_note[]" value="">'
        .'</div>';
}
function rs8_prechecked_posted_dispositions(int $n,int $location,bool $receiving,int $limit=250): array {
    rs8_three_conditions_require_ready();
    $conditions=posted_lines('condition',$limit);
    $destinations=posted_lines('quality_bin_id',$limit);
    $notes=posted_lines('quality_note',$limit);
    if(count($conditions)!==$n || count($destinations)!==$n || count($notes)!==$n)throw new RuntimeException('Incomplete condition / bin fields. Review every product line.');
    $good=null; $result=[];
    foreach($conditions as $i=>$input) {
        $type=rs8_prechecked_condition($input);
        $note=trim((string)$notes[$i]);
        if(strlen($note)>500)throw new RuntimeException('Condition note exceeds 500 characters.');
        if($type==='good'){
            if(trim((string)$destinations[$i])!=='')throw new RuntimeException('Good items must not be assigned to a non-sellable condition bin.');
            if($receiving)$good??=rs8_prechecked_default_good_bin($location);
            $result[]=['condition'=>$type,'bin_id'=>$receiving?(int)$good['id']:null,'note'=>''];
        }else{
            $bin=rs8_prechecked_default_quality_bin($location,$type);
            // Fail closed when a client selects a different bin or modifies the
            // auto-routed ID; the server always re-derives the exact destination.
            if((int)$bin['id']!==valid_id($destinations[$i]))
                throw new RuntimeException('Quality destination differs from the configured automatic bin for this warehouse. Reload the entry and verify the warehouse.');
            $result[]=['condition'=>$type,'bin_id'=>(int)$bin['id'],'note'=>$note];
        }
    }
    return $result;
}
/** Admin can post in any warehouse; a Supervisor can post only in an assigned warehouse.
 * Admin Officer remains an entry-only role and waits for authorized approval.
 * This check must run on the server as well as in the document UI. */
function rs8_prechecked_auto_post_allowed(int $warehouse): bool {
    if(!is_role('admin','warehouse_supervisor'))return false;
    assert_location_visible($warehouse);
    return true;
}
/** Manual approval also supports an existing pending record created by the same
 * Admin or assigned Supervisor. Automatic creation must match the actor. */
function rs8_prechecked_assert_approver(array $doc,bool $automatic=false): void {
    require_role('admin','warehouse_supervisor');
    $warehouse=(int)($doc['location_id']??0);
    if($warehouse<1)throw new RuntimeException('This document has no verified warehouse.');
    assert_location_visible($warehouse);
    if($automatic){
        if((int)$doc['created_by']!==u_id())throw new RuntimeException('Automatic posting is permitted only for the Admin/Supervisor who created this checked document.');
    }elseif(($_POST['confirm_prechecked']??'')!=='yes'){
        throw new RuntimeException('Confirm that all prechecked quantities, conditions, source/destination bins, and document references were reviewed.');
    }
}
/**
 * Performs final dispatch and condition-bin transfer inside the caller's existing
 * database transaction. This is used both by the creation transaction (for an
 * authorized Admin/Supervisor) and by the later approval transaction (for an
 * Admin Officer-created or historical pending request). Never call standalone.
 */
function rs8_prechecked_dispatch_outbound_locked(int $id,bool $automatic=false): void {
        rs8_three_conditions_require_ready();
        $o=one('SELECT * FROM outbounds WHERE id=? FOR UPDATE',[$id])??throw new RuntimeException('Release not found.');
        if(($o['workflow_mode']??'legacy')!=='prechecked'||$o['status']!=='requested')throw new RuntimeException('Only a pending prechecked release may use the fast approval.');
        rs8_prechecked_assert_approver($o,$automatic);
        if(!$o['location_id'])throw new RuntimeException('Warehouse is not assigned.');
        $dr=$automatic?'':trim((string)($_POST['approval_dr_ref']??''));
        if(strlen($dr)>120)throw new RuntimeException('DR reference is too long.');
        if($dr==='')$dr=docno('DR',$id);
        if(one('SELECT id FROM outbounds WHERE dr_ref=? AND id<>?',[$dr,$id]))throw new RuntimeException('This Delivery Receipt reference is already in use.');
        $lines=all('SELECT * FROM outbound_lines WHERE outbound_id=? ORDER BY product_id,bin_id,id FOR UPDATE',[$id]);
        if(!$lines)throw new RuntimeException('Release is missing verified lines.');
        rs8_v718_require_unique_posting('outbound',$o);
        rs8_v718_require_receipt_source('outbound',$id);
        $combined=[]; $goodTotal=0; $moveTotal=0;
        foreach($lines as $l){
            $key=(int)$l['product_id'].'|'.(int)$l['bin_id'];
            $combined[$key]=($combined[$key]??0)+(int)$l['qty_requested'];
            if($l['quality_disposition']==='good')$goodTotal+=(int)$l['qty_requested'];
            else $moveTotal+=(int)$l['qty_requested'];
        }
        if($goodTotal<1)throw new RuntimeException('A release needs at least one GOOD item to dispatch. For non-sellable conditions only, use a controlled stock transfer.');
        foreach($combined as $key=>$qty){
            [$pid,$bid]=array_map('intval',explode('|',$key));
            $b=assert_bin($bid,'available');
            if((int)$b['location_id']!==(int)$o['location_id'])throw new RuntimeException('Release source bin belongs to another warehouse.');
            $stock=lock_stock($pid,$bid);
            if($stock-reservation($pid,$bid)<$qty)throw new RuntimeException('Insufficient available unreserved stock for '.bin_label($bid).'. Reviewed quantity cannot be approved.');
        }
        $ref=docno('IF',$id);
        foreach($lines as $l){
            $lid=(int)$l['id'];$pid=(int)$l['product_id'];$source=(int)$l['bin_id'];$n=(int)$l['qty_requested'];
            $condition=rs8_prechecked_condition($l['quality_disposition']);
            if($condition==='good'){
                if(!empty($l['quarantine_bin_id']))throw new RuntimeException('GOOD line unexpectedly contains a condition bin.');
                move_stock($pid,$source,-$n,'dispatch','outbound',$id,$lid,$ref,'Prechecked GOOD item; '.($automatic?'auto-approved at creation':'authorized on review').' and physically released');
                q('UPDATE outbound_lines SET qty_shipped=? WHERE id=?',[$n,$lid]);
            }else{
                $dest=assert_bin(valid_id($l['quarantine_bin_id']),$condition);
                if((int)$dest['location_id']!==(int)$o['location_id'])throw new RuntimeException('Quality bin belongs to another warehouse.');
                if((int)$dest['id']===$source)throw new RuntimeException('Quality transfer source and destination are identical.');
                $memo='Condition: '.$condition.'; '.(trim((string)($l['quality_note']??''))!==''?'Note: '.trim((string)$l['quality_note']).'; ':'');
                move_stock($pid,$source,-$n,'transfer_out','outbound',$id,$lid,$ref,$memo.'not shipped');
                move_stock($pid,(int)$dest['id'],$n,'transfer_in','outbound',$id,$lid,$ref,$memo.'routed to non-sellable storage');
                q('UPDATE outbound_lines SET qty_shipped=0 WHERE id=?',[$lid]);
            }
        }
        q("UPDATE outbounds SET status='dispatched',dr_ref=?,fulfillment_ref=?,approved_by=?,dispatched_by=?,dispatched_at=NOW() WHERE id=?",[$dr,$ref,u_id(),u_id(),$id]);
        audit_event($automatic?'prechecked_release_auto_dispatched':'prechecked_release_approved_dispatched','outbound',$id,($automatic?'Automatic Admin/Supervisor approval at creation; ':'Authorized review; ').$goodTotal.' PCS GOOD dispatched, '.$moveTotal.' PCS routed to non-sellable storage, DR '.$dr.' / '.$ref.'; actor #'.u_id());
}
/** External action: own approval allowed for Admin/assigned Supervisor, with confirmation. */
function rs8_prechecked_approve_outbound(int $id): void {
    tx(static function()use($id){rs8_prechecked_dispatch_outbound_locked($id,false);});
}

/** Compact live counts in the manual and scanned entry panels. */
function rs8_prechecked_line_summary_html(): string {
    return '<div class="rs8-v659-line-counts" data-rs8-condition-summary aria-live="polite">'
      .'<span><b data-rs8-good-count>0</b> Good PCS</span>'
      .'<span><b data-rs8-for_packaging-count>0</b> For Packaging PCS</span>'
      .'<span><b data-rs8-damaged-count>0</b> Damaged PCS</span></div>';
}
