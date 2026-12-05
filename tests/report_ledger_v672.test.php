<?php
declare(strict_types=1);
/** No live DB required; checks all-row query, original references and historical balances. */
function rs8_filter_window(array $in): array {return ['mode'=>'all','to'=>'','from'=>'','end_exclusive'=>''];}
function scope_condition(string $column):string{return '1=1';}
function admin_all_locations():bool{return true;}
function scalar(string $sql,array $args=[]):int{return str_contains($sql,'STATISTICS')?1:2;}
function warehouse_options():array{return [['id'=>3,'name'=>'BULACAN_WH1']];}
class FakeStatement {
    public int $index=0;
    public function execute(array $params):void {}
    public function fetch(int $mode=0):array|false {if($this->index>=225)return false;return ['n'=>++$this->index];}
    public function closeCursor():void {}
}
class FakeDb {public function prepare(string $sql):FakeStatement{return new FakeStatement();}}
function db(): FakeDb {return new FakeDb();}
function all(string $sql,array $params=[]):array{return [];}
require __DIR__.'/../app/reports_v668.php';
function ok(bool $condition,string $description):void{if(!$condition)throw new RuntimeException($description);}
foreach([50,100,200] as $n)ok(rs8_ledger_page_size(['rows'=>(string)$n])===$n,'Must allow '.$n.' rows');
ok(rs8_ledger_page_size(['rows'=>'999'])===50,'Invalid size defaults to 50');
ok(rs8_ledger_bin_type(['bin_type'=>'for_packaging'])==='for_packaging','Packaging filter');
ok(rs8_ledger_bin_type(['bin_type'=>'hold'])==='','Retired storage excluded from active filter');
ok(rs8_ledger_bin_type(['bin_type'=>'bad sql'])==='','Invalid condition rejected');
$spec=rs8_export_spec('ledger',['bin_type'=>'available','bin_id'=>'7','rows'=>'50','history_view'=>'full']);
ok(str_contains($spec['sql'],'FROM receipt_documents'),'Original scanned reference must be displayed');
ok(str_contains($spec['sql'],'final_item_balance'),'Warehouse item balance must be included');
ok(str_contains($spec['sql'],'final_bin_balance'),'Historical bin balance must be included');
ok(str_contains($spec['sql'],'ORDER BY COALESCE(m.document_date,DATE(m.created_at)) ASC'),'Oldest document date first');
ok(str_contains($spec['sql'],"CASE WHEN m.movement_type='opening_balance' THEN 0 ELSE 1 END ASC,m.created_at ASC,m.id ASC"),'Opening balance first within date, then immutable posting timestamp and ID');
ok(str_contains($spec['sql'],'COALESCE(prior.document_date,DATE(prior.created_at))'),'Running balance uses the same document date');
ok($spec['columns'][0][0]==='Document Date' && $spec['columns'][1][0]==='Posted Date / Time','Both dates exported');
ok(str_contains($spec['sql'],'b.type=?') && str_contains($spec['sql'],'m.bin_id=?'),'Bin filters in SQL');
ok(!preg_match('/ORDER BY m\.created_at ASC,m\.id ASC\s+LIMIT\s+/i',$spec['sql']),'Export must not LIMIT movement rows');
$fake=['sql'=>'SELECT n FROM sample','params'=>[],'transform'=>static fn(array $r):array=>[$r['n']]];
$results=iterator_to_array(rs8_export_report_rows($fake),false);
ok(count($results)===225 && $results[224][0]===225,'Export retains all 225 matching records, not just the 50 displayed');
echo "PASS: v6.72 historical references, balances, bin filters, oldest-first order and 225-row export.\n";
