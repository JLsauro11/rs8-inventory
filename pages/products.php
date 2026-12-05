<?php
if (!initial_stock_schema_ready()) throw new RuntimeException('Before importing starting inventory, an Admin must complete upgrades v5.2, v5.3 and v5.4.');
$productLocationScope=scope_condition('b.location_id');
// Aggregate bin balances in one pass. A correlated per-product stock query
// becomes progressively slower as more workbooks are imported.
$products=all("SELECT p.*, COALESCE(stock.physical_qty,0) AS physical_qty FROM products p
    LEFT JOIN (
        SELECT s.product_id, SUM(s.qty) AS physical_qty
        FROM stock_balances s JOIN bins b ON b.id=s.bin_id
        WHERE {$productLocationScope}
        GROUP BY s.product_id
    ) stock ON stock.product_id=p.id
    WHERE ".rs8_product_visible_sql('p')." ORDER BY p.name,p.sku");
$schemaReady=rs8_catalog_name_schema_ready();
$canDelete=is_role('admin') && product_opening_delete_schema_ready() && $schemaReady;
$warehouses=[];
foreach(warehouse_options() as $loc) if(in_visible_location((int)$loc['id'])) $warehouses[$loc['id']]=$loc['name'];
$itemDateReady=is_role('admin') && rs8_opening_item_dates_schema_ready();
$itemOpenings=[];$selectedBegbalProduct=null;
$begbalProductId=filter_var($_GET['begbal_product_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
if($itemDateReady){
    foreach(all("SELECT bl.id,bl.product_id,bl.good_qty,bl.packaging_qty,bl.damaged_qty,
        COALESCE(bl.document_date,ob.document_date) AS document_date,ob.doc_no,ob.location_id,ob.created_at,l.name AS warehouse
        FROM opening_balance_lines bl JOIN opening_balances ob ON ob.id=bl.opening_balance_id
        JOIN locations l ON l.id=ob.location_id WHERE ".scope_condition('ob.location_id')." ORDER BY l.name,ob.id,bl.id") as $line)
        $itemOpenings[(int)$line['product_id']][]=$line;
    if($begbalProductId)foreach($products as $pr)if((int)$pr['id']===$begbalProductId){$selectedBegbalProduct=$pr;break;}
}
$packagingReady=rs8_packaging_schema_ready();
$categoryReady=rs8_product_category_schema_ready();
$mappingReport=$packagingReady && is_role('admin')?rs8_packaging_seed_report():[];
$legacyUnits=array_values(array_filter($products,static fn($row)=>strtolower(trim((string)$row['unit']))!=='pcs'));
$removedHistory=$canDelete?all("SELECT p.id,p.sku,p.name,p.deleted_at,p.deleted_reference,u.full_name AS removed_by FROM products p LEFT JOIN users u ON u.id=p.deleted_by WHERE p.deleted_at IS NOT NULL ORDER BY p.deleted_at DESC,p.id DESC"):[];
$history=bulk_schema_ready()?all("SELECT b.*,u.full_name AS uploaded_by FROM product_bulk_imports b JOIN users u ON u.id=b.created_by ORDER BY b.id DESC"):[];
$recent=null;$posted=null;
if (isset($_GET['imported']) && bulk_schema_ready()) {
    $recent=one('SELECT * FROM product_bulk_imports WHERE id=?',[valid_id($_GET['imported'])]);
    if ($recent && isset($_GET['opening_id'])) $posted=one('SELECT * FROM opening_balances WHERE id=?',[valid_id($_GET['opening_id'])]);
}
?>
<div class="catalog-banner products-v56-banner">
  <div><div class="eyebrow">RS8 / PRODUCT &amp; FIRST STOCK ENTRY</div><h2>Manage Products</h2>
  <p>One place for new products and their first verified warehouse count. Item Description identifies each product; Good / For Packaging / Damage beginning stock quantities are posted in PCS to the inventory ledger. Internal record identifiers are maintained for traceability.</p></div>
  <div class="products-banner-note"><strong>Product &rarr; Beginning Stock &rarr; Current Inventory</strong><small>No separate Beginning Balance page.</small></div>
</div>
<?php if(is_role('admin') && !$packagingReady):?><div class="alert warning">New packaging / receipt features require the <a href="index.php?page=system_maintenance&amp;tab=upgrades" class="table-link">Admin v6.11 database upgrade</a> first. Back up MySQL before migration.</div><?php endif;?>
<?php if(is_role('admin') && !$categoryReady):?><div class="alert warning">Run <a href="index.php?page=system_maintenance&amp;tab=upgrades">v6.79 Product Category / Eight-Column Excel Upgrade</a> before importing the new template or editing categories. No stock is changed by the upgrade.</div><?php endif;?>
<?php if(is_role('admin') && !rs8_document_dates_schema_ready()):?><div class="alert warning">Run <a class="table-link" href="index.php?page=system_maintenance&amp;tab=upgrades">v7.41 Document Dates</a> before posting Beginning Balance. Existing stock and product metadata remain available.</div><?php endif;?>
<?php if(is_role('admin') && rs8_document_dates_schema_ready() && !$itemDateReady):?><div class="alert warning">Run <a class="table-link" href="index.php?page=system_maintenance&amp;tab=upgrades">v7.43 Per-item BEGBAL Dates</a> to assign dates to older beginning balances.</div><?php endif;?>
<?php if($itemDateReady && !rs8_legacy_begbal_cutoff_ready()):?><div class="alert warning">Set the original OPC BEGBAL dates to November 1, 2026 in one step: <a class="table-link" href="index.php?page=system_maintenance&amp;tab=upgrades">Run database upgrade v7.44</a>. No item quantities will change.</div><?php endif;?>
<?php if($legacyUnits):?><div class="alert warning"><strong><?=count($legacyUnits)?> legacy products have an old non-PCS UOM.</strong> Existing physical quantities were not automatically converted. Confirm those historical counts with Admin before treating them as PCS.</div><?php endif;?>
<?php if(is_role('admin') && !$schemaReady):?><div class="alert warning"><strong>New product registration and inventory imports are temporarily locked. You may still Edit an existing product name to resolve a conflict:</strong> Back up MySQL and run <a class="table-link" href="index.php?page=system_maintenance&amp;tab=upgrades">v6.6 Item Description Validation Upgrade</a> to enable duplicate protection. Existing stock/history remain accessible.</div><?php endif;?>
<?php if(is_role('admin') && $schemaReady && !$canDelete):?><div class="alert warning">Run <a class="table-link" href="index.php?page=system_maintenance&amp;tab=upgrades">database upgrade v5.8</a> to enable safe deletion of Beginning Balance-only products. Back up MySQL first.</div><?php endif;?>
<?php if($recent && !$posted):?><div class="alert success"><strong>Excel packaging import completed:</strong> <?=h($recent['doc_no'])?> &middot; <?=number_format((int)$recent['matched_count'])?> existing products matched. No physical inventory movements were posted. Source <a class="table-link" href="product_source.php?id=<?=(int)$recent['id']?>">Download archived Excel</a>.</div><?php endif;?>
<?php if($recent && $posted):?><div class="alert success"><strong>Excel import completed:</strong> <?=h($recent['doc_no'])?> &middot; <?=number_format((int)$recent['created_count'])?> created, <?=number_format((int)$recent['matched_count'])?> matched &middot; <?=number_format((int)$posted['total_good'])?> Good, <?=number_format((int)($posted['total_packaging']??0))?> For Packaging, <?=number_format((int)$posted['total_damaged'])?> Damage units posted. Source <a class="table-link" href="product_source.php?id=<?=(int)$recent['id']?>">Download archived Excel</a>.</div><?php endif;?>
<?php if($selectedBegbalProduct):?>
<section class="card" id="rs8-begbal-date">
  <div class="card-head"><div><div class="eyebrow">EXISTING BEGINNING BALANCE / DOCUMENT DATE</div><h3><?=h($selectedBegbalProduct['name'])?></h3><p>Set the date of the original physical count for this item and warehouse. Original BEGBAL quantities are read-only; current Physical Stock is not used as the beginning quantity.</p></div><a class="btn light" href="<?=h(url('products'))?>">Close</a></div>
  <?php if(empty($itemOpenings[$begbalProductId])):?><p class="note">No original beginning balance exists for this item in the selected warehouse scope. There is no existing BEGBAL date to assign. Do not receive stock again just to add a date.</p><?php endif;?>
  <?php foreach($itemOpenings[$begbalProductId]??[] as $line):?>
  <section class="card">
    <h3><?=h($line['warehouse'])?> / <?=h($line['doc_no']??'Opening balance')?></h3>
    <p class="note">Original posting: <?=fmt_date($line['created_at'])?></p>
    <div class="table-wrap"><table><thead><tr><th>Good (PCS)</th><th>For Packaging (PCS)</th><th>Damage (PCS)</th><th>Original BEGBAL (PCS)</th></tr></thead>
    <tbody><tr><td><?=number_format((int)$line['good_qty'])?></td><td><?=number_format((int)$line['packaging_qty'])?></td><td><?=number_format((int)$line['damaged_qty'])?></td><td><strong><?=number_format((int)$line['good_qty']+(int)$line['packaging_qty']+(int)$line['damaged_qty'])?></strong></td></tr></tbody></table></div>
    <?php if($line['document_date']!==null):?>
      <p><strong>Document Date:</strong> <?=h($line['document_date'])?> <span class="pill success">Set</span></p>
    <?php else:?>
      <form method="post" action="index.php" class="stack-form" data-confirm="Save this item's verified original BEGBAL date? No quantities will change.">
        <?=csrf()?><?=here_field()?><input type="hidden" name="action" value="opening_item_date_assign"><input type="hidden" name="product_id" value="<?=$begbalProductId?>"><input type="hidden" name="opening_line_id" value="<?=(int)$line['id']?>"><input type="hidden" name="location_id" value="<?=(int)$line['location_id']?>">
        <?=field('Document Date','document_date','date','',true,'max="'.h(date('Y-m-d')).'"')?>
        <label class="opening-attestation"><input type="checkbox" name="confirmed" value="yes" required><span>I verified the actual original physical count date for this item and warehouse.</span></label>
        <button class="btn primary" type="submit">Save BEGBAL Date</button>
      </form>
    <?php endif;?>
  </section>
  <?php endforeach;?>
</section>
<?php endif;?>

<section class="card products-main-card">
  <div class="card-head products-heading">
    <div><h3>Product master list</h3><p>Search, filter, edit, archive or remove products. Products with only Beginning Balance may be removed with an audited opening-stock reversal.</p></div>
    <?php if(is_role('admin')):?>
    <div class="products-toolbar-actions">
      <div class="products-single-form-slot">
        <?=form_open('product_save','stack-form')?><input type="hidden" name="id" value="0">
        <div class="form-section-label">PRODUCT INFORMATION</div>
        <label class="field" data-product-mode-picker><span>Entry Type</span>
          <select name="entry_mode" data-product-entry-mode data-rs8-no-search>
            <option value="new">New Product</option>
            <option value="existing">Existing Product — Beginning Balance</option>
          </select>
        </label>
        <div data-product-existing-picker hidden>
          <label class="field"><span>Existing Product</span>
            <select name="existing_product_id" aria-label="Existing Product" required disabled>
              <option value="">Select existing product...</option>
              <?php foreach($products as $existing):if(!(int)$existing['is_active'] || (string)$existing['unit']!=='pcs')continue;?>
              <option value="<?=(int)$existing['id']?>"><?=h($existing['name'])?></option>
              <?php endforeach;?>
            </select>
          </label>
          <p class="note">Choose the registered item and its first verified count in the selected warehouse. The Product Master and other warehouses will not be changed.</p>
        </div>
        <div data-product-metadata-fields>
        <?=field('Product description','name','text','',true,'maxlength="240" placeholder="Full product name from inventory count"')?>
        <label class="field"><span>Category <span class="rs8-required" aria-hidden="true">*</span></span>
          <select name="category" required><option value="">Select Oils or Parts</option><option value="oils">Oils</option><option value="parts">Parts</option></select>
        </label>
        <p class="note">Oils suggest BOX; Parts suggest PCS on Invoice/Packing Slip review. Confirm the printed unit before posting. All inventory is still stored as PCS.</p>
        <div class="form-grid"><?=field('PCS per Box (optional)','pcs_per_box','number','',false,'min="1" max="99999" step="1" placeholder="e.g. 12"')?>
        <?=field('Low stock / reorder level','reorder_level','number','0',true,'min="0" max="999999999" step="1"')?></div>
        </div>
        <?php if(rs8_opening_item_dates_schema_ready()):?>
        <div data-existing-begbal-fields hidden>
          <div class="form-section-label">EXISTING BEGINNING BALANCE</div>
          <p class="note">View original beginning quantities and Document Dates per warehouse. New items still require a verified date.</p>
          <a class="btn secondary" data-existing-begbal-link>Beginning Balance Details</a>
        </div>
        <?php else:?>
        <div data-existing-begbal-fields hidden>
          <div class="form-section-label">EXISTING BEGINNING BALANCE</div>
          <p class="note">Complete database upgrade v7.43 to set the original Document Date for this item.</p>
          <a class="btn secondary" href="<?=h(url('system_maintenance',['tab'=>'upgrades']))?>">Database Upgrades</a>
        </div>
        <?php endif;?>
        <div data-new-stock-fields>
          <div class="form-section-label">FIRST PHYSICAL INVENTORY / BEGINNING STOCK</div>
          <p class="note">Your first verified count for this item in the selected warehouse. 0 is allowed. Good goes to MAIN; For Packaging to PACK; Damage to DAMAGED. A warehouse with an existing BEGBAL or stock activity cannot be initialized again.</p>
          <label class="field"><span>Warehouse</span><?=select_html('location_id',$warehouses,null,'Choose warehouse',true)?></label>
          <div class="form-grid"><?=field('Quantity - Good','good','number','0',true,'min="0" max="999999999" step="1"')?>
          <?=field('Quantity - For Packaging','for_packaging','number','0',true,'min="0" max="999999999" step="1"')?>
          <?=field('Quantity - Damaged','damaged','number','0',true,'min="0" max="999999999" step="1"')?></div>
          <?=field('Document Date','document_date','date','',true,'max="'.h(date('Y-m-d')).'"')?>
          <p class="note">Enter the verified physical count date. The system separately records the actual posting time.</p>
          <label class="field"><span>Count notes (optional)</span><textarea name="opening_notes" maxlength="500" placeholder="Physical count date, checker, packaging notes"></textarea></label>
          <label class="opening-attestation"><input type="checkbox" name="confirmed" value="yes" required><span>I verified the document date, Good / For Packaging / Damage PCS and the warehouse. This first stock entry cannot be repeated for the same product in this warehouse.</span></label>
        </div>
        <input type="hidden" name="manual_review_signature" value="">
        <input type="hidden" name="manual_review_expires" value="">
        <input type="hidden" name="manual_review_choice" value="">
        <section class="rs8-review-panel rs8-manual-review" data-manual-review-panel hidden aria-label="Manual product duplicate verification">
          <h3>Verify a possible duplicate</h3>
          <div class="rs8-manual-candidate"><span>Existing Item Description</span><strong data-manual-review-candidate></strong></div>
          <p class="rs8-manual-review-detail" data-manual-review-detail></p>
          <div class="rs8-review-options" data-manual-review-choices></div>
          <p class="note">Distinct products must have different item identities. Confirming Duplicate cancels this manual entry without saving any product or stock. Verification expires after 10 minutes, and changing the form requires a new check.</p>
        </section>
        <p class="rs8-review-message rs8-manual-review-status" data-manual-review-message hidden role="status" aria-live="polite"></p>
        <button type="submit" class="btn primary">+ Add Product &amp; Beginning Stock</button>
        </form>
      </div>
      <button type="button" class="btn secondary" data-open-dialog="rs8-excel-import" aria-haspopup="dialog">&#8593; Bulk Upload Excel</button>
    </div>
    <?php endif;?>
  </div>
  <?=rs8_table_filters('rs8-products',[
      ['key'=>'status','label'=>'Status','values'=>['active'=>'Active','archived'=>'Archived']],
      ['key'=>'stock','label'=>'Stock','values'=>['with'=>'With stock','zero'=>'Zero stock']],
      ['key'=>'category','label'=>'Category','values'=>['oils'=>'Oils','parts'=>'Parts','unassigned'=>'Unassigned']]
  ],'Search Item Description...')?>
  <?php if($canDelete):?>
  <form id="rs8-multi-delete" method="post" action="index.php" data-confirm="Remove ALL selected products and reverse their beginning balances? Only unused/opening-only products qualify. Original Excel and ledger will stay in the audit trail. If one product has operational history, NOTHING will change. Removal applies to each selected product across ALL warehouses.">
    <?=csrf()?><?=here_field()?><input type="hidden" name="action" value="products_bulk_delete"></form>
  <?php endif;?>
  <div class="table-wrap"><table id="rs8-products" class="rs8-list-table"><thead><tr>
    <?php if($canDelete):?><th class="bulk-select-head"><input type="checkbox" aria-label="Select all filtered products" data-select-visible-products></th><?php endif;?>
    <th>Item Description</th><th>Category</th><th class="num">PCS / Box</th><th class="num">Reorder</th><th class="num">Physical stock</th><th>Status</th><th class="actions-head">Actions</th>
  </tr></thead><tbody>
  <?php foreach($products as $p):$hasQty=(int)$p['physical_qty']>0; ?>
  <tr data-filter-status="<?=$p['is_active']?'active':'archived'?>" data-filter-stock="<?=$hasQty?'with':'zero'?>" data-filter-category="<?=h($p['category']??'unassigned')?>">
    <?php if($canDelete):?><td class="bulk-select-cell"><input type="checkbox" name="selected_ids[]" value="<?=(int)$p['id']?>" form="rs8-multi-delete" data-product-select aria-label="Select <?=h($p['name'])?>"></td><?php endif;?>
    <td><strong class="rs8-item-description"><?=h($p['name'])?></strong><?php if($itemDateReady):$itemLines=$itemOpenings[(int)$p['id']]??[];?><?php if($itemLines):foreach($itemLines as $il):?><div class="ref-line">BEGBAL &middot; <?=h($il['warehouse'])?> &middot; <?=h($il['document_date']??'Not set')?></div><?php endforeach;else:?><div class="ref-line">No original BEGBAL</div><?php endif;?><?php endif;?></td><td><?=h($categoryReady && !empty($p['category'])?ucfirst((string)$p['category']):'Unassigned')?></td><td class="num"><?=h($packagingReady?($p['pcs_per_box']??'—'):'Run upgrade')?></td><td class="num"><?=number_format((int)$p['reorder_level'])?></td><td class="num"><?=number_format((int)$p['physical_qty'])?></td><td><?=badge($p['is_active']?'active':'inactive')?></td>
    <td class="actions-cell"><div class="rs8-row-actions">
      <?php if(is_role('admin')):?>
      <button type="button" class="btn light small-btn" data-edit-form="product_save" data-edit-title="Edit Product — <?=h($p['name'])?>" data-record="<?=h(json_encode(['id'=>(int)$p['id'],'name'=>$p['name'],'category'=>($categoryReady?$p['category']:null),'pcs_per_box'=>($packagingReady?$p['pcs_per_box']:null),'reorder_level'=>$p['reorder_level']],JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT))?>">Edit</button>
      <?=form_open('product_toggle','inline-form')?><input type="hidden" name="id" value="<?=(int)$p['id']?>"><button class="btn light small-btn" type="submit"><?=$p['is_active']?'Archive':'Activate'?></button></form>
      <?php if($canDelete):?>
      <form method="post" action="index.php" class="inline-form" data-confirm="Remove <?=h($p['name'])?> from Product Master and reverse any opening-only stock? Original count and reversal history will remain. Products with operational history cannot be deleted. Opening stock in ALL warehouses for this product will be reversed."><?=csrf()?><?=here_field()?><input type="hidden" name="action" value="product_delete"><input type="hidden" name="id" value="<?=(int)$p['id']?>"><input type="hidden" name="expected_sku" value="<?=h($p['sku'])?>"><button class="btn danger small-btn" type="submit">Delete</button></form>
      <?php endif;?>
      <?php endif;?>
    </div></td>
  </tr><?php endforeach;?>
  <?php if(!$products):?><tr class="table-empty-row"><td colspan="<?=$canDelete?8:7?>" class="empty">No products yet. Use Add Product or Bulk Upload Excel to register your starting inventory.</td></tr><?php endif;?>
  </tbody></table></div>
</section>

<?php if($canDelete):?>
<!-- Only displayed after a product is selected; stays within thumb reach on phones. -->
<div class="rs8-bulk-action-bar" id="rs8-bulk-action-bar" data-rs8-bulk-bar hidden role="region" aria-label="Selected product actions">
  <div class="rs8-bulk-selected" role="status" aria-live="polite"><span class="rs8-bulk-selected-icon" aria-hidden="true">&#10003;</span><span><strong data-selected-count>0</strong> <span data-selected-word>products</span> selected</span></div>
  <div class="rs8-bulk-action-buttons">
    <button type="button" class="btn secondary rs8-bulk-select-visible" data-select-shown-in-bar>Select visible</button>
    <button type="button" class="btn secondary rs8-bulk-clear" data-clear-selection>Clear</button>
    <button type="button" class="btn primary rs8-bulk-delete-button" data-open-bulk-delete disabled>Delete selected</button>
  </div>
  <p class="rs8-bulk-limit-note" data-selection-warning hidden>Maximum 200 products per deletion.</p>
</div>
<dialog closedby="closerequest" class="rs8-bulk-confirm-dialog" id="rs8-bulk-confirm-dialog" aria-labelledby="rs8-bulk-confirm-title" aria-describedby="rs8-bulk-confirm-details">
  <div class="rs8-bulk-confirm-symbol" aria-hidden="true">!</div>
  <h2 id="rs8-bulk-confirm-title">Delete <span data-confirm-selected-count>0</span> selected products?</h2>
  <p id="rs8-bulk-confirm-details">Products with only Beginning Balance can be removed with an audited stock reversal. This affects the selected products in all warehouses.</p>
  <div class="rs8-bulk-confirm-summary" data-confirm-selected-preview></div>
  <p class="rs8-bulk-confirm-warning"><strong>Important:</strong> If any selected product has Receiving, Releasing, Transfers, Returns or Audit activity, the entire batch will be rejected. The original Excel and stock movement history remain available for audit.</p>
  <div class="rs8-bulk-confirm-actions">
    <button type="button" class="btn secondary" data-cancel-bulk-delete>Cancel</button>
    <button type="button" class="btn rs8-bulk-confirm-danger" data-confirm-bulk-delete>Yes, delete products</button>
  </div>
</dialog>
<?php endif;?>

<?php if($canDelete && $removedHistory):?>
<details class="card products-import-history rs8-deleted-history"><summary class="rs8-disclosure-summary"><span class="rs8-summary-copy"><b>Removed Products / Reversal Audit</b><small>Read-only record of removed items and their opening-stock reversals</small></span><span class="rs8-summary-side"><span class="rs8-summary-count"><?=count($removedHistory)?> records</span><span class="rs8-details-chevron" aria-hidden="true"></span></span></summary>
<?=rs8_table_filters('rs8-removed-products',[],'Search removed item, user or reference...')?>
<div class="table-wrap"><table id="rs8-removed-products"><thead><tr><th>Item Description</th><th>Removed at</th><th>Removed by</th><th>Audit reference</th></tr></thead><tbody>
<?php foreach($removedHistory as $removed):?><tr><td><?=h($removed['name'])?></td><td><?=fmt_date($removed['deleted_at'])?></td><td><?=h($removed['removed_by']??'Unknown')?></td><td class="mono"><?=h($removed['deleted_reference'])?></td></tr><?php endforeach;?>
</tbody></table></div><p class="note">Original beginning-count lines, archived Excel files and append-only movement reversals are retained in the database for reconciliation.</p></details>
<?php endif;?>

<?php if(is_role('admin')):?>
<dialog closedby="closerequest" class="rs8-import-dialog" id="rs8-excel-import" aria-labelledby="rs8-excel-import-title">
  <div class="rs8-dialog-heading"><div><span class="eyebrow">MANAGE PRODUCTS / DIRECT UPLOAD</span><h2 id="rs8-excel-import-title">Bulk Upload Products &amp; Starting Stock</h2></div><button type="button" class="rs8-dialog-close" data-close-dialog aria-label="Close upload">&times;</button></div>
  <p class="note rs8-import-intro">Upload an 8-column Excel file. All stock quantities are <strong>PCS</strong>; possible duplicates are reviewed before saving.</p>
  <div class="rs8-v622-template-buttons"><a class="btn light small-btn" href="product_template.php" download>&darr; Download 8-Column Template</a><a class="btn light small-btn" href="packaging_template.php" download>&darr; Packaging-Only Template</a></div>
  <details class="rs8-import-help"><summary>Excel format &amp; important rules</summary>
    <div class="import-example rs8-import-eight"><span>1. Item Description</span><span>2. Good</span><span>3. For Packaging</span><span>4. Damage</span><span>5. Reorder Level</span><span>6. Beginning Balance</span><span>7. PCS per Box</span><span>8. Category: Oils / Parts</span></div>
    <p class="note"><strong>Beginning Balance = Good + For Packaging + Damage.</strong> Enter PCS, not boxes. Use PCS per Box for BOX conversions.</p>
    <p class="note">To update packaging or category without posting stock, leave B–F blank, or use the two-column Packaging-Only template. Existing products must match by name.</p>
  </details>
  <form method="post" action="index.php" enctype="multipart/form-data" class="stack-form rs8-direct-upload">
    <?=csrf()?><?=here_field()?><input type="hidden" name="action" value="product_bulk_direct">
    <label class="field"><span>Warehouse (only required for starting-stock rows)</span><?=select_html('location_id',$warehouses,null,'Select warehouse for stock rows',false)?><small class="rs8-import-warehouse-error" data-import-warehouse-error role="alert" hidden></small></label>
    <label class="field"><span>Document Date (required for beginning-stock rows)</span><input type="date" name="document_date" max="<?=h(date('Y-m-d'))?>"><small>One verified count date per workbook. Packaging-only updates do not require a date.</small></label>
    <label class="field"><span>Inventory Excel (.xlsx, max 5 MB)</span><input type="file" name="inventory_file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></label>
    <input type="hidden" name="default_unit" value="pcs">
    <input type="hidden" name="reorder_level" value="0">

    <label class="field"><span>Notes (optional)</span><textarea name="opening_notes" maxlength="500" placeholder="Checker, cutoff time, PCS verification"></textarea></label>
    <label class="opening-attestation"><input type="checkbox" name="confirmed" value="yes" required><span>I verified the product names, category, warehouse, document date and PCS quantities.</span></label>
    <input type="hidden" name="review_signature" value=""><input type="hidden" name="review_expires" value="">
    <div class="rs8-review-panel" data-rs8-review-panel hidden aria-label="Potential duplicate verification">
      <h3>Verify possible duplicates</h3>
      <p class="note">Compare the two descriptions and quantities. Skip a true duplicate, or give a different product its own unique description. Nothing is saved until you confirm the import.</p>
      <div class="rs8-review-entries" data-rs8-review-entries></div>

    </div>
    <p class="rs8-review-message" data-rs8-review-message hidden role="status" aria-live="polite"></p>
    <div class="rs8-dialog-footer"><button type="button" class="btn light" data-close-dialog>Cancel</button><button type="submit" class="btn primary" data-import-submit>Validate &amp; Review Excel</button></div>
    <p class="rs8-import-working" data-import-working hidden role="status" aria-live="polite"><span class="rs8-import-spinner" aria-hidden="true"></span><span>Processing Excel. Do not close until the import finishes.</span></p>
  </form>
</dialog>
<?php endif;?>
<?php if(is_role('admin') && $packagingReady):?>
<details class="card rs8-v611-mapping"><summary class="rs8-disclosure-summary"><span class="rs8-summary-copy"><b>Product Packaging Mapping — 22-Item Verified Excel</b><small>Review exact Item Description matches. No product will be created for an unmatched spreadsheet name.</small></span><span class="rs8-details-chevron" aria-hidden="true"></span></summary>
<div class="rs8-mapping-toolbar"><p class="note">Source: List of Item With Boxes.xlsx (22 validated entries). Run this after import/creation of matching products. Conflicting saved values will never be overwritten automatically.</p>
<?=form_open('packaging_seed_apply','inline-form')?><button type="submit" class="btn primary">Apply exact product matches</button></form></div>
<div class="table-wrap"><table><thead><tr><th>Excel item description</th><th>PCS / Box</th><th>Existing product match</th><th>Status</th></tr></thead><tbody>
<?php foreach($mappingReport as $entry):?><tr><td><?=h($entry['name'])?></td><td class="num"><?=h($entry['pcs_per_box'])?></td><td><?=h($entry['matched_name']??'No exact match — verify Product Master description')?></td><td><span class="rs8-map-state rs8-map-<?=h($entry['status'])?>"><?=h(ucfirst($entry['status']))?></span></td></tr><?php endforeach;?></tbody></table></div>
<p class="note">An unmatched name may be corrected by editing the Product Master name or adding PCS per Box manually to the intended existing product. No fuzzy mapping is automatically applied.</p>
</details>
<?php endif;?>
<?php if($history):?>
<details class="card products-import-history"><summary class="rs8-disclosure-summary"><span class="rs8-summary-copy"><b>Recent Excel Import History</b><small>Uploaded workbooks and completed import batches</small></span><span class="rs8-summary-side"><span class="rs8-summary-count"><?=count($history)?> records</span><span class="rs8-details-chevron" aria-hidden="true"></span></span></summary>
<?=rs8_table_filters('rs8-product-history',[],'Search batch, uploader or date...')?>
<div class="table-wrap"><table id="rs8-product-history"><thead><tr><th>Import</th><th>Original Excel</th><th>Rows</th><th>Created</th><th>Matched</th><th>Uploaded by</th><th class="actions-head">Source file</th></tr></thead><tbody>
<?php foreach($history as $batch):?><tr><td><b><?=h($batch['doc_no'])?></b><div class="ref-line"><?=fmt_date($batch['created_at'])?></div></td><td><?=h($batch['source_filename'])?></td><td class="num"><?=(int)$batch['row_count']?></td><td class="num"><?=(int)$batch['created_count']?></td><td class="num"><?=(int)$batch['matched_count']?></td><td><?=h($batch['uploaded_by'])?></td><td class="actions-cell"><a class="btn light small-btn" href="product_source.php?id=<?=(int)$batch['id']?>">Download Excel</a></td></tr><?php endforeach;?></tbody></table></div>
</details>
<?php endif;?>
