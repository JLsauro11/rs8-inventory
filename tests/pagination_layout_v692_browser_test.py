"""Chromium regression for shared pagination layout + filtering, not a live Hostinger test."""
from pathlib import Path
from playwright.sync_api import sync_playwright
from html import escape
import tempfile
root = Path(__file__).resolve().parent.parent

def card(identifier, count, prefix, with_toolbar=True):
    row_markup = ''.join(
        f'<tr><td>{escape(prefix)} {i:03d}</td><td>{i * 2}</td></tr>'
        for i in range(1, count + 1)
    )
    tools = (f'<div class="rs8-table-filters" data-filters-for="{identifier}">'
             f'<label><input data-table-search="{identifier}" placeholder="Search items..."></label>'
             f'<button type="button" data-filter-reset>Clear filters</button>'
             f'<span data-filter-count></span></div>') if with_toolbar else ''
    return (f'<section class="card" id="card-{identifier}"><div class="card-head">'
            f'<h3>{escape(prefix)} list</h3></div>{tools}'
            f'<div class="table-wrap"><table id="{identifier}" class="rs8-list-table">'
            f'<thead><tr><th>Product</th><th>Qty</th></tr></thead><tbody>{row_markup}'
            '</tbody></table></div></section>')

html = ('<!doctype html><html lang="en"><head><meta charset="utf-8">'
        '<meta name="viewport" content="width=device-width, initial-scale=1"></head>'
        '<body><main class="main-content" style="max-width:1170px;margin:auto;padding:22px">'
        + card('stock-table', 534, 'Product')
        + card('stock-by-bin', 333, 'Bin')
        + card('rs8-products', 76, 'Master', with_toolbar=False)
        + '<section class="card"><div class="table-wrap"><table id="rs8-movements" data-rs8-server-paged="yes"><tbody><tr><td>Existing SQL pager</td></tr></tbody></table></div></section>'
        + '<section class="card"><form><div class="table-wrap"><table id="editable-form-table"><tbody><tr><td><input value="Do not paginate"></td></tr></tbody></table></div></form></section>'
        + '</main></body></html>')
with sync_playwright() as p:
    browser = p.chromium.launch(headless=True, executable_path='/usr/bin/chromium', args=['--no-sandbox'])
    page = browser.new_page(viewport={'width': 1550, 'height': 950})
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.set_content(html)
    for style in ['app.css', 'receipt_v611.css', 'verification_and_reports_v672.css',
                  'report_table_layout_v673.css', 'print_reports_v668.css']:
        page.add_style_tag(content='\n'.join(line for line in (root/'assets'/style).read_text().splitlines() if not line.lstrip().startswith('@import')))
    for script in ['app.js', 'table_paging_v672.js']:
        page.add_script_tag(content=(root/'assets'/script).read_text())
    page.evaluate('document.dispatchEvent(new Event("DOMContentLoaded"))')

    def state(identifier):
        return page.evaluate('''id => {
          const table=document.getElementById(id),rows=[...table.tBodies[0].rows];
          const card=table.closest('.card');
          const sel=card.querySelector('.rs8-client-rows select');
          const pager=card.querySelector('.rs8-client-pager');
          return {visible:rows.filter(r=>!r.hidden&&!r.classList.contains('rs8-page-hidden')).length,
                  total:rows.length,
                  rowsPerPage:sel?.value,
                  page:pager?.querySelector('.rs8-page-counter')?.textContent,
                  footerHidden:pager?.hidden,
                  previousHidden:pager?.querySelector('button:first-of-type')?.hidden,
                  nextHidden:pager?.querySelector('button:last-of-type')?.hidden,
                  topCount:card.querySelector('.rs8-page-range')?.textContent,
                  topBeforeFilters:!!card.querySelector('.rs8-client-rows + .rs8-table-filters'),
                  footerAfterTable:table.closest('.table-wrap').nextElementSibling===pager,
                  inForm:!!table.closest('form')};
        }''', identifier)

    s = state('stock-table')
    assert s == {'visible':50,'total':534,'rowsPerPage':'50','page':'Page 1 / 11',
                 'footerHidden':False,'previousHidden':True,'nextHidden':False,
                 'topCount':'Showing 1-50 of 534','topBeforeFilters':True,
                 'footerAfterTable':True,'inForm':False}, s
    second = state('stock-by-bin')
    assert second['page']=='Page 1 / 7' and second['visible']==50
    third = state('rs8-products')
    assert third['page']=='Page 1 / 2' and third['visible']==50
    assert page.locator('#rs8-movements').get_attribute('data-rs8-client-pagination') is None
    assert page.locator('#editable-form-table').get_attribute('data-rs8-client-pagination') is None
    assert page.locator('.rs8-client-rows').count()==3
    assert page.locator('.rs8-client-pager').count()==3

    # The first page has Next only; footer appears AFTER table (as in Movement History).
    page.locator('#card-stock-table .rs8-client-pager button:last-of-type').click()
    s=state('stock-table')
    assert s['visible']==50 and s['page']=='Page 2 / 11' and not s['previousHidden']
    assert state('stock-by-bin')['page']=='Page 1 / 7', 'Tables must paginate independently'

    # Row count changes page navigation, but does not remove or alter records.
    page.locator('#card-stock-table .rs8-client-rows select').select_option('200')
    s=state('stock-table')
    assert s['visible']==200 and s['page']=='Page 1 / 3' and s['total']==534, s
    page.locator('#card-stock-table .rs8-client-pager button:last-of-type').click()
    assert state('stock-table')['page']=='Page 2 / 3'

    # Search across all rows resets the page and hides the unnecessary footer.
    page.locator('#card-stock-table input[data-table-search]').fill('Product 007')
    page.wait_for_function("document.querySelector('#card-stock-table .rs8-page-range').textContent === 'Showing 1-1 of 1'")
    s=state('stock-table')
    assert s['visible']==1 and s['footerHidden'] and s['page']=='Page 1 / 1', s
    page.locator('#card-stock-table [data-filter-reset]').click()
    page.wait_for_function("document.querySelector('#card-stock-table .rs8-page-range').textContent === 'Showing 1-200 of 534'")
    assert state('stock-table')['page']=='Page 1 / 3'

    # Check the bottom navigation visually in a compact design preview.
    page.locator('#card-stock-table .rs8-client-pager').screenshot(path=str(Path(tempfile.gettempdir()) / 'rs8_pagination_v692_footer_preview.png'))
    page.locator('#card-stock-table .rs8-client-rows').screenshot(path=str(Path(tempfile.gettempdir()) / 'rs8_pagination_v692_top_preview.png'))

    # Print should render all filter-matching rows rather than only current 200.
    page.emulate_media(media='print')
    printed = page.evaluate('''() => [...document.querySelectorAll('#stock-table tbody tr')].filter(
        r => getComputedStyle(r).display !== 'none').length''')
    assert printed==534, f'Print must show all 534 matching rows, not only the on-screen page: {printed}'
    assert not page.locator('#card-stock-table .rs8-client-pager').is_visible()
    assert not page.locator('#card-stock-table .rs8-client-rows').is_visible()
    page.emulate_media(media='screen')

    # Phone view uses the same paging, not a second Show more control.
    page.set_viewport_size({'width':390,'height':844})
    assert state('stock-table')['page']=='Page 1 / 3'
    assert page.locator('#card-stock-table .rs8-client-rows').is_visible()
    assert page.locator('#card-stock-table .rs8-client-pager').is_visible()
    assert not errors, errors
    print('PASS Chromium: 534 Current Stocks, 333 physical bins, Product Master, standalone Movement History, form exclusions, filtered counts, 50/100/200, print full rows, and mobile navigation.')
    browser.close()
