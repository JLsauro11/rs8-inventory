<?php
declare(strict_types=1);
require_once __DIR__.'/../app/cancellation_queue_v703.php';
function cq_check(bool $ok,string $message): void {
    if(!$ok)throw new RuntimeException($message);
}
$catalog=['receiving'=>[],'outbound'=>[]];
$warehouses=[2=>'Warehouse OPC'];
$f=rs8_cq_filters([], $catalog,$warehouses,true);
cq_check($f['cq_page']===1&&$f['cq_size']===10&&$f['cq_sort']==='pending','Default pending-first pagination');
$f=rs8_cq_filters(['cq_status'=>'approved','cq_type'=>'receiving','cq_warehouse'=>'2','cq_operation'=>'stock_void','cq_basis'=>'reviewed','cq_from'=>'2026-11-30','cq_to'=>'2026-11-01','cq_search'=>"DR_5%!",'cq_size'=>'25','cq_page'=>'4'],$catalog,$warehouses,true);
cq_check($f['cq_from']==='2026-11-01'&&$f['cq_to']==='2026-11-30','Date range normalized');
[$sql,$args]=rs8_cq_where($f,true);
cq_check(substr_count($sql,'?')===count($args),'SQL placeholder count');
cq_check(str_contains($sql,'c.reviewed_at>=?')&&str_contains($sql,'c.reviewed_at<=?'),'Reviewed date range');
cq_check($args===['approved','receiving',2,'stock_void','2026-11-01 00:00:00','2026-11-30 23:59:59','%DR!_5!%!!%'],'Bound values and escaped LIKE wildcards');
$f=rs8_cq_filters(['cq_status'=>'bad','cq_type'=>'unknown','cq_warehouse'=>'99','cq_size'=>'9999','cq_page'=>['1'],'cq_from'=>'2026-02-30','cq_operation'=>'stock_void'],$catalog,$warehouses,false);
cq_check($f['cq_warehouse']===0&&$f['cq_type']===''&&$f['cq_status']===''&&$f['cq_size']===10&&$f['cq_page']===1&&$f['cq_from']===''&&$f['cq_operation']==='','Reject invalid values and missing migration filters');
$f=rs8_cq_filters(['cancellation'=>'23','cq_status'=>'approved','cq_page'=>'8','cq_search'=>'different'],$catalog,$warehouses,true);
cq_check($f['cq_status']===''&&$f['cq_page']===1&&$f['cq_search']===''&&rs8_cq_where($f,true)===['c.id=?',[23]],'Exact request overrides list filters');
cq_check(rs8_cq_date('2024-02-29')==='2024-02-29'&&rs8_cq_date('2026-02-29')==='','Calendar validation');
echo "PASS: cancellation queue defaults, filters, dates, pagination, LIKE escaping, and direct request focus.\n";
