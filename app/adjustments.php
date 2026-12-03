<?php
declare(strict_types=1);
/** RS8 v6.7: single-product Short / Over requests with independent approval. */
function rs8_adjustments_schema_ready(): bool {
    try {
        $tables=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments'");
        $movement=(string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='stock_movements' AND COLUMN_NAME='movement_type'");
        $files=(string)scalar("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attachments' AND COLUMN_NAME='record_type'");
        $cols=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND COLUMN_NAME IN ('location_id','bin_id','product_id','qty_change','status','active_key')");
        $unique=(int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND INDEX_NAME='ux_adjustment_active'");
        return $tables===1 && $cols===6 && $unique>=1 && str_contains($movement,"'adjust_short'") && str_contains($movement,"'adjust_over'") && str_contains($files,"'adjustment'");
    } catch(Throwable $e) { return false; }
}
function rs8_require_adjustments(): void {
    if (!rs8_adjustments_schema_ready()) throw new RuntimeException('Inventory Adjustment is not enabled yet. Ask Admin to run System Maintenance (v6.7) after backing up the database.');
}
/** v7.17: manually entered business dates are separate from real audit timestamps. */
function rs8_adjustment_dates_schema_ready(): bool {
    try {
        return (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND COLUMN_NAME IN ('document_date','creation_date') AND DATA_TYPE='date' AND IS_NULLABLE='YES'")===2;
    } catch(Throwable $e){return false;}
}
function rs8_adjustment_require_dates_schema(): void {
    if(!rs8_adjustment_dates_schema_ready())throw new RuntimeException('Ask Admin to install the v7.17 Inventory Adjustment Dates upgrade in System Maintenance before creating a new adjustment.');
}
/** v7.21: optional external Document #, separate from the immutable ADJ reference. */
function rs8_adjustment_document_schema_ready(): bool {
    try {
        return (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_adjustments' AND COLUMN_NAME='document_number' AND DATA_TYPE='varchar' AND CHARACTER_MAXIMUM_LENGTH=100 AND IS_NULLABLE='YES'")===1;
    } catch(Throwable $e){return false;}
}
function rs8_adjustment_document_number(mixed $raw): ?string {
    if($raw===null)return null;
    if(!is_string($raw))throw new InvalidArgumentException('Invalid Document #.');
    $number=trim($raw);
    if($number==='')return null;
    if(!preg_match('/\A[^\p{C}]{1,100}\z/u',$number))throw new InvalidArgumentException('Enter a Document # of up to 100 characters without control characters.');
    return $number;
}
function rs8_adjustment_business_date(mixed $raw,string $label): string {
    if(!is_string($raw)||!preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D',$raw,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))throw new InvalidArgumentException('Enter a valid '.$label.' (YYYY-MM-DD).');
    return $raw;
}
function rs8_adjustment_business_dates(array $post): array {
    return [
        'document_date'=>rs8_adjustment_business_date($post['document_date']??null,'Document Date'),
        'creation_date'=>rs8_adjustment_business_date($post['creation_date']??null,'Creation Date'),
    ];
}
function rs8_adjustment_date_label(?string $value): string {
    if($value===null||$value==='')return '—';
    try{$valid=rs8_adjustment_business_date($value,'date');}
    catch(InvalidArgumentException $e){return '—';}
    return DateTimeImmutable::createFromFormat('!Y-m-d',$valid)->format('M d, Y');
}
/** Server-authoritative direction: NEVER accept the adjustment type from the browser. */
function rs8_adjustment_kind_from_counts(int $current,int $actual): string {
    if ($current<0 || $actual<0 || $actual>999999999) throw new RuntimeException('Invalid non-negative whole-number count.');
    $delta=$actual-$current;
    if ($delta===0) throw new RuntimeException('Actual count matches system stock. No inventory adjustment is necessary.');
    return $delta>0?'over':'short';
}
/** Verify historical stored type on approval; a forged or conflicting type cannot post stock. */
function rs8_adjustment_variance(int $current,int $actual,string $kind): int {
    if (!in_array($kind,['short','over'],true)) throw new RuntimeException('Invalid inventory adjustment direction.');
    $expected=rs8_adjustment_kind_from_counts($current,$actual);
    if ($kind!==$expected) throw new RuntimeException('Saved adjustment direction conflicts with the physical count. No stock posted.');
    return $actual-$current;
}
function rs8_adjustment_audit_block(int $bin): void {
    // Bin-wide audit snapshot must not conflict with an individual adjustment.
    if (one("SELECT id FROM audits WHERE bin_id=? AND status IN ('counting','investigating','pending_approval','approved') LIMIT 1",[$bin])) {
        throw new RuntimeException('This bin has an active physical audit. Finish or cancel that count first; do not post a second correction for the same stock.');
    }
}
function rs8_adjustment_visible(int $id,bool $lock=false): array {
    $row=one('SELECT * FROM inventory_adjustments WHERE id=?'.($lock?' FOR UPDATE':''),[$id]);
    if (!$row) throw new RuntimeException('Adjustment record was not found.');
    assert_location_visible((int)$row['location_id']);
    return $row;
}
/** Parse an explicit multi-item submission; no silent omissions or duplicate SKUs. */
function rs8_adjustment_batch_items(array $post): array {
    $products=$post['product_id']??null;$counts=$post['actual_qty']??null;$snapshots=$post['snapshot_qty']??null;
    if(!is_array($products)||!is_array($counts)||!is_array($snapshots)||!array_is_list($products)||!array_is_list($counts)||!array_is_list($snapshots)||count($products)<1||count($products)>50||count($products)!==count($counts)||count($products)!==count($snapshots))throw new RuntimeException('Select 1–50 products and enter an actual count for every item.');
    $items=[];
    foreach($products as $i=>$raw){
        $product=valid_id($raw);if(isset($items[$product]))throw new RuntimeException('Duplicate item selected. Each product may appear only once per bin.');
        $actual=count_qty($counts[$i],true);
        $rawSnapshot=$snapshots[$i];
        if((!is_string($rawSnapshot)&&!is_int($rawSnapshot))||!preg_match('/^\d{1,10}$/D',(string)$rawSnapshot)||(int)$rawSnapshot>4294967295)throw new RuntimeException('A valid stock snapshot is required for each item. Reload the form.');
        $items[$product]=['actual'=>$actual,'snapshot'=>(int)$rawSnapshot];
    }
    ksort($items,SORT_NUMERIC);
    return $items;
}
function rs8_adjustment_batch_ids(mixed $raw): array {
    if(!is_array($raw)||!array_is_list($raw)||count($raw)<1||count($raw)>50)throw new RuntimeException('Select 1–50 adjustment records.');
    $ids=[];foreach($raw as $v){$id=valid_id($v);if(isset($ids[$id]))throw new RuntimeException('Duplicate adjustment record selected.');$ids[$id]=$id;}
    sort($ids,SORT_NUMERIC);return $ids;
}
/** Must run within the caller's transaction. Existing per-product ledger identity is retained. */
function rs8_adjustment_draft_locked(int $location,int $bin,int $product,int $actual,string $reason,?int $snapshot,array $dates,?string $documentNumber=null): int {
    $binRow=assert_bin($bin);assert_active_product($product);
    one('SELECT id FROM bins WHERE id=? FOR UPDATE',[$bin]);
    if ((int)$binRow['location_id']!==$location) throw new RuntimeException('Selected bin does not belong to the selected warehouse.');
    rs8_adjustment_audit_block($bin);
    $current=lock_stock($product,$bin);
    if($snapshot!==null&&$snapshot!==$current)throw new RuntimeException('System stock changed since the form was opened. Refresh and verify the actual count.');
    $kind=rs8_adjustment_kind_from_counts($current,$actual);
    $delta=rs8_adjustment_variance($current,$actual,$kind);
    if ($delta<0 && $binRow['type']==='available' && $actual<reservation($product,$bin)) {
        throw new RuntimeException('SHORT would reduce available stock below quantities reserved for approved releases.');
    }
    // Database UNIQUE(active_key) prevents concurrent duplicate draft / pending requests.
    $key=$product.':'.$bin;
    if (one("SELECT id FROM inventory_adjustments WHERE active_key=? LIMIT 1",[$key])) throw new RuntimeException('An open adjustment already exists for this product and bin. Complete or cancel it first.');
    q("INSERT INTO inventory_adjustments(location_id,bin_id,product_id,adjustment_type,system_qty,actual_qty,qty_change,reason,active_key,document_number,status,created_by,document_date,creation_date) VALUES (?,?,?,?,?,?,?,?,?,?,'draft',?,?,?)",
        [$location,$bin,$product,$kind,$current,$actual,$delta,$reason,$key,$documentNumber,u_id(),$dates['document_date'],$dates['creation_date']]);
    $id=(int)db()->lastInsertId();
    $ref=docno('ADJ',$id);
    q('UPDATE inventory_adjustments SET doc_no=? WHERE id=?',[$ref,$id]);
    rs8_v718_save_snapshot('adjustment',$id,$bin,$product);
    audit_event('adjustment_drafted','adjustment',$id,$ref.' / '.strtoupper($kind).' / '.($delta>0?'+':'').$delta.($documentNumber!==null?' / Document #: '.$documentNumber:'').' / Document date: '.$dates['document_date'].' / Creation date: '.$dates['creation_date'].' (NO stock posted)');
    return $id;
}
function rs8_adjustment_ajax_requested(): bool {
    return ($_POST['action']??null)==='adjustment_create'&&(
        ($_POST['_rs8_adjustment_ajax']??null)==='1' ||
        ($_SERVER['HTTP_X_RS8_ADJUSTMENT_REQUEST']??'')==='1'
    );
}
function rs8_adjustment_json_response(array $payload,int $status=200): never {
    http_response_code($status);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
    echo json_encode($payload,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE);exit;
}
function action_adjustment_create(): void {
    require_role('admin','warehouse_supervisor','admin_officer');
    rs8_require_adjustments();
    rs8_adjustment_require_dates_schema();
    if(!rs8_adjustment_document_schema_ready())throw new RuntimeException('Ask Admin to install the v7.21 Inventory Adjustment Document # upgrade in System Maintenance before creating a new adjustment.');
    $dates=rs8_adjustment_business_dates($_POST);
    $documentNumber=rs8_adjustment_document_number($_POST['document_number']??null);
    $location=scoped_location_from_post();$bin=valid_id($_POST['bin_id']??null);
    $reason=req('reason',500);
    if(strlen($reason)<10)throw new RuntimeException('Explain the physical discrepancy in at least 10 characters.');
    if(($_POST['confirm_count']??'')!=='yes')throw new RuntimeException('Confirm that the actual quantities were physically counted in the selected bin.');
    $operation=$_POST['adjustment_operation']??'draft';
    if(!in_array($operation,['draft','direct_post'],true))throw new RuntimeException('Select a valid adjustment action.');
    $direct=$operation==='direct_post';
    if($direct){
        require_role('admin');
        if(($_POST['confirm_direct_post']??'')!=='yes')throw new RuntimeException('Confirm direct posting of the verified adjustment counts.');
    }
    $proof=$_FILES['proof']??null;
    if(is_array($proof)&&($proof['error']??null)===UPLOAD_ERR_NO_FILE)$proof=null;
    if($proof!==null&&!is_array($proof))throw new RuntimeException('Select a valid supporting document.');
    if($direct&&$proof===null)throw new RuntimeException('Attach a supporting document before direct posting.');
    $batch=($_POST['adjustment_mode']??'')==='batch';
    $items=$batch?rs8_adjustment_batch_items($_POST):[valid_id($_POST['product_id']??null)=>['actual'=>count_qty($_POST['actual_qty']??null,true),'snapshot'=>null]];
    $savedPath=null;
    try{
        $ids=tx(function()use($items,$location,$bin,$reason,$dates,$documentNumber,$proof,$direct,&$savedPath){
            $ids=[];
            foreach($items as $product=>$item){
                $name=assert_active_product((int)$product)['name'];
                try{$ids[]=rs8_adjustment_draft_locked($location,$bin,(int)$product,$item['actual'],$reason,$item['snapshot'],$dates,$documentNumber);}
                catch(RuntimeException $e){if($e instanceof PDOException)throw $e;throw new RuntimeException($name.': '.$e->getMessage().' No drafts were saved.',0,$e);}
            }
            if($proof!==null)rs8_adjustment_store_evidence_locked($ids,$proof,$savedPath);
            if($direct){
                foreach($ids as $id){
                    $row=rs8_adjustment_visible($id,true);
                    try{rs8_adjustment_approve_locked($id,'Admin direct posting after verified physical count.',true);}
                    catch(RuntimeException $e){if($e instanceof PDOException)throw $e;throw new RuntimeException($row['doc_no'].': '.$e->getMessage().' Entire batch rolled back.',0,$e);}
                }
            }
            return $ids;
        });
    }catch(Throwable $e){
        if($savedPath!==null)@unlink($savedPath);
        throw $e;
    }
    if($direct){
        flash('success',count($ids).' adjustment(s) posted directly by Admin to Current Stocks and Movement History.');
        $redirect=count($ids)===1?url('adjustment',['id'=>$ids[0]]):url('adjustments');
        if(rs8_adjustment_ajax_requested())rs8_adjustment_json_response(['ok'=>true,'redirect'=>$redirect]);
        jump($redirect);
    }
    if(count($ids)===1){
        flash('success','Adjustment '.docno('ADJ',$ids[0]).' saved as Draft. '.($proof===null?'Upload supporting evidence before posting.':'Supporting document attached.').' Stock is unchanged.');
        $redirect=url('adjustment',['id'=>$ids[0]]);
        if(rs8_adjustment_ajax_requested())rs8_adjustment_json_response(['ok'=>true,'redirect'=>$redirect]);
        jump($redirect);
    }
    flash('success',count($ids).' adjustment drafts saved together. '.($proof===null?'Attach shared evidence before posting.':'Shared supporting document attached.').' Stock is unchanged.');
    $redirect=url('adjustments',['batch_ids'=>implode(',',$ids)]);
    if(rs8_adjustment_ajax_requested())rs8_adjustment_json_response(['ok'=>true,'redirect'=>$redirect]);
    jump($redirect);
}
/** Shared locked operation for single and batch requests. */
function rs8_adjustment_submit_locked(int $id): void {
    $a=rs8_adjustment_visible($id,true);
    rs8_block_pending_cancellation('adjustment',$id);
    if ($a['status']!=='draft') throw new RuntimeException('Only a Draft adjustment may be submitted.');
    if ((int)$a['created_by']!==u_id() && !is_role('admin','warehouse_supervisor','admin_officer')) throw new RuntimeException('Only the requester or a Warehouse Supervisor/Admin can submit this Draft.');
    rs8_v718_require_evidence('adjustment',$id,'Upload or restore a readable physical-count sheet or photo before requesting approval.');
    one('SELECT id FROM bins WHERE id=? FOR UPDATE',[(int)$a['bin_id']]);
    rs8_adjustment_audit_block((int)$a['bin_id']);
    rs8_v718_require_snapshot('adjustment',$a,(int)$a['bin_id'],(int)$a['product_id']);
    $now=lock_stock((int)$a['product_id'],(int)$a['bin_id']);
    if ($now!==(int)$a['system_qty']) throw new RuntimeException('Warehouse quantity changed after this Draft was created. Cancel and create a new adjustment with a fresh count.');
    q("UPDATE inventory_adjustments SET status='pending_approval',submitted_at=NOW() WHERE id=?",[$id]);
    audit_event('adjustment_submitted','adjustment',$id,'Evidence attached; pending independent approval. No stock change.');
}
function action_adjustment_submit(): void {
    require_role('admin','warehouse_supervisor','admin_officer');rs8_require_adjustments();
    $id=valid_id($_POST['id']??null);
    tx(static fn()=>rs8_adjustment_submit_locked($id));
    flash('success','Adjustment submitted for independent approval. Inventory stock remains unchanged.');
    jump(url('adjustment',['id'=>$id]));
}
/** Shared locked operation for single and batch requests. */
function rs8_adjustment_approve_locked(int $id,string $note,bool $direct=false): void {
    if($direct)require_role('admin');
    else require_role('admin','warehouse_supervisor');
    $a=rs8_adjustment_visible($id,true);
    rs8_block_pending_cancellation('adjustment',$id);
    if($direct){
        if($a['status']!=='draft')throw new RuntimeException('Direct posting is only available for Draft adjustments.');
        if($note==='')$note='Admin direct posting after verified physical count.';
    }else{
        if ($a['status']!=='pending_approval') throw new RuntimeException('This adjustment is not pending approval. It may already be posted, cancelled, or rejected.');
        if ((int)$a['created_by']===u_id()) throw new RuntimeException('Independent approval required: the requester cannot approve their own adjustment.');
    }
    if(one("SELECT id FROM stock_movements WHERE source_type='adjustment' AND source_id=? LIMIT 1",[$id]))throw new RuntimeException('A stock movement already exists for this adjustment. Do not post it again.');
    assert_active_product((int)$a['product_id']);
    $binRow=assert_bin((int)$a['bin_id']);
    if((int)$binRow['location_id']!==(int)$a['location_id'])throw new RuntimeException('The saved warehouse and bin do not match.');
    rs8_v718_require_evidence('adjustment',$id,'Readable supporting physical count evidence is required.');
    one('SELECT id FROM bins WHERE id=? FOR UPDATE',[(int)$a['bin_id']]);
    rs8_adjustment_audit_block((int)$a['bin_id']);
    rs8_v718_require_snapshot('adjustment',$a,(int)$a['bin_id'],(int)$a['product_id']);
    $actualCurrent=lock_stock((int)$a['product_id'],(int)$a['bin_id']);
    if ($actualCurrent!==(int)$a['system_qty']) throw new RuntimeException('Stock has changed since the physical count. Adjustment NOT posted. Reject this request and create a fresh verified count.');
    // Re-evaluate direction, bounds and reserved stock in the same DB transaction.
    $delta=rs8_adjustment_variance($actualCurrent,(int)$a['actual_qty'],(string)$a['adjustment_type']);
    if ($delta!==(int)$a['qty_change']) throw new RuntimeException('Saved variance does not match this request. No stock posted.');
    $movement=$delta<0?'adjust_short':'adjust_over';
    move_stock((int)$a['product_id'],(int)$a['bin_id'],$delta,$movement,'adjustment',$id,null,(string)$a['doc_no'],(string)$a['reason'].($direct?' | Admin direct post: ':' | approval: ').$note);
    q("UPDATE inventory_adjustments SET status='posted',active_key=NULL,reviewed_by=?,review_note=?,reviewed_at=NOW(),posted_at=NOW() WHERE id=?",[u_id(),$note,$id]);
    audit_event('adjustment_posted','adjustment',$id,$a['doc_no'].' / '.strtoupper($a['adjustment_type']).' / '.($delta>0?'+':'').$delta.($direct?'; Admin direct posting after evidence and stock validation':'; independently approved'));
}
function action_adjustment_approve(): void {
    require_role('admin','warehouse_supervisor');rs8_require_adjustments();
    $id=valid_id($_POST['id']??null);$note=opt('approval_note',500);
    tx(static fn()=>rs8_adjustment_approve_locked($id,$note));
    flash('success','Approved: adjustment posted to Current Stocks and the Movement History ledger exactly once.');
    jump(url('adjustment',['id'=>$id]));
}
function action_adjustment_reject(): void {
    require_role('admin','warehouse_supervisor');rs8_require_adjustments();
    $id=valid_id($_POST['id']??null);$note=req('review_note',500);
    if (strlen($note)<8) throw new RuntimeException('Please explain the rejection (at least 8 characters).');
    tx(function()use($id,$note){
        $a=rs8_adjustment_visible($id,true);
        if ($a['status']!=='pending_approval') throw new RuntimeException('Only Pending Approval adjustments can be rejected.');
        if ((int)$a['created_by']===u_id()) throw new RuntimeException('Requester must use Cancel; another Warehouse Supervisor/Admin must review a pending request.');
        q("UPDATE inventory_adjustments SET status='rejected',active_key=NULL,reviewed_by=?,review_note=?,reviewed_at=NOW() WHERE id=?",[u_id(),$note,$id]);
        audit_event('adjustment_rejected','adjustment',$id,$note.'; no stock change');
    });
    flash('success','Request rejected. No stock was changed.');
    jump(url('adjustment',['id'=>$id]));
}
function action_adjustment_cancel(): void {
    require_role('admin');throw new RuntimeException('Use the Adjustment record to request cancellation or stock void in Supervisor Approvals.');
}


/** Batch selections are explicit, scoped and limited to one warehouse/bin. */
function rs8_adjustment_batch_lock(array $ids,string $requiredStatus): array {
    $rows=[];$location=null;$bin=null;
    foreach($ids as $id){
        $row=rs8_adjustment_visible($id,true);
        rs8_block_pending_cancellation('adjustment',$id);
        if($row['status']!==$requiredStatus)throw new RuntimeException($row['doc_no'].': all selected records must be '.$requiredStatus.'. No batch changes applied.');
        if($location===null){$location=(int)$row['location_id'];$bin=(int)$row['bin_id'];}
        if((int)$row['location_id']!==$location||(int)$row['bin_id']!==$bin)throw new RuntimeException('Select records from the same warehouse and storage bin.');
        $rows[]=$row;
    }
    return $rows;
}
/** Caller owns the transaction and removes only the new file if it rolls back. */
function rs8_adjustment_store_evidence_locked(array $ids,array $file,?string &$savedPath): void {
    if(($file['error']??null)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name'])||!is_string($file['name']??null))throw new RuntimeException('Select a valid supporting document. Check the upload size limit.');
    $size=filesize($file['tmp_name']);
    if($size===false||$size<1||$size>cfg('max_upload_bytes',10485760))throw new RuntimeException('File size must be between 1 byte and 10 MB.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $allowed=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
    if(!isset($allowed[$mime]))throw new RuntimeException('Only PDF, JPG, PNG or WEBP files allowed.');
    $original=substr(preg_replace('/[\x00-\x1F\x7F]/','',basename($file['name'])),0,240)?:'uploaded-file.'.$allowed[$mime];
    $stored=bin2hex(random_bytes(24)).'.'.$allowed[$mime];
    $path=rs8_private_storage_dir('uploads').'/'.$stored;
    if(!move_uploaded_file($file['tmp_name'],$path))throw new RuntimeException('Failed saving shared evidence. Check private storage permissions.');
    $savedPath=$path;
    if(rs8_source_inspect('uploads',$stored,null,$size,$mime)['state']!=='ready')throw new RuntimeException('Uploaded evidence could not be verified.');
    foreach($ids as $id){
        q('INSERT INTO attachments(record_type,record_id,original_name,stored_name,mime_type,byte_size,uploaded_by) VALUES(?,?,?,?,?,?,?)',['adjustment',$id,$original,$stored,$mime,$size,u_id()]);
        audit_event('evidence_uploaded','adjustment',$id,'Shared physical count evidence: '.$original);
    }
}
function rs8_adjustment_batch_upload(array $ids): void {
    if(($_POST['confirm_batch_evidence']??'')!=='yes')throw new RuntimeException('Confirm the count sheet covers every selected item.');
    $file=$_FILES['proof']??null;
    if(!is_array($file))throw new RuntimeException('Select a valid supporting document.');
    $savedPath=null;
    try{
        tx(function()use($ids,$file,&$savedPath){
            rs8_adjustment_batch_lock($ids,'draft');
            rs8_adjustment_store_evidence_locked($ids,$file,$savedPath);
        });
    }catch(Throwable $e){if($savedPath!==null)@unlink($savedPath);throw $e;}
}
function action_adjustment_batch(): void {
    require_role('admin','warehouse_supervisor','admin_officer');rs8_require_adjustments();
    $ids=rs8_adjustment_batch_ids($_POST['batch_ids']??null);
    $operation=req('batch_operation',20);
    if($operation==='evidence'){
        rs8_adjustment_batch_upload($ids);
        $message='Shared count evidence attached to '.count($ids).' drafts.';
    }elseif(in_array($operation,['submit','approve','direct_post'],true)){
        if($operation==='direct_post')require_role('admin');
        if($operation==='approve'||$operation==='direct_post'){
            if($operation==='approve')require_role('admin','warehouse_supervisor');
            if(($_POST['confirm_batch_review']??'')!=='yes')throw new RuntimeException('Confirm that every selected count, reason and supporting document was reviewed.');
        }
        $note=$operation==='submit'?'':opt('approval_note',500);
        tx(function()use($ids,$operation,$note){
            $rows=rs8_adjustment_batch_lock($ids,$operation==='approve'?'pending_approval':'draft');
            if($operation==='approve')foreach($rows as $row)if((int)$row['created_by']===u_id())throw new RuntimeException('Independent approval required: '.$row['doc_no'].' was created by you. No stock posted.');
            // Verify actual evidence is readable before any selected record changes state.
            $checkedFiles=[];
            foreach($rows as $row){
                $hasEvidence=false;
                foreach(all("SELECT stored_name,byte_size,mime_type FROM attachments WHERE record_type='adjustment' AND record_id=? ORDER BY id DESC",[(int)$row['id']]) as $e){
                    $key=$e['stored_name'].'|'.$e['byte_size'].'|'.$e['mime_type'];
                    if(!array_key_exists($key,$checkedFiles))$checkedFiles[$key]=rs8_source_inspect('uploads',(string)$e['stored_name'],null,(int)$e['byte_size'],(string)$e['mime_type'])['state']==='ready';
                    if($checkedFiles[$key]){$hasEvidence=true;break;}
                }
                if(!$hasEvidence)throw new RuntimeException($row['doc_no'].': no readable physical-count evidence. Restore or attach the original file. No batch changes applied.');
            }
            foreach($rows as $row){
                try{
                    if($operation==='submit')rs8_adjustment_submit_locked((int)$row['id']);
                    else rs8_adjustment_approve_locked((int)$row['id'],$note,$operation==='direct_post');
                }catch(RuntimeException $e){if($e instanceof PDOException)throw $e;throw new RuntimeException($row['doc_no'].': '.$e->getMessage().' Entire batch rolled back.',0,$e);}
            }
        });
        $message=$operation==='submit'?count($ids).' adjustments submitted for independent approval. Stock is unchanged.':count($ids).($operation==='direct_post'?' adjustments posted directly by Admin to Current Stocks and Movement History.':' adjustments independently approved and posted exactly once.');
    }else throw new RuntimeException('Select a valid batch action.');
    flash('success',$message);
    jump(url('adjustments',['batch_ids'=>implode(',',$ids)]));
}
