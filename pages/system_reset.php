<?php
declare(strict_types=1);
require_role('admin');
$ready=true;
$warning='';
$snapshot=[];$files=[];$storageReport=['missing'=>[],'uncreated'=>[],'fingerprint'=>''];
try {
    $snapshot=rs8_reset_schema_and_counts();
    $storageReport=rs8_reset_storage_report_live();
    $files=$storageReport['files'];
} catch(Throwable $e) {
    $ready=false;$warning=$e->getMessage();
}
$stage=(string)($_GET['stage']??'');
$plan=$_SESSION['rs8_reset_plan']??null;
$confirm=$stage==='confirm' && $ready && is_array($plan) && ($plan['expires']??0)>=time() && ($plan['admin_id']??0)===u_id()
    && hash_equals((string)($plan['counts_fingerprint']??''),(string)($snapshot['fingerprint']??''))
    && hash_equals((string)($plan['files_fingerprint']??''),rs8_reset_file_fingerprint($files))
    && hash_equals((string)($plan['storage_fingerprint']??''),(string)$storageReport['fingerprint'])
    && (int)($plan['missing_evidence_count']??-1)===count($storageReport['missing']);
$keep=rs8_reset_preserved_tables();$delete=rs8_reset_delete_order();
$groups=rs8_reset_display_groups();
?>
<section class="rs8-reset-hero card">
  <div class="rs8-reset-hero-icon" aria-hidden="true">!</div>
  <div><div class="eyebrow">ADMIN ONLY / TEMPORARY MAINTENANCE</div>
    <h2>Reset Inventory Operational Data</h2>
    <p>This starts a fresh inventory while keeping all user accounts, role/warehouse assignments and existing warehouses/bins. No change occurs until the final confirmation.</p>
  </div>
</section>
<?php if(isset($_GET['result']) && $_GET['result']==='complete'):?>
<div class="alert success"><b>Operational reset finished.</b> You can now import a clean Product Master and new beginning balances. Users, warehouses and bins are unchanged.</div>
<?php endif;?>
<?php if(!$ready):?><div class="alert error"><b>Reset disabled for safety.</b> <?=h($warning)?></div><?php endif;?>
<?php if($ready && $storageReport['missing']):?>
<section class="alert warning rs8-reset-missing-evidence" role="status">
  <strong>Missing source documents: <?=number_format(count($storageReport['missing']))?> reference(s).</strong>
  Database metadata points to source files that are no longer present in private storage. <strong>Updating the application cannot restore original files.</strong>
  Restore the files from a verified Hostinger backup before continuing regular transactions. If your intention is to erase all operational history and start fresh, you may continue only after explicitly acknowledging these missing originals and verifying an external backup.
  <details><summary>Show missing file references</summary>
    <ul><?php foreach(array_slice($storageReport['missing'],0,30) as $lost):?>
      <li><code><?=h('storage/'.$lost['directory'].'/'.($lost['name']?:'[no file reference]'))?></code> — <?=h($lost['table'].' #'.$lost['record_id'])?> (<?=h($lost['reason'])?>)</li>
    <?php endforeach;?></ul>
    <?php if(count($storageReport['missing'])>30):?><p>Additional missing references are not shown here. Restore the complete storage backup.</p><?php endif;?>
  </details>
</section>
<?php endif;?>
<?php if($ready && $storageReport['uncreated'] && !$storageReport['missing']):?>
<div class="alert info"><b>Unused storage folders:</b> <?=h(implode(', ',$storageReport['uncreated']))?>. No source documents reference these folders. Opening this page does not create them.</div>
<?php endif;?>
<div class="grid-2 rs8-reset-grid">
  <section class="card rs8-reset-keep">
    <div class="card-head"><div><h3>These records are preserved</h3><p>Exact records, settings and user permissions remain in place.</p></div><span class="tag">KEEP</span></div>
    <?php foreach(['users'=>'Users & Access','user_locations'=>'User warehouse assignments','locations'=>'Warehouses','bins'=>'Storage bins & conditions'] as $table=>$label):?>
    <div class="rs8-reset-counter"><span><?=h($label)?></span><strong><?= $ready?number_format($snapshot['counts'][$table]):'--' ?></strong></div>
    <?php endforeach;?>
    <p class="note">Passwords, employee roles, active/inactive settings, authorized locations, and the five warehouse/bin configurations will not be reset.</p>
  </section>
  <section class="card rs8-reset-remove">
    <div class="card-head"><div><h3>These records will be removed</h3><p>Clears all operational documents, pending approvals, product verification drafts, quantities and historical imports.</p></div><span class="tag">ERASE</span></div>
    <?php foreach($groups as $name=>$tables):$groupCount=0;foreach($tables as $table)$groupCount+=(int)($snapshot['counts'][$table]??0);?>
    <div class="rs8-reset-counter"><span><?=h($name)?></span><strong><?= $ready?number_format($groupCount):'--' ?></strong></div>
    <?php endforeach;?>
    <div class="rs8-reset-counter"><span>Uploaded workbooks and evidence files</span><strong><?= $ready?number_format(count($files)):'--' ?></strong></div>
    <p class="note">Includes pending cancellation requests and unrecognized-product verification drafts. All stock and movement history will be cleared. One system-reset audit event is retained for accountability.</p>
  </section>
</div>
<section class="card rs8-reset-steps">
  <div class="card-head"><div><h3><?= $confirm?'Step 2: Final reset confirmation':'Step 1: Review and verify backup' ?></h3><p>Deleting operational records is permanent unless you can restore a complete database and storage backup.</p></div><span class="tag">HIGH-RISK ACTION</span></div>
  <?php if(!$confirm):?>
    <p>Before continuing, create and verify both backups in Hostinger: <b>MySQL database export</b> and <b>the entire storage/ folder</b>. A backup reference is documentation; this page cannot independently verify that your backups are restorable.</p>
    <form action="index.php" method="post" class="stack-form rs8-reset-form">
      <?=csrf()?><input type="hidden" name="action" value="system_reset_prepare"><input type="hidden" name="return_to" value="index.php?page=system_maintenance&amp;tab=reset">
      <label class="field"><span>Backup file name / backup reference</span><input name="backup_reference" type="text" maxlength="160" minlength="5" placeholder="Example: RS8_DB_BACKUP_2026-10-22.sql" required autocomplete="off"></label>
      <label class="rs8-reset-check"><input type="checkbox" name="backup_confirmed" value="yes" required><span>I have downloaded and checked a recent MySQL backup and storage/ backup.</span></label>
      <label class="rs8-reset-check"><input type="checkbox" name="impact_confirmed" value="yes" required><span>I understand that ALL inventory and operational records will be cleared, including closed documents and evidence. Only Users/Access and Warehouses/Bins will remain; all pending cancellation and product-verification requests will also be erased.</span></label>
      <?php if($storageReport['missing']):?><label class="rs8-reset-check rs8-reset-missing-ack"><input type="checkbox" name="missing_evidence_ack" value="yes" required><span>I reviewed the <?=count($storageReport['missing'])?> missing source-file reference(s), verified an external MySQL/storage backup, and understand this reset will erase the remaining database metadata without recovering these originals.</span></label><?php endif;?>
      <div class="rs8-reset-action-row"><button class="btn danger" type="submit" <?=$ready?'':'disabled'?>>Review final reset details &rarr;</button><a class="btn secondary" href="<?=h(url('dashboard'))?>">Back to Dashboard</a></div>
    </form>
  <?php else:?>
    <div class="alert warning"><strong>Last chance.</strong> This action will erase <?=number_format((int)$snapshot['counts']['products'])?> products and all transactions in the <?=count($delete)?> operational tables. Users, warehouse assignments, warehouses and bins are protected.</div>
    <p><b>Recorded backup reference:</b> <?=h($plan['backup_reference'])?></p>
    <?php if($storageReport['missing']):?><div class="alert warning"><strong>Missing evidence acknowledged in step 1:</strong> <?=count($storageReport['missing'])?> file reference(s). Original files cannot be restored by this reset. The administrator must re-confirm this exception.</div><?php endif;?>
    <form action="index.php" method="post" class="stack-form rs8-reset-form" autocomplete="off">
      <?=csrf()?><input type="hidden" name="action" value="system_reset_execute"><input type="hidden" name="return_to" value="index.php?page=system_maintenance&amp;tab=reset"><input type="hidden" name="reset_token" value="<?=h($plan['token'])?>">
      <label class="field"><span>Type RESET RS8 INVENTORY exactly</span><input type="text" name="exact_phrase" placeholder="RESET RS8 INVENTORY" required pattern="RESET RS8 INVENTORY" autocomplete="off" spellcheck="false"></label>
      <label class="field"><span>Enter your administrator password again</span><input type="password" name="admin_password" required autocomplete="current-password"></label>
      <label class="rs8-reset-check"><input type="checkbox" name="backup_confirmed" value="yes" required><span>I confirm that I have an external database and storage backup that I can restore.</span></label>
      <label class="rs8-reset-check"><input type="checkbox" name="acknowledge" value="yes" required><span>I authorize removal of ALL inventory data and history, preserving only Users/Access and Warehouses/Bins.</span></label>
      <?php if($storageReport['missing']):?><label class="rs8-reset-check rs8-reset-missing-ack"><input type="checkbox" name="missing_evidence_ack" value="yes" required><span>I explicitly authorize the full reset despite <?=count($storageReport['missing'])?> missing source-file reference(s) and accept that the original files cannot be recovered by this action.</span></label><?php endif;?>
      <div class="rs8-reset-action-row"><button type="submit" class="btn danger">Confirm &amp; Reset Inventory Data</button><a class="btn secondary" href="<?=h(url('system_maintenance',['tab'=>'reset']))?>">Cancel reset</a></div>
      <p class="note">Confirmation expires in 10 minutes. If anything changes after the preview, the request will be refused automatically.</p>
    </form>
  <?php endif;?>
</section>
