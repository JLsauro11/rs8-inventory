<?php
/** Offline 12-column ledger export exercising both quantity and free-text cells. */
declare(strict_types=1);
class RS8Excel674FakeStatement {
    private int $row = 0;
    public function execute(array $params=[]): bool {return true;}
    public function fetch(int $mode): array|false {
        if($this->row >= 225)return false;
        ++$this->row;
        return ['n'=>$this->row];
    }
    public function closeCursor(): void {}
}
class RS8Excel674FakeDb {
    public function prepare(string $sql): RS8Excel674FakeStatement {return new RS8Excel674FakeStatement();}
}
function db():RS8Excel674FakeDb{return new RS8Excel674FakeDb();}
require __DIR__.'/../app/reports_v668.php';
$headers=[
    'Date / Time','Movement','Original invoice / source ref','Item Description',
    'Warehouse','Storage bin','Condition','Qty change PCS',
    'Final item balance (warehouse) PCS','Final bin balance PCS','Posted by','Notes'
];
$columns=[];
foreach($headers as $i=>$label)$columns[]=[$label,in_array($i,[7,8,9],true)?'number':'text',in_array($i,[3,11],true)?55:22];
$spec=[
    'sql'=>'SELECT fake','params'=>[], 'columns'=>$columns,
    'transform'=>static function(array $r):array {
        $n=(int)$r['n'];
        return ['2026-11-14 09:40:10','receipt','INV-RS8-TEST-'.str_pad((string)$n,5,'0',STR_PAD_LEFT),
        'RS8 Scooter Oil & Gear 10w - 1 Liter','DEMO_WH1', $n%2?'MAIN':'DAMAGED', $n%2?'available':'damaged',
        $n%2?$n:-$n,14500+$n,2000-$n,'RS8 Admin', $n===7?'=HYPERLINK("https://example.invalid")':'Note & <check>'];
    },
    'title'=>'Physical Stock Movement Ledger',
    'scope'=>'DUMMY DATA ONLY - NOT FROM LIVE INVENTORY','period'=>'Excel compatibility fixture (225 fake records)',
    'basename'=>'rs8_v674_test_ledger'
];
rs8_export_xlsx($spec);
