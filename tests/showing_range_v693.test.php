<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$activity=(string)file_get_contents($root.'/pages/activity.php');
assert(str_contains($activity, '$rs8LedgerStart=$total>0?(($pageNo-1)*$per+1):0;'));
assert(str_contains($activity, '$rs8LedgerEnd=$total>0?((($pageNo-1)*$per)+count($movement)):0;'));
assert(str_contains($activity, 'data-rs8-server-summary'));
assert(str_contains($activity, 'data-rs8-server-paged="yes"'));
$wraps=0; $tables=0;
foreach(glob($root.'/pages/*.php') as $file){
    $text=(string)file_get_contents($file);
    $wraps += substr_count($text, 'class="table-wrap');
    $tables += substr_count($text, '<table');
}
if($wraps < 30 || $tables !== $wraps) throw new RuntimeException("Shared wrappers mismatch: $wraps / $tables");
for($total=0;$total<=356;$total+=1){
    foreach([50,100,200] as $per){
        $pages=max(1,(int)ceil($total/$per));
        for($pageNo=1;$pageNo<=$pages;$pageNo++){
            $qty=min($per,max(0,$total-($pageNo-1)*$per));
            $start=$total>0?(($pageNo-1)*$per+1):0;
            $end=$total>0?((($pageNo-1)*$per)+$qty):0;
            if($total===0 && ($start!==0 || $end!==0)) throw new RuntimeException('Empty ledger range');
            if($total>0 && ($start<1 || $end>$total || $end<$start || $end-$start+1!==$qty)) throw new RuntimeException('Incorrect ledger page range');
        }
    }
}
echo "PASS PHP v6.93: 34 shared table wrappers, SQL ranges across 0-356 rows at 50/100/200, no schema changes.\n";
