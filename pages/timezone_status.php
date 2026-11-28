<?php
declare(strict_types=1);
require_role('admin');
require_once dirname(__DIR__).'/app/timezone_diagnostics.php';
$tzReport = null; $tzError = null;
try { $tzReport = rs8_timezone_diagnostics(); }
catch (Throwable $e) {
    error_log('RS8 timezone diagnostics: '.get_class($e));
    $tzError = 'Could not read the database timezone and date columns. Check the database connection / error logs.';
}
?>
<section class="card">
  <div class="card-head"><div><h3>Database Date &amp; Time Verification</h3><p>Read-only admin diagnostic for Receiving, Releasing, stock movements, approvals and other timestamped tables.</p></div><span class="tag">PHILIPPINE TIME</span></div>
  <?php if ($tzError): ?>
  <div class="alert error" role="alert"><?=h($tzError)?></div>
  <?php else: ?>
  <div class="alert <?=$tzReport['pass']?'success':'error'?>" role="status"><b><?=$tzReport['pass']?'PHP and MySQL clocks are synchronized.':'Timezone verification failed.'?></b> Database sessions should use <?=h($tzReport['offset'])?> for <?=h($tzReport['zone'])?>. PHP configuration alone does not change MySQL timestamps.</div>
  <div class="table-wrap"><table><thead><tr><th>Clock / setting</th><th>Value</th></tr></thead><tbody>
    <tr><td>PHP timezone</td><td><b><?=h($tzReport['zone'])?> (<?=h($tzReport['offset'])?>)</b></td></tr>
    <tr><td>PHP current time</td><td><?=h($tzReport['php_now'])?> PHT</td></tr>
    <tr><td>MySQL session timezone</td><td><b><?=h($tzReport['session_zone'])?></b></td></tr>
    <tr><td>MySQL NOW()</td><td><?=h($tzReport['db_now'])?> PHT</td></tr>
    <tr><td>MySQL UTC_TIMESTAMP()</td><td><?=h($tzReport['utc_now'])?> UTC</td></tr>
    <tr><td>MySQL global default (reference only)</td><td><?=h($tzReport['global_zone'])?></td></tr>
  </tbody></table></div>
  <p class="note">MySQL's global/server default does not need to be changed. Each RS8 application connection explicitly uses the configured PHP timezone offset. All DATETIME <code>DEFAULT CURRENT_TIMESTAMP</code> and <code>NOW()</code> writes will follow it.</p>
</section>
<section class="card">
  <div class="card-head"><div><h3>Created time across every database table</h3><p>Newest stored value per table with a <code>created_at</code> DATETIME column, without editing historical data.</p></div><span class="tag"><?=count($tzReport['samples'])?> TABLES</span></div>
  <div class="table-wrap"><table><thead><tr><th>Table</th><th>Latest stored created_at</th><th>If that historical value was UTC (+8h)</th></tr></thead><tbody>
    <?php foreach ($tzReport['samples'] as $row): ?>
    <tr><td class="mono"><?=h($row['table'])?></td><td class="nowrap"><?=h($row['stored'] ?? 'No records')?></td><td class="nowrap"><?=h($row['if_old_utc'] ?? '—')?></td></tr>
    <?php endforeach; ?>
    <?php if (!$tzReport['samples']): ?><tr><td colspan="3" class="empty">No created_at DATETIME columns found.</td></tr><?php endif; ?>
  </tbody></table></div>
  <div class="alert warning"><strong>Important for old records:</strong> The right-hand column is an illustration only; it is not an automatic correction. A value already created in PHT must not receive another +8 hours. Old records written when MySQL was UTC will remain unchanged until a separately reviewed, backed-up data correction is performed.</div>
</section>
<section class="card">
  <div class="card-head"><div><h3>All timestamp columns (schema audit)</h3><p>Includes created, updated, submitted, approved, posted, dispatched, deleted, login and other date/time fields. DATE-only business document dates are excluded.</p></div><span class="tag"><?=count($tzReport['columns'])?> COLUMNS</span></div>
  <div class="table-wrap"><table><thead><tr><th>Database table</th><th>Column</th><th>MySQL type</th><th>Default</th><th>Extra</th></tr></thead><tbody>
    <?php foreach ($tzReport['columns'] as $c): ?>
    <tr><td class="mono"><?=h($c['TABLE_NAME'])?></td><td class="mono"><?=h($c['COLUMN_NAME'])?></td><td><?=h(strtoupper((string)$c['DATA_TYPE']))?></td><td><?=h($c['COLUMN_DEFAULT'] ?? '—')?></td><td><?=h($c['EXTRA'] ?: '—')?></td></tr>
    <?php endforeach; ?>
    <?php if (!$tzReport['columns']): ?><tr><td colspan="5" class="empty">No timestamped columns found.</td></tr><?php endif; ?>
  </tbody></table></div>
</section>
<?php endif;?>
