<?php
declare(strict_types=1);
require_once __DIR__.'/void_policy_v707.php';
require_once __DIR__.'/void_database_v709.php';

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
    foreach($lines as $line)if($line['later']||!empty($line['later_audits']))return true;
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
            $line['product_id'],$line['bin_id'],$line['qty_change'],$line['stock'],$line['reserved'],$line['latest'],!empty($line['verified_source']),!empty($line['source_requires_count']),$line['later_audits']??[],
            array_map(static fn($m)=>[(int)$m['id'],(int)$m['qty_change'],(string)$m['movement_type'],(string)$m['source_type'],(int)$m['source_id'],(int)$m['correction_active'],(int)$m['claimed'],(int)($m['independent_void']??0)],$line['later'])
        ];
    }
    return hash('sha256',json_encode([$kind,$id,$values],JSON_THROW_ON_ERROR));
}
/** Read-only preview on GET; use the same snapshot under existing write/row locks on POST. */
function rs8_void_snapshot(string $kind,array $row,bool $locked=false): array {
    $id=(int)$row['id'];
    $plan=rs8_void_db_step_v709('original ledger plan',$kind,$id,static fn()=>rs8_void_plan($kind,$row));
    $verifiedSource=rs8_void_source_verified($kind,$row);
    $sourceRequiresCount=in_array($kind,['receiving','outbound'],true)&&!$verifiedSource;
    $lines=[];
    foreach($plan as $m){
        $pid=$m['product_id'];$bin=$m['bin_id'];$delta=$m['qty_change'];
        if($locked)rs8_void_db_step_v709('bin lock',$kind,$id,static fn()=>one('SELECT id FROM bins WHERE id=? FOR UPDATE',[$bin]),$pid,$bin);
        $b=rs8_void_db_step_v709('storage bin',$kind,$id,static fn()=>assert_bin($bin),$pid,$bin);
        $stock=rs8_void_db_step_v709('stock balance',$kind,$id,static fn()=>$locked?lock_stock($pid,$bin):(int)scalar('SELECT qty FROM stock_balances WHERE product_id=? AND bin_id=?',[$pid,$bin]),$pid,$bin);
        rs8_void_db_step_v709('stock versus movement ledger',$kind,$id,static fn()=>rs8_v708_assert_balance($pid,$bin,$stock),$pid,$bin);
        $reserved=$b['type']==='available'?rs8_void_db_step_v709('stock reservations',$kind,$id,static fn()=>reservation($pid,$bin),$pid,$bin):0;
        $last=rs8_void_db_step_v709('original movement ID',$kind,$id,static fn()=>(int)scalar('SELECT COALESCE(MAX(id),0) FROM stock_movements WHERE source_type=? AND source_id=? AND product_id=? AND bin_id=?',[$kind,$id,$pid,$bin]),$pid,$bin);
        $latest=rs8_void_db_step_v709('latest movement ID',$kind,$id,static fn()=>(int)scalar('SELECT COALESCE(MAX(id),0) FROM stock_movements WHERE product_id=? AND bin_id=?',[$pid,$bin]),$pid,$bin);
        $later=rs8_void_db_step_v709('later stock corrections',$kind,$id,static fn()=>all("SELECT m.id,m.qty_change,m.movement_type,m.source_type,m.source_id,m.reference_no,m.created_at,
            CASE WHEN m.movement_type='audit_adjust' AND m.source_type='audit' AND EXISTS (SELECT 1 FROM audits a WHERE a.id=m.source_id AND a.status IN ('approved','closed')) THEN 1
                 WHEN m.movement_type IN ('adjust_short','adjust_over') AND m.source_type='adjustment' AND EXISTS (SELECT 1 FROM inventory_adjustments a WHERE a.id=m.source_id AND a.status='posted') THEN 1
                 ELSE 0 END AS correction_active,
            EXISTS (SELECT 1 FROM activity_log e WHERE e.action='void_record_evidence_v706' AND e.details LIKE CONCAT('movement=',m.id,';%')) AS claimed,
            CASE WHEN m.movement_type='void_reversal' AND m.source_type IN ('receiving','outbound') AND NOT (m.source_type=? AND m.source_id=?)
                 AND EXISTS (SELECT 1 FROM cancellation_requests c WHERE c.record_type=m.source_type AND c.record_id=m.source_id AND c.operation='stock_void' AND c.status='approved' AND m.reference_no=CONCAT('VOID-',LPAD(c.id,GREATEST(6,CHAR_LENGTH(c.id)),'0')))
                 AND ((m.source_type='receiving' AND EXISTS (SELECT 1 FROM receivings r WHERE r.id=m.source_id AND r.status='cancelled')) OR (m.source_type='outbound' AND EXISTS (SELECT 1 FROM outbounds o WHERE o.id=m.source_id AND o.status='cancelled')))
                 THEN 1 ELSE 0 END AS independent_void
            FROM stock_movements m WHERE m.product_id=? AND m.bin_id=? AND m.id>? AND m.movement_type IN ('audit_adjust','adjust_short','adjust_over','opening_reversal','void_reversal') ORDER BY m.id ASC",[$kind,$id,$pid,$bin,$last]),$pid,$bin);
        // Zero-variance audits have no ledger movement but may supersede older posting assumptions.
        $laterAudits=rs8_void_later_audits_v709($kind,$id,$pid,$bin,$last);
        $product=rs8_void_db_step_v709('product details',$kind,$id,static fn()=>one('SELECT sku,name FROM products WHERE id=?',[$pid]),$pid,$bin);
        $binLabel=rs8_void_db_step_v709('bin label',$kind,$id,static fn()=>bin_label($bin),$pid,$bin);
        $lines[]=$m+['verified_source'=>$verifiedSource,'source_requires_count'=>$sourceRequiresCount,'stock'=>$stock,'reserved'=>$reserved,'latest'=>$latest,'later'=>$later,'later_audits'=>$laterAudits,'bin_type'=>$b['type'],'bin_label'=>$binLabel,'name'=>(string)($product['name']??('Product #'.$pid)),'sku'=>(string)($product['sku']??'')];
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
    $recountAll=($input['void_recount_all']??'')==='yes';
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
        $requiresCount=rs8_void_line_requires_count($line,$mode,$recountAll);
        $supplied=array_key_exists($key,$counts)&&$counts[$key]!=='';
        if($requiresCount||$supplied){
            if(!$supplied)throw new RuntimeException('Verified physical quantity is required for '.$label.'. Enter the actual bin count, not the projected system balance.');
            $actual=rs8_void_count_value($counts[$key]);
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
        $results[]=['line'=>$line,'target'=>$target,'actual'=>$actual,'evidence'=>$evidence,'basis'=>rs8_void_verification_basis($line,$actual)];
    }
    return ['mode'=>$mode,'conflicts'=>$conflicts,'results'=>$results];
}
/** Mobile-friendly form; fields stay optional in HTML so an Admin can still reject a pending request. */
function rs8_void_preview_form(string $kind,int $id): string {
    if(!is_role('admin'))return '';
    try{
        $catalog=rs8_cancel_catalog();
        if(!isset($catalog[$kind]))throw new RuntimeException('Unknown transaction type.');
        $snapshot=rs8_void_db_step_v709('original document lookup',$kind,$id,static function()use($catalog,$kind,$id){
            rs8_cancel_location($kind,$id);
            $row=one('SELECT * FROM '.$catalog[$kind]['table'].' WHERE id=?',[$id])??throw new RuntimeException('Original record unavailable.');
            return rs8_void_snapshot($kind,$row);
        });
    }catch(Throwable $e){
        if($e instanceof PDOException||!($e instanceof RuntimeException)){
            error_log('RS8 stock void v7.09 [preview] source='.$kind.' #'.$id.' '.substr(str_replace(["\r","\n"],' ',$e->getMessage()),0,1000));
            $message='Unexpected preview validation failure (v7.09). See the server error log.';
        }else $message=$e->getMessage();
        return '<div class="alert warning" role="alert"><strong>Stock preview unavailable</strong><p>'.h($message).'</p><p>Approval is blocked until a valid preview is loaded. Rejection remains available.</p></div>';
    }
    $lines=$snapshot['lines'];$conflicts=rs8_void_has_conflicts($lines);$recordOnly=rs8_void_can_offer_record_only($lines);
    $required=0;foreach($lines as $line)if(rs8_void_line_requires_count($line))$required++;
    $out='<section class="rs8-void-preview" data-void-preview aria-label="Stock reversal preview"><div class="rs8-void-preview-heading"><div><h4>Stock reversal preview</h4><p class="note">Exact original posting reversed per product and bin. Live balances are rechecked on approval.</p></div><span class="pill '.($required?'warning':'success').'">'.($required?$required.' line(s) require verification':'No mandatory recount').'</span></div>';
    $out.='<input type="hidden" name="void_preview_token" value="'.h($snapshot['token']).'">';
    if($required)$out.='<div class="alert warning"><strong>Physical verification required on flagged lines.</strong> Existing records do not fully resolve these stock corrections or the original verification is missing. Enter only actual counted quantities.</div>';
    elseif($conflicts)$out.='<div class="rs8-void-verified-note"><strong>Separate approved transaction voids detected.</strong> Existing verified receiving/releasing records may be used. No new physical count is required if the original posting is proven erroneous and has not already been corrected.</div>';
    else $out.='<p class="note">Review the original checked record and supporting documents. Only reverse an erroneous posting, duplicate entry or a physically undone movement; a document-reference error alone does not justify changing stock.</p>';
    $out.='<div class="rs8-void-options"><label class="field"><span>Resolution</span><select name="void_mode" data-void-mode><option value="reverse">Stock void / reverse original posting</option>'.($recordOnly?'<option value="record_only">Void record only — stock already corrected</option>':'').'</select></label>';
    if($lines)$out.='<label class="rs8-self-approval-check rs8-void-recount"><input type="checkbox" name="void_recount_all" value="yes" data-void-recount><span>Require physical count for all lines (if a discrepancy or uncertainty remains).</span></label>';
    $out.='</div>';
    if($recordOnly)$out.='<p class="note" data-void-record-only>Record-only leaves the current stock unchanged. Each affected line requires verified physical quantity and eligible correction movement IDs that exactly offset the original posting. Another document void cannot be used as evidence.</p>';
    if(!$lines)$out.='<p class="note">No net stock movements. A normal void changes the document status only.</p>';
    else $out.='<div class="rs8-void-table" role="table" aria-label="Affected product balances"><div class="rs8-void-table-head" role="row"><span role="columnheader">Product / bin</span><span role="columnheader">Current PCS</span><span role="columnheader">Change</span><span role="columnheader">Projected PCS</span><span role="columnheader">Reserved</span><span role="columnheader">Verification</span></div>';
    foreach($lines as $line){
        $key=rs8_void_line_key($line['product_id'],$line['bin_id']);$delta=$line['qty_change'];$projected=$line['stock']+$delta;$needs=rs8_void_line_requires_count($line);
        $blocked=$projected<0||$projected>2147483647||($delta<0&&$projected<$line['reserved']);
        $out.='<div class="rs8-void-row" data-void-line data-stock="'.(int)$line['stock'].'" data-delta="'.(int)$delta.'" data-reserved="'.(int)$line['reserved'].'" data-requires-count="'.($needs?'1':'0').'" data-verified-source="'.(!empty($line['verified_source'])?'1':'0').'">';
        $out.='<div class="rs8-void-data" role="row"><div role="cell" class="rs8-void-product"><strong>'.h($line['name']).'</strong><small>'.h($line['sku'].' · '.$line['bin_label']).'</small></div>';
        $out.='<div role="cell" class="rs8-void-number"><small>Current PCS</small><b>'.number_format($line['stock']).'</b></div><div role="cell" class="rs8-void-number"><small>Change</small><b data-void-delta>'.($delta>0?'+':'').number_format($delta).'</b></div><div role="cell" class="rs8-void-number rs8-void-projected"><small>Projected PCS</small><b data-void-target>'.number_format($projected).'</b></div><div role="cell" class="rs8-void-number"><small>Reserved</small><b>'.number_format($line['reserved']).'</b></div>';
        $out.='<div role="cell" class="rs8-void-status"><small>Verification</small><span class="pill '.($needs?'warning':'success').'" data-void-line-status>'.($needs?'Count required':(!empty($line['verified_source'])?'Existing verified record':'Ledger review')).'</span></div></div>';
        $out.='<p class="alert warning" data-void-stock-error'.(!$blocked?' hidden':'').'>Projected balance is invalid or below reserved stock. Reversal cannot proceed.</p>';
        $out.='<div class="rs8-void-line-controls"><label class="field" data-void-count-wrap><span>Verified physical quantity (PCS)</span><input name="void_count['.h($key).']" data-void-count type="number" inputmode="numeric" min="0" max="2147483647" step="1" placeholder="Actual count"><small data-void-count-message>Enter actual counted quantity only when required.</small></label>';
        if($recordOnly)$out.='<label class="field" data-void-record-only><span>Correction movement IDs (record-only)</span><input name="void_evidence['.h($key).']" data-void-evidence type="text" maxlength="400" placeholder="e.g. 1475, 1482"></label>';
        $out.='</div>';
        $auditCount=count($line['later_audits']??[]);
        $out.='<details class="rs8-void-history"><summary>'.count($line['later']).' later correction(s)'.($auditCount?' · '.$auditCount.' later zero-variance audit(s)':'').' · Movement history</summary>';
        if($auditCount){$out.='<ul class="rs8-void-evidence-list">';foreach(array_slice($line['later_audits'],0,20) as $a)$out.='<li>Audit '.h($a['audit_no']).' · '.h((string)($a['approved_at']??'approval date unavailable')).' · verified '.number_format((int)$a['counted_qty']).' PCS (zero variance; recount required)</li>';$out.='</ul>';}
        if($line['later']){
            $out.='<ul class="rs8-void-evidence-list">';
            foreach(array_slice($line['later'],0,20) as $m){
                $out.='<li>#'.(int)$m['id'].' · '.h((string)$m['reference_no']).' · '.h(str_replace('_',' ',(string)$m['movement_type'])).' · '.h((string)$m['source_type']).' #'.(int)$m['source_id'].' · '.((int)$m['qty_change']>0?'+':'').number_format((int)$m['qty_change']).' PCS · '.h((string)$m['created_at']).((int)($m['independent_void']??0)===1?' (separate approved void)':(rs8_void_evidence_eligible($m)?' (eligible evidence; verify linkage)':'')).'</li>';
            }
            $out.='</ul>'.(count($line['later'])>20?'<p class="note">First 20 shown. Review all movements in Movement History.</p>':'');
        }
        $out.='<a class="table-link" href="'.h(url('activity',['product_id'=>$line['product_id'],'bin_id'=>$line['bin_id'],'date_mode'=>'all'])).'" target="_blank" rel="noopener">Open item/bin movement history ↗</a></details></div>';
    }
    if($lines)$out.='</div>';
    if($recordOnly)$out.='<label class="rs8-self-approval-check" data-void-record-only><input type="checkbox" name="confirm_record_only" value="yes" data-void-record-confirm><span>I verified the selected corrections fully resolve this specific erroneous original document. No new movement is needed.</span></label>';
    $out.='<p class="rs8-void-form-message" data-void-form-message role="status" aria-live="polite">Review balances and confirm the supporting documents before approval.</p>';
    return $out.'</section>';
}
