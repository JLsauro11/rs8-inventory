<?php
declare(strict_types=1);
/** Receipt capture is an assisted-data-entry workflow, NEVER an automatic inventory movement. */
/** v6.61: One printed invoice row can yield 1-3 stock-condition allocations.
 * Enforce source-row grouping and exact PCS conservation BEFORE stock records
 * are created. The document count always means printed invoice rows. */
function rs8_receipt_review_source_count(array $review): int {
    if(!$review)return 0;
    if(!array_key_exists('source_line',$review[0]))return count($review);
    $keys=[];
    foreach($review as $r){if(!is_array($r)||!is_int($r['source_line']??null))throw new RuntimeException('Invalid OCR source row allocation.');$keys[$r['source_line']]=true;}
    return count($keys);
}
/** During resume, compare approved Product Request lines with the ORIGINAL
 * invoice rows, not the expanded stock condition lines. */
function rs8_receipt_source_product_ids(array $products,string $json): array {
    $rows=json_decode($json,true);
    if(!is_array($rows)||!array_is_list($rows)||count($rows)!==count($products))return $products;
    if(!$rows||!array_key_exists('source_line',$rows[0]))return $products;
    $group=[];
    foreach($rows as $i=>$r){
        if(!is_array($r)||!is_int($r['source_line']??null)||$r['source_line']<1||$r['source_line']>250)
            throw new RuntimeException('Invalid original invoice row in the saved Product Request.');
        $source=$r['source_line'];$product=valid_id($products[$i]);
        if(isset($group[$source])&&$group[$source]!==$product)throw new RuntimeException('Original invoice item cannot change products across Good / For Packaging / Damage allocations.');
        $group[$source]=$product;
    }
    ksort($group,SORT_NUMERIC);
    if(array_keys($group)!==range(1,count($group)))throw new RuntimeException('Missing original invoice row. Review the document.');
    return array_values($group);
}
function rs8_receipt_validate_lines(array $products,array $qtys,string $json,string $documentType): array {
    if(strlen($json)>150000)throw new RuntimeException('Receipt review data is too large.');
    $rows=json_decode($json,true);
    if (!is_array($rows) || !array_is_list($rows) || count($rows)!==count($products) || count($rows)<1 || count($rows)>750)
        throw new RuntimeException('Please reverify every receipt line before submitting.');
    $split=false;
    foreach($rows as $r){
        if(!is_array($r))throw new RuntimeException('Invalid receipt review line.');
        if(array_key_exists('source_line',$r))$split=true;
    }
    if($split){
        foreach($rows as $r)if(!array_key_exists('source_line',$r))throw new RuntimeException('Receipt has mixed legacy and split quality lines. Re-apply the original document.');
        $conditions=posted_lines('condition',750);
        if(count($conditions)!==count($rows))throw new RuntimeException('Condition allocations do not match the verified invoice.');
    }else{$conditions=[];}
    $ids=[];
    foreach ($rows as $r) $ids[valid_id($r['product_id']??null)]=true;
    $queryIds=array_map('intval',array_keys($ids));
    $lookupRows=all('SELECT id,pcs_per_box FROM products WHERE deleted_at IS NULL AND id IN ('.implode(',',array_fill(0,count($queryIds),'?')).')',$queryIds);
    $savedFactors=[];
    foreach($lookupRows as $entry)$savedFactors[(int)$entry['id']]=$entry['pcs_per_box'];
    $prepared=[];$sourceGroups=[];
    foreach($rows as $i=>$r){
        $product=valid_id($r['product_id']??null);
        if($product!==valid_id($products[$i]))throw new RuntimeException('Receipt line '.($i+1).' does not match selected product.');
        $unit=(string)($r['unit']??'');
        if(!in_array($unit,['box','pcs'],true))throw new RuntimeException('Select BOX or PCS for each invoice line.');
        $raw=count_qty((string)($r['source_qty']??''));
        $factor=$unit==='pcs'?1:rs8_packaging_qty($r['pcs_per_box']??null,false);
        if($documentType==='packing_slip' && $unit==='box' && (int)($r['extracted_factor']??0)!==$factor)
            throw new RuntimeException('Packing Slip box count differs from confirmed PCS per Box. Review line '.($i+1).'.');
        $original=$raw*$factor;
        if($original>999999999)throw new RuntimeException('Converted PCS exceeds the allowed amount.');
        $posted=count_qty($qtys[$i]);
        if(!array_key_exists($product,$savedFactors))throw new RuntimeException('Receipt product not found.');
        $saved=$savedFactors[$product];
        if($unit==='box' && $saved!==null && (int)$saved!==$factor)
            throw new RuntimeException('Box count does not match the saved packaging mapping for line '.($i+1).'. Edit the mapping with Admin approval first.');
        if($split){
            $source=$r['source_line'];
            if(!is_int($source)||$source<1||$source>250)throw new RuntimeException('Invalid source invoice line number.');
            $condition=(string)($conditions[$i]??'');
            if(!in_array($condition,['good','for_packaging','damaged'],true)||($r['condition']??null)!==$condition)
                throw new RuntimeException('Quality condition differs from the verified invoice allocation. Re-apply the review.');
            if((int)($r['source_total_pcs']??0)!==$original || (int)($r['allocated_pcs']??0)!==$posted || (int)($r['total_pcs']??0)!==$posted)
                throw new RuntimeException('Quality allocation does not match original invoice PCS on line '.($i+1).'.');
            if($posted>$original)throw new RuntimeException('Quality allocation is larger than the source invoice line.');
            if(!isset($sourceGroups[$source])){
                $sourceGroups[$source]=['identity'=>[$product,$raw,$unit,$factor,$original],'sum'=>0,'conditions'=>[]];
            }
            $group=&$sourceGroups[$source];
            if($group['identity']!==[$product,$raw,$unit,$factor,$original])
                throw new RuntimeException('The same printed invoice row has conflicting products, quantities or packaging.');
            if(isset($group['conditions'][$condition]))throw new RuntimeException('The same printed invoice row has duplicate '.$condition.' allocations.');
            $group['conditions'][$condition]=true;$group['sum']+=$posted;
            if($group['sum']>$original)throw new RuntimeException('Good + For Packaging + Damage exceeds the original invoice PCS.');
            unset($group);
            $prepared[]=['product_id'=>$product,'source_line'=>$source,'source_qty'=>$raw,'unit'=>$unit,'pcs_per_box'=>$factor,
                'source_total_pcs'=>$original,'total_pcs'=>$posted,'condition'=>$condition];
        }else{
            if($original!==$posted)throw new RuntimeException('Converted PCS does not match item quantity on line '.($i+1).'.');
            $prepared[]=['product_id'=>$product,'source_qty'=>$raw,'unit'=>$unit,'pcs_per_box'=>$factor,'total_pcs'=>$original];
        }
    }
    if($split){
        ksort($sourceGroups,SORT_NUMERIC);
        if(count($sourceGroups)>250||array_keys($sourceGroups)!==range(1,count($sourceGroups)))
            throw new RuntimeException('Original invoice row numbering has missing or duplicate lines.');
        foreach($sourceGroups as $source=>$group){
            if($group['sum']!==$group['identity'][4])
                throw new RuntimeException('Invoice item '.$source.' has missing PCS: Good + For Packaging + Damage must equal its original total.');
        }
    }
    return $prepared;
}
/** Track human confirmation of the printed TIME date without letting it
 * bypass OCR, template recognition, reference validation or item checks.
 * The browser alone cannot certify a physical reading; the responsible user
 * must review the original and explicitly attest to the correct TIME field.
 */
function rs8_receipt_date_origin(string $direction,string $type): string {
    if(!in_array($direction,['receiving','outbound'],true) || !in_array($type,['invoice','packing_slip'],true))
        throw new RuntimeException('The scanned source document type or direction is invalid.');
    $origin=(string)($_POST['receipt_date_source']??'ocr');
    if($origin==='')$origin='ocr';
    if(!in_array($origin,['ocr','manual_time','manual_document'],true))throw new RuntimeException('Invalid receipt document date source. Scan again.');
    $raw=(string)($_POST['expected_date']??'');
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$raw);
    if(!$dt||$dt->format('Y-m-d')!==$raw)
        throw new RuntimeException('Verify the original scanned Invoice or Packing Slip Document Date (YYYY-MM-DD) before submitting.');
    if($origin==='manual_time'||$origin==='manual_document') {
        $attested=(($_POST['receipt_manual_date_confirmed']??'')==='yes'||($_POST['receipt_manual_time_confirmed']??'')==='yes');
        if(!$attested || ($origin==='manual_time'&&$type!=='invoice'))
            throw new RuntimeException('Manually entered document date requires explicit verification against the original document.');
    }
    return $origin;
}
/** Store the verified issue date with the source-document item evidence.
 * receipt_documents.review_json already owns the immutable reviewed source
 * snapshot; no schema changes or stock-ledger edits are required.
 */
function rs8_receipt_review_with_date(array $review,?string $date,string $source): array {
    if(!$review || $date===null || $date==='')return $review; // older outbound approvals had no saved date
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if(!$dt || $dt->format('Y-m-d')!==$date)throw new RuntimeException('Invalid original document date in reviewed source record.');
    if(!in_array($source,['ocr','manual_time','manual_document'],true))throw new RuntimeException('Invalid document date provenance.');
    $review[0]['verified_document_date']=$date;
    $review[0]['verified_document_date_source']=$source;
    return $review;
}
/** Read only date metadata for the Releasing detail screen, without adding
 * a second OCR product-review panel or touching historical stock records. */
function rs8_receipt_recorded_date(int $recordId): string {
    if($recordId<1 || !rs8_packaging_schema_ready())return '';
    $document=one("SELECT review_json FROM receipt_documents WHERE direction='outbound' AND record_id=? ORDER BY id DESC LIMIT 1",[$recordId]);
    $review=$document?json_decode((string)$document['review_json'],true):null;
    if(!is_array($review) || !isset($review[0]) || !is_array($review[0]))return '';
    $date=(string)($review[0]['verified_document_date']??'');
    if($date==='')return '';
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    return $dt && $dt->format('Y-m-d')===$date ? $date : '';
}
/** A ready Product Request belongs to one immutable scanned document.
 * Final stock quantities may be re-verified against the original; changing the
 * document number or original issue date silently would break its audit trail.
 */
function rs8_receipt_assert_saved_draft_identity(array $draft,array $savedForm,string $submittedRef,?string $submittedDate): void {
    $savedRef=strtoupper(trim((string)($draft['document_ref']??'')));
    $postedRef=strtoupper(trim($submittedRef));
    if($savedRef==='' || !hash_equals($savedRef,$postedRef))
        throw new RuntimeException('Approved product request reference differs from the saved original document. Contact Admin to investigate the saved draft; do not change the reference on Resume.');
    $savedDate=(string)($savedForm['expected_date']??'');
    if($savedDate!=='' || ($draft['direction']??'')==='receiving'){
        if($savedDate==='' || !hash_equals($savedDate,(string)$submittedDate))
            throw new RuntimeException('Approved product request date differs from the saved original TIME/document date. Contact Admin to investigate the saved draft; do not change the date on Resume.');
    }
    // Legacy outbound drafts approved before v6.90 have no date saved. Do not
    // invent a date or prevent those older requests from being completed.
}
/** Prevent obvious document-type / official-reference conflicts on the server.
 * Actual scan recognition is browser-side and must still be reviewed against the original.
 */
function rs8_receipt_assert_reference_type(string $type,string $reference): void {
    if(!in_array($type,['invoice','packing_slip'],true))throw new RuntimeException('Document type was not detected. Re-scan a readable Invoice or Packing Slip, or use Single Manual Input.');
    $ref=strtoupper(trim($reference));
    // Two exact Sales Invoice families are supported by the source matcher.
    // No arbitrary INV family, incomplete/alphabetic suffix, or digit guessing.
    // Printed Delivery Form remains RDSPD-only in the template scanner/UI.
    if($type==='invoice' && !preg_match('/^INV-(?:RDSPD|RS8)-[0-9]{4,12}$/D',$ref))
        throw new RuntimeException('Invoice reference must use the printed INV-RDSPD- or INV-RS8- prefix followed by its exact 4 to 12 digits. Verify the original and re-scan if unclear.');
    if($type==='packing_slip' && !preg_match('/^IF[0-9]{4,9}$/D',$ref))throw new RuntimeException('Packing Slip reference must start with IF followed by its exact printed numeric suffix (4 to 9 digits). Verify the original.');
    if(preg_match('/^IF[0-9]{4,9}$/D',$ref) && $type!=='packing_slip')throw new RuntimeException('A Packing Slip IF reference cannot be saved as an Invoice. Re-scan the original document.');
    if(preg_match('/^INV[-_]/D',$ref) && $type!=='invoice')throw new RuntimeException('An Invoice reference cannot be saved as a Packing Slip. Re-scan the original document.');
}
function rs8_receipt_prepare(string $direction,int $location,array $products,array $qtys): ?array {
    $draftId=(int)($_POST['receipt_draft_id']??0);
    if($draftId>0){
        rs8_require_packaging();
        $ready=rs8_intake_validate_resume($draftId,$direction,$location,rs8_receipt_source_product_ids($products,(string)($_POST['receipt_line_audit']??'')));
        $d=$ready['draft'];
        if($direction==='outbound' && trim((string)($d['ocr_text']??''))==='')
            throw new RuntimeException('Saved releasing draft has no reviewed OCR evidence. Ask Admin to investigate the original request.');
        // A resumed, approved request retains the verified date-source provenance
        // from the saved draft; do not require photographing or attesting again.
        $savedForm=json_decode((string)($d['form_json']??'{}'),true);
        $dateSource=is_array($savedForm)?(string)($savedForm['receipt_date_source']??'ocr'):'ocr';
        if(!in_array($dateSource,['ocr','manual_time','manual_document'],true))throw new RuntimeException('Saved document date source is invalid. Contact Admin.');
        if(($_POST['receipt_verified']??'')!=='yes')throw new RuntimeException('Verify all saved document lines before submitting.');
        if(($_POST['receipt_pages_verified']??'')!=='yes')throw new RuntimeException('Confirm that ALL original document pages have been attached.');
        $type=(string)($_POST['receipt_type']??'');
        if($type!==$d['document_type'])throw new RuntimeException('Saved document type cannot be switched during resume.');
        $ref=opt('receipt_ref',120);
        rs8_receipt_assert_reference_type($type,$ref);
        if(strlen($ref)<3)throw new RuntimeException('Enter the verified official document reference.');
        rs8_receipt_assert_saved_draft_identity($d,is_array($savedForm)?$savedForm:[],$ref,(string)($_POST['expected_date']??''));
        $review=rs8_receipt_validate_lines($products,$qtys,(string)($_POST['receipt_line_audit']??''),$type);
        $review=rs8_receipt_review_with_date($review,(string)($savedForm['expected_date']??''),$dateSource);
        rs8_receipt_verify_document_line_count(rs8_receipt_review_source_count($review));
        $filename=(string)$d['document_stored'];
        if(!preg_match('/^intake_[a-f0-9]{48}\.(?:pdf|jpg|png|webp)$/D',$filename))throw new RuntimeException('Saved document storage reference is invalid.');
        $source=rs8_source_inspect('uploads',$filename,(string)$d['document_sha'],(int)$d['document_size'],(string)$d['document_mime']);
        if($source['state']!=='ready')throw new RuntimeException('The saved source is unavailable: '.rs8_source_state_label($source['state']).'. Open Product Verification to restore the original. No transaction was recorded.');
        return ['type'=>$type,'ref'=>$ref,'ref_key'=>hash('sha256',rs8_name_match_key($ref)),
            'direction'=>$direction,'location'=>$location,'original'=>$d['document_name'],'stored'=>$filename,
            'sha'=>$d['document_sha'],'mime'=>$d['document_mime'],'size'=>(int)$d['document_size'],
            'review'=>json_encode($review,JSON_THROW_ON_ERROR),'intake_id'=>$draftId,
             'replacement_record_id'=>!empty($savedForm['replacement_record_id'])?rs8_replacement_requested($savedForm['replacement_record_id']):rs8_replacement_requested($_POST['replacement_record_id']??null),
            'date_source'=>$dateSource];
    }
    $upload=$_FILES['receipt_file']??null;
    if(!$upload || (int)($upload['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE) {
        if(!empty($_POST['receipt_verified']))throw new RuntimeException('Attach the reviewed invoice or packing slip.');
        return null;
    }
    rs8_require_packaging();
    if(!is_array($upload) || is_array($upload['error']??null) || (int)$upload['error']!==UPLOAD_ERR_OK || !is_uploaded_file((string)($upload['tmp_name']??''))) throw new RuntimeException('Receipt upload failed. Check your browser and PHP upload limits.');
    $size=(int)$upload['size'];
    if($size<1 || $size>min(10485760,(int)cfg('max_upload_bytes',10485760)))throw new RuntimeException('Receipt must be 10 MB or less.');
    $allowed=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file((string)$upload['tmp_name']);
    if(!isset($allowed[$mime]))throw new RuntimeException('Attach a valid PDF/JPG/PNG/WEBP receipt.');
    rs8_receipt_validate_image_attachment((string)$upload['tmp_name'],$mime);
    $ref=opt('receipt_ref',120);
    if(strlen($ref)<3)throw new RuntimeException('Provide the official invoice or packing slip document reference (at least 3 characters).');
    $type=(string)($_POST['receipt_type']??'');
    rs8_receipt_assert_reference_type($type,$ref);
    rs8_ai_assert_proof((string)$upload['tmp_name'],$type);
    // Validate operator attestation BEFORE saving the uploaded file so a
    // rejected date cannot leave an orphan document in private storage.
    $dateSource=rs8_receipt_date_origin($direction,$type);
    if(($_POST['receipt_verified']??'')!=='yes')throw new RuntimeException('Verify all receipt lines before submitting.');
    if(($_POST['receipt_pages_verified']??'')!=='yes')throw new RuntimeException('Confirm that ALL original document pages have been attached.');
    $review=rs8_receipt_validate_lines($products,$qtys,(string)($_POST['receipt_line_audit']??''),$type);
    rs8_receipt_verify_document_line_count(rs8_receipt_review_source_count($review));
    $review=rs8_receipt_review_with_date($review,(string)($_POST['expected_date']??''),$dateSource);
    $replacementId=rs8_replacement_requested($_POST['replacement_record_id']??null);
    $dir=rs8_private_storage_dir('uploads');
    $original=substr(preg_replace('/[\x00-\x1f\x7f]/','',basename((string)$upload['name']))?:'Receipt',0,240);
    $stored=bin2hex(random_bytes(24)).'.'.$allowed[$mime];$target=$dir.'/'.$stored;
    $sha=hash_file('sha256',(string)$upload['tmp_name']);
    if(!move_uploaded_file((string)$upload['tmp_name'],$target))throw new RuntimeException('Failed to securely store receipt.');
    if(!is_string($sha)||rs8_source_inspect('uploads',$stored,$sha,$size,$mime)['state']!=='ready'){@unlink($target);throw new RuntimeException('Receipt could not be verified in private storage. No transaction was recorded.');}
    return ['type'=>$type,'ref'=>$ref,'ref_key'=>hash('sha256',rs8_name_match_key($ref)),
        'direction'=>$direction,'location'=>$location,'original'=>$original,'stored'=>$stored,'target'=>$target,
        'sha'=>$sha,'mime'=>$mime,'size'=>$size,'review'=>json_encode($review,JSON_THROW_ON_ERROR),
        'date_source'=>rs8_receipt_date_origin($direction,$type),'replacement_record_id'=>$replacementId];
}
function rs8_receipt_abort(?array $document): void {if($document && isset($document['target'])) @unlink($document['target']);}
function rs8_receipt_commit(?array $d,int $recordId): void {
    if(!$d)return;
    rs8_v718_assert_reference((string)$d['direction'],(int)$d['location'],(string)$d['ref'],(string)$d['sha'],$recordId,(int)($d['intake_id']??0),(int)($d['replacement_record_id']??0));
    $replacement=rs8_replacement_candidate((string)$d['direction'],(int)$d['location'],(string)$d['ref_key'],(string)$d['sha'],(int)($d['replacement_record_id']??0),true);
    if($replacement){
        // Same transaction: failure of insertion or posting restores original identity.
        $changed=q('UPDATE receipt_documents SET active_slot=NULL WHERE id=? AND active_slot=1',[(int)$replacement['id']])->rowCount();
        if($changed!==1)throw new RuntimeException('Original receipt was already replaced.');
        q('INSERT INTO receipt_documents(direction,document_type,location_id,document_ref,document_ref_key,sha256,record_id,review_json,created_by,active_slot,supersedes_id) VALUES (?,?,?,?,?,?,?,?,?,1,?)',
          [$d['direction'],$d['type'],$d['location'],$d['ref'],$d['ref_key'],$d['sha'],$recordId,$d['review'],u_id(),(int)$replacement['id']]);
        audit_event('receipt_replacement_created_v708',$d['direction'],$recordId,'Replacement of original transaction #'.(int)$replacement['record_id'].'; receipt revision #'.(int)$replacement['id'].'; original record and attachments retained.');
    }else{
        q('INSERT INTO receipt_documents(direction,document_type,location_id,document_ref,document_ref_key,sha256,record_id,review_json,created_by) VALUES (?,?,?,?,?,?,?,?,?)',
          [$d['direction'],$d['type'],$d['location'],$d['ref'],$d['ref_key'],$d['sha'],$recordId,$d['review'],u_id()]);
    }
    q('INSERT INTO attachments(record_type,record_id,original_name,stored_name,mime_type,byte_size,uploaded_by) VALUES(?,?,?,?,?,?,?)',
        [$d['direction'],$recordId,$d['original'],$d['stored'],$d['mime'],$d['size'],u_id()]);
    audit_event('receipt_source_attachment_v718',$d['direction'],$recordId,'attachment='.(int)db()->lastInsertId());
    audit_event('receipt_scanned',$d['direction'],$recordId,'Reviewed '.(string)$d['type'].' document '.$d['ref'].'; date source: '.(match(($d['date_source']??'ocr')){'manual_time'=>'operator confirmed physical TIME field','manual_document'=>'operator confirmed original document date',default=>'OCR read'}).' ; audit lines recorded; attachment secured');
}
/** User-confirmed source count blocks silent OCR omissions in receipt-based entries.
 * An OCR engine cannot prove it did not miss an entire line on a photo.
 * Reconciliation is therefore explicit, mandatory, and also checked server-side.
 */
function rs8_receipt_verify_document_line_count(int $actual): int {
    $input=$_POST['receipt_document_line_count']??null;
    if(!is_string($input)&&!is_int($input))throw new RuntimeException('Count the product lines on the original document before submitting.');
    $raw=(string)$input;
    if(!preg_match('/^[1-9][0-9]{0,2}$/D',$raw))throw new RuntimeException('Count every product line on the original document (1 to 250) before submitting.');
    $expected=(int)$raw;
    if($actual<1||$actual>250||$expected>250||$expected!==$actual)throw new RuntimeException('Original document has '.$expected.' line(s), but the receipt contains '.$actual.'. Add missing item lines or remove duplicates and reverify.');
    return $expected;
}
/** Minimum source-image integrity. Focus/lighting diagnostics run client-side;
 * never reject solely because a document is under 900px wide. */
function rs8_receipt_validate_image_attachment(string $path,string $mime): void {
    if(!str_starts_with($mime,'image/'))return;
    $details=@getimagesize($path);
    if(!is_array($details))throw new RuntimeException('The image cannot be decoded. Upload a valid original JPG, PNG or WebP file.');
    $width=(int)($details[0]??0);$height=(int)($details[1]??0);
    $verifiedMime=(string)($details['mime']??'');
    if($width<320||$height<320||$width*$height<100000)
        throw new RuntimeException('The uploaded photo is extremely small. Retake at a readable original resolution, including the heading, official reference, date, and all item lines.');
    if($verifiedMime!==$mime)throw new RuntimeException('The uploaded image format does not match its image contents.');
}
/** Embedded assistive OCR widget inside existing Receiving or Releasing CREATE form.
 * No posting: OCR only drafts verified pieces into ordinary server-validated line items. */
function rs8_receipt_widget(string $direction,int $replacementId=0): string {
    if(!rs8_packaging_schema_ready()) {
        return '<div class="alert warning">Receipt/photo-assisted entry requires the Admin <a href="index.php?page=system_maintenance&amp;tab=upgrades">v6.11 database upgrade</a> first. Existing manual entry is unchanged.</div>';
    }
    $products=all('SELECT p.id,p.name,p.pcs_per_box'.(rs8_product_category_schema_ready()?',p.category':''). ' FROM products p WHERE '.rs8_product_visible_sql('p').' AND p.is_active=1 ORDER BY p.name');
    $allowed=is_role('admin')?'1':'0';
    ob_start();
    ?>
    <section class="rs8-receipt-widget" data-rs8-receipt-widget data-rs8-receipt-direction="<?=h($direction)?>" data-rs8-map-admin="<?=$allowed?>" data-rs8-intake-available="<?=rs8_intake_schema_ready()?'yes':'no'?>">
      <div class="rs8-receipt-heading"><strong>Invoice / Packing Slip document</strong><span class="rs8-receipt-head-tag">PDF · JPG · PNG · WebP</span></div>
      <?php if(is_role('admin')&&rs8_replacement_schema_ready()):?><details class="rs8-replacement-field" <?=$replacementId?'open':''?>><summary>Replace approved cancelled document (optional)</summary><p class="note">For an erroneous cancelled upload, not a new receipt or DR-only void. The corrected document must match its source reference or file.</p><label class="field"><span>Original transaction ID</span><input type="number" name="replacement_record_id" min="1" step="1" inputmode="numeric" value="<?=$replacementId?:''?>" placeholder="e.g. 19"></label></details><?php endif;?>
      <label class="field rs8-ai-model-picker"><span>AI model for document scan</span><select data-rs8-ai-model disabled><option value="">Auto (Gemini 3.5 Flash Lite first)</option></select><small>Selected AI is preferred. If it is on cooldown, the next available AI is used automatically.</small></label>
      <div class="rs8-file-pickers" aria-label="Upload a digital document or photograph a printed copy">
        <button type="button" class="rs8-upload-tile rs8-click-tile" data-rs8-choose-file disabled><span class="rs8-upload-icon" aria-hidden="true">↑</span><span class="rs8-upload-copy"><strong>Upload soft copy</strong><small data-rs8-file-name>Invoice / Packing Slip · Max 10 MB</small></span><span class="rs8-upload-action">Browse</span></button>
        <button type="button" class="rs8-upload-tile rs8-camera-tile rs8-click-tile" data-rs8-open-camera disabled><span class="rs8-upload-icon rs8-camera-icon" aria-hidden="true">▣</span><span class="rs8-upload-copy"><strong>Take photo</strong><small>Printed Invoice / Packing Slip / Delivery Form</small></span><span class="rs8-upload-action">Scan</span></button>
        <input type="file" name="receipt_file" accept="application/pdf,image/jpeg,image/png,image/webp" data-rs8-receipt-file aria-label="Upload invoice or packing slip" hidden>
      </div>
      <div class="rs8-ai-status-actions"><p class="rs8-vision-status" data-rs8-vision-status data-state="idle" role="status" aria-live="polite">Checking AI Vision...</p><button type="button" class="btn light" data-rs8-ai-recheck>Check AI status</button></div>
      <div class="rs8-ai-model-states" data-rs8-ai-model-states aria-label="AI model availability"></div>
      <section class="rs8-document-scanner" data-rs8-document-scanner role="dialog" aria-modal="true" aria-label="Auto-capture printed document" hidden>
        <div class="rs8-camera-header"><div><strong>Scan printed document</strong><small>Focus on readable text · auto-capture when stable</small></div><button type="button" class="rs8-camera-close" data-rs8-camera-close>✕ Close</button></div>
        <div class="rs8-camera-modes" role="group" aria-label="Camera scanning area">
          <button type="button" class="rs8-camera-mode is-active" data-rs8-camera-mode="content" aria-pressed="true">Delivery Form · Content Only</button>
          <button type="button" class="rs8-camera-mode" data-rs8-camera-mode="page" aria-pressed="false">Full Page · Other Forms</button>
        </div>
        <div class="rs8-camera-stage"><video autoplay playsinline muted aria-label="Live rear camera preview"></video><canvas aria-hidden="true"></canvas></div>
        <div class="rs8-camera-crop-controls" data-rs8-camera-crop-controls>
          <label>Top: DELIVERY FORM<input type="range" min="0" max="35" step="1" value="1" data-rs8-crop-top aria-label="Adjust content crop top"></label>
          <label>Bottom: TOTAL<input type="range" min="55" max="98" step="1" value="73" data-rs8-crop-bottom aria-label="Adjust content crop bottom"></label>
          <button type="button" data-rs8-crop-reset title="Reset content crop guide">Reset</button>
        </div>
        <div class="rs8-camera-bottom"><div class="rs8-camera-corner-hint" data-rs8-camera-hint>Frame DELIVERY FORM + INV reference at the top, all items and TOTAL at the bottom. Footer stays outside. Adjust top / bottom if needed.</div><div class="rs8-camera-status" data-rs8-camera-message role="status" aria-live="polite">Align only the content to scan.</div><div class="rs8-camera-progress"><div data-rs8-camera-progress></div></div><button type="button" class="rs8-camera-shutter" data-rs8-camera-shutter disabled>Capture photo manually</button><div class="rs8-camera-tip">Green means the framed area is clear and steady, not that OCR has confirmed its contents. Manual capture uses exactly the same crop guide. OCR, document date/reference checks and item verification are always required.</div></div>
      </section>
      <div class="rs8-document-metadata" data-rs8-document-metadata hidden>
      <div class="rs8-receipt-source-grid">
        <div class="field rs8-document-type"><span>Document type</span><output class="rs8-detected-field is-pending" data-rs8-receipt-type-display aria-live="polite">Waiting for document scan</output><input type="hidden" name="receipt_type" data-rs8-receipt-type value=""><small class="rs8-detection-hint" data-rs8-type-hint>Detected from the original document, not manually selectable.</small></div>
        <label class="field rs8-reference-field"><span>Reference no.</span><input name="receipt_ref" maxlength="120" data-rs8-receipt-ref placeholder="e.g. INV-RDSPD-003041 or INV-RS8-12345678901" autocomplete="off" spellcheck="false"><small class="rs8-reference-hint" data-rs8-ref-hint>Auto-detected after upload or photo. Confirm against the original.</small></label>
      </div>
      <div class="rs8-receiving-doc-date"><div class="field"><span>Document date</span><output class="rs8-detected-field is-pending" data-rs8-upload-document-date-display aria-live="polite">Waiting for document scan</output><input type="text" inputmode="numeric" maxlength="10" pattern="[0-9]{1,2}/[0-9]{1,2}/20[0-9]{2}" placeholder="MM/DD/YYYY" autocomplete="off" autocapitalize="off" spellcheck="false" class="rs8-manual-document-date" data-rs8-time-date aria-label="Verified document date (MM/DD/YYYY)" disabled hidden><input type="hidden" name="expected_date" data-rs8-upload-document-date value=""><input type="hidden" name="receipt_date_source" data-rs8-date-source value="ocr"><small class="rs8-date-extract-hint" data-rs8-upload-date-hint>Printed Delivery Form: date beside TIME (not DUE DATE). Sales Invoice: first date below its reference. Packing Slip: date below TO-RS8 / TO-RDSPD or the SO sales-order reference.</small></div>
      <div class="rs8-time-date-confirm" data-rs8-time-confirm role="group" aria-label="Printed TIME date confirmation" hidden>
        <div class="rs8-time-confirm-header"><span class="rs8-time-confirm-icon" aria-hidden="true">!</span><div class="rs8-time-confirm-title"><strong>TIME date unreadable by OCR</strong><span>Verify the original printed document</span></div></div>
        <p class="rs8-time-confirm-help">Read the exact date printed beside <b>TIME</b> on the Delivery Form. <b>Do not copy DUE DATE.</b></p>
        <label class="rs8-time-attest"><input type="checkbox" name="receipt_manual_date_confirmed" data-rs8-time-attest value="yes"><span class="rs8-time-attest-text">I personally checked this date against the printed TIME field.</span></label>
        <small class="rs8-time-confirm-footer">All OCR, item, reference, photo and inventory checks still apply.</small>
      </div></div>
      </div>
      <details class="rs8-scan-details" data-rs8-scan-details>
        <summary>Scan details <span>OCR &amp; image quality</span></summary>
      <section class="rs8-image-quality" data-rs8-image-quality hidden>
        <span class="rs8-image-quality-icon" aria-hidden="true">i</span>
        <div><strong data-rs8-quality-title>Checking upload quality</strong><p data-rs8-quality-detail>Inspecting the original photo before OCR.</p><small data-rs8-quality-stats></small></div>
      </section>
      <section class="rs8-ocr-comparison" data-rs8-ocr-comparison hidden>
        <strong data-rs8-ocr-comparison-title>Automatic OCR comparison</strong>
        <p data-rs8-ocr-comparison-details></p>
      </section>
      <details class="rs8-receipt-text-details" data-rs8-text-details><summary>AI source transcription <span>View</span></summary><label class="field"><span>Recognized source text (read only)</span><textarea data-rs8-ocr-text rows="4" maxlength="60000" readonly placeholder="The AI source transcription will appear here."></textarea></label><button type="button" class="btn secondary rs8-review-text-button" data-rs8-parse>Restore AI extracted items</button></details>
      </details>
      <div class="rs8-receipt-ocr-buttons"><button type="button" class="btn light" data-rs8-scan hidden>↻ Scan again</button></div>
      <div role="status" aria-live="polite" class="rs8-receipt-status" data-rs8-receipt-status hidden></div>
      <div class="rs8-receipt-review" data-rs8-receipt-review hidden>
       <div class="rs8-review-head"><strong>Verify items</strong><button type="button" class="btn light small-btn" data-rs8-add-review-line>+ Add missing item</button></div>
       <div class="rs8-line-reconciliation" data-rs8-reconciliation>
         <div class="rs8-line-reconcile-top"><strong>Product lines</strong><span data-rs8-count-label>0 scanned</span></div>
         <label class="field"><span>Total lines on document</span><input type="number" name="receipt_document_line_count" data-rs8-document-line-count min="1" max="250" step="1" inputmode="numeric" aria-label="Product lines on original document" placeholder="Auto-counted"></label>
         <small class="rs8-count-source" data-rs8-count-source hidden></small>
         <div class="rs8-source-warning" data-rs8-ai-count-review hidden>
           <strong>Item count needs verification</strong>
           <p data-rs8-ai-count-detail></p>
           <label class="opening-attestation"><input type="checkbox" name="receipt_ai_count_verified" value="yes" data-rs8-ai-count-attest disabled><span>I counted every product line on the original document and entered its exact total above.</span></label>
         </div>
         <p data-rs8-reconcile-status role="status"></p>
         <button type="button" class="btn secondary small-btn rs8-jump-unverified" data-rs8-next-unverified hidden>Find next item to verify ↓</button>
       </div>
       <div data-rs8-page-warning class="rs8-source-warning" role="alert" hidden></div>
       <div data-rs8-review-rows class="rs8-review-rows"></div>
       <?php if($direction==='outbound'):?>
       <!-- This warehouse-level source-bin notice must never replace the shared
            OCR product match / quantity result inside an individual item. -->
       <div class="rs8-review-source-bin-feedback" data-rs8-source-bin-feedback role="status" hidden></div>
       <?php endif;?>
       <template data-rs8-review-template><article class="rs8-review-row" data-rs8-review-row>
        <div class="rs8-review-index" data-rs8-line-no></div>
        <label class="field rs8-review-source"><span>Original item description (editable OCR)</span><input type="text" maxlength="240" data-rs8-source-name placeholder="Enter the exact item name printed in your document"></label>
        <div class="rs8-unrecognized" data-rs8-unknown-warning hidden><strong>Match product</strong><small>Select the correct item from Product Master.</small></div>
        <div class="rs8-match-suggestions" data-rs8-match-suggestions hidden><strong>Suggested existing products</strong><div class="rs8-match-suggestion-list" data-rs8-suggestion-list></div></div>
        <label class="field"><span>Matched Item Description</span><select data-rs8-review-product><option value="">Select existing product</option>
        <?php foreach($products as $product):?><option value="<?=(int)$product['id']?>" data-pcs-box="<?=h($product['pcs_per_box']??'')?>" data-category="<?=h($product['category']??'')?>"><?=h($product['name'])?></option><?php endforeach;?></select></label>
        <div class="rs8-source-warning" data-rs8-qty-source-warning hidden>Check Shipped quantity against the original.</div>
        <label class="field"><span>Invoice Qty / Shipped</span><input type="number" min="1" step="1" data-rs8-review-source-qty placeholder="e.g. 10"></label>
        <label class="field"><span>Invoice unit / Packing Slip Units</span><select data-rs8-review-unit><option value="">Verify BOX / PCS</option><option value="box">BOX</option><option value="pcs">PCS</option></select></label>
        <label class="field"><span>PCS per Box</span><input type="number" min="1" max="99999" step="1" data-rs8-review-factor placeholder="required for BOX"></label>
        <div class="rs8-review-result"><strong data-rs8-review-total>Pending</strong><small data-rs8-review-note>Review required</small></div>
        <?php if(function_exists('rs8_prechecked_quality_options_html')):?>
        <div class="rs8-v661-review-quality rs8-v662-review-quality" data-rs8-review-quality>
          <div class="rs8-v661-quality-heading"><strong>Checked condition allocation</strong><small>Tap + or − to adjust the exception PCS. The Good quantity updates automatically.</small></div>
          <div class="rs8-v662-warehouse-hint" data-rs8-review-warehouse-hint role="status">Select the warehouse first to enable allocation and automatic bin routing.</div>
          <div class="rs8-v662-quick-row" role="group" aria-label="Checked condition allocation in PCS">
            <button type="button" class="rs8-v662-good-action" data-rs8-review-reset-quality aria-label="Reset all PCS to Good"><span>Good</span><b class="rs8-v662-count-badge" data-rs8-quality-good>—</b><small>PCS</small></button>
            <?php foreach(['for_packaging'=>'For Packaging','damaged'=>'Damage'] as $kind=>$title):?>
            <div class="rs8-v662-stepper is-<?=h($kind)?>" data-rs8-quality-stepper="<?=h($kind)?>">
              <button type="button" data-rs8-review-adjust-quality="<?=h($kind)?>" data-rs8-delta="-1" aria-label="Subtract one <?=h($title)?> PCS">−</button>
              <span class="rs8-v662-stepper-label"><?=h($title)?><b class="rs8-v662-count-badge" data-rs8-quality-<?=h($kind)?>>0</b></span>
              <button type="button" data-rs8-review-adjust-quality="<?=h($kind)?>" data-rs8-delta="1" aria-label="Add one <?=h($title)?> PCS">+</button>
            </div>
            <?php endforeach;?>
          </div>
          <?php foreach(['for_packaging','damaged'] as $kind):?>
          <!-- Nonvisual state only; visible feedback is in the attached quantity badges. -->
          <input type="hidden" data-rs8-review-exception="<?=h($kind)?>" data-rs8-count="0">
          <input type="hidden" data-rs8-review-exception-bin="<?=h($kind)?>" value="">
          <?php endforeach;?>
          <p class="rs8-v661-quality-error" data-rs8-review-quality-error role="status" hidden></p>
        </div>
        <?php endif;?>
        <div class="rs8-review-quick-map" data-rs8-review-mapping hidden><small>Not in Packaging Mapping. Enter PCS/Box now; save it for future invoices to avoid repeated manual entry.</small>
        <?php if($allowed==='1'):?><button type="button" class="btn light small-btn" data-rs8-save-mapping>+ Save to Product Mapping</button><?php else:?><small>Ask Admin to add this mapping for future transactions.</small><?php endif;?></div>
        <button type="button" class="btn light small-btn" data-rs8-remove-review>Remove line</button>
       </article></template>
       <div class="rs8-intake-draft-action" data-rs8-request-area hidden>
        <p>Unmatched product? Review the original scanned document and save a pending product request. Supervisor/Admin approval is required before Receiving or Releasing can continue. No stock movement occurs now. Choose a warehouse first; Supplier Name is required only for the final Receiving entry.</p>
        <label class="opening-attestation rs8-draft-attestation"><input type="checkbox" name="receipt_draft_confirmed" value="yes" data-rs8-draft-confirm><span>I compared the scanned item descriptions, quantities, product-line count and document pages with the original. I understand this saves a pending request, not an inventory transaction.</span></label>
        <button class="btn secondary" type="button" data-rs8-save-draft>Request New Product &amp; Save Draft</button>
       </div>
       <label class="opening-attestation" data-rs8-transaction-attestation><input type="checkbox" data-rs8-review-confirm><span>I verified all items, quantities, product-line count, and document pages.</span></label><input type="hidden" name="receipt_pages_verified" data-rs8-pages-verified value="">
       
      </div>
      <input type="hidden" name="receipt_ocr_snapshot" value="" data-rs8-ocr-snapshot><input type="hidden" name="receipt_ai_proof_id" value="" data-rs8-ai-proof><input type="hidden" name="receipt_ai_pdf_count_verified" value="" data-rs8-ai-pdf-count>
      <input type="hidden" name="receipt_verified" value="" data-rs8-receipt-verified>
      <input type="hidden" name="receipt_line_audit" value="" data-rs8-receipt-audit>
      <div class="rs8-receipt-applied" data-rs8-receipt-applied hidden>Verified items added. Ready to create transaction.</div>
    </section>
    <?php return ob_get_clean();
}
