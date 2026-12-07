<?php
declare(strict_types=1);
function scalar(string $sql,array $args=[]):int{return str_contains($sql,'STATISTICS')?1:2;}
function scope_condition(string $col):string{return $col.' IN (3)';}
function rs8_filter_window(array $input):array{return ['mode'=>'all','from'=>'','to'=>'','end_exclusive'=>''];}
function admin_all_locations():bool{return true;}
function warehouse_options():array{return [['id'=>3,'name'=>'OPC']];}
function all(string $sql,array $params=[]):array{return [];}
require __DIR__.'/../app/reports_v668.php';
function ok752(bool $v,string $s):void{if(!$v)throw new RuntimeException($s);}
$from=rs8_history_from_sql();
ok752(substr_count($from,'UNION ALL')===6,'Physical rows plus receiving and outbound audit events');
ok752(str_contains($from,"a.action IN ('receiving_cancelled','transaction_record_voided')"),'Unposted and record-only receiving');
ok752(str_contains($from,"a.action IN ('request_cancelled','transaction_record_voided','dr_void_after_dispatch')"),'Unposted and document-only release');
ok752(str_contains($from,"vm.movement_type='void_reversal'")&&str_contains($from,"vr.movement_type='void_reversal'")&&str_contains($from,"vo.movement_type='void_reversal'"),'No extra stock-void event when linked reversal exists');
foreach(['sb.location_id','r.location_id','o.location_id'] as $scope)ok752(str_contains($from,$scope.' IN (3)'),'Every branch scoped');
ok752(str_contains($from,'rl.product_id,rb.id,0,')&&str_contains($from,'ol.product_id,ob.id,0,'),'No quantity effect from cancellation events');
$spec=rs8_export_spec('ledger',['movement_type'=>'cancelled','search'=>'IF005228']);
ok752(str_contains($spec['sql'],rs8_history_cancellation_sql()),'Filter cancelled source, reversal and event');
ok752(str_contains($spec['sql'],'CASE WHEN m.history_is_event=1 THEN NULL ELSE'),'No invented running balances for audit events');
ok752($spec['params']===['IF005228'],'Literal search remains bound');
ok752(rs8_history_movement_label(['movement_type'=>'receipt','source_status'=>'cancelled'])==='receipt (cancelled source)','Original receipt retained');
ok752(rs8_history_movement_label(['movement_type'=>'void_reversal'])==='Stock void reversal','Actual reversal');
ok752(rs8_history_movement_label(['movement_type'=>'document_void'])==='Document void (stock retained)','Document-only void');
$row=['ledger_document_date'=>'2026-12-02','has_document_date'=>1,'created_at'=>'2026-12-02 11:00:00','movement_type'=>'cancelled','official_ref'=>'IF005228','original_ref'=>'IF005228','name'=>'Test','warehouse'=>'OPC','bin'=>'MAIN','bin_condition'=>null,'qty_change'=>0,'effective_qty'=>0,'posted_item_balance'=>null,'posted_bin_balance'=>null,'final_item_balance'=>null,'final_bin_balance'=>null,'full_name'=>'Admin','notes'=>'Cancelled before posting','movement_id'=>12,'source_type'=>'receiving','source_module'=>'Receiving','source_id'=>25,'reference_no'=>'INB-000025','history_is_event'=>1,'source_status'=>'cancelled'];
$out=($spec['transform'])($row);
ok752($out[8]===0 && $out[9]===null && $out[10]===null && $out[13]==='' && $out[20]==='Receiving','Export does not misrepresent audit event as a stock movement');
echo "PASS: cancellation history SQL, scope, original rows, zero effect, no duplicate reversal and export mapping.\n";
