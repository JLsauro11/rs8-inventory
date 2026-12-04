<?php
declare(strict_types=1);
/**
 * v6.96: read-only, request-scoped stock resolution navigation.
 * A valid Releasing line (release + product + physical bin) is mandatory.
 * No GET action posts, reserves, transfers, adjusts, or changes stock.
 */
function rs8_stock_resolution_v696_context(): ?array {
    $releaseId=filter_var($_GET['resolve_release_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
    $productId=filter_var($_GET['product_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
    $binId=filter_var($_GET['resolve_bin_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
    if(!$releaseId || !$productId || !$binId) return null;
    // Only an existing, authorized product/bin line in the release can carry context.
    $record=one("SELECT o.id,o.status,o.location_id,o.dispatched_at,o.dr_voided,
                    p.name AS product_name,b.code AS source_bin,b.type AS source_type,
                    l.code AS source_warehouse
                 FROM outbounds o
                 JOIN outbound_lines ol ON ol.outbound_id=o.id
                 JOIN products p ON p.id=ol.product_id
                 JOIN bins b ON b.id=ol.bin_id
                 JOIN locations l ON l.id=b.location_id
                 WHERE o.id=? AND ol.product_id=? AND ol.bin_id=? LIMIT 1",
               [$releaseId,$productId,$binId]);
    if(!$record || !(is_role('admin') || in_visible_location((int)$record['location_id'])))return null;
    $pending=rs8_release_pending_editable($record);
    $stock=$pending?(rs8_release_stock_preview($releaseId)[rs8_release_stock_key($productId,$binId)]??null):null;
    return [
        'release_id'=>$releaseId,'product_id'=>$productId,'bin_id'=>$binId,
        'record'=>$record,'stock'=>$stock,'pending'=>$pending,
        'can_manage'=>is_role('admin','warehouse_supervisor','admin_officer')
    ];
}

function rs8_stock_resolution_v696_url(string $page,array $context,string $fragment='',array $extra=[]): string {
    $params=array_merge([
        'product_id'=>(int)$context['product_id'],
        'resolve_release_id'=>(int)$context['release_id'],
        'resolve_bin_id'=>(int)$context['bin_id'],
    ],$extra);
    return url($page,$params).($fragment!==''?'#'.$fragment:'');
}

/** Consistent guided workflow panel on Stocks, Receiving and Adjustments. */
function rs8_stock_resolution_v696_panel(array $context,string $currentPage): string {
    $record=$context['record'];
    $pending=$context['pending'];
    $stock=$context['stock'];
    $canManage=$context['can_manage'];
    $currentPage=in_array($currentPage,['inventory','receivings','adjustments'],true)?$currentPage:'inventory';
    $viewUrl=rs8_stock_resolution_v696_url('inventory',$context,'stock-by-bin');
    $transferUrl=rs8_stock_resolution_v696_url('inventory',$context,'rs8-stock-resolution',['resolve_action'=>'transfer']);
    $receiveUrl=rs8_stock_resolution_v696_url('receivings',$context,'rs8-stock-resolution');
    $adjustUrl=rs8_stock_resolution_v696_url('adjustments',$context,'rs8-stock-resolution');
    $returnUrl=url('releasing',['id'=>(int)$context['release_id']]);
    $active=$currentPage==='receivings'?'receiving':($currentPage==='adjustments'?'adjustment':'bin');
    ob_start(); ?>
<section class="card rs8-stock-resolution-guide rs8-stock-resolution-workflow" id="rs8-stock-resolution"
         data-rs8-stock-resolution data-rs8-active-default="<?=h($active)?>"
         data-rs8-resolution-page="<?=h($currentPage)?>"
         aria-label="Fix stock for Releasing #<?=(int)$context['release_id']?>">
  <div class="card-head"><div><h3>Fix stock for Releasing #<?=(int)$context['release_id']?></h3>
    <p><strong><?=h($record['product_name'])?></strong> &middot; Required source bin: <strong><?=h($record['source_warehouse'].' / '.$record['source_bin'])?></strong></p></div>
    <span class="tag">NO AUTOMATIC STOCK CHANGE</span></div>
  <?php if(!$pending):?>
    <div class="alert warning">This release is no longer pending. Review the request status before any stock movement. The release items were not changed.</div>
  <?php elseif(!$stock):?>
    <div class="alert warning">Source-bin stock could not be verified. Refresh the Releasing request and ask an authorized officer to investigate.</div>
  <?php elseif((int)$stock['shortage']===0):?>
    <div class="alert success"><strong>Current stock is sufficient.</strong> <?=number_format((int)$stock['available'])?> available PCS covers <?=number_format((int)$stock['needed'])?> required PCS. Return to Releasing and refresh for the final live check.</div>
  <?php else:?>
    <div class="alert warning"><strong>Stock correction required: <?=number_format((int)$stock['shortage'])?> PCS short.</strong> Need <?=number_format((int)$stock['needed'])?> PCS; available <?=number_format((int)$stock['available'])?> PCS (on hand <?=number_format((int)$stock['on_hand'])?> minus reserved <?=number_format((int)$stock['reserved'])?>). Stock must be available as GOOD in the exact source bin.</div>
  <?php endif;?>
  <p class="note">Choose a verified action to resolve the stock discrepancy. Transfer only real GOOD stock from a confirmed bin, post Receiving only for a physically checked delivery, or request an Adjustment only for a documented count discrepancy with independent approval. No item will be removed from Releasing.</p>
  <nav class="action-row rs8-stock-resolution-actions rs8-stock-resolution-steps" aria-label="Stock resolution actions">
    <a class="btn secondary rs8-stock-return" href="<?=h($returnUrl)?>">&larr; Return to Releasing &amp; refresh</a>
    <a class="btn rs8-stock-step <?= $active==='bin'?'is-active':'' ?>" data-rs8-stock-step="bin" href="<?=h($viewUrl)?>" <?= $active==='bin'?'aria-current="step"':'' ?>>View product stock by bin &darr;</a>
    <?php if($pending && $canManage):?>
      <?php if($currentPage==='inventory'):?>
        <a class="btn rs8-stock-step" data-rs8-stock-step="transfer" href="#rs8-transfer-panel" data-open-modal-action="transfer_create" aria-haspopup="dialog">Transfer verified stock &rarr;</a>
      <?php else:?>
        <a class="btn rs8-stock-step" data-rs8-stock-step="transfer" href="<?=h($transferUrl)?>">Transfer verified stock &rarr;</a>
      <?php endif;?>
      <a class="btn rs8-stock-step <?= $active==='receiving'?'is-active':'' ?>" data-rs8-stock-step="receiving" href="<?=h($receiveUrl)?>" <?= $active==='receiving'?'aria-current="step"':'' ?>>Post verified Receiving &rarr;</a>
      <?php if(is_role('admin','warehouse_supervisor')):?><a class="btn rs8-stock-step <?= $active==='adjustment'?'is-active':'' ?>" data-rs8-stock-step="adjustment" href="<?=h($adjustUrl)?>" <?= $active==='adjustment'?'aria-current="step"':'' ?>>Request verified Adjustment &rarr;</a><?php endif;?>
    <?php else:?>
      <span class="rs8-release-stock-note"><?= $pending?'Ask an authorized officer to perform the verified stock correction.':'Return to the Releasing document for its latest status.' ?></span>
    <?php endif;?>
  </nav>
  <?php if($currentPage==='receivings'):?>
    <p class="rs8-stock-step-hint">Receiving is selected. Create a verified Item Receipt below; posting is controlled by the normal Receiving approval process.</p>
  <?php elseif($currentPage==='adjustments'):?>
    <p class="rs8-stock-step-hint">Adjustment is selected. Verify the physical count below. Admin posts the batch directly; Supervisor submits it for Admin approval.</p>
  <?php else:?>
    <p class="rs8-stock-step-hint">Stock by Bin is the default view. Inventory by product is collapsed so you can inspect the exact physical source bin.</p>
  <?php endif;?>
</section>
<?php return (string)ob_get_clean();
}
