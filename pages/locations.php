<?php
$warehouses=array_values(array_filter(warehouse_options(true),static fn($w)=>in_visible_location((int)$w['id'])));
$bins=all('SELECT b.*,l.code AS location_code,l.name AS location_name FROM bins b JOIN locations l ON l.id=b.location_id WHERE '.scope_condition('b.location_id')." AND b.type IN ('available','for_packaging','damaged') AND l.code IN (".approved_warehouse_code_sql().') ORDER BY l.code,b.type,b.code');
$packagingSeedReady=rs8_packaging_bin_seed_ready();
$finalConditionsReady=rs8_three_conditions_schema_ready();
$opts=[];
foreach($warehouses as $w) if($w['is_active']) $opts[$w['id']]=$w['name'];
$packagingReady=rs8_bin_packaging_schema_ready();
?>
<section class="card" data-rs8-help-anchor="warehouse-guidance">
  <div class="card-head"><div><h3>Registered warehouses</h3><p>Manage RS8 company storage locations and availability</p></div><span class="tag">WAREHOUSES</span></div>
  <?=rs8_table_filters('rs8-warehouses',[
      ['key'=>'status','label'=>'Status','values'=>['active'=>'Active','inactive'=>'Inactive']]
  ],'Search warehouse...')?>
  <div class="table-wrap"><table id="rs8-warehouses" class="rs8-list-table"><thead><tr><th>Code</th><th>Warehouse</th><th>Status</th><th class="actions-head">Actions</th></tr></thead><tbody>
    <?php foreach($warehouses as $w):?>
      <tr data-filter-status="<?=$w['is_active']?'active':'inactive'?>">
        <td><b><?=h($w['code'])?></b></td><td><?=h($w['name'])?></td><td><?=badge($w['is_active']?'active':'inactive')?></td>
        <td class="actions-cell"><div class="rs8-row-actions">
          <?php if(is_role('admin') && !$w['is_active']):?>
            <?=form_open('location_toggle','inline-form')?><input type="hidden" name="id" value="<?=$w['id']?>"><button class="btn light small-btn">Reactivate</button></form>
          <?php else:?><span class="tag">Fixed company location</span><?php endif;?>
        </div></td>
      </tr>
    <?php endforeach;?>
  </tbody></table></div>
</section>
<div class="grid-2">
  <section class="card">
    <div class="card-head"><div><h3>Warehouses &amp; stock bins</h3><p>Physical locations and their verified inventory conditions</p></div><span class="tag">STORAGE MASTER</span></div>
    <?php if(is_role('admin') && $packagingReady && !$packagingSeedReady):?>
      <div class="alert warning" role="status">The v6.75 upgrade enabled For Packaging, but your existing warehouses still need their own For Packaging bins. Run <strong>System Maintenance &gt; Database Upgrades &gt; v6.76</strong> to create the missing PACK bins.</div>
    <?php endif;?>
    <?php if(is_role('admin') && $packagingSeedReady && !$finalConditionsReady):?><div class="alert warning" role="status">Run <strong>System Maintenance &gt; Database Upgrades &gt; v6.77</strong> to retire unused legacy bin types and enable the final three-condition workflow in all modules.</div><?php endif;?>
    <?=rs8_table_filters('rs8-bins',[
        ['key'=>'warehouse','label'=>'Warehouse','values'=>rs8_filter_options($bins,'location_code')],
        ['key'=>'type','label'=>'Condition','values'=>[
            'available'=>'Good','for_packaging'=>'For Packaging','damaged'=>'Damage'
        ]],
        ['key'=>'status','label'=>'Status','values'=>['active'=>'Active','inactive'=>'Inactive']]
    ],'Search bin code or location...')?>
    <div class="table-wrap"><table id="rs8-bins" class="rs8-list-table"><thead><tr><th>Warehouse</th><th>Bin</th><th>Inventory condition</th><th>Status</th><th class="actions-head">Actions</th></tr></thead><tbody>
      <?php foreach($bins as $b):?>
        <tr data-filter-warehouse="<?=h($b['location_code'])?>" data-filter-type="<?=h($b['type'])?>" data-filter-status="<?=$b['is_active']?'active':'inactive'?>">
          <td><b><?=h($b['location_code'])?></b><div class="ref-line"><?=h($b['location_name'])?></div></td>
          <td><b><?=h($b['code'])?></b></td>
          <td><?=rs8_bin_condition_badge((string)$b['type'])?></td>
          <td><?=badge($b['is_active']?'active':'inactive')?></td>
          <td class="actions-cell"><div class="rs8-row-actions">
            <?php if(is_role('admin')):?>
              <button type="button" class="btn light small-btn" data-edit-form="bin_update" data-edit-title="Edit storage bin description" data-record="<?=h(json_encode(['id'=>$b['id'],'name'=>$b['name']],JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT))?>">Edit</button>
              <?=form_open('bin_toggle','inline-form')?><input type="hidden" name="id" value="<?=$b['id']?>"><button class="btn light small-btn"><?=$b['is_active']?'Archive':'Reactivate'?></button></form>
            <?php endif;?>
          </div></td>
        </tr>
      <?php endforeach;?>
      <?php if(!$bins):?><tr><td colspan="5" class="empty">No storage bins configured.</td></tr><?php endif;?>
    </tbody></table></div>
  </section>
  <div>
    <?php if(is_role('admin')):?>
      <section class="card crud-cta-card" data-rs8-info-for="warehouse-guidance">
        <h3>Approved company warehouses</h3>
        <p class="note">The company uses exactly five fixed warehouses. Their names and codes cannot be added or renamed. The regular bin table shows Good, For Packaging and Damage. The three current storage conditions are Good, For Packaging and Damage. Prior storage records remain available in the audit ledger. Manage stock through approved transfers.</p>
      </section>
      <section class="card crud-cta-card rs8-inline-action-card" data-rs8-inline-action="bin_create">
        <h3>Add storage bin / inventory condition</h3>
        <?=form_open('bin_create','stack-form')?>
          <label class="field"><span>Warehouse / location</span><?=select_html('location_id',$opts)?></label>
          <p class="note" data-rs8-bin-auto-code role="status">Bin code is generated automatically when you save (GOOD-0001, PACK-0001 or DMG-0001). Existing and archived codes will not be reused.</p>
          <?=field('Bin description','name','text','',true,'placeholder="e.g. Packaging rack A1"')?>
          <label class="field"><span>Inventory condition</span><select name="type" required>
            <option value="available">Good</option>
            <option value="for_packaging">For Packaging</option>
            <option value="damaged">Damage</option>
          </select></label>
          <?php if(!$packagingReady):?>
            <p class="note">To create a For Packaging bin, run the v6.75 database upgrade first under System Maintenance &gt; Database Upgrades. Creating Good and Damage bins does not require this upgrade.</p>
          <?php endif;?>
          <button class="btn primary">Create storage bin &rarr;</button>
        </form>
      </section>
      <section class="card modal-template-card">
        <h3>Edit bin description</h3><p class="note">Generated bin codes, condition and parent warehouse are permanent. Use a controlled stock transfer to change the location or condition of physical inventory.</p>
        <?=form_open('bin_update','stack-form')?><input type="hidden" name="id" value="0"><?=field('Bin description','name','text','',true)?><button class="btn secondary">Save bin description &rarr;</button></form>
      </section>
    <?php endif;?>
  </div>
</div>
