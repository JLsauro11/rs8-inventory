<?php
/** Offline 225-row XLSX/CSV/print fixture, independent of production MySQL. */
declare(strict_types=1);
class RS8FullFakeStatement {
 private int $index=0;
 public function execute(array $params=[]):bool{return true;}
 public function fetch(int $mode):array|false{
  if($this->index>=225)return false;
  $i=++$this->index;
  return ['label'=>'Item '.str_pad((string)$i,4,'0',STR_PAD_LEFT),'quantity'=>$i,'notes'=>$i===3?'=HYPERLINK("http://example.invalid")':'Stock movement'];
 }
 public function closeCursor():bool{return true;}
}
class RS8FullFakeDatabase{public function prepare(string $sql):RS8FullFakeStatement{return new RS8FullFakeStatement();}}
function db():RS8FullFakeDatabase{return new RS8FullFakeDatabase();}
require __DIR__.'/../app/reports_v668.php';
$spec=['sql'=>'SELECT test rows','params'=>[],
 'columns'=>[['Item','text',30],['PCS','number',16],['Notes','text',50]],
 'transform'=>static fn(array $r):array=>[$r['label'],$r['quantity'],$r['notes']],
 'title'=>'Physical Stock Movement Ledger','scope'=>'Authorized warehouse','period'=>'All Time',
 'basename'=>'rs8_225_test'];
$format=$argv[1]??'xlsx';
if($format==='xlsx')rs8_export_xlsx($spec);
if($format==='csv')rs8_export_csv($spec);
if($format==='print')rs8_export_print($spec);
throw new RuntimeException('Unknown fixture format');
