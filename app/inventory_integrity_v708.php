<?php
declare(strict_types=1);

/** Full-ledger check before and after a stock void. The caller holds existing write/stock locks. */
function rs8_v708_assert_balance(int $product,int $bin,int $balance): void {
    $ledger=(int)scalar('SELECT COALESCE(SUM(qty_change),0) FROM stock_movements WHERE product_id=? AND bin_id=?',[$product,$bin]);
    if($balance!==$ledger||$balance<0)throw new RuntimeException('Inventory integrity check failed for product #'.$product.' / '.bin_label($bin).': stock balance '.$balance.' PCS, movement ledger '.$ledger.' PCS. No void applied. Review System Maintenance > Inventory Integrity.');
}
/** Verify the immutable original and approved compensating movements/evidence. */
function rs8_v708_verify_approved_void(array $c,array $source): void {
    $kind=(string)$c['record_type'];$id=(int)$c['record_id'];$request=(int)$c['id'];
    if($c['status']!=='approved'||($c['operation']??'')!=='stock_void'||(int)($source['id']??0)!==$id||
       ($kind!=='transfer'&&($source['status']??'')!=='cancelled'))throw new RuntimeException('Approved stock void does not have a cancelled original record.');
    $original=all("SELECT id,product_id,bin_id,qty_change,movement_type FROM stock_movements WHERE source_type=? AND source_id=? AND movement_type<>'void_reversal' ORDER BY id",[$kind,$id]);
    $expected=rs8_void_expected_movements($kind,$source);
    if(rs8_void_group_movements($kind,$original,true)!==rs8_void_group_movements($kind,$expected,true))throw new RuntimeException('Original posting differs from saved quantities.');
    $plan=rs8_void_group_movements($kind,$original);
    $reverse=all("SELECT product_id,bin_id,qty_change,reference_no FROM stock_movements WHERE source_type=? AND source_id=? AND movement_type='void_reversal' ORDER BY id",[$kind,$id]);
    $actual=[];$wanted=[];$last=[];
    foreach($reverse as $m){
        $key=rs8_void_line_key((int)$m['product_id'],(int)$m['bin_id']);
        if(isset($actual[$key])||$m['reference_no']!==docno('VOID',$request))throw new RuntimeException('Duplicate or unexpected reversal reference.');
        $actual[$key]=(int)$m['qty_change'];
    }
    foreach($plan as $m)$wanted[rs8_void_line_key($m['product_id'],$m['bin_id'])]=$m['qty_change'];
    foreach($original as $m){$key=rs8_void_line_key((int)$m['product_id'],(int)$m['bin_id']);$last[$key]=max($last[$key]??0,(int)$m['id']);}
    if(rs8_void_record_only($c)){
        if($actual)throw new RuntimeException('Record-only void unexpectedly has a stock reversal.');
        $logs=all("SELECT details FROM activity_log WHERE action='void_record_evidence_v706' AND entity_type=? AND entity_id=?",[$kind,$id]);
        $used=[];
        foreach($logs as $log){
            if(!preg_match('/^movement=([0-9]+); request=([0-9]+); product=([0-9]+); bin=([0-9]+);/',(string)$log['details'],$m)||(int)$m[2]!==$request)continue;
            $mid=(int)$m[1];$key=rs8_void_line_key((int)$m[3],(int)$m[4]);
            if(isset($used[$mid])||!isset($wanted[$key])||$mid<=($last[$key]??PHP_INT_MAX))throw new RuntimeException('Invalid or duplicated record-only evidence.');
            $used[$mid]=true;
            $e=one("SELECT m.*,CASE WHEN m.movement_type='audit_adjust' AND m.source_type='audit' AND EXISTS(SELECT 1 FROM audits a WHERE a.id=m.source_id AND a.status IN ('approved','closed')) THEN 1 WHEN m.movement_type IN ('adjust_short','adjust_over') AND m.source_type='adjustment' AND EXISTS(SELECT 1 FROM inventory_adjustments a WHERE a.id=m.source_id AND a.status='posted') THEN 1 ELSE 0 END AS active_correction FROM stock_movements m WHERE m.id=?",[$mid]);
            if(!$e||!(int)$e['active_correction']||rs8_void_line_key((int)$e['product_id'],(int)$e['bin_id'])!==$key||
               (int)scalar("SELECT COUNT(*) FROM activity_log WHERE action='void_record_evidence_v706' AND details LIKE CONCAT('movement=',?,';%')",[$mid])!==1)throw new RuntimeException('Record-only evidence is missing, reused or no longer posted.');
            $actual[$key]=($actual[$key]??0)+(int)$e['qty_change'];
        }
    }
    ksort($wanted);ksort($actual);
    if($wanted!==$actual)throw new RuntimeException('Approved void quantities do not exactly offset the original posting.');
}
function rs8_v708_integrity_report(): array {
    require_role('admin');
    if(!rs8_void_schema_ready()||!rs8_adjustments_schema_ready()||!rs8_three_conditions_schema_ready())throw new RuntimeException('Complete earlier database upgrades first.');
    db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    return tx(static function(){
        $results=[];
        // A batch reversal is approved once at its immutable anchor. Keep pre-upgrade reports usable.
        $batchReady=function_exists('rs8_adjustment_batch_schema_ready')&&rs8_adjustment_batch_schema_ready();
        $movementVoidMatch=$batchReady?"(c.record_id=m.source_id OR (m.source_type='adjustment' AND EXISTS(SELECT 1 FROM inventory_adjustments ba WHERE ba.id=m.source_id AND ba.batch_id=c.record_id)))":"c.record_id=m.source_id";
        $recordVoidMatch=$batchReady?"(c.record_id=x.record_id OR (x.kind='adjustment' AND EXISTS(SELECT 1 FROM inventory_adjustments ba WHERE ba.id=x.record_id AND ba.batch_id=c.record_id)))":"c.record_id=x.record_id";
        $add=static function(string $label,string $sql)use(&$results){
            $count=(int)scalar('SELECT COUNT(*) FROM ('.$sql.') issues');
            $rows=$count?all('SELECT * FROM ('.$sql.') issues LIMIT 25'):[];
            $results[]=['label'=>$label,'count'=>$count,'rows'=>$rows];
        };
        $add('Stock balances versus movement ledger',"SELECT x.product_id,x.bin_id,p.name AS product,CONCAT(l.code,' / ',b.code) AS storage,SUM(x.balance) AS system_qty,SUM(x.ledger) AS ledger_qty,SUM(x.balance)-SUM(x.ledger) AS difference FROM (SELECT product_id,bin_id,qty AS balance,0 AS ledger FROM stock_balances UNION ALL SELECT product_id,bin_id,0,qty_change FROM stock_movements) x JOIN products p ON p.id=x.product_id JOIN bins b ON b.id=x.bin_id JOIN locations l ON l.id=b.location_id GROUP BY x.product_id,x.bin_id,p.name,l.code,b.code HAVING SUM(x.balance)<>SUM(x.ledger)");
        $add('Negative stock balances',"SELECT s.product_id,s.bin_id,p.name AS product,CONCAT(l.code,' / ',b.code) AS storage,s.qty FROM stock_balances s JOIN products p ON p.id=s.product_id JOIN bins b ON b.id=s.bin_id JOIN locations l ON l.id=b.location_id WHERE s.qty<0");
        $add('Reserved stock versus physical availability',"SELECT ol.product_id,ol.bin_id,p.name AS product,CONCAT(l.code,' / ',b.code) AS storage,COALESCE(s.qty,0) AS on_hand,SUM(ol.qty_requested) AS reserved FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id JOIN products p ON p.id=ol.product_id JOIN bins b ON b.id=ol.bin_id JOIN locations l ON l.id=b.location_id LEFT JOIN stock_balances s ON s.product_id=ol.product_id AND s.bin_id=ol.bin_id WHERE o.status IN ('approved','picking','checked') GROUP BY ol.product_id,ol.bin_id,p.name,l.code,b.code,b.type,s.qty HAVING SUM(ol.qty_requested)>COALESCE(s.qty,0) OR b.type<>'available'");
        $add('Posted return quantities versus shipped quantities',"SELECT ol.outbound_id,ol.id AS line_id,ol.product_id,ol.qty_shipped,SUM(rl.qty_received) AS returned FROM return_lines rl JOIN return_cases r ON r.id=rl.return_id JOIN outbound_lines ol ON ol.id=rl.outbound_line_id JOIN outbounds o ON o.id=ol.outbound_id WHERE r.status='posted' GROUP BY ol.outbound_id,ol.id,ol.product_id,ol.qty_shipped,o.status HAVING SUM(rl.qty_received)>ol.qty_shipped OR o.status='cancelled'");
        $add('Duplicate operational stock movement keys',"SELECT source_type,source_id,source_line_id,product_id,bin_id,movement_type,COUNT(*) AS copies FROM stock_movements WHERE source_type IN ('receiving','outbound','return','audit','adjustment','transfer') GROUP BY source_type,source_id,source_line_id,product_id,bin_id,movement_type HAVING COUNT(*)>1");
        $original="SELECT 'receiving' AS kind,r.id AS record_id,rl.product_id,rl.bin_id,'receipt' AS movement_type,CAST(rl.counted_qty AS SIGNED) AS qty FROM receiving_lines rl JOIN receivings r ON r.id=rl.receiving_id WHERE r.posted_at IS NOT NULL AND rl.counted_qty<>0
            UNION ALL SELECT 'outbound',o.id,ol.product_id,ol.bin_id,'dispatch',-CAST(ol.qty_shipped AS SIGNED) FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id WHERE o.dispatched_at IS NOT NULL AND ol.qty_shipped>0
            UNION ALL SELECT 'outbound',o.id,ol.product_id,ol.bin_id,'transfer_out',-CAST(ol.qty_requested AS SIGNED) FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id WHERE o.dispatched_at IS NOT NULL AND o.workflow_mode='prechecked' AND ol.quality_disposition<>'good'
            UNION ALL SELECT 'outbound',o.id,ol.product_id,ol.quarantine_bin_id,'transfer_in',CAST(ol.qty_requested AS SIGNED) FROM outbound_lines ol JOIN outbounds o ON o.id=ol.outbound_id WHERE o.dispatched_at IS NOT NULL AND o.workflow_mode='prechecked' AND ol.quality_disposition<>'good'
            UNION ALL SELECT 'return',r.id,ol.product_id,rl.bin_id,CASE rl.disposition WHEN 'restock' THEN 'return_restock' WHEN 'for_packaging' THEN 'return_packaging' WHEN 'damaged' THEN 'return_damaged' ELSE 'return_hold' END,CAST(rl.qty_received AS SIGNED) FROM return_lines rl JOIN return_cases r ON r.id=rl.return_id JOIN outbound_lines ol ON ol.id=rl.outbound_line_id WHERE r.posted_at IS NOT NULL AND rl.qty_received>0
            UNION ALL SELECT 'audit',a.id,al.product_id,a.bin_id,'audit_adjust',CAST(al.counted_qty AS SIGNED)-al.system_qty FROM audit_lines al JOIN audits a ON a.id=al.audit_id WHERE a.approved_at IS NOT NULL AND al.counted_qty<>al.system_qty
            UNION ALL SELECT 'adjustment',id,product_id,bin_id,IF(qty_change<0,'adjust_short','adjust_over'),qty_change FROM inventory_adjustments WHERE posted_at IS NOT NULL
            UNION ALL SELECT 'transfer',id,product_id,from_bin_id,'transfer_out',-CAST(qty AS SIGNED) FROM transfers
            UNION ALL SELECT 'transfer',id,product_id,to_bin_id,'transfer_in',CAST(qty AS SIGNED) FROM transfers";
        $add('Original posted documents versus ledger movements',"SELECT kind,record_id,product_id,bin_id,movement_type,SUM(expected) AS expected_qty,SUM(posted) AS posted_qty,SUM(expected)-SUM(posted) AS difference FROM (SELECT kind,record_id,product_id,bin_id,movement_type,qty AS expected,0 AS posted FROM ($original) orig UNION ALL SELECT source_type,source_id,product_id,bin_id,movement_type,0,qty_change FROM stock_movements WHERE source_type IN ('receiving','outbound','return','audit','adjustment','transfer') AND movement_type<>'void_reversal') x GROUP BY kind,record_id,product_id,bin_id,movement_type HAVING SUM(expected)<>SUM(posted)");
        $add('Reversal movements without matching approved void',"SELECT m.source_type,m.source_id,m.product_id,m.bin_id,m.reference_no,m.id AS movement_id FROM stock_movements m WHERE m.movement_type='void_reversal' AND NOT EXISTS(SELECT 1 FROM cancellation_requests c WHERE c.record_type=m.source_type AND $movementVoidMatch AND c.operation='stock_void' AND c.status='approved' AND m.reference_no=CONCAT('VOID-',LPAD(c.id,GREATEST(6,CHAR_LENGTH(c.id)),'0')))");
        $warehouseSql="SELECT m.id AS movement_id,m.source_type,m.source_id,m.product_id,m.bin_id,b.location_id AS actual_warehouse,CASE m.source_type WHEN 'receiving' THEN r.location_id WHEN 'outbound' THEN o.location_id WHEN 'return' THEN ro.location_id WHEN 'audit' THEN ab.location_id WHEN 'adjustment' THEN a.location_id END AS expected_warehouse FROM stock_movements m JOIN bins b ON b.id=m.bin_id LEFT JOIN receivings r ON m.source_type='receiving' AND r.id=m.source_id LEFT JOIN outbounds o ON m.source_type='outbound' AND o.id=m.source_id LEFT JOIN return_cases rc ON m.source_type='return' AND rc.id=m.source_id LEFT JOIN outbounds ro ON ro.id=rc.outbound_id LEFT JOIN audits au ON m.source_type='audit' AND au.id=m.source_id LEFT JOIN bins ab ON ab.id=au.bin_id LEFT JOIN inventory_adjustments a ON m.source_type='adjustment' AND a.id=m.source_id WHERE m.source_type IN ('receiving','outbound','return','audit','adjustment')";
        $add('Original document warehouse versus posted bin',"SELECT * FROM ($warehouseSql) w WHERE expected_warehouse IS NULL OR expected_warehouse<>actual_warehouse");
        $add('Cancelled posted documents without approved stock void',"SELECT x.kind,x.record_id FROM (SELECT 'receiving' AS kind,id AS record_id FROM receivings WHERE status='cancelled' AND posted_at IS NOT NULL UNION ALL SELECT 'outbound',id FROM outbounds WHERE status='cancelled' AND dispatched_at IS NOT NULL UNION ALL SELECT 'return',id FROM return_cases WHERE status='cancelled' AND posted_at IS NOT NULL UNION ALL SELECT 'audit',id FROM audits WHERE status='cancelled' AND approved_at IS NOT NULL UNION ALL SELECT 'adjustment',id FROM inventory_adjustments WHERE status='cancelled' AND posted_at IS NOT NULL) x WHERE NOT EXISTS(SELECT 1 FROM cancellation_requests c WHERE c.record_type=x.kind AND $recordVoidMatch AND c.status='approved' AND c.operation='stock_void')");
        $add('Multiple approved stock voids for one source',"SELECT record_type,record_id,COUNT(*) AS approved_count FROM cancellation_requests WHERE operation='stock_void' AND status='approved' GROUP BY record_type,record_id HAVING COUNT(*)>1");
        $catalog=rs8_cancel_catalog();$voidProblems=[];$voidCount=0;
        foreach(all("SELECT * FROM cancellation_requests WHERE operation='stock_void' AND status='approved' ORDER BY id") as $c){
            try{
                $kind=(string)$c['record_type'];
                if(!isset($catalog[$kind]))throw new RuntimeException('Unsupported source type.');
                $row=one('SELECT * FROM '.$catalog[$kind]['table'].' WHERE id=?',[(int)$c['record_id']]);
                if(!$row)throw new RuntimeException('Missing original record.');
                if($batchReady&&$kind==='adjustment'&&(int)($row['batch_id']??0)===(int)$row['id']){
                    $members=all('SELECT * FROM inventory_adjustments WHERE batch_id=? ORDER BY id',[(int)$row['id']]);
                    rs8_adjustment_group_validate($members,(int)$row['id']);
                    foreach($members as $member)rs8_v708_verify_approved_void(array_replace($c,['record_id'=>$member['id']]),$member);
                }else rs8_v708_verify_approved_void($c,$row);
            }catch(RuntimeException $e){
                if($e instanceof PDOException)throw $e;
                $voidCount++;
                if(count($voidProblems)<25)$voidProblems[]=['request_id'=>$c['id'],'source_type'=>$c['record_type'],'record_id'=>$c['record_id'],'issue'=>$e->getMessage()];
            }
        }
        $results[]=['label'=>'Approved voids and record-only evidence','count'=>$voidCount,'rows'=>$voidProblems];
        if(rs8_replacement_schema_ready()){
            $add('Receipt revision linkage and active document protection',"SELECT d.id AS receipt_id,d.direction,d.record_id,d.supersedes_id,d.active_slot FROM receipt_documents d LEFT JOIN receipt_documents prev ON prev.id=d.supersedes_id LEFT JOIN receipt_documents successor ON successor.supersedes_id=d.id WHERE (d.active_slot IS NULL AND successor.id IS NULL) OR (d.active_slot IS NOT NULL AND (d.active_slot<>1 OR successor.id IS NOT NULL)) OR (d.supersedes_id IS NOT NULL AND (prev.id IS NULL OR prev.id>=d.id OR prev.direction<>d.direction OR prev.location_id<>d.location_id OR prev.active_slot IS NOT NULL))");
        }
        $add('Multiple active audits in the same bin',"SELECT bin_id,COUNT(*) AS active_audits FROM audits WHERE status IN ('counting','investigating','pending_approval','approved') GROUP BY bin_id HAVING COUNT(*)>1");
        $add('Multiple active return cases for one dispatch',"SELECT outbound_id,COUNT(*) AS active_cases FROM return_cases WHERE status NOT IN ('posted','cancelled') GROUP BY outbound_id HAVING COUNT(*)>1");
        $add('Duplicate active receiving references',"SELECT location_id,UPPER(TRIM(expected_ref)) AS document_ref,COUNT(*) AS copies FROM receivings WHERE status<>'cancelled' GROUP BY location_id,UPPER(TRIM(expected_ref)) HAVING COUNT(*)>1");
        $add('Duplicate active releasing references',"SELECT location_id,UPPER(TRIM(request_ref)) AS document_ref,COUNT(*) AS copies FROM outbounds WHERE status<>'cancelled' AND request_ref IS NOT NULL AND TRIM(request_ref)<>'' GROUP BY location_id,UPPER(TRIM(request_ref)) HAVING COUNT(*)>1");
        return $results;
    });
}
