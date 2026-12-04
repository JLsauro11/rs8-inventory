<?php
declare(strict_types=1);

/** Read-only, SQL-paged cancellation desk. Never use GET filters as authorization. */
function rs8_cq_text(array $input,string $name,int $max=160): string {
    $value=$input[$name]??'';
    return is_string($value)?substr(trim($value),0,$max):'';
}
function rs8_cq_date(string $value): string {
    if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m))return '';
    return checkdate((int)$m[2],(int)$m[3],(int)$m[1]) && (int)$m[1]>=1000 && (int)$m[1]<=9999?$value:'';
}
function rs8_cq_int(mixed $value,int $default=0): int {
    if(!is_string($value)&&!is_int($value))return $default;
    $n=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4294967295]]);
    return $n===false?$default:(int)$n;
}
function rs8_cq_filters(array $input,array $catalog,array $warehouses,bool $voidReady): array {
    $filters=[
        'cq_search'=>rs8_cq_text($input,'cq_search'),
        'cq_status'=>rs8_cq_text($input,'cq_status',20),
        'cq_type'=>rs8_cq_text($input,'cq_type',24),
        'cq_warehouse'=>rs8_cq_int($input['cq_warehouse']??null),
        'cq_operation'=>rs8_cq_text($input,'cq_operation',20),
        'cq_basis'=>rs8_cq_text($input,'cq_basis',20)==='reviewed'?'reviewed':'submitted',
        'cq_from'=>rs8_cq_date(rs8_cq_text($input,'cq_from',10)),
        'cq_to'=>rs8_cq_date(rs8_cq_text($input,'cq_to',10)),
        'cq_sort'=>rs8_cq_text($input,'cq_sort',20),
        'cq_size'=>rs8_cq_int($input['cq_size']??null,10),
        'cq_page'=>rs8_cq_int($input['cq_page']??null,1),
        'cancellation'=>rs8_cq_int($input['cancellation']??null),
    ];
    if(!in_array($filters['cq_status'],['pending','approved','rejected'],true))$filters['cq_status']='';
    if(!isset($catalog[$filters['cq_type']]))$filters['cq_type']='';
    if(!isset($warehouses[$filters['cq_warehouse']]))$filters['cq_warehouse']=0;
    if(!$voidReady||!in_array($filters['cq_operation'],['stock_void','legacy'],true))$filters['cq_operation']='';
    if(!in_array($filters['cq_sort'],['pending','newest','oldest'],true))$filters['cq_sort']='pending';
    if(!in_array($filters['cq_size'],[10,25,50],true))$filters['cq_size']=10;
    if($filters['cq_from']!==''&&$filters['cq_to']!==''&&$filters['cq_from']>$filters['cq_to']){
        [$filters['cq_from'],$filters['cq_to']]=[$filters['cq_to'],$filters['cq_from']];
    }
    // Notification/document links deliberately open the exact request independent of list filters.
    if($filters['cancellation']>0){
        $focus=$filters['cancellation'];
        $filters=rs8_cq_filters([], $catalog,$warehouses,$voidReady);
        $filters['cancellation']=$focus;
    }
    return $filters;
}
function rs8_cq_scope(): string {
    return approval_scope_condition('c.location_id').(is_role('admin','warehouse_supervisor')?'':" AND c.record_type<>'adjustment'")." AND (c.record_type<>'transfer' OR EXISTS(SELECT 1 FROM transfers t JOIN bins dest ON dest.id=t.to_bin_id WHERE t.id=c.record_id AND ".approval_scope_condition('dest.location_id')."))";
}
/** Source references only from records associated with the cancellation's warehouse.
 * Each join is by primary key; return/audit/transfer refs are restricted through their bin/outbound.
 * Legacy records without a source document remain visible via their request/record ID.
 */
function rs8_cq_source_joins(): string {
    return " LEFT JOIN receivings cr ON c.record_type='receiving' AND cr.id=c.record_id AND cr.location_id=c.location_id
        LEFT JOIN outbounds co ON c.record_type='outbound' AND co.id=c.record_id AND co.location_id=c.location_id
        LEFT JOIN return_cases ct ON c.record_type='return' AND ct.id=c.record_id AND EXISTS(SELECT 1 FROM outbounds ro WHERE ro.id=ct.outbound_id AND ro.location_id=c.location_id)
        LEFT JOIN audits ca ON c.record_type='audit' AND ca.id=c.record_id AND EXISTS(SELECT 1 FROM bins ab WHERE ab.id=ca.bin_id AND ab.location_id=c.location_id)
        LEFT JOIN inventory_adjustments cj ON c.record_type='adjustment' AND cj.id=c.record_id AND cj.location_id=c.location_id
        LEFT JOIN transfers cf ON c.record_type='transfer' AND cf.id=c.record_id AND EXISTS(SELECT 1 FROM bins fb WHERE fb.id=cf.from_bin_id AND fb.location_id=c.location_id)";
}
function rs8_cq_refs_sql(): string {
    return "CONCAT_WS(' ',NULLIF(cr.doc_no,''),NULLIF(cr.expected_ref,''),CASE WHEN cr.posted_at IS NOT NULL THEN CONCAT('IR-',LPAD(cr.id,GREATEST(6,CHAR_LENGTH(cr.id)),'0')) END,NULLIF(co.doc_no,''),NULLIF(co.request_ref,''),NULLIF(co.dr_ref,''),NULLIF(co.fulfillment_ref,''),NULLIF(ct.doc_no,''),NULLIF(ct.item_receipt_ref,''),NULLIF(ca.audit_no,''),NULLIF(cj.doc_no,''),NULLIF(cf.transfer_no,''))";
}
function rs8_cq_where(array $f,bool $voidReady): array {
    $parts=[];$params=[];
    if($f['cancellation']>0)return ['c.id=?',[$f['cancellation']]];
    if($f['cq_status']!==''){$parts[]='c.status=?';$params[]=$f['cq_status'];}
    if($f['cq_type']!==''){$parts[]='c.record_type=?';$params[]=$f['cq_type'];}
    if($f['cq_warehouse']>0){$parts[]='c.location_id=?';$params[]=$f['cq_warehouse'];}
    if($voidReady&&$f['cq_operation']!==''){$parts[]='c.operation=?';$params[]=$f['cq_operation'];}
    $date=$f['cq_basis']==='reviewed'?'c.reviewed_at':'c.created_at';
    if($f['cq_from']!==''){$parts[]="$date>=?";$params[]=$f['cq_from'].' 00:00:00';}
    if($f['cq_to']!==''){$parts[]="$date<=?";$params[]=$f['cq_to'].' 23:59:59';}
    if($f['cq_search']!==''){
        // LIKE wildcard characters are literal, not hidden filter operators.
        $needle=strtr($f['cq_search'],['!'=>'!!','%'=>'!%','_'=>'!_']);
        $operation=$voidReady?"c.operation,IF(c.operation='stock_void','stock void reversal','cancel document void'),":"";
        $parts[]="CONCAT_WS(' ',c.id,CONCAT('Request #',c.id),CONCAT('VOID-',LPAD(c.id,GREATEST(6,CHAR_LENGTH(c.id)),'0')),CONCAT('#',c.record_id),CONCAT('Transaction #',c.record_id),c.record_id,c.record_type,CASE c.record_type WHEN 'receiving' THEN 'Receiving Item Receipt' WHEN 'outbound' THEN 'Releasing Delivery Receipt' WHEN 'return' THEN 'Return Failed Delivery' WHEN 'audit' THEN 'Audit Physical Count' WHEN 'adjustment' THEN 'Inventory Adjustment Short Over' WHEN 'transfer' THEN 'Stock Transfer' ELSE '' END,c.status,$operation u.full_name,l.name,reviewer.full_name,c.reason,c.review_note,".rs8_cq_refs_sql().") LIKE ? ESCAPE '!'";
        $params[]='%'.$needle.'%';
    }
    return [$parts?implode(' AND ',$parts):'1=1',$params];
}
function rs8_cq_link(array $filters,array $override=[]): string {
    $query=array_replace($filters,$override);
    $query=array_filter($query,static fn($v)=>$v!==''&&$v!==0);
    return url('approvals',$query).'#cancellation-requests';
}
function rs8_cq_load(array $input,array $catalog): array {
    $scope=rs8_cq_scope();$voidReady=rs8_void_schema_ready();
    $warehouses=[];
    foreach(all("SELECT DISTINCT l.id,l.name FROM cancellation_requests c JOIN locations l ON l.id=c.location_id WHERE $scope ORDER BY l.name") as $r)$warehouses[(int)$r['id']]=$r['name'];
    $counts=['pending'=>0,'approved'=>0,'rejected'=>0];
    foreach(all("SELECT c.status,COUNT(*) AS total FROM cancellation_requests c WHERE $scope GROUP BY c.status") as $r)$counts[$r['status']]=(int)$r['total'];
    $f=rs8_cq_filters($input,$catalog,$warehouses,$voidReady);
    [$condition,$params]=rs8_cq_where($f,$voidReady);
    $from=" FROM cancellation_requests c JOIN users u ON u.id=c.requested_by JOIN locations l ON l.id=c.location_id LEFT JOIN users reviewer ON reviewer.id=c.reviewed_by".rs8_cq_source_joins();
    $where=" WHERE ($scope) AND ($condition)";
    $total=(int)scalar("SELECT COUNT(*)".$from.$where,$params);
    $pages=max(1,(int)ceil($total/$f['cq_size']));
    $f['cq_page']=min($f['cq_page'],$pages);
    $size=$f['cq_size'];$offset=($f['cq_page']-1)*$size;
    $sort=match($f['cq_sort']){'newest'=>'c.id DESC','oldest'=>'c.id ASC',default=>"(c.status='pending') DESC,c.id DESC"};
    // Only validated allow-listed integer limits and fixed order clauses are interpolated.
    $rows=all("SELECT c.*,u.full_name AS requester,l.name AS warehouse,reviewer.full_name AS reviewer_name,".rs8_cq_refs_sql()." AS source_refs".$from.$where." ORDER BY $sort LIMIT $size OFFSET $offset",$params);
    return ['filters'=>$f,'warehouses'=>$warehouses,'counts'=>$counts,'rows'=>$rows,'total'=>$total,'pages'=>$pages,'first'=>$total?$offset+1:0,'last'=>$offset+count($rows),'void_ready'=>$voidReady];
}
