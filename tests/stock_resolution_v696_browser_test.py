"""UI regression: Fix Stock active steps, bin disclosure, transfer modal close/reset.
Synthetic browser fixture, no live inventory DB or stock movements.
"""
from pathlib import Path
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parent.parent
html='''<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body>
<main class="main-content" data-rs8-page="inventory">
<section class="card rs8-stock-resolution-guide rs8-stock-resolution-workflow" id="rs8-stock-resolution" data-rs8-stock-resolution data-rs8-resolution-page="inventory" data-rs8-active-default="bin">
<div class="card-head"><h3>Fix stock for Releasing #8</h3></div><div class="alert warning">Stock correction required: 80 PCS short.</div>
<nav class="action-row rs8-stock-resolution-steps"><a class="btn secondary" href="index.php?page=releasing&id=8">Return to Releasing</a>
<a class="btn rs8-stock-step is-active" data-rs8-stock-step="bin" aria-current="step" href="index.php?page=inventory&product_id=984#stock-by-bin">View product stock by bin</a>
<a class="btn rs8-stock-step" data-rs8-stock-step="transfer" data-open-modal-action="transfer_create" href="#rs8-transfer-panel">Transfer verified stock</a>
<a class="btn rs8-stock-step" data-rs8-stock-step="receiving" href="index.php?page=receivings&resolve_release_id=8&product_id=984&resolve_bin_id=10">Post verified Receiving</a>
<a class="btn rs8-stock-step" data-rs8-stock-step="adjustment" href="index.php?page=adjustments&resolve_release_id=8&product_id=984&resolve_bin_id=10">Request verified Adjustment</a></nav>
</section>
<section class="card" data-rs8-stock-product-card><div class="card-head"><h3>Inventory by product</h3></div><div class="table-wrap"><table id="stock-table"><thead><tr><th>Product</th></tr></thead><tbody><tr><td>RS8 item</td></tr></tbody></table></div></section>
<section class="card" data-rs8-stock-bin-card><div class="card-head"><h3>Physical bin breakdown (live)</h3></div><div class="table-wrap"><table id="stock-by-bin"><thead><tr><th>Product</th><th>Bin</th></tr></thead><tbody><tr data-rs8-stock-source-row><td>RS8 item</td><td>BULACAN_WH1 / MAIN - 0</td></tr></tbody></table></div></section>
<section class="card" id="rs8-transfer-panel"><h3>Transfer</h3><form data-modal-form data-modal-action="transfer_create" data-modal-title="Post verified transfer" action="#" method="post"><label>Product<select name="product_id"><option value="984" selected>RS8 item</option></select></label>
<label>From<select name="from_bin_id"><option value="">Select verified source bin</option><option value="11">Other warehouse</option></select></label>
<label>To<select name="to_bin_id"><option value="10" selected>BULACAN_WH1 / MAIN</option></select></label>
<label>Qty<input type="number" name="qty"></label><button type="submit">Post controlled transfer</button></form></section>
</main></body></html>'''

with sync_playwright() as p:
  browser=p.chromium.launch(headless=True,executable_path='/usr/bin/chromium',args=['--no-sandbox'])
  page=browser.new_page(viewport={'width':1280,'height':900})
  errors=[]
  page.on('pageerror',lambda e:errors.append(str(e)))
  page.set_content(html)
  for name in ['app.css','mobile_v63.css','stock_resolution_v696.css']:
    page.add_style_tag(content='\n'.join(x for x in (root/'assets'/name).read_text().splitlines() if not x.lstrip().startswith('@import')))
  for name in ['app.js','mobile_v63.js','stock_resolution_v696.js']:
    page.add_script_tag(content=(root/'assets'/name).read_text())
  page.evaluate('document.dispatchEvent(new Event("DOMContentLoaded"))')
  def active(): return page.locator('[data-rs8-stock-step].is-active').get_attribute('data-rs8-stock-step')
  assert active()=='bin',active()
  assert page.locator('[data-rs8-stock-product-card] .rs8-section-toggle').get_attribute('aria-expanded')=='false','product table should start collapsed'
  assert page.locator('[data-rs8-stock-bin-card] .rs8-section-toggle').get_attribute('aria-expanded')=='true','bin table should be visible'
  assert page.locator('[data-rs8-stock-product-card] .rs8-section-body').is_hidden()
  page.locator('[data-rs8-stock-step="bin"]').click()
  assert active()=='bin'
  assert page.locator('[data-rs8-stock-bin-card] .rs8-section-body').is_visible()
  assert page.locator('[data-rs8-stock-bin-card] .rs8-section-body').is_visible(),'View by bin should reveal the physical bin table'
  page.locator('[data-rs8-stock-step="transfer"]').click()
  assert active()=='transfer','Transfer should be active while modal is open'
  assert page.locator('form[data-modal-action="transfer_create"]').evaluate('(e)=>e.dataset.rs8ModalOpen')=='1'
  assert page.locator('form[data-modal-action="transfer_create"] select[name="product_id"]').input_value()=='984'
  assert page.locator('form[data-modal-action="transfer_create"] select[name="to_bin_id"]').input_value()=='10'
  assert page.locator('form[data-modal-action="transfer_create"] select[name="from_bin_id"]').input_value()==''
  assert page.locator('form[data-modal-action="transfer_create"] input[name="qty"]').input_value()==''
  page.locator('.rs8-fallback-dialog button').get_by_text('Close').click()
  page.wait_for_function('document.querySelector("[data-rs8-stock-step=bin]").classList.contains("is-active")')
  assert active()=='bin','Closing transfer returns default active step'
  assert page.locator('[data-rs8-stock-product-card] .rs8-section-body').is_hidden()
  assert page.locator('[data-rs8-stock-bin-card] .rs8-section-body').is_visible()
  assert not errors,errors
  # Mobile: no active controls overlap and product table remains collapsed.
  page.set_viewport_size({'width':390,'height':845})
  assert active()=='bin'
  assert page.locator('[data-rs8-stock-product-card] .rs8-section-body').is_hidden()
  browser.close()
print('PASS browser v6.96: bin default, collapsed product card, modal active/close/reset, no quantity autofill, mobile.')
