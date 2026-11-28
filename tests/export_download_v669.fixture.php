<?php
/** Local deterministic export fixture: no database or production data. */
declare(strict_types=1);
class RS8ReportFakeStatement {
    private int $pos=0;
    private array $rows=[
      ['product'=>'RS8 Eco Scooter Synt. Performance 10w-40 1 Liter','qty'=>31550,'status'=>'Healthy'],
      ['product'=>"' =UNSAFE, with \"quoted\" text",'qty'=>-5,'status'=>'Low stock'],
      ['product'=>'Nanomoly Competition Series 10w-50 1 Liter','qty'=>1315,'status'=>'Healthy'],
    ];
    public function execute(array $params=[]):bool{return true;}
    public function fetch(int $mode):array|false{return $this->rows[$this->pos++]??false;}
    public function closeCursor():bool{return true;}
}
class RS8ReportFakeDatabase {public function prepare(string $sql):RS8ReportFakeStatement{return new RS8ReportFakeStatement();}}
function db(): RS8ReportFakeDatabase {return new RS8ReportFakeDatabase();}
require __DIR__.'/../app/reports_v668.php';
$report=[
  'sql'=>'SELECT fake','params'=>[],
  'columns'=>[['Item Description','text',58],['Quantity PCS','number',20],['Status','text',22]],
  'transform'=>static fn(array $row):array=>[$row['product'],$row['qty'],$row['status']],
  'title'=>'Current Stock Report','scope'=>'Bulacan Warehouse 1','period'=>'Current live stock','basename'=>'rs8_test_inventory'
];
if(($argv[1]??'')==='xlsx')rs8_export_xlsx($report);
if(($argv[1]??'')==='csv')rs8_export_csv($report);
throw new RuntimeException('Provide xlsx or csv');
