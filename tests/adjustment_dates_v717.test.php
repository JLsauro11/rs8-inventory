<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/adjustments.php';
require dirname(__DIR__).'/app/workflow_integrity_v718.php';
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
// Exercise the real draft insert using a fixture database and two products.
$GLOBALS['fixture_writes']=[];$GLOBALS['fixture_id']=0;$GLOBALS['fixture_events']=[];
function assert_bin(int $id): array {return ['location_id'=>7,'type'=>'available'];}
function assert_active_product(int $id): array {return ['id'=>$id,'name'=>'Fixture item'];}
function one(string $sql,array $params=[]): ?array {return null;}
function lock_stock(int $product,int $bin): int {return 20;}
function reservation(int $product,int $bin): int {return 0;}
function q(string $sql,array $params=[]): void {
    $GLOBALS['fixture_writes'][]=[$sql,$params];
    if(str_starts_with($sql,'INSERT INTO inventory_adjustments'))$GLOBALS['fixture_id']++;
}
function db(): object {return new class {function lastInsertId(): string {return (string)$GLOBALS['fixture_id'];}};}
function u_id(): int {return 9;}
function docno(string $prefix,int $id): string {return $prefix.'-'.$id;}
function audit_event(string $action,string $type,int $id,string $details): void {$GLOBALS['fixture_events'][]=$details;}
$a=rs8_adjustment_draft_locked(7,2,100,15,'Verified test count',20,$dates);
$b=rs8_adjustment_draft_locked(7,2,101,23,'Verified test count',20,$dates);
ck($a===1&&$b===2,'separate adjustment records for each item');
$inserts=array_values(array_filter($GLOBALS['fixture_writes'],fn($w)=>str_starts_with($w[0],'INSERT INTO inventory_adjustments')));
ck(count($inserts)===2,'both items have individual inserts');
foreach($inserts as [$sql,$params]){
    ck(str_contains($sql,'created_by,document_date,creation_date')&&substr_count($sql,'?')===count($params),'all business date parameters bound');
    ck(array_slice($params,-2)===array_values($dates),'shared manual dates persisted per item');
    ck(!str_contains($sql,'created_at')&&!str_contains($sql,'posted_at'),'actual system timestamps not supplied by client');
}
ck($inserts[0][1][3]==='short'&&$inserts[0][1][6]===-5,'short variance preserved');
ck($inserts[1][1][3]==='over'&&$inserts[1][1][6]===3,'over variance preserved');
ck(str_contains($GLOBALS['fixture_events'][1],'Document date: 2024-02-29 / Creation date: 2026-12-02'),'audit details retain both dates');
echo 'All adjustment date tests passed.'.PHP_EOL;
