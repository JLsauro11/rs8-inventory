<?php
declare(strict_types=1);
function layout_start(string $title,string $subtitle,string $page): void {
    // A v5 session may still contain a legacy warehouse filter ID. Clear it.
    if (is_role('admin') && (int)($_SESSION['location_filter']??0)>0 && !approved_warehouse_id((int)$_SESSION['location_filter'])) {
        unset($_SESSION['location_filter']);
    }
    $menus=[
        ['dashboard','▦','Overview'],
        ['inventory','▤','Current Stocks'],
        ['receivings','⇥','Receiving'],
        ['releasings','⇤','Releasing & DR'],
        ['returnss','↩','Returns & Failed'],
        ['audits','◈','Audit & Count'],
        ['adjustments','↕','Inventory Adjustment'],
        ['approvals','✓','Supervisor Approvals'],
        ['product_requests','?','Product Verification'],
        ['activity','≡','Movement History'],
        ['notifications','♧','Notifications'],
    ];
    $refs=[['products','Manage Products'],['locations','Warehouses & Bins'],['users','Users & Access'],['account','Account Settings'],['system_maintenance','System Maintenance'],['ai_vision','AI Vision'],['guide','Workflow Guide']];
    $active=['receiving'=>'receivings','releasing'=>'releasings','returns'=>'returnss','audit'=>'audits','adjustment'=>'adjustments'][$page]??$page;
    $moduleHelp=[
      'dashboard'=>'Overview of inventory health, pending deliveries, requests, returns and audits. Open a module for detailed transactions.',
      'inventory'=>'Live PCS stock, and custom As of Date / Date Range historical stock from the posted ledger. No historical reservation estimates. Use Transfer Stock for authorized bin changes.',
      'receivings'=>'Choose document upload or manual PCS entry. Admin/assigned Supervisor entries post immediately after verification; Admin Officer entries need approval. Only posted Item Receipts increase stock.',
      'receiving'=>'Check actual quantities, supporting references and discrepancies. Stocks are added only when the authorized receipt is posted.',
      'releasings'=>'Physically check items before entering. Admin or assigned Supervisor requests dispatch immediately; Admin Officer requests await authorized review. Older requests retain their workflow.',
      'releasing'=>'Review verified conditions and source bins. Good stock is dispatched and packaging/damage quantities are transferred to matching bins. POD follows.',
      'returnss'=>'Manage failed deliveries and customer returns. Returned items affect stock only after physical receipt, inspection and authorized posting.',
      'returns'=>'Log a physical return, inspect condition, then post Good, For Packaging or Damage quantities to the matching storage bin.',
      'audits'=>'Start physical counts by bin, record variances, and submit for independent approval. You may cancel an unapproved count without changing stock.',
      'audit'=>'Count actual items, explain differences, and add or remove manually found zero-stock items. An independent approver must approve any stock adjustment.',
      'adjustments'=>'Create a verified batch for one warehouse/bin. Admin posts directly; Supervisor submissions await Admin approval.',
      'adjustment'=>'Review all items in the batch. Admin posts and cancels; Supervisors request approval and cancellation.',
      'products'=>'Identify products by Item Description, prevent duplicate descriptions, and manage first warehouse stock and Excel imports. Opening inventory is distinct from Receiving and Releasing.',
      'locations'=>'Manage exactly three active conditions: Good (sellable), For Packaging (separate non-sellable stock) and Damage (non-sellable).',
      'users'=>'Assign Viewer, Admin Officer, Warehouse Supervisor or Admin roles. Only Admin can manage accounts.',
      'account'=>'Update your profile and password. Protect account access on shared warehouse devices.',
      'ai_vision'=>'Admin-only AI provider configuration, connection tests and local usage monitoring.',
      'system_maintenance'=>'Admin-only migration checklist with explicit backup/password confirmation, plus a separate protected inventory data reset. Nothing runs automatically.',
      'activity'=>'Search all authorized posted movements before pagination; combine with Product, Warehouse, Movement Type, As of Date or Date Range filters.',
      'notifications'=>'Your warehouse-scoped action items and decisions. Read status is personal; opening a notification does not change any workflow.',
      'approvals'=>'Supervisor review desk for pending inventory adjustments, audit corrections and cancellation requests.',
      'product_requests'=>'Admin Officer product requests may be finally verified by either the assigned Warehouse Supervisor or an Admin, once only. Without an assigned Supervisor they route directly to Admin. Product registration starts at zero stock; only normal transactions may move inventory.',
      'guide'=>'A reference for inventory workflows and responsibilities.'
    ];
    $mobileTabs=[['dashboard','▦','Home'],['inventory','▤','Stocks'],['receivings','↓','Receive'],['releasings','↑','Release'],['audits','◈','Audits']];
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><meta name="description" content="RS8 Inventory Control System">
<!-- RS8_FIRST_PAINT_BEGIN -->
<style id="rs8-first-paint-css">
.rs8-ui-status{display:none}
@media screen{
  /* Apply before the first body paint, not from the deferred app.js. */
  html.rs8-ui-boot form[data-modal-form]:not([data-rs8-approval-form]):not(.rs8-dialog-form),
  html.rs8-ui-failed form[data-modal-form]:not([data-rs8-approval-form]):not(.rs8-dialog-form){
    display:none!important;
  }
  /* Keep the shell and title visible. Do not paint half-enhanced module cards,
     raw forms, unpaged tables, or mobile action bars before their setup. */
  html.rs8-ui-boot .main-content{min-width:0;overflow-x:clip}
  html.rs8-ui-boot .main-content>:not(.page-header):not(.rs8-print-report-header):not(.rs8-ui-status){
    visibility:hidden!important;opacity:0!important;pointer-events:none!important;
  }
  html.rs8-ui-boot .rs8-ui-status,html.rs8-ui-failed .rs8-ui-status{
    display:flex;align-items:center;gap:10px;padding:15px 18px;margin:0 0 18px;
    border:1px solid #e3e8ef;border-radius:12px;background:#fff;color:#687589;font-size:13px;
  }
  html.rs8-ui-failed .rs8-ui-status{border-color:#e6c88c;color:#795315}
}
@media print{.rs8-ui-status{display:none!important}}
</style>
<script id="rs8-first-paint-bootstrap">
(function(){
  var root=document.documentElement;
  root.classList.add('rs8-ui-boot');
  function finish(){
    if(!root.classList.contains('rs8-ui-boot'))return;
    // The critical app marks itself ready only after registering its controls.
    // Failed downloads release the module shell but keep raw modal forms hidden.
    if(root.dataset.rs8CoreReady!=='1'){
      root.classList.add('rs8-ui-failed');
      var status=document.querySelector('.rs8-ui-status');
      if(status)status.textContent='Interactive controls could not initialize. Reload this page before creating or editing records.';
    }
    root.classList.remove('rs8-ui-boot');
  }
  // This listener is registered in the head, before deferred modules attach
  // their own DOMContentLoaded handlers. Reveal on the next paint, AFTER
  // those synchronous handlers and their queued microtasks have completed.
  document.addEventListener('DOMContentLoaded',function(){
    if(window.requestAnimationFrame)window.requestAnimationFrame(finish);
    else window.setTimeout(finish,0);
  },{once:true});
  window.addEventListener('pageshow',finish);
})();
</script>
<!-- RS8_FIRST_PAINT_END -->
<link rel="icon" type="image/x-icon" href="assets/favicon.ico?v=3"><link rel="icon" type="image/png" sizes="256x256" href="assets/favicon-256.png?v=3"><link rel="apple-touch-icon" href="assets/apple-touch-icon.png?v=3"><link rel="stylesheet" href="assets/app.css?v=6.82"><link rel="stylesheet" href="assets/void_reconciliation_v706.css?v=7.11"><link rel="stylesheet" href="assets/product_import_review_v680.css?v=6.83"><link rel="stylesheet" href="assets/product_import_keep_open_v684.css?v=6.85"><link rel="stylesheet" href="assets/product_manual_review_v681.css?v=6.81"><link rel="stylesheet" href="assets/mobile_v63.css?v=6.3"><link rel="stylesheet" href="assets/header_alignment_v64.css?v=6.4"><link rel="stylesheet" href="assets/bulk_actions_v65.css?v=6.5"><link rel="stylesheet" href="assets/adjustments_v67.css?v=7.28"><link rel="stylesheet" href="assets/system_reset_v68.css?v=6.8"><link rel="stylesheet" href="assets/receipt_v611.css?v=6.44"><link rel="stylesheet" href="assets/receipt_camera_v637.css?v=6.37"><link rel="stylesheet" href="assets/maintenance_v612.css?v=6.12"><link rel="stylesheet" href="assets/roles_filters_v613.css?v=6.13"><link rel="stylesheet" href="assets/receipt_ui_v614.css?v=6.70"><link rel="stylesheet" href="assets/product_intake_v615.css?v=7.12"><link rel="stylesheet" href="assets/receipt_quality_v616.css?v=6.19"><link rel="stylesheet" href="assets/receipt_image_quality_v620.css?v=6.20"><link rel="stylesheet" href="assets/receipt_preprocess_v621.css?v=6.21"><link rel="stylesheet" href="assets/receiving_entry_v623.css?v=6.24"><link rel="stylesheet" href="assets/receipt_compact_v625.css?v=6.25"><link rel="stylesheet" href="assets/receiving_reset_v626.css?v=6.27"><link rel="stylesheet" href="assets/transaction_forms_v628.css?v=6.68"><link rel="stylesheet" href="assets/document_ledger_v629.css?v=6.29"><link rel="stylesheet" href="assets/forms_v631.css?v=6.31"><link rel="stylesheet" href="assets/entry_feedback_v643.css?v=6.43"><link rel="stylesheet" href="assets/ui_refinements_v647.css?v=6.52"><link rel="stylesheet" href="assets/checkbox_alignment_v654.css?v=6.54"><link rel="stylesheet" href="assets/searchable_select_v656.css?v=6.56"><link rel="stylesheet" href="assets/manual_line_actions_v658.css?v=6.58"><link rel="stylesheet" href="assets/prechecked_v659.css?v=6.77"><link rel="stylesheet" href="assets/release_availability_v694.css?v=6.95"><link rel="stylesheet" href="assets/stock_resolution_v696.css?v=6.96"><link rel="stylesheet" href="assets/receipt_quality_allocation_v661.css?v=6.77"><link rel="stylesheet" href="assets/user_password_v668.css?v=6.68"><link rel="stylesheet" href="assets/print_reports_v668.css?v=6.92"><link rel="stylesheet" href="assets/verification_and_reports_v672.css?v=6.93"><link rel="stylesheet" href="assets/report_table_layout_v673.css?v=6.73"><link rel="stylesheet" href="assets/three_conditions_v677.css?v=6.78"><title><?=h($title)?> · RS8 Inventory</title><link rel="stylesheet" href="assets/notifications_v699.css?v=6.99"><link rel="stylesheet" href="assets/responsive_v702.css?v=7.02"><link rel="stylesheet" href="assets/cancellation_queue_v703.css?v=7.08"><link rel="stylesheet" href="assets/layout_spacing_v713.css?v=7.20"><link rel="stylesheet" href="assets/ai_vision_v734.css?v=7.56"></head><body>
    <div class="app-shell"><div class="sidebar-backdrop" data-close-nav></div>
      <aside class="sidebar" id="sidebar" aria-label="Main navigation">
        <div class="logo-row"><img src="assets/rs8-wordmark-light.png?v=2" alt="RS8 Moto Corp" class="brand-wordmark"><span class="brand-label">INVENTORY CONTROL</span></div>
        <div class="workspace-label">RS8 MOTO CORP <span>WAREHOUSE CONTROL</span></div>
        <div class="menu-heading">OPERATIONS</div>
        <nav class="nav-menu"><?php foreach($menus as [$slug,$icon,$name]): if($slug==='adjustments'&&!is_role('admin','warehouse_supervisor'))continue; ?><a class="nav-link <?=$active===$slug?'selected':''?>" href="<?=h(url($slug))?>"><span class="nav-icon"><?=h($icon)?></span><?=h($name)?></a><?php endforeach;?></nav>
        <div class="menu-heading">ADMINISTRATION</div>
        <nav class="nav-menu"><?php foreach($refs as [$slug,$name]): if(in_array($slug,['users','system_maintenance','ai_vision'],true) && !is_role('admin'))continue; ?><a class="nav-link <?=$active===$slug?'selected':''?>" href="<?=h(url($slug))?>"><span class="nav-icon">·</span><?=h($name)?></a><?php endforeach;?></nav>
        <div class="sidebar-bottom"><div class="security-dot"></div>Stock ledger secured<br><small>Physical movement controls active</small></div>
      </aside>
      <div class="content-shell"><header class="topbar"><button class="nav-toggle" type="button" data-toggle-nav aria-label="Open navigation menu" aria-controls="sidebar" aria-expanded="false">☰</button><a href="<?=h(url('dashboard'))?>" class="rs8-mobile-brand" aria-label="RS8 Inventory home" title="Go to Overview"><img src="assets/favicon-256.png?v=3" alt=""></a><div class="breadcrumb">Operations <span>/</span> <strong><?=h($title)?></strong></div><div class="topbar-right">
<?php if(is_role('admin')):?>
<form action="index.php" method="post" class="warehouse-scope-form" aria-label="Choose inventory warehouse">
<?=csrf()?><?=here_field()?><input type="hidden" name="action" value="location_scope">
<label for="warehouse-scope"><span class="scope-label">Inventory location</span><select id="warehouse-scope" name="location_filter" data-auto-submit aria-label="Filter inventory by warehouse"><option value="0">All location</option>
<?php foreach(warehouse_options() as $loc): ?><option value="<?=$loc['id']?>" <?=((int)($_SESSION['location_filter']??0)===(int)$loc['id']?'selected':'')?>><?=h($loc['name'])?></option><?php endforeach;?></select></label></form>
<?php else:?>
<div class="warehouse-scope-chip" title="Warehouse access is assigned by an administrator">☷ <?=h(implode(', ',array_column(warehouse_options(),'name'))?:'No warehouse assigned')?></div>
<?php endif;?><span class="system-indicator">● System online</span><a class="rs8-notification-bell" data-rs8-notification-bell href="<?=h(url('notifications'))?>" title="Notifications" aria-label="Notifications"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg><span data-rs8-notification-count hidden>0</span></a><a class="account-shortcut" href="<?=h(url('account'))?>" title="Account Settings"><div class="avatar"><?=h(strtoupper(substr(me()['full_name'],0,1)))?></div><div class="user-caption"><b><?=h(me()['full_name'])?></b><small><?=h(nice_status(me()['role']))?></small></div></a><?=form_open('logout','logout-form')?><button class="logout" type="submit" title="Log out">↪</button></form></div></header>
      <main class="main-content" data-rs8-page="<?=h($page)?>">
        <?php
          $rs8PrintLocations=warehouse_options();
          $rs8PrintScope=is_role('admin')?'All authorized warehouses':(implode(', ',array_column($rs8PrintLocations,'name'))?:'No assigned warehouse');
          if(is_role('admin') && (int)($_SESSION['location_filter']??0)>0){foreach($rs8PrintLocations as $r8loc){if((int)$r8loc['id']===(int)$_SESSION['location_filter']){$rs8PrintScope=$r8loc['name'];break;}}}
        ?>
        <section class="rs8-print-report-header" aria-label="Printed report information"><div class="rs8-print-heading"><div class="rs8-print-identity"><img src="assets/rs8-wordmark.png" alt="RS8 Moto Corp"><span>RS8 MOTO CORP<br><small>INVENTORY CONTROL SYSTEM</small></span></div><div class="rs8-print-internal">INTERNAL WAREHOUSE RECORD<br><small>AUTHORIZED ACCESS ONLY</small></div></div><h1><?=h($title)?></h1><p><?=h($subtitle)?></p><div class="rs8-print-meta"><span>Warehouse scope: <strong><?=h($rs8PrintScope)?></strong></span><span>Printed: <strong><?=h(date('Y-m-d H:i'))?> PHT</strong></span><span>Report page: <strong><?=h($page)?></strong></span></div></section>
        <div class="page-header"><div class="rs8-page-heading"><div class="eyebrow">RS8 / INVENTORY OPERATIONS</div><div class="rs8-page-title-row"><h1><?=h($title)?></h1><button type="button" class="rs8-info-trigger rs8-page-info" data-info-title="<?=h($title)?>" data-info-text="<?=h($moduleHelp[$page]??$subtitle)?>" aria-label="About <?=h($title)?>">i</button></div><p><?=h($subtitle)?></p></div><div class="header-actions"><a href="<?=h(url('guide'))?>" class="btn secondary">Workflow guide</a></div></div>
        <div class="rs8-ui-status" role="status" aria-live="polite">Preparing module&hellip;</div>
        <?php $quickAction=['returnss'=>['return_create','+ New return'],'audits'=>['audit_create','+ Start Physical Count'],'adjustments'=>['adjustment_create','+ New adjustment'],'audit'=>['audit_count','✓ Record count'],'products'=>['product_save','+ Add product'],'locations'=>['bin_create','+ Add bin'],'users'=>['user_create','+ Add employee'],'account'=>['account_profile','Edit profile']][$page]??null;
          $quickSecondary=['users'=>['user_password','Reset password'],'account'=>['account_password','Change password']][$page]??null; ?>
        <?php if($quickAction && (is_role('admin','warehouse_supervisor','admin_officer') || $page==='account') && (!in_array($page,['products','locations','users'],true) || is_role('admin')) && ($page!=='users' || rs8_supervisor_schema_ready())):?><div class="rs8-mobile-quick-actions" aria-label="Page quick actions"><button type="button" class="btn primary" data-open-modal-action="<?=h($quickAction[0])?>" aria-haspopup="dialog"><?=h($quickAction[1])?></button><?php if($page==='products'):?><button type="button" class="btn secondary" data-open-dialog="rs8-excel-import" aria-haspopup="dialog">↑ Excel</button><?php elseif($quickSecondary):?><button type="button" class="btn secondary" data-open-modal-action="<?=h($quickSecondary[0])?>" aria-haspopup="dialog"><?=h($quickSecondary[1])?></button><?php endif;?></div><?php endif;?>
        <?php if(!is_role('admin') && !assigned_location_ids()):?><div class="alert warning">No warehouse is assigned to your account. Contact your administrator to view or record warehouse transactions.</div><?php endif;?>
        <?php foreach(flashes() as $f):?><div class="alert <?=h($f['kind'])?>" data-flash="<?=h($f['kind'])?>"><?=h($f['message'])?></div><?php endforeach;?>
    <?php
}
function layout_end(): void {
    $currentPage=(string)($_GET['page']??'dashboard');
    $active=['receiving'=>'receivings','releasing'=>'releasings','returns'=>'returnss','audit'=>'audits','adjustment'=>'adjustments'][$currentPage]??$currentPage;
    $mobileTabs=[['dashboard','▦','Home'],['inventory','▤','Stocks'],['receivings','↓','Receive'],['releasings','↑','Release'],['audits','◈','Audits']];
    ?>
      </main><footer class="footer">© <?=date('Y')?> RS8 Moto Corp · Internal Warehouse Control · Internal warehouse stock records</footer>
      <nav class="rs8-mobile-bottom-nav" aria-label="Mobile quick navigation"><?php foreach($mobileTabs as [$slug,$icon,$name]):?><a href="<?=h(url($slug))?>" class="rs8-bottom-link <?=$active===$slug?'selected':''?>" <?=$active===$slug?'aria-current="page"':''?>><span aria-hidden="true"><?=h($icon)?></span><small><?=h($name)?></small></a><?php endforeach;?><button type="button" class="rs8-bottom-link rs8-bottom-more" data-toggle-nav aria-label="Open more menus" aria-controls="sidebar" aria-expanded="false"><span aria-hidden="true" class="rs8-more-icon">•••</span><small>More</small></button></nav>
      </div>
    </div><dialog closedby="closerequest" id="rs8-info-dialog" class="rs8-native-dialog rs8-info-dialog" aria-labelledby="rs8-info-title"><div class="rs8-dialog-heading"><h2 id="rs8-info-title">About this section</h2><button type="button" class="rs8-dialog-close" data-close-dialog aria-label="Close">&times;</button></div><p data-info-content></p><div class="rs8-dialog-footer"><button type="button" class="btn secondary" data-close-dialog>Close</button></div></dialog>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11.26.25/dist/sweetalert2.all.min.js" defer></script><script src="assets/modal_backdrop_v610.js?v=6.10" defer></script><script src="assets/app.js?v=7.45" defer></script><script src="assets/modal_reset_v682.js?v=6.82" defer></script><script src="assets/product_import_alert_v686.js?v=6.86" defer></script><script src="assets/product_import_keep_open_v684.js?v=6.86" defer></script><script src="assets/product_import_review_v680.js?v=6.86" defer></script><script src="assets/product_manual_review_v681.js?v=6.82" defer></script><script src="assets/number_wheel_guard_v671.js?v=7.16" defer></script><script src="assets/report_export_v669.js?v=6.73" defer></script><script src="assets/table_paging_v672.js?v=6.93" defer></script><script src="assets/searchable_select_v656.js?v=6.59" defer></script><script src="assets/receipt_reference_v617.js?v=6.55" defer></script><script src="assets/receipt_templates_v635.js?v=6.64&amp;rev=7.32" defer></script><script src="assets/receipt_camera_v637.js?v=6.53" defer></script><script src="assets/receipt_parser_v617.js?v=6.88&amp;rev=7.32" defer></script><script src="assets/receipt_invoice_v657.js?v=7.00&amp;rev=7.30" defer></script><script src="assets/receipt_spatial_v618.js?v=6.88&amp;rev=7.33" defer></script><script src="assets/receipt_printed_delivery_v640.js?v=6.40" defer></script><script src="assets/receipt_count_v619.js?v=6.88&amp;rev=7.32" defer></script><script src="assets/receipt_image_quality_v620.js?v=6.87" defer></script><script src="assets/receipt_preprocess_v621.js?v=6.88" defer></script><script src="assets/receipt_date_v623.js?v=6.64&amp;rev=7.36" defer></script><script src="assets/receipt_shipto_v631.js?v=6.31" defer></script><script src="assets/entry_feedback_v643.js?v=6.44" defer></script><script src="assets/receipt_quality_allocation_v661.js?v=6.77" defer></script><script src="assets/receipt_review_line_count_v689.js?v=6.89" defer></script><script src="assets/receipt_pdf_verify_v740.js?v=7.40" defer></script><script src="assets/receipt_ai_v734.js?v=7.60" defer></script><script src="assets/receipt_v611.js?v=7.00&amp;rev=7.60" defer></script><script src="assets/ai_vision_admin_v734.js?v=7.60" defer></script><script src="assets/manual_unit_hint_v679.js?v=6.79" defer></script><script src="assets/prechecked_v659.js?v=6.91" defer></script><script src="assets/receiving_entry_v623.js?v=6.77" defer></script><script src="assets/releasing_entry_v628.js?v=6.90" defer></script><script src="assets/entry_confirm_v631.js?v=6.31" defer></script><script src="assets/password_toggle_v631.js?v=6.31" defer></script><script src="assets/user_password_v668.js?v=6.82" defer></script><script src="assets/date_filters_v611.js?v=6.11" defer></script><script src="assets/mobile_v63.js?v=7.20" defer></script><script src="assets/bulk_actions_v65.js?v=6.62" defer></script><script src="assets/adjustments_v67.js?v=7.26" defer></script><script src="assets/stock_resolution_v696.js?v=6.97" defer></script><div class="rs8-notification-toast" data-rs8-notification-toast hidden role="status" aria-live="polite"><div><b>RS8 Inventory notification</b><p data-rs8-toast-message></p><a class="table-link" href="<?=h(url('notifications'))?>">Open notifications →</a></div><button type="button" data-rs8-toast-close aria-label="Dismiss notification">×</button></div><script src="assets/global_search_v699.js?v=6.99" defer></script><script src="assets/notifications_v699.js?v=6.99" defer></script><script src="assets/notifications_v701.js?v=7.02" defer></script><script src="assets/approval_ui_v702.js?v=7.15" defer></script></body></html>
    <?php
}
