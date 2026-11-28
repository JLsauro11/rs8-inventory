"""Regression for the Current Stocks Fix stock deep link and transfer modal.
This is a synthetic browser test, not a live Hostinger or database test.
"""
from pathlib import Path
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parent.parent
html='''<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body>
<main class="main-content"><section class="card rs8-stock-resolution-guide" id="rs8-stock-resolution">
<h3>Fix stock for Releasing #8</h3><p>RS8 Pulley A - Required source bin BULACAN_WH1 / MAIN</p>
<div class="alert warning">Stock correction required: 33 PCS short.</div>
<div class="action-row"><a class="btn secondary" href="index.php?page=releasing&id=8">Return to Releasing &amp; refresh</a>
<a class="btn secondary" href="#stock-by-bin">View product stock by bin</a>
<a class="btn primary" href="#rs8-transfer-panel" data-open-modal-action="transfer_create">Transfer verified stock</a>
<a class="btn light" href="index.php?page=receivings">Post verified Receiving</a>
<a class="btn light" href="index.php?page=adjustments">Request verified Adjustment</a></div></section>
<section id="rs8-transfer-panel" class="card"><form action="#" method="post" data-modal-form data-modal-action="transfer_create" data-modal-title="Post bin stock transfer">
<label>Product<select name="product_id"><option value="">Select</option><option value="100" selected>RS8 Pulley A</option></select></label>
<label>From<select name="from_bin_id"><option value="">Select</option><option value="5">OTHER MAIN</option></select></label>
<label>To<select name="to_bin_id"><option value="">Select</option><option value="7" selected>BULACAN_WH1 / MAIN</option></select></label>
<label>Quantity<input type="number" name="qty"></label><button type="submit">Post controlled transfer</button></form></section></main></body></html>'''
with sync_playwright() as p:
    browser=p.chromium.launch(headless=True,executable_path='/usr/bin/chromium',args=['--no-sandbox'])
    page=browser.new_page(viewport={'width':1280,'height':900})
    errors=[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    page.set_content(html)
    for file in ('app.css','release_availability_v694.css'):
        page.add_style_tag(content='\n'.join(line for line in (root/'assets'/file).read_text().splitlines() if not line.lstrip().startswith('@import')))
    page.add_script_tag(content=(root/'assets/app.js').read_text())
    page.evaluate('document.dispatchEvent(new Event("DOMContentLoaded"))')
    assert page.get_by_text('Stock correction required: 33 PCS short.').is_visible()
    trigger=page.get_by_text('Transfer verified stock')
    assert trigger.is_visible()
    trigger.click()
    assert page.locator('form[data-modal-action="transfer_create"]').evaluate('(e)=>e.dataset.rs8ModalOpen')=='1', 'Transfer modal did not open'
    assert page.locator('select[name="product_id"]').input_value()=='100', 'Product preselection lost'
    assert page.locator('select[name="to_bin_id"]').input_value()=='7', 'Target source-bin preselection lost'
    assert page.locator('select[name="from_bin_id"]').input_value()=='', 'Should not invent source of transfer'
    assert page.locator('input[name="qty"]').input_value()=='', 'Should not invent physical transfer quantity'
    assert page.locator('form[data-modal-action="transfer_create"]').is_visible()
    assert not errors,errors
    browser.close()
print('PASS browser v6.95: stock-resolution guide, operational transfer modal, product/source-bin prefill, no fabricated transfer quantity.')
