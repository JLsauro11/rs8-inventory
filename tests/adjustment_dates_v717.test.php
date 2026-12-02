<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/adjustments.php';
function scalar(string $sql,array $params=[]): int {return (int)$GLOBALS['date_columns'];}
function ck(bool $ok,string $message): void {if(!$ok)throw new RuntimeException('FAIL: '.$message);echo 'PASS: '.$message.PHP_EOL;}
function rejects(callable $fn,string $message): void {try{$fn();}catch(InvalidArgumentException $e){ck(true,$message);return;}throw new RuntimeException('FAIL: '.$message);}
$dates=rs8_adjustment_business_dates(['document_date'=>'2024-02-29','creation_date'=>'2026-12-02','created_at'=>'1999-01-01']);
ck($dates===['document_date'=>'2024-02-29','creation_date'=>'2026-12-02'],'valid independent dates; ignores forged audit timestamp');
foreach(['2026-02-29','2026-04-31','0000-01-01','0999-01-01','2026-00-10','2026-1-01','2026-01-01 00:00:00',' 2026-01-01','',null,[],123] as $bad){
    rejects(fn()=>rs8_adjustment_business_date($bad,'Document Date'),'reject invalid input '.json_encode($bad));
}
rejects(fn()=>rs8_adjustment_business_dates(['creation_date'=>'2026-12-02']),'document date is required');
rejects(fn()=>rs8_adjustment_business_dates(['document_date'=>'2026-12-02']),'creation date is required');
ck(rs8_adjustment_date_label(null)==='—','legacy null date stays unknown');
ck(rs8_adjustment_date_label('2024-02-29')==='Feb 29, 2024','date-only display without invented time');
$GLOBALS['date_columns']=0;ck(!rs8_adjustment_dates_schema_ready(),'old schema not ready');
$GLOBALS['date_columns']=1;ck(!rs8_adjustment_dates_schema_ready(),'partial schema not ready');
$GLOBALS['date_columns']=2;ck(rs8_adjustment_dates_schema_ready(),'both nullable DATE columns ready');
echo 'All adjustment date tests passed.'.PHP_EOL;
