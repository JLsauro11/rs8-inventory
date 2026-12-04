<?php
declare(strict_types=1);
/** v6.15: Unrecognized document products are staged, never posted to the stock ledger. */
function rs8_intake_schema_ready(): bool {
    try {
        return (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('product_intake_drafts','product_intake_lines')")===2
            && (int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product_intake_lines' AND COLUMN_NAME IN ('source_name','proposed_name','resolved_product_id','status')")===4
            && (int)scalar("SELECT COUNT(DISTINCT INDEX_NAME) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='product_intake_drafts' AND NON_UNIQUE=0 AND INDEX_NAME IN ('ux_intake_active_sha','ux_intake_active_ref')")===2;
    } catch(Throwable $e){return false;}
}
/** Active assigned warehouse Supervisors are optional. Admin is the fallback approver. */
function rs8_intake_supervised_location_ids(): array {
    static $ids=null;
    if($ids!==null)return $ids;
    $ids=array_map('intval',array_column(all(
        "SELECT DISTINCT ul.location_id FROM user_locations ul JOIN users u ON u.id=ul.user_id JOIN locations l ON l.id=ul.location_id WHERE u.role='warehouse_supervisor' AND u.is_active=1 AND l.is_active=1",
    ),'location_id'));
    return $ids;
}
function rs8_intake_has_supervisor(int $warehouse): bool {
    return $warehouse>0 && in_array($warehouse,rs8_intake_supervised_location_ids(),true);
}
/** Legacy Pending Supervisor drafts are shown in the Admin queue without editing GET requests. */
function rs8_intake_routed_status(string $state,int $warehouse): string {
    return $state==='pending_supervisor' && !rs8_intake_has_supervisor($warehouse) ? 'pending_admin' : $state;
}
/** Only an assigned Supervisor may finalize an Admin Officer's saved, unresolved request.
 * A previously endorsed Officer request may be completed by that same Supervisor,
 * but not taken over by a different Supervisor once the endorsement is recorded.
 */
function rs8_intake_supervisor_can_finalize(array $draft,array $line,string $requesterRole): bool {
    return is_role('warehouse_supervisor')
        && $requesterRole==='admin_officer'
        && (int)$draft['created_by']!==u_id()
        && rs8_intake_has_supervisor((int)$draft['location_id'])
        && ($line['status']==='pending_supervisor' || ($line['status']==='pending_admin' && ($line['supervisor_by']===null || (int)$line['supervisor_by']===u_id())));
}
function rs8_intake_reviewer_display_status(string $state,int $warehouse,string $requesterRole): string {
    $routed=rs8_intake_routed_status($state,$warehouse);
    return $routed==='pending_supervisor' && $requesterRole==='admin_officer'
        ? 'pending_supervisor_or_admin' : $routed;
}
function rs8_intake_require(): void {
    if(!rs8_intake_schema_ready())throw new RuntimeException('Admin must run the v6.15 Product Verification upgrade in System Maintenance first. No transaction was changed.');
}
function rs8_intake_draft(int $id,bool $lock=false): array {
    rs8_intake_require();
    $d=one('SELECT * FROM product_intake_drafts WHERE id=?'.($lock?' FOR UPDATE':''),[$id]);
    if(!$d)throw new RuntimeException('Product request draft was not found.');
    assert_location_visible((int)$d['location_id']);
    if(!is_role('admin','warehouse_supervisor') && (int)$d['created_by']!==u_id())throw new RuntimeException('Access denied: this product request belongs to a different operator.');
    return $d;
}
function rs8_intake_json_array(string $raw): array {
    if(strlen($raw)>180000)throw new RuntimeException('Document review is too large.');
    $rows=json_decode($raw,true);
    if(!is_array($rows)||!array_is_list($rows)||count($rows)<1||count($rows)>250)throw new RuntimeException('Review 1 to 250 document item lines before requesting products.');
    return $rows;
}
function rs8_intake_optional_quantity($v): ?int {
    if($v===null||$v==='')return null;
    return count_qty((string)$v);
}
function rs8_intake_submit(): void {
    require_role('admin','warehouse_supervisor','admin_officer');rs8_intake_require();
    $direction=req('receipt_direction',20);
    if(!in_array($direction,['receiving','outbound'],true))throw new RuntimeException('Invalid document direction.');
    $warehouse=scoped_location_from_post();
    $type=req('receipt_type',20);
    if(!in_array($type,['invoice','packing_slip'],true))throw new RuntimeException('Document type could not be detected. Re-scan the document.');
    // A pending product request still needs the same explicit TIME-date proof as a final receipt.
    // This does not create inventory and does not require a Supplier yet.
    $dateSource=rs8_receipt_date_origin($direction,$type);
    $ref=opt('receipt_ref',120);
    rs8_receipt_assert_reference_type($type,$ref);
    $rows=rs8_intake_json_array((string)($_POST['receipt_intake_payload']??''));
    $prepared=[];$unknown=0;
    foreach($rows as $i=>$row){
        if(!is_array($row))throw new RuntimeException('Document line '.($i+1).' is invalid.');
        $name=rs8_clean_item_description((string)($row['source_name']??''));
        $pid=($row['product_id']??'')!==''?valid_id($row['product_id']):null;
        if($pid!==null)assert_active_product($pid);
        $qty=rs8_intake_optional_quantity($row['source_qty']??null);
        $unit=in_array((string)($row['unit']??''),['box','pcs'],true)?(string)$row['unit']:null;
        $factor=rs8_intake_optional_quantity($row['pcs_per_box']??null);
        if($factor!==null && $factor>99999)throw new RuntimeException('Invalid PCS per Box on line '.($i+1).'.');
        if($pid===null)$unknown++;
        // Original document line is retained even if a product is later matched or newly created.
        $prepared[]=['name'=>$name,'pid'=>$pid,'qty'=>$qty,'unit'=>$unit,'factor'=>$factor];
    }
    rs8_receipt_verify_document_line_count(count($rows));
    if(($_POST['receipt_draft_confirmed']??'')!=='yes')throw new RuntimeException('Confirm the Pending New Product Request against the original document before saving its draft. This does not create an inventory transaction.');
    if(($_POST['receipt_pages_verified']??'')!=='yes')throw new RuntimeException('Confirm that every original document page is attached before requesting product verification.');
    if($unknown<1)throw new RuntimeException('All products are already recognized. Verify them and submit the normal transaction instead.');
    $formFields=$direction==='receiving' ? ['expected_date'=>10,'notes'=>2000] : ['expected_date'=>10,'customer'=>180,'request_ref'=>120,'notes'=>2000];
    $form=[];
    foreach($formFields as $key=>$length)$form[$key]=opt($key,$length);
    if($direction==='receiving'){
        if(($_POST['receiving_input_mode']??'')!=='upload')throw new RuntimeException('New-product requests require the Document Upload method.');
        $form['expected_ref']=$ref;
        $form['supplier']='';
    }
    $form['receipt_date_source']=$dateSource;
    $form['receipt_document_line_count']=(string)count($rows);
    $form['replacement_record_id']=rs8_replacement_requested($_POST['replacement_record_id']??null);
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$form['expected_date']);
    if(!$date || $date->format('Y-m-d')!==$form['expected_date'])throw new RuntimeException('Verify the original Invoice/Packing Slip Document Date before requesting product approval.');
    $ocr=substr((string)($_POST['receipt_ocr_snapshot']??''),0,60000);
    if(trim($ocr)==='')throw new RuntimeException('The original document OCR text is missing. Re-scan before saving a Product Request; an unchecked photo cannot become an approved draft.');
    $file=$_FILES['receipt_file']??null;
    if(!is_array($file)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($file['tmp_name']??'')))throw new RuntimeException('Attach the source Invoice or Packing Slip to save a pending product request.');
    $size=(int)$file['size'];
    if($size<1||$size>min(10485760,(int)cfg('max_upload_bytes',10485760)))throw new RuntimeException('Document exceeds the 10 MB upload limit.');
    $allowed=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if(!isset($allowed[$mime]))throw new RuntimeException('Attach a genuine PDF, JPG, PNG or WebP file.');
    rs8_receipt_validate_image_attachment((string)$file['tmp_name'],$mime);
    rs8_ai_assert_proof((string)$file['tmp_name'],$type);
    $dir=rs8_private_storage_dir('uploads');
    $stored='intake_'.bin2hex(random_bytes(24)).'.'.$allowed[$mime];$target=$dir.'/'.$stored;
    $sha=hash_file('sha256',$file['tmp_name']);
    $original=substr(preg_replace('/[\x00-\x1f\x7f]/','',basename((string)$file['name']))?:'Document',0,240);
    if(!move_uploaded_file($file['tmp_name'],$target))throw new RuntimeException('Could not securely save document.');
    if(!is_string($sha)||rs8_source_inspect('uploads',$stored,$sha,$size,$mime)['state']!=='ready'){@unlink($target);throw new RuntimeException('Source document could not be verified in private storage. No request was recorded.');}
    try {
        [$draftId,$approvalRoute]=tx(function()use($direction,$warehouse,$type,$ref,$form,$ocr,$prepared,$sha,$stored,$original,$mime,$size){
            // Prevent accidental duplicate pending scans in the same direction/warehouse.
            if(one("SELECT id FROM product_intake_drafts WHERE direction=? AND location_id=? AND document_sha=? AND status NOT IN ('completed','cancelled') LIMIT 1",[$direction,$warehouse,$sha]))throw new RuntimeException('This source file already has an active product request. Open the existing draft instead.');
            $refKey=$ref!==''?hash('sha256',rs8_name_match_key($ref)):null;
            rs8_v718_assert_reference($direction,$warehouse,$ref,$sha,0,0,(int)$form['replacement_record_id']);
            rs8_replacement_candidate($direction,$warehouse,$refKey,$sha,(int)$form['replacement_record_id']);

            $route=rs8_intake_has_supervisor($warehouse)?'pending_supervisor':'pending_admin';
            q("INSERT INTO product_intake_drafts(direction,location_id,created_by,status,form_json,ocr_text,document_type,document_ref,document_name,document_stored,document_mime,document_sha,active_sha,active_ref_key,document_size) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
                [$direction,$warehouse,u_id(),$route,json_encode($form,JSON_THROW_ON_ERROR),$ocr,$type,$ref,$original,$stored,$mime,$sha,$sha,$refKey,$size]);
            $id=(int)db()->lastInsertId();
            foreach($prepared as $i=>$line){
                $status=$line['pid']!==null?'matched':$route;
                q('INSERT INTO product_intake_lines(draft_id,line_no,source_name,proposed_name,source_qty,unit,pcs_per_box,matched_product_id,resolved_product_id,status) VALUES(?,?,?,?,?,?,?,?,?,?)',
                    [$id,$i+1,$line['name'],$line['name'],$line['qty'],$line['unit'],$line['factor'],$line['pid'],$line['pid'],$status]);
            }
            audit_event('product_intake_submitted','product_intake',$id,$direction.' scanned document; route '.$route.'; warehouse #'.$warehouse.'; NO stock movement');
            return [$id,$route];
        });
    } catch(Throwable $e) {@unlink($target);throw $e;}
    flash('success','Document saved. Unrecognized Product request sent to '.($approvalRoute==='pending_admin'?'Admin directly (no active assigned Supervisor).':'Supervisor / Admin review.').' No stock was posted.');
    jump(url('product_requests',['id'=>$draftId]));
}
function rs8_intake_update_status(int $draftId): void {
    $statuses=array_column(all('SELECT status FROM product_intake_lines WHERE draft_id=?',[$draftId]),'status');
    $state=in_array('rejected',$statuses,true)?'needs_revision':(in_array('pending_supervisor',$statuses,true)?'pending_supervisor':(in_array('pending_admin',$statuses,true)?'pending_admin':'ready'));
    q('UPDATE product_intake_drafts SET status=?,updated_at=NOW() WHERE id=? AND status NOT IN (\'completed\',\'cancelled\')',[$state,$draftId]);
    if($state==='ready')audit_event('product_intake_ready','product_intake',$draftId,'All scanned product lines resolved; ready for user to verify and resume, without stock changes');
}
function rs8_intake_supervisor_review(): void {
    require_role('admin','warehouse_supervisor');rs8_intake_require();
    $id=valid_id($_POST['line_id']??null);$decision=req('decision',24);$note=opt('review_note',500);
    if(!in_array($decision,['match','endorse','reject'],true))throw new RuntimeException('Invalid supervisor decision.');
    tx(function()use($id,$decision,$note){
        $line=one('SELECT * FROM product_intake_lines WHERE id=? FOR UPDATE',[$id])??throw new RuntimeException('Request item missing.');
        $d=rs8_intake_draft((int)$line['draft_id'],true);
        if(in_array($d['status'],['cancelled','completed'],true))throw new RuntimeException('This draft is closed.');
        if((int)$d['created_by']===u_id())throw new RuntimeException('Separation of duties: cannot supervise your own requested product.');
        $requester=one('SELECT role FROM users WHERE id=?',[(int)$d['created_by']]);
        if(($requester['role']??'')==='admin_officer')throw new RuntimeException('Admin Officer requests use the single Supervisor or Admin final verification action. Reload the request and choose Match, Approve or Reject.');
        if($line['status']!=='pending_supervisor')throw new RuntimeException('This item has already left the Supervisor queue.');
        if($decision!=='reject')rs8_v718_require_intake_source($d);
        if($decision==='match'){
            $pid=valid_id($_POST['resolved_product_id']??null);assert_active_product($pid);
            q("UPDATE product_intake_lines SET status='matched',resolved_product_id=?,supervisor_by=?,supervisor_note=? WHERE id=?",[$pid,u_id(),$note,$id]);
        } elseif($decision==='endorse'){
            q("UPDATE product_intake_lines SET status='pending_admin',supervisor_by=?,supervisor_note=? WHERE id=?",[u_id(),$note,$id]);
        } else {
            if(strlen($note)<8)throw new RuntimeException('Explain why the product needs revision (at least eight characters).');
            q("UPDATE product_intake_lines SET status='rejected',supervisor_by=?,supervisor_note=? WHERE id=?",[u_id(),$note,$id]);
        }
        rs8_intake_update_status((int)$d['id']);
        audit_event('product_intake_supervisor','product_intake',(int)$d['id'],'Line '.$id.' decision '.$decision.' (no stock movement). Note: '.$note);
    });
    flash('success','Supervisor review saved. Product Master and inventory remain unchanged.');
    jump(url('product_requests',['id'=>(int)($_POST['draft_id']??0)]));
}
/**
 * Final product verification: either Admin, or an assigned Supervisor for a request
 * submitted by an Admin Officer. The product mutex and FOR UPDATE lock guarantee
 * that only the first authorized decision changes the unresolved line.
 * A Supervisor gets no general Product Master permissions via this path.
 */
function rs8_intake_approver_review(): void {
    require_role('admin','warehouse_supervisor');rs8_intake_require();rs8_require_catalog_name_schema();
    $id=valid_id($_POST['line_id']??null);$decision=req('decision',24);$note=opt('review_note',500);
    if(!in_array($decision,['create','match','reject'],true))throw new RuntimeException('Invalid product-verification decision.');
    $isAdmin=is_role('admin');
    rs8_product_mutex(function()use($id,$decision,$note,$isAdmin){
        tx(function()use($id,$decision,$note,$isAdmin){
            $line=one('SELECT * FROM product_intake_lines WHERE id=? FOR UPDATE',[$id])??throw new RuntimeException('Product item missing.');
            $d=rs8_intake_draft((int)$line['draft_id'],true);
            if(!in_array($d['status'],['pending_supervisor','pending_admin','needs_revision'],true))throw new RuntimeException('This draft is no longer awaiting product approval. Reload before taking action.');
            if(!in_array($line['status'],['pending_supervisor','pending_admin'],true))throw new RuntimeException('Another reviewer has already resolved this product. Reload to see their decision; duplicate approval was blocked.');
            $requester=one('SELECT role FROM users WHERE id=?',[(int)$d['created_by']]);
            $requesterRole=(string)($requester['role']??'');
            $supervisorFinal=rs8_intake_supervisor_can_finalize($d,$line,$requesterRole);
            if(!$isAdmin && !$supervisorFinal)throw new RuntimeException('Only an assigned Supervisor may finalize an Admin Officer request in their own warehouse. Other requests require the existing authorized review route.');
            if($decision!=='reject')rs8_v718_require_intake_source($d);
            $hasSupervisor=rs8_intake_has_supervisor((int)$d['location_id']);
            $sameAsRequester=(int)$d['created_by']===u_id();
            $sameAsSupervisor=$line['supervisor_by']!==null && (int)$line['supervisor_by']===u_id();
            $exceptions=[];
            if($isAdmin && $sameAsRequester)$exceptions[]='Admin approved own request';
            if($isAdmin && $sameAsSupervisor)$exceptions[]='Admin also performed earlier Supervisor review';
            // An Admin reviewing someone else's Admin Officer request is an ordinary
            // alternative reviewer, not an override of a mandatory Supervisor stage.
            if($isAdmin && $line['status']==='pending_supervisor' && $hasSupervisor && $requesterRole!=='admin_officer')$exceptions[]='Admin substituted for assigned Supervisor';
            if($exceptions){
                if(($_POST['admin_review_exception']??'')!=='yes')throw new RuntimeException('Confirm the audited Admin approval exception before continuing.');
                if(strlen(trim($note))<20)throw new RuntimeException('Explain the Admin approval exception and document checks in at least 20 characters.');
            }
            // Require primary-document verification for either eligible approver.
            if($requesterRole==='admin_officer'){
                if(($_POST['review_source_verified']??'')!=='yes')throw new RuntimeException('Confirm the source document, product description and quantity before approving the Admin Officer request.');
                if(strlen(trim($note))<12)throw new RuntimeException('Enter a verification note (at least 12 characters) for this Admin Officer request.');
            }
            $roleLabel=$isAdmin?'admin':'warehouse_supervisor';
            $route=$supervisorFinal && !$isAdmin ? 'supervisor_final_admin_officer'
                : ($requesterRole==='admin_officer' ? 'admin_alternative_admin_officer'
                : ($line['status']==='pending_admin' ? ($line['supervisor_by']===null?'admin_direct_no_supervisor':'admin_after_supervisor')
                : (!$hasSupervisor?'admin_direct_legacy':'admin_substitute_supervisor')));
            if($decision==='match'){
                $pid=valid_id($_POST['resolved_product_id']??null);assert_active_product($pid);
                if($supervisorFinal && !$isAdmin){
                    q("UPDATE product_intake_lines SET status='matched',resolved_product_id=?,supervisor_by=?,supervisor_note=? WHERE id=?",[$pid,u_id(),$note,$id]);
                }else{
                    q("UPDATE product_intake_lines SET status='matched',resolved_product_id=?,admin_by=?,admin_note=? WHERE id=?",[$pid,u_id(),$note,$id]);
                }
            }elseif($decision==='reject'){
                if(strlen(trim($note))<8)throw new RuntimeException('Explain why the item needs correction (at least eight characters).');
                if($supervisorFinal && !$isAdmin){
                    q("UPDATE product_intake_lines SET status='rejected',supervisor_by=?,supervisor_note=? WHERE id=?",[u_id(),$note,$id]);
                }else{
                    q("UPDATE product_intake_lines SET status='rejected',admin_by=?,admin_note=? WHERE id=?",[u_id(),$note,$id]);
                }
            }else{
                if(!rs8_product_category_schema_ready())throw new RuntimeException('Run the v6.79 Product Category upgrade before registering a product.');
                $category=rs8_valid_product_category($_POST['category']??null);
                $name=rs8_clean_item_description(req('approved_name',240));
                rs8_check_catalog_name($name);
                $pcsRaw=(string)($_POST['pcs_per_box']??'');
                $pcs=$pcsRaw===''?null:rs8_packaging_qty($pcsRaw,false);
                if($line['unit']==='box'&&$pcs===null)throw new RuntimeException('PCS per Box is required for this BOX document line.');
                if($line['unit']==='box'&&$line['pcs_per_box']!==null && $pcs!==(int)$line['pcs_per_box'])throw new RuntimeException('PCS/Box conflicts with the document. Revise the original request before approval.');
                $reorder=count_qty((string)($_POST['reorder_level']??'0'),true);
                $sku=opt('sku',80);
                if($sku==='')$sku=rs8_new_sku();
                elseif(!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,79}$/D',$sku))throw new RuntimeException('SKU can contain only letters, numbers, dots, underscores, and hyphens.');
                if(one('SELECT id FROM products WHERE sku=?',[$sku]))throw new RuntimeException('SKU already exists. Choose a unique SKU.');
                // Verified product only, zero opening stock; physical inventory must
                // still go through the original authorized Receiving/Releasing flow.
                q('INSERT INTO products(sku,name,name_identity,unit,pcs_per_box,reorder_level,category) VALUES(?,?,?,?,?,?,?)',[$sku,$name,rs8_name_identity($name),'pcs',$pcs,$reorder,$category]);
                $pid=(int)db()->lastInsertId();
                if($supervisorFinal && !$isAdmin){
                    q("UPDATE product_intake_lines SET status='approved',resolved_product_id=?,supervisor_by=?,supervisor_note=? WHERE id=?",[$pid,u_id(),$note,$id]);
                }else{
                    q("UPDATE product_intake_lines SET status='approved',resolved_product_id=?,admin_by=?,admin_note=? WHERE id=?",[$pid,u_id(),$note,$id]);
                }
                audit_event('product_created_from_request','product',$pid,'Request #'.(int)$d['id'].'; approved by '.$roleLabel.' #'.u_id().'; '.$name.'; category '.ucfirst($category).'; zero opening stock; NO stock movement');
            }
            rs8_intake_update_status((int)$d['id']);
            if($exceptions)audit_event('product_intake_admin_exception','product_intake',(int)$d['id'],
                'Line '.$id.'; warehouse #'.(int)$d['location_id'].'; requested by #'.(int)$d['created_by'].'; reviewed by #'.u_id().'; '.implode('; ',$exceptions).'; decision '.$decision.'; rationale: '.$note.'; NO stock movement');
            audit_event('product_intake_final_approval','product_intake',(int)$d['id'],
                'Line '.$id.'; warehouse #'.(int)$d['location_id'].'; requester #'.(int)$d['created_by'].' ('.$requesterRole.'); actor #'.u_id().' ('.$roleLabel.'); decision '.$decision.'; route '.$route.'; NO stock movement. Note: '.$note);
        });
    });
    flash('success','Product verification saved by '.($isAdmin?'Admin':'Supervisor').'. Matched/registered items are ready for normal transaction verification; no physical stock has moved.');
    jump(url('product_requests',['id'=>(int)($_POST['draft_id']??0)]));
}
/** Backward compatibility for any v6.45 form still open during deployment. */
function rs8_intake_admin_review(): void { rs8_intake_approver_review(); }
function rs8_intake_revise(): void {
    require_role('admin','warehouse_supervisor','admin_officer');rs8_intake_require();
    $id=valid_id($_POST['line_id']??null);$newName=rs8_clean_item_description(req('proposed_name',240));
    $qty=rs8_intake_optional_quantity($_POST['source_qty']??null);
    $unit=opt('unit',8);if($unit!==''&&!in_array($unit,['box','pcs'],true))throw new RuntimeException('Select BOX, PCS or leave unverified.');
    $factor=rs8_intake_optional_quantity($_POST['pcs_per_box']??null);
    if($factor!==null&&$factor>99999)throw new RuntimeException('PCS per box must be 1 to 99999.');
    tx(function()use($id,$newName,$qty,$unit,$factor){
        $line=one('SELECT * FROM product_intake_lines WHERE id=? FOR UPDATE',[$id])??throw new RuntimeException('Item missing.');
        $d=rs8_intake_draft((int)$line['draft_id'],true);
        if(in_array($d['status'],['cancelled','completed'],true))throw new RuntimeException('This draft is closed.');
        if((int)$d['created_by']!==u_id())throw new RuntimeException('Only the original requester can revise the submitted line.');
        if($line['status']!=='rejected')throw new RuntimeException('Only rejected requests can be revised.');
        $route=rs8_intake_has_supervisor((int)$d['location_id'])?'pending_supervisor':'pending_admin';
        q("UPDATE product_intake_lines SET proposed_name=?,source_qty=?,unit=?,pcs_per_box=?,status=?,supervisor_by=NULL,supervisor_note=NULL,admin_by=NULL,admin_note=NULL WHERE id=?",[$newName,$qty,$unit?:null,$factor,$route,$id]);
        rs8_intake_update_status((int)$d['id']);
        audit_event('product_intake_revised','product_intake',(int)$d['id'],'Submitted corrected product name / qty / BOX factor for original scanned line #'.$id.'; route '.$route.'; previous scan retained');
    });
    flash('success','Revised item resubmitted for Supervisor/Admin review according to warehouse assignments. Original scan retained.');
    jump(url('product_requests',['id'=>(int)($_POST['draft_id']??0)]));
}
function rs8_intake_ready(int $id,string $direction): array {
    $d=rs8_intake_draft($id);
    if($d['status']!=='ready'||$d['direction']!==$direction)throw new RuntimeException('This draft is not yet approved for the selected transaction.');
    if((int)$d['created_by']!==u_id()&&!is_role('admin'))throw new RuntimeException('Only the requester or Admin can resume this draft.');
    $lines=all('SELECT l.*,p.name AS product_name,p.pcs_per_box AS saved_factor FROM product_intake_lines l JOIN products p ON p.id=l.resolved_product_id AND p.is_active=1 AND p.deleted_at IS NULL WHERE l.draft_id=? ORDER BY l.line_no',[$id]);
    $total=(int)scalar('SELECT COUNT(*) FROM product_intake_lines WHERE draft_id=?',[$id]);
    if(count($lines)!==$total)throw new RuntimeException('A resolved product is now inactive or deleted. Ask Admin to review it before resuming.');
    return ['draft'=>$d,'form'=>json_decode($d['form_json'],true)??[],'lines'=>$lines];
}
function rs8_intake_validate_resume(int $id,string $direction,int $location,array $products): array {
    $ready=rs8_intake_ready($id,$direction);
    if((int)$ready['draft']['location_id']!==$location)throw new RuntimeException('Cannot change the approved draft warehouse. Create a new request if this warehouse is incorrect.');
    if(count($products)!==count($ready['lines']))throw new RuntimeException('The item count changed after product verification. Reopen the saved draft.');
    foreach($ready['lines'] as $i=>$line)if((int)$line['resolved_product_id']!==valid_id($products[$i]))throw new RuntimeException('Product line '.($i+1).' does not match the Supervisor/Admin approved mapping.');
    return $ready;
}
/** Mark completion in the SAME TX as the real Receiving or Releasing create. */
function rs8_intake_complete(int $id,string $direction,int $recordId): void {
    if(!$id)return;
    $d=rs8_intake_draft($id,true);
    if($d['status']!=='ready'||$d['direction']!==$direction)throw new RuntimeException('Draft has already been used or is not approved.');
    if((int)$d['created_by']!==u_id()&&!is_role('admin'))throw new RuntimeException('Only the requester/Admin can finalize this draft.');
    q("UPDATE product_intake_drafts SET status='completed',active_sha=NULL,active_ref_key=NULL,completed_record_id=?,updated_at=NOW() WHERE id=?",[$recordId,$id]);
    audit_event('product_intake_completed','product_intake',$id,'Converted to '.$direction.' #'.$recordId.' using normal transaction checks; stock posting remains separate');
}

function rs8_intake_cancel_draft(): void {
    require_role('admin','warehouse_supervisor','admin_officer');rs8_intake_require();
    $id=valid_id($_POST['id']??null);$reason=req('cancel_reason',500);
    if(strlen(trim($reason))<8)throw new RuntimeException('Explain cancellation in at least eight characters.');
    tx(function()use($id,$reason){
        $d=rs8_intake_draft($id,true);
        if((int)$d['created_by']!==u_id()&&!can_supervise())throw new RuntimeException('Only the requester or an authorized Supervisor/Admin may cancel this draft.');
        if(!in_array($d['status'],['pending_supervisor','pending_admin','needs_revision','ready'],true))throw new RuntimeException('A completed or already cancelled draft cannot be cancelled. Void the resulting transaction instead.');
        q("UPDATE product_intake_drafts SET status='cancelled',active_sha=NULL,active_ref_key=NULL,updated_at=NOW() WHERE id=?",[$id]);
        audit_event('product_intake_cancelled','product_intake',$id,'Unposted draft cancelled; original scan and independently approved product master entries retained; no stock change. '.$reason);
    });
    flash('success','Unposted product verification draft cancelled. Stock and approved catalog items were not changed.');
    jump(url('product_requests',['id'=>$id]));
}
