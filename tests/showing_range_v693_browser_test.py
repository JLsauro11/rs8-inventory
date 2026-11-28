"""Chromium coverage: Showing range on every eligible table, no ledger double-paging.
This uses real project JS/CSS, but not the live Hostinger server/database.
"""
from pathlib import Path
from html import escape
from playwright.sync_api import sync_playwright
root = Path(__file__).resolve().parent.parent

def table_card(identifier, count, category, *, placeholder=False):
    body=''.join(f'<tr><td>{escape(category)} {i:03d}</td><td>{i}</td></tr>' for i in range(1,count+1))
    if placeholder: body='<tr class="table-empty-row"><td colspan="2" class="empty">No records yet.</td></tr>'
    toolbar=(f'<div class="rs8-table-filters" data-filters-for="{identifier}">'
             f'<input data-table-search="{identifier}" placeholder="Search...">'
             f'<button type="button" data-filter-reset>Clear filters</button>'
             f'<span data-filter-count></span></div>')
    return (f'<section id="card-{identifier}" class="card"><h3>{escape(category)}</h3>'
            f'{toolbar}<div class="table-wrap"><table id="{identifier}"><thead>'
            '<tr><th>Item</th><th>Quantity</th></tr></thead>'
            f'<tbody>{body}</tbody></table></div></section>')

ledger_rows=''.join(f'<tr><td>Movement {i:03d}</td></tr>' for i in range(51,101))
html=('<!doctype html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
      '<body><main class="main-content">'
      + table_card('inventory',534,'Current Stocks')
      + table_card('bins',333,'Physical Bin Breakdown')
      + table_card('receiving',2,'Receiving')
      + table_card('releasing',61,'Releasing')
      + table_card('returns',8,'Returns')
      + table_card('audits',0,'Audits',placeholder=True)
      + table_card('users',1,'Users & Access')
      + '<section class="card" id="card-ledger"><h3>Movement History</h3>'
      + '<form class="rs8-pagination-bar rs8-ledger-row-select">'
      + '<span class="rs8-page-range rs8-server-page-range" role="status" data-rs8-server-summary '
      + 'data-rs8-for="movements" data-rs8-total="355">Showing 51-100 of 355</span>'
      + '<label>Rows per page <select name="rows"><option>50</option></select></label></form>'
      + '<div class="rs8-table-filters" data-filters-for="movements"><input data-table-search="movements">'
      + '<button type="button" data-filter-reset>Clear</button></div>'
      + '<div class="table-wrap"><table id="movements" data-rs8-server-paged="yes"><tbody>'
      + ledger_rows + '</tbody></table></div></section>'
      + '<section class="card"><form><div class="table-wrap"><table id="editable">'
      + '<tbody><tr><td><input value="Edit"></td></tr></tbody></table></div></form></section>'
      + '</main></body></html>')

with sync_playwright() as p:
    browser=p.chromium.launch(headless=True,executable_path='/usr/bin/chromium',args=['--no-sandbox'])
    page=browser.new_page(viewport={'width':1440,'height':900})
    errors=[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    page.set_content(html)
    for fname in ['app.css','verification_and_reports_v672.css','receipt_v611.css','print_reports_v668.css']:
        page.add_style_tag(content='\n'.join(line for line in (root/'assets'/fname).read_text().splitlines() if not line.lstrip().startswith('@import')))
    for fname in ['app.js','table_paging_v672.js']:
        page.add_script_tag(content=(root/'assets'/fname).read_text())
    page.evaluate('document.dispatchEvent(new Event("DOMContentLoaded"))')
    expected={'inventory':'Showing 1-50 of 534','bins':'Showing 1-50 of 333',
              'receiving':'Showing 1-2 of 2','releasing':'Showing 1-50 of 61',
              'returns':'Showing 1-8 of 8','audits':'Showing 0-0 of 0',
              'users':'Showing 1-1 of 1'}
    for key,status in expected.items():
        el=page.locator(f'#card-{key} .rs8-client-rows .rs8-page-range')
        assert el.count()==1,(key,'missing Showing counter')
        assert el.inner_text()==status,(key,el.inner_text(),status)
        assert page.locator(f'#card-{key} .rs8-client-rows select').count()==1,key
        assert page.locator(f'#card-{key} .rs8-client-pager').count()==1,key
    assert page.locator('#card-audits .rs8-client-rows select').is_disabled()
    assert page.locator('#card-audits .rs8-client-pager').is_hidden()
    assert page.locator('#card-audits .table-empty-row').count()==1
    assert page.locator('#card-ledger .rs8-client-rows').count()==0
    assert page.locator('#card-ledger .rs8-client-pager').count()==0
    assert page.locator('#card-ledger .rs8-server-page-range').inner_text()=='Showing 51-100 of 355'
    assert page.locator('#editable').get_attribute('data-rs8-client-pagination') is None
    assert page.locator('.rs8-client-rows').count()==len(expected)

    # Client-page range uses actual visible start/end, independent across cards.
    page.locator('#card-inventory .rs8-client-pager button:last-of-type').click()
    assert page.locator('#card-inventory .rs8-page-range').inner_text()=='Showing 51-100 of 534'
    assert page.locator('#card-bins .rs8-page-range').inner_text()=='Showing 1-50 of 333'
    page.locator('#card-inventory .rs8-client-rows select').select_option('200')
    assert page.locator('#card-inventory .rs8-page-range').inner_text()=='Showing 1-200 of 534'
    page.locator('#card-inventory .rs8-client-pager button:last-of-type').click()
    page.locator('#card-inventory .rs8-client-pager button:last-of-type').click()
    assert page.locator('#card-inventory .rs8-page-range').inner_text()=='Showing 401-534 of 534'

    # Filtered totals recalculate; clearing restores full count and page 1.
    page.locator('#card-releasing input[data-table-search]').fill('Releasing 060')
    page.wait_for_function('document.querySelector("#card-releasing .rs8-page-range").textContent==="Showing 1-1 of 1"')
    page.locator('#card-releasing input[data-table-search]').fill('Not a product')
    page.wait_for_function('document.querySelector("#card-releasing .rs8-page-range").textContent==="Showing 0-0 of 0"')
    page.locator('#card-releasing [data-filter-reset]').click()
    page.wait_for_function('document.querySelector("#card-releasing .rs8-page-range").textContent==="Showing 1-50 of 61"')

    # SQL ledger: page-only search is not misrepresented as global filtered SQL count.
    page.locator('#card-ledger input[data-table-search]').fill('Movement 058')
    page.wait_for_function('document.querySelector("#card-ledger .rs8-server-page-range").textContent.includes("Showing 1 of 50 on this page")')
    assert '355 matching overall' in page.locator('#card-ledger .rs8-server-page-range').inner_text()
    page.locator('#card-ledger [data-filter-reset]').click()
    page.wait_for_function('document.querySelector("#card-ledger .rs8-server-page-range").textContent==="Showing 51-100 of 355"')

    # Mobile: counters stay visible, with all editable inputs untouched.
    page.set_viewport_size({'width':390,'height':844})
    for key in expected:
        assert page.locator(f'#card-{key} .rs8-page-range').is_visible(),key
    assert not errors,errors
    print('PASS Chromium v6.93: Showing for Stocks, bins, Receiving, Releasing, Returns, Audits (empty), Users, SQL Movement History; navigation, filters, range, zero rows and mobile.')
    browser.close()
