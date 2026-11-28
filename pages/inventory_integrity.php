<?php
require_role('admin');
$report=null;$problem='';
if(($_GET['run']??'')==='1'){
    try{$report=rs8_v708_integrity_report();}
    catch(Throwable $e){error_log('RS8 integrity check: '.$e->getMessage());$problem=$e instanceof PDOException?'Database check could not complete. Inspect the database schema and error log.':$e->getMessage();}
}
?>
<section class="card rs8-integrity">
  <div class="card-head"><div><h3>Inventory Integrity Check</h3><p>All warehouses · consistent database snapshot · read only</p></div><span class="pill neutral">ADMIN ONLY</span></div>
  <p class="note">Compare live bin balances with the posted movement ledger, document quantities, reservations, returns and approved voids. The check never updates, deletes or auto-corrects records. It cannot verify actual physical stocks without supporting evidence.</p>
  <div class="page-actions"><a class="btn primary" href="<?=h(url('system_maintenance',['tab'=>'integrity','run'=>'1']))?>">Run integrity check</a><a class="btn secondary" href="<?=h(url('activity'))?>">Movement History</a></div>
  <?php if($problem!==''):?><p class="alert error" role="alert"><?=h($problem)?></p><?php endif;?>
  <?php if($report!==null):$issues=array_sum(array_column($report,'count'));?>
    <div class="alert <?=$issues?'warning':'success'?>"><strong><?=$issues?number_format($issues).' check finding(s)':'No exceptions detected in these database checks'?></strong><p>Checked <?=h(date('Y-m-d H:i:s'))?>. Findings can overlap; investigate source records before any adjustment.</p></div>
    <?php foreach($report as $check):?><details class="rs8-integrity-check" <?=$check['count']?'open':''?>><summary><strong><?=h($check['label'])?></strong><span class="pill <?=$check['count']?'warning':'success'?>"><?=$check['count']?number_format($check['count']).' finding(s)':'Passed'?></span></summary>
    <?php if($check['rows']):?><p class="note">Showing up to 25 exception records. No data was changed.</p><div class="table-wrap"><table class="no-card-table"><thead><tr><?php foreach(array_keys($check['rows'][0]) as $col):?><th><?=h(ucwords(str_replace('_',' ',$col)))?></th><?php endforeach;?></tr></thead><tbody><?php foreach($check['rows'] as $item):?><tr><?php foreach($item as $val):?><td><?=h((string)($val??'—'))?></td><?php endforeach;?></tr><?php endforeach;?></tbody></table></div><?php else:?><p class="note">No exceptions found by this check.</p><?php endif;?></details><?php endforeach;?>
  <?php else:?><p class="note">Select Run integrity check to scan the database. Large ledgers may take longer; run during a quiet period.</p><?php endif;?>
</section>
