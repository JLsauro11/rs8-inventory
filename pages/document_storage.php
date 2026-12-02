<?php
declare(strict_types=1);
require_role('admin');
$groups=[
    ['label'=>'Supporting documents','directory'=>'uploads','endpoint'=>'download.php','ready'=>true,'query'=>'SELECT id,stored_name AS stored,original_name AS filename,byte_size AS bytes,NULL AS sha,mime_type AS mime FROM attachments ORDER BY id'],
    ['label'=>'Product verification originals','directory'=>'uploads','endpoint'=>'intake_document.php','ready'=>rs8_intake_schema_ready(),'query'=>'SELECT id,document_stored AS stored,document_name AS filename,document_size AS bytes,document_sha AS sha,document_mime AS mime FROM product_intake_drafts ORDER BY id'],
    ['label'=>'Opening stock archives','directory'=>'opening_imports','endpoint'=>'opening_source.php','ready'=>opening_schema_ready(),'query'=>'SELECT id,stored_file AS stored,source_filename AS filename,NULL AS bytes,source_sha256 AS sha,NULL AS mime FROM opening_balances ORDER BY id'],
    ['label'=>'Product import archives','directory'=>'product_imports','endpoint'=>'product_source.php','ready'=>bulk_schema_ready(),'query'=>'SELECT id,stored_file AS stored,source_filename AS filename,NULL AS bytes,source_sha256 AS sha,NULL AS mime FROM product_bulk_imports ORDER BY id'],
];
$run=($_GET['run']??'')==='1';
$reports=[];
if($run){
    foreach($groups as $group){
        $report=['label'=>$group['label'],'checked'=>0,'issues'=>0,'samples'=>[],'error'=>''];
        if(!$group['ready']){$report['error']='Complete the earlier database upgrade for this document type.';$reports[]=$report;continue;}
        try{
            foreach(all($group['query']) as $r){
                $report['checked']++;
                $state=rs8_source_inspect($group['directory'],(string)$r['stored'],$r['sha']===null?null:(string)$r['sha'],$r['bytes']===null?null:(int)$r['bytes'],$r['mime']===null?null:(string)$r['mime'],null,false)['state'];
                if($state==='ready')continue;
                $report['issues']++;
                if(count($report['samples'])<30)$report['samples'][]=['id'=>(int)$r['id'],'filename'=>$r['filename'],'stored'=>$r['stored'],'state'=>$state,'endpoint'=>$group['endpoint'],'directory'=>$group['directory']];
            }
        }catch(Throwable $e){error_log('RS8 document storage check: '.get_class($e));$report['error']='This check could not complete. Review the server error log.';}
        $reports[]=$report;
    }
}
?>
<section class="card rs8-document-storage">
  <div class="card-head"><div><h3>Document Storage Check</h3><p>Admin-only &middot; read-only filesystem check</p></div></div>
  <div class="info-panel">Source files are stored separately from the database, in private <code>storage/uploads</code>, <code>storage/opening_imports</code> and <code>storage/product_imports</code>. Preserve these folders during every deployment. This check counts stored references, not unique physical files; shared draft/transaction files may appear twice.</div>
  <p class="note">The report checks file presence, readability, metadata and saved size where available. Opening an individual source also validates its saved checksum when available and document format. Nothing is automatically restored, overwritten or deleted.</p>
  <div class="action-row"><a class="btn primary" href="<?=h(url('system_maintenance',['tab'=>'documents','run'=>'1']))?>">Run document storage check</a></div>
  <?php if($run):foreach($reports as $report):?>
    <details class="rs8-storage-group" <?=$report['issues']||$report['error']!==''?'open':''?>>
      <summary><strong><?=h($report['label'])?></strong><span class="pill <?=$report['error']!==''||$report['issues']?'warning':'success'?>"><?=$report['error']!==''?'Incomplete':number_format($report['issues']).' issue(s) / '.number_format($report['checked'])?></span></summary>
      <?php if($report['error']!==''):?><p class="alert warning"><?=h($report['error'])?></p><?php endif;?>
      <?php if($report['samples']):?><p class="note">Showing up to 30 affected records. Open the source to see recovery options. Files without an original checksum must be restored from the storage backup, not replaced with a new file.</p>
      <div class="table-wrap"><table class="no-card-table"><thead><tr><th>Record</th><th>Original file</th><th>Stored file</th><th>Issue</th><th>Action</th></tr></thead><tbody>
      <?php foreach($report['samples'] as $r):?><tr><td>#<?=(int)$r['id']?></td><td><?=h($r['filename'])?></td><td><?=h('storage/'.$r['directory'].'/'.$r['stored'])?></td><td><?=h(rs8_source_state_label($r['state']))?></td><td><a class="btn secondary small-btn" target="_blank" rel="noopener" href="<?=h($r['endpoint'].'?id='.$r['id'].($r['directory']==='uploads'?'&view=1':''))?>">Open / recover</a></td></tr><?php endforeach;?>
      </tbody></table></div><?php elseif($report['error']===''):?><p class="note">No missing or unreadable files detected by this basic check.</p><?php endif;?>
    </details>
  <?php endforeach;endif;?>
</section>
