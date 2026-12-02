<?php
declare(strict_types=1);
require_role('admin');
$tab=(string)($_GET['tab']??'upgrades');
if (!in_array($tab,['upgrades','reset','timezone','integrity','documents'],true)) $tab='upgrades';
$statuses=rs8_maintenance_statuses();
$installed=array_filter($statuses,static fn($s)=>$s['state']==='installed');
$remaining=array_filter($statuses,static fn($s)=>$s['state']!=='installed');
$installedCount=count($installed);
$allCount=count($statuses);
?>
<section class="card rs8-maint-hero">
  <div class="rs8-maint-hero-title">
    <span class="rs8-maint-symbol" aria-hidden="true">&#9881;</span>
    <div><div class="eyebrow">ADMINISTRATION / SYSTEM CONTROLS</div><h2>System Maintenance</h2><p>Database upgrades, migration status and protected inventory reset in one administrator-only workspace. No operation runs just by opening this page.</p></div>
  </div>
  <div class="rs8-maint-hero-stats"><div><strong><?=$installedCount?> / <?=$allCount?></strong><span>Migrations installed</span></div></div>
</section>
<nav class="rs8-maint-tabs" aria-label="System maintenance sections">
  <a href="<?=h(url('system_maintenance',['tab'=>'upgrades']))?>" class="rs8-maint-tab <?=$tab==='upgrades'?'is-active':''?>" <?=$tab==='upgrades'?'aria-current="page"':''?>><span aria-hidden="true">&#9881;</span><span>Database Upgrades<small>Status and manual migration controls</small></span><?php if($remaining):?><span class="rs8-maint-count"><?=count($remaining)?></span><?php endif;?></a>
  <a href="<?=h(url('system_maintenance',['tab'=>'reset']))?>" class="rs8-maint-tab <?=$tab==='reset'?'is-active':''?>" <?=$tab==='reset'?'aria-current="page"':''?>><span aria-hidden="true">&#9888;</span><span>System Data Reset<small>Clear operational records safely</small></span></a>
  <a href="<?=h(url('system_maintenance',['tab'=>'timezone']))?>" class="rs8-maint-tab <?=$tab==='timezone'?'is-active':''?>" <?=$tab==='timezone'?'aria-current="page"':''?>><span aria-hidden="true">&#9201;</span><span>Timezone Check<small>Verify PHP, MySQL and dated tables</small></span></a>
  <a href="<?=h(url('system_maintenance',['tab'=>'integrity']))?>" class="rs8-maint-tab <?=$tab==='integrity'?'is-active':''?>" <?=$tab==='integrity'?'aria-current="page"':''?>><span aria-hidden="true">&#10003;</span><span>Inventory Integrity<small>Read-only stock and void reconciliation</small></span></a>
  <a href="<?=h(url('system_maintenance',['tab'=>'documents']))?>" class="rs8-maint-tab <?=$tab==='documents'?'is-active':''?>" <?=$tab==='documents'?'aria-current="page"':''?>><span aria-hidden="true">&#128196;</span><span>Document Storage<small>Check missing source files</small></span></a>
</nav>
<?php if($tab==='documents'):?>
  <?php require __DIR__.'/document_storage.php';?>
<?php elseif($tab==='integrity'):?>
  <?php require __DIR__.'/inventory_integrity.php';?>
<?php elseif($tab==='timezone'):?>
  <?php require __DIR__.'/timezone_status.php';?>
<?php elseif($tab==='reset'):?>
  <section class="rs8-maint-reset-context"><p><strong>Separate destructive action.</strong> Database upgrades do not reset records. The reset below still requires an external backup, count review, exact confirmation phrase and current Admin password.</p></section>
  <?php require __DIR__.'/system_reset.php';?>
<?php else:
  $catalogScripts=array_column(rs8_maintenance_migrations(),'script');
  $unregistered=array_filter(array_map('basename',glob(dirname(__DIR__).'/upgrade_v*.php')?:[]),static fn($filename)=>!in_array($filename,$catalogScripts,true));
?>
<section class="card rs8-maint-intro">
  <div class="card-head"><div><h3>Database Upgrades &amp; Migrations</h3><p>Run only the next pending upgrade. Already-installed versions are shown for reference.</p></div><span class="pill neutral">ADMIN ONLY</span></div>
  <div class="alert warning"><strong>Backup first:</strong> Download and verify a recent MySQL database backup and the complete <code>storage/</code> folder. Some MySQL DDL statements commit automatically and cannot be automatically rolled back. Use staging before production.</div>
  <p class="note">Every migration requires a new password confirmation and your explicit permission. The server checks prerequisites again immediately before execution. Opening the page never runs SQL upgrades.</p>
</section>
<?php if($unregistered):?><div class="alert error" role="alert">One or more upgrade files are not yet registered in this System Maintenance release. Do not execute them manually; contact your developer for an updated reviewed registry.</div><?php endif;?>
<?php if(!$remaining):?>
  <div class="alert success"><strong>All <?=$allCount?> database migrations are installed.</strong> No upgrade action is required. Continue using Receiving, Releasing, Products and Current Stocks normally.</div>
<?php else:?>
  <div class="alert warning"><strong><?=count($remaining)?> migration<?=count($remaining)===1?'':'s'?> still need attention.</strong> Complete the first actionable upgrade before attempting later versions.</div>
<?php endif;?>
<div class="rs8-maint-list">
<?php foreach($remaining as $key=>$migration):?>
  <section class="card rs8-maint-upgrade <?=$migration['state']==='pending'?'rs8-maint-next':''?>" id="migration-<?=h($key)?>">
    <div class="rs8-maint-upgrade-heading"><div class="rs8-maint-upgrade-icon" aria-hidden="true">&#8634;</div><div class="rs8-maint-upgrade-body"><h3><?=h($migration['version'].' — '.$migration['title'])?></h3><p><?=h($migration['description'])?></p></div>
      <span class="rs8-maint-status <?=$migration['state']==='pending'?'rs8-maint-status-pending':'rs8-maint-status-blocked'?>"><?=h($migration['state']==='pending'?'Action Required':($migration['state']==='blocked'?'Waiting':'Unavailable'))?></span></div>
    <?php if($migration['state']==='pending'): ?>
    <form class="rs8-maint-run" action="index.php" method="post" autocomplete="off" data-maintenance-upgrade="<?=h($key)?>">
      <?=csrf()?><input type="hidden" name="action" value="maintenance_migration_run"><input type="hidden" name="migration_key" value="<?=h($key)?>"><input type="hidden" name="return_to" value="index.php?page=system_maintenance&amp;tab=upgrades">
      <div class="rs8-maint-fields">
        <label class="rs8-maint-check"><input type="checkbox" name="backup_complete" value="yes" required><span>I have downloaded and verified recent MySQL and storage/ backups.</span></label>
        <label class="rs8-maint-check"><input type="checkbox" name="migration_authorized" value="yes" required><span>I authorize ONLY this <?=h($migration['version'])?> database upgrade. I understand it may modify database tables or indexes, but must not reset inventory data.</span></label>
        <label class="field rs8-maint-password"><span>Confirm current Admin password</span><input name="admin_password" type="password" autocomplete="current-password" required maxlength="256" placeholder="Enter your password"></label>
      </div>
      <div class="rs8-maint-run-bottom"><button type="submit" class="btn primary">Run <?=h($migration['version'])?> Upgrade</button><span class="note">Only this version will run. You will return here for the result.</span></div>
    </form>
    <?php elseif($migration['state']==='blocked'):?>
      <p class="rs8-maint-dependency">Complete the earlier pending upgrade first. No changes have been made.</p>
    <?php else:?>
      <p class="rs8-maint-dependency">Unable to verify this version. Check your live MySQL connection and PHP error logs before proceeding.</p>
    <?php endif;?>
  </section>
<?php endforeach;?>
<?php if($installed): ?>
<details class="rs8-maint-disclosure" <?=$remaining?'':'open'?>>
  <summary><span aria-hidden="true">&#10003;</span><strong>Installed / Verified Migrations (<?=count($installed)?>)</strong><span class="rs8-maint-show">Show details &#9662;</span></summary>
  <div class="rs8-maint-disclosure-items">
  <?php foreach($installed as $key=>$migration):?>
    <section class="card rs8-maint-upgrade" id="migration-<?=h($key)?>"><div class="rs8-maint-upgrade-heading"><div class="rs8-maint-upgrade-icon" aria-hidden="true">&#10003;</div><div class="rs8-maint-upgrade-body"><h3><?=h($migration['version'].' — '.$migration['title'])?></h3><p><?=h($migration['description'])?></p></div><span class="rs8-maint-status rs8-maint-status-installed">Installed</span></div></section>
  <?php endforeach;?></div>
</details>
<?php endif;?>
</div>
<section class="card rs8-maint-help"><h3>About System Maintenance</h3><p>Existing migration scripts are administered from this page. Direct upgrade URLs redirect here for administrators, and direct POST requests are refused. A future migration must be reviewed and registered before it appears in this list. The <strong>System Data Reset</strong> tab is separate and never runs during database upgrades.</p></section>
<?php endif;?>
