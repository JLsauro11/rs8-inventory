<?php
declare(strict_types=1);

/** Preserve every historical reference and file hash; only one active revision per chain. */
function rs8_replacement_schema_ready(): bool {
    static $ready=null;
    if($ready===true)return true;
    try{
        if((int)scalar("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='receipt_documents' AND COLUMN_NAME IN ('active_slot','supersedes_id')")!==2)return false;
        $indexes=all("SELECT INDEX_NAME,GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='receipt_documents' AND NON_UNIQUE=0 GROUP BY INDEX_NAME");
        $map=array_column($indexes,'cols','INDEX_NAME');
        $ready=($map['uq_receipt_active_ref']??'')==='direction,location_id,document_ref_key,active_slot'&&($map['uq_receipt_active_file']??'')==='direction,location_id,sha256,active_slot'&&($map['uq_receipt_supersedes']??'')==='supersedes_id'&&!isset($map['uq_receipt_ref'])&&!isset($map['uq_receipt_file']);
        return $ready;
    }catch(Throwable $e){return false;}
}
function rs8_replacement_requested(mixed $raw): int {
    if($raw===null||$raw==='')return 0;
    if(!is_int($raw)&&!is_string($raw))throw new RuntimeException('Invalid original transaction ID.');
    $id=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4294967295]]);
    if($id===false)throw new RuntimeException('Enter the original cancelled transaction ID as a positive whole number.');
    return (int)$id;
}
function rs8_replacement_original(string $direction,int $location,int $recordId,bool $lock=false): array {
    require_role('admin');
    if(!rs8_replacement_schema_ready())throw new RuntimeException('Run the v7.08 database upgrade before replacing a cancelled scanned document.');
    $table=match($direction){'receiving'=>'receivings','outbound'=>'outbounds',default=>throw new RuntimeException('Invalid replacement type.')};
    assert_location_visible($location);
    $suffix=$lock?' FOR UPDATE':'';
    $row=one("SELECT * FROM $table WHERE id=? AND location_id=?".$suffix,[$recordId,$location]);
    if(!$row||$row['status']!=='cancelled')throw new RuntimeException('Replacement requires a cancelled original transaction in the same warehouse and direction. DR-only voids are not eligible.');
    $doc=one("SELECT * FROM receipt_documents WHERE direction=? AND location_id=? AND record_id=? AND active_slot=1".$suffix,[$direction,$location,$recordId]);
    if(!$doc)throw new RuntimeException('No eligible original scanned document, or a replacement has already been created.');
    if(one("SELECT id FROM cancellation_requests WHERE record_type=? AND record_id=? AND status='pending'",[$direction,$recordId]))throw new RuntimeException('Resolve the pending cancellation first.');
    $posted=($direction==='receiving'?!empty($row['posted_at']):!empty($row['dispatched_at']))||one('SELECT id FROM stock_movements WHERE source_type=? AND source_id=? LIMIT 1',[$direction,$recordId]);
    $c=one("SELECT * FROM cancellation_requests WHERE record_type=? AND record_id=? AND status='approved' AND operation=? ORDER BY id DESC LIMIT 1",[$direction,$recordId,$posted?'stock_void':'legacy']);
    if(!$c)throw new RuntimeException('No approved cancellation covering the original posting.');
    if($posted)rs8_v708_verify_approved_void($c,$row);
    return $doc;
}
function rs8_replacement_candidate(string $direction,int $location,?string $refKey,string $sha,int $recordId,bool $lock=false): ?array {
    if(!$recordId){
        if(one('SELECT id FROM receipt_documents WHERE direction=? AND location_id=? AND (sha256=? OR document_ref_key=?) LIMIT 1',[$direction,$location,$sha,$refKey??'']))throw new RuntimeException('This document reference or file is already registered. For an approved cancelled scan, use the Admin replacement field. Active or DR-only-voided transactions cannot be uploaded again.');
        return null;
    }
    $doc=rs8_replacement_original($direction,$location,$recordId,$lock);
    if($doc['sha256']!==$sha&&$doc['document_ref_key']!==$refKey)throw new RuntimeException('Replacement must match the original source file or official document reference.');
    $chain=[(int)$doc['id']];$parent=(int)($doc['supersedes_id']??0);
    while($parent){
        if(in_array($parent,$chain,true)||$parent>=end($chain))throw new RuntimeException('Invalid document revision chain. Contact Admin.');
        $prior=one('SELECT id,direction,location_id,supersedes_id,active_slot FROM receipt_documents WHERE id=?',[$parent]);
        if(!$prior||$prior['direction']!==$direction||(int)$prior['location_id']!==$location||$prior['active_slot']!==null)throw new RuntimeException('Invalid historical receipt revision.');
        $chain[]=$parent;$parent=(int)($prior['supersedes_id']??0);
    }
    foreach(all('SELECT id FROM receipt_documents WHERE direction=? AND location_id=? AND (sha256=? OR document_ref_key=?)',[$direction,$location,$sha,$refKey??'']) as $match){
        if(!in_array((int)$match['id'],$chain,true))throw new RuntimeException('The replacement reference or file belongs to another transaction. Duplicate blocked.');
    }
    return $doc;
}
function rs8_replacement_link(string $direction,array $row): string {
    if(!is_role('admin')||($row['status']??'')!=='cancelled'||!rs8_replacement_schema_ready())return '';
    try{rs8_replacement_original($direction,(int)$row['location_id'],(int)$row['id']);}
    catch(Throwable $e){return '';}
    $href=h(url($direction==='receiving'?'receivings':'releasings',['replace_record'=>(int)$row['id']]));
    return '<section class="card rs8-replacement-action" aria-labelledby="rs8-replacement-title">'
        .'<div class="rs8-replacement-copy"><span class="rs8-replacement-kicker">APPROVED CANCELLATION</span>'
        .'<h3 id="rs8-replacement-title">Correct this cancelled transaction</h3>'
        .'<p>Create a corrected entry using the same official reference. The cancelled original and its audit history remain intact.</p></div>'
        .'<a class="btn primary rs8-replacement-btn" href="'.$href.'">Create corrected replacement <span aria-hidden="true">&rarr;</span></a>'
        .'</section>';
}

function rs8_receipt_revision_links(string $direction,int $recordId): string {
    if(!rs8_replacement_schema_ready())return '';
    $row=one("SELECT d.id,d.supersedes_id,prev.record_id AS original_id,n.record_id AS replacement_id FROM receipt_documents d LEFT JOIN receipt_documents prev ON prev.id=d.supersedes_id AND prev.direction=d.direction AND prev.location_id=d.location_id LEFT JOIN receipt_documents n ON n.supersedes_id=d.id AND n.direction=d.direction AND n.location_id=d.location_id WHERE d.direction=? AND d.record_id=? LIMIT 1",[$direction,$recordId]);
    if(!$row||(!$row['original_id']&&!$row['replacement_id']))return '';
    $page=$direction==='receiving'?'receiving':'releasing';
    $out='<div class="info-panel"><strong>Document revision history</strong>';
    if($row['original_id'])$out.='<p>Corrected replacement of <a class="table-link" href="'.h(url($page,['id'=>(int)$row['original_id']])).'">transaction #'.(int)$row['original_id'].'</a>.</p>';
    if($row['replacement_id'])$out.='<p>Replaced by <a class="table-link" href="'.h(url($page,['id'=>(int)$row['replacement_id']])).'">transaction #'.(int)$row['replacement_id'].'</a>. Original posting and evidence retained.</p>';
    return $out.'</div>';
}
