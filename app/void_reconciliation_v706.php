<?php
declare(strict_types=1);

/** v7.06: preview and reconciliation of a posted stock void. No ledger rows are removed. */
const RS8_VOID_RECORD_ONLY_PREFIX='RS8 V7.06 RECORD ONLY: ';
const RS8_VOID_REVERSED_PREFIX='RS8 V7.06 REVERSAL: ';
function rs8_void_record_only(array $request): bool {
    return ($request['status']??'')==='approved' && str_starts_with((string)($request['review_note']??''),RS8_VOID_RECORD_ONLY_PREFIX);
}
function rs8_void_resolution_mode(array $input): string {
    $mode=$input['void_mode']??'reverse';
    if(!is_string($mode)||!in_array($mode,['reverse','record_only'],true))throw new RuntimeException('Choose a valid stock void resolution.');
    return $mode;
}
function rs8_void_resolution_note(string $mode,string $note): string {
    $prefix=$mode==='record_only'?RS8_VOID_RECORD_ONLY_PREFIX:RS8_VOID_REVERSED_PREFIX;
    if(strlen($prefix.$note)>500)throw new RuntimeException('Shorten review remarks to fit the recorded resolution.');
    return $prefix.$note;
}
function rs8_void_line_key(int $product,int $bin): string {return 'p'.$product.'_b'.$bin;}
function rs8_void_count_value(mixed $value): int {
    if((!is_string($value)&&!is_int($value))||!preg_match('/^\d{1,10}$/D',(string)$value)||(int)$value>2147483647)throw new RuntimeException('Enter a verified physical quantity (whole, non-negative PCS) for every affected product and bin.');
    return (int)$value;
}
function rs8_void_evidence_ids(mixed $raw): array {
    if(!is_string($raw)||strlen($raw)>400||!preg_match('/^\s*[1-9][0-9]{0,17}(?:\s*,\s*[1-9][0-9]{0,17})*\s*$/D',$raw))throw new RuntimeException('Enter valid correction movement IDs separated by commas.');
    $ids=array_map(static fn($v)=>(int)trim($v),explode(',',$raw));
    if(count($ids)!==count(array_unique($ids)))throw new RuntimeException('Do not enter the same correction movement twice.');
    return $ids;
}
/** Only live, posted physical corrections can support record-only void, never another document's reversal. */
function rs8_void_evidence_eligible(array $m): bool {
    return in_array((string)$m['movement_type'],['audit_adjust','adjust_short','adjust_over'],true)
        && (int)$m['correction_active']===1 && (int)$m['claimed']===0;
}
function rs8_void_has_conflicts(array $lines): bool {
    foreach($lines as $line)if($line['later'])return true;
    return false;
}
function rs8_void_can_offer_record_only(array $lines): bool {
    if(!$lines)return false;
    foreach($lines as $line){
        $eligible=array_filter($line['later'],'rs8_void_evidence_eligible');
        if(!$eligible)return false;
    }
    return true;
}
/** Capture exactly the values used for reconciliation, including later movement identity and reservation state. */
function rs8_void_snapshot_token(string $kind,int $id,array $lines): string {
    $values=[];
    foreach($lines as $line){
        $values[]=[
            $line['product_id'],$line['bin_id'],$line['qty_change'],$line['stock'],$line['reserved'],$line['latest'],
            array_map(static fn($m)=>[(int)$m['id'],(int)$m['qty_change'],(string)$m['movement_type'],(string)$m['source_type'],(int)$m['source_id'],(int)$m['correction_active'],(int)$m['claimed']],$line['later'])
        ];
    }
    return hash('sha256',json_encode([$kind,$id,$values],JSON_THROW_ON_ERROR));
}
/** Read-only preview on GET; use the same snapshot under existing write/row locks on POST. */
function rs8_void_snapshot(string $kind,array $row,bool $locked=false): array {
    $id=(int)$row['id'];
    $plan=rs8_void_plan($kind,$row);
    $lines=[];
    foreach($plan as $m){
        $pid=$m['product_id'];$bin=$m['bin_id'];$delta=$m['qty_change'];
        if($locked)one('SELECT id FROM bins WHERE id=? FOR UPDATE',[$bin]);
        $b=assert_bin($bin);
        $stock=$locked?lock_stock($pid,$bin):(int)scalar('SELECT qty FROM stock_balances WHERE product_id=? AND bin_id=?',[$pid,$bin]);
        $reserved=$b['type']==='available'?reservation($pid,$bin):0;
        $last=(int)scalar('SELECT COALESCE(MAX(id),0) FROM stock_movements WHERE source_type=? AND source_id=? AND product_id=? AND bin_id=?',[$kind,$id,$pid,$bin]);
        $latest=(int)scalar('SELECT COALESCE(MAX(id),0) FROM stock_movements WHERE product_id=? AND bin_id=?',[$pid,$bin]);
        $later=all("SELECT m.id,m.qty_change,m.movement_type,m.source_type,m.source_id,m.reference_no,m.created_at,
            CASE WHEN m.movement_type='audit_adjust' AND m.source_type='audit' AND EXISTS (SELECT 1 FROM audits a WHERE a.id=m.source_id AND a.status IN ('approved','closed')) THEN 1
                 WHEN m.movement_type IN ('adjust_short','adjust_over') AND m.source_type='adjustment' AND EXISTS (SELECT 1 FROM inventory_adjustments a WHERE a.id=m.source_id AND a.status='posted') THEN 1
                 ELSE 0 END AS correction_active,
            EXISTS (SELECT 1 FROM activity_log e WHERE e.action='void_record_evidence_v706' AND e.details LIKE CONCAT('movement=',m.id,';%')) AS claimed
            FROM stock_movements m WHERE m.product_id=? AND m.bin_id=? AND m.id>? AND m.movement_type IN ('audit_adjust','adjust_short','adjust_over','opening_reversal','void_reversal') ORDER BY m.id ASC",[$pid,$bin,$last]);
        $product=one('SELECT sku,name FROM products WHERE id=?',[$pid]);
        $lines[]=$m+['stock'=>$stock,'reserved'=>$reserved,'latest'=>$latest,'later'=>$later,'bin_type'=>$b['type'],'bin_label'=>bin_label($bin),'name'=>(string)($product['name']??('Product #'.$pid)),'sku'=>(string)($product['sku']??'')];
    }
    return ['lines'=>$lines,'token'=>rs8_void_snapshot_token($kind,$id,$lines)];
}
/** Pure validation. No stock is modified unless every affected line passes. */
function rs8_void_reconcile(array $lines,array $input): array {
    $mode=rs8_void_resolution_mode($input);
    $counts=$input['void_count']??[];
    $refs=$input['void_evidence']??[];
    if(!is_array($counts)||!is_array($refs))throw new RuntimeException('Invalid reconciliation fields.');
    $conflicts=rs8_void_has_conflicts($lines);
    if($mode==='record_only'&&(!$conflicts||!rs8_void_can_offer_record_only($lines)))throw new RuntimeException('Record-only void requires a separate, still-posted physical correction for every affected product and bin.');
    if($mode==='record_only'&&($input['confirm_record_only']??'')!=='yes')throw new RuntimeException('Confirm that the selected corrections fully correct this specific erroneous original posting before using record-only void.');
    $results=[];
    foreach($lines as $line){
        $key=rs8_void_line_key($line['product_id'],$line['bin_id']);
        $delta=$line['qty_change'];$stock=$line['stock'];$reserved=$line['reserved'];
        $target=$mode==='reverse'?$stock+$delta:$stock;
        $label=$line['name'].' / '.$line['bin_label'];
        if($target<0||$target>2147483647||($mode==='reverse'&&$delta<0&&$target<$reserved))throw new RuntimeException('Void blocked: insufficient unreserved stock or invalid projected balance for '.$label.'.');
        $actual=null;$evidence=[];
        if($conflicts||$mode==='record_only'){
            $actual=rs8_void_count_value($counts[$key]??null);
            if($actual!==$target)throw new RuntimeException('Physical count does not match the '.($mode==='reverse'?'projected reversal':'unchanged').' balance for '.$label.' (expected '.$target.' PCS, verified '.$actual.' PCS). No changes applied. Reconcile the discrepancy before proceeding.');
        }
        if($mode==='record_only'){
            $ids=rs8_void_evidence_ids($refs[$key]??null);
            $eligible=[];
            foreach($line['later'] as $m)if(rs8_void_evidence_eligible($m))$eligible[(int)$m['id']]=$m;
            $sum=0;
            foreach($ids as $mid){
                if(!isset($eligible[$mid]))throw new RuntimeException('Correction movement #'.$mid.' is not eligible for '.$label.' or has already been claimed. A different transaction reversal is not valid evidence.');
                $sum+=(int)$eligible[$mid]['qty_change'];$evidence[]=$mid;
            }
            if($sum!==$delta)throw new RuntimeException('The documented corrections for '.$label.' total '.$sum.' PCS; the original posting requires an exact offset of '.$delta.' PCS. Record-only void blocked.');
        }
        $results[]=['line'=>$line,'target'=>$target,'actual'=>$actual,'evidence'=>$evidence];
    }
    return ['mode'=>$mode,'conflicts'=>$conflicts,'results'=>$results];
}
/** Mobile-friendly form; fields stay optional in HTML so an Admin can still reject a pending request. */
function rs8_void_preview_form(string $kind,int $id): string {
    if(!is_role('admin'))return '';
    try{
        $catalog=rs8_cancel_catalog();
        if(!isset($catalog[$kind]))throw new RuntimeException('Unknown transaction type.');
        rs8_cancel_location($kind,$id);
        $row=one('SELECT * FROM '.$catalog[$kind]['table'].' WHERE id=?',[$id])??throw new RuntimeException('Original record unavailable.');
        $snapshot=rs8_void_snapshot($kind,$row);
    }catch(Throwable $e){return '<p class="alert warning">Stock preview unavailable: '.h($e instanceof PDOException?'Database validation unavailable. Reload or contact Admin.':$e->getMessage()).' Approval is blocked until a valid preview is loaded; rejection remains available.</p>';}
    $lines=$snapshot['lines'];$conflicts=rs8_void_has_conflicts($lines);$recordOnly=rs8_void_can_offer_record_only($lines);
    $out='<section class="rs8-void-preview" aria-label="Stock reversal preview"><h4>Stock reversal preview</h4><p class="note">Quantities are live per physical bin, in PCS. Reload after any stock movement. The server rechecks balances, reservations and movement history before approval.</p>';
    $out.='<input type="hidden" name="void_preview_token" value="'.h($snapshot['token']).'">';
    if($conflicts)$out.='<div class="alert warning"><strong>Later corrections detected.</strong> A different document reversal does not automatically prevent this void. Review source IDs, count every affected item/bin, and enter the actual physical quantity. To reverse, that quantity must equal the projected balance. Do not deduct stock twice.</div>';
    $out.='<label class="field"><span>Resolution</span><select name="void_mode"><option value="reverse">Stock void / reverse original posting</option>'.($recordOnly?'<option value="record_only">Void record only — stock already corrected</option>':'').'</select></label>';
    if($recordOnly)$out.='<p class="note">Record-only: leave stock unchanged. Enter eligible correction movement IDs per line (comma-separated) that exactly offset the original posting. Verify those corrections actually relate to this document; another document void cannot be used. Counts must match current stock.</p>';
    if(!$lines)$out.='<p class="note">The original document has no net stock movements. A normal void changes its status only.</p>';
    foreach($lines as $line){
        $key=rs8_void_line_key($line['product_id'],$line['bin_id']);$delta=$line['qty_change'];$projected=$line['stock']+$delta;
        $out.='<div class="rs8-void-preview-line"><strong>'.h($line['name']).'</strong><div class="note">'.h($line['sku'].' · '.$line['bin_label']).'</div>';
        $out.='<div class="rs8-void-preview-qty"><div><small>Current bin</small><b>'.number_format($line['stock']).'</b></div><div><small>Reversal</small><b>'.($delta>0?'+':'').number_format($delta).'</b></div><div><small>Projected bin</small><b>'.number_format($projected).'</b></div><div><small>Reserved</small><b>'.number_format($line['reserved']).'</b></div></div>';
        if($projected<0||($delta<0&&$projected<$line['reserved']))$out.='<p class="alert warning">Reversal exceeds unreserved stock. Approval will be blocked.</p>';
        if($line['later']){
            $out.='<details'.(count($line['later'])<=4?' open':'').'><summary>'.count($line['later']).' later correction(s)</summary><ul class="rs8-void-evidence-list">';
            foreach(array_slice($line['later'],0,20) as $m){
                $out.='<li>#'.(int)$m['id'].' · '.h((string)$m['reference_no']).' · '.h(str_replace('_',' ',(string)$m['movement_type'])).' · '.h((string)$m['source_type']).' #'.(int)$m['source_id'].' · '.((int)$m['qty_change']>0?'+':'').number_format((int)$m['qty_change']).' PCS · '.h((string)$m['created_at']).(rs8_void_evidence_eligible($m)?' (eligible evidence; verify linkage)':'').'</li>';
            }
            $out.='</ul>'.(count($line['later'])>20?'<p class="note">First 20 shown. Review all movements in Movement History.</p>':'').'</details>';
        }
        $out.='<a class="table-link" href="'.h(url('activity',['product_id'=>$line['product_id'],'bin_id'=>$line['bin_id'],'date_mode'=>'all'])).'" target="_blank" rel="noopener">Open this item/bin movement history ↗</a>';
        if($conflicts)$out.='<label class="field"><span>Verified physical quantity (PCS)</span><input name="void_count['.h($key).']" type="number" inputmode="numeric" min="0" max="2147483647" step="1" placeholder="Actual counted quantity"></label>';
        if($recordOnly)$out.='<label class="field"><span>Correction movement IDs (record-only)</span><input name="void_evidence['.h($key).']" type="text" maxlength="400" placeholder="e.g. 1475, 1482"></label>';
        $out.='</div>';
    }
    if($recordOnly)$out.='<label class="rs8-self-approval-check"><input type="checkbox" name="confirm_record_only" value="yes"><span>Record-only approval: I verified these exact correction movements resolve this specific erroneous document in full, and marking it void will not invalidate a legitimate physical transaction. No stock movement should be added.</span></label>';
    return $out.'</section>';
}
