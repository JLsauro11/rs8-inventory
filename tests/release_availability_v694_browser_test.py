"""v6.95 browser regression: fix-stock guidance instead of removing a release line.
Actual stock/action HTML comes from app/release_availability_v694.php via PHP fixture.
No live database, posting, or deleted line.
"""
from pathlib import Path
from subprocess import run
from playwright.sync_api import sync_playwright

root=Path(__file__).resolve().parent.parent
fixture=run(['php',str(root/'tests/release_resolution_fixture_v695.php')],capture_output=True,text=True,check=True).stdout
assert 'outbound_remove_unavailable' not in fixture
assert 'Fix stock' in fixture

with sync_playwright() as p:
    browser=p.chromium.launch(headless=True,executable_path='/usr/bin/chromium',args=['--no-sandbox'])
    page=browser.new_page(viewport={'width':1550,'height':960})
    errors=[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    page.set_content(fixture)
    for name in ('app.css','prechecked_v659.css','release_availability_v694.css'):
        page.add_style_tag(content='\n'.join(line for line in (root/'assets'/name).read_text().splitlines() if not line.lstrip().startswith('@import')))
    for name in ('app.js','prechecked_v659.js','mobile_v63.js'):
        page.add_script_tag(content=(root/'assets'/name).read_text())
    page.evaluate('document.dispatchEvent(new Event("DOMContentLoaded"))')
    assert page.get_by_text('No available stock').count()==1
    assert page.get_by_text('Ready to release').count()==1
    assert page.locator('.rs8-release-stock-number').count()==2
    assert page.locator('.rs8-release-fix-stock').count()==1
    assert page.locator('form.rs8-release-unavailable-form').count()==0
    assert page.get_by_text('Remove unavailable item').count()==0
    link=page.locator('.rs8-release-fix-stock')
    assert 'product_id=100' in link.get_attribute('href')
    assert 'resolve_bin_id=7' in link.get_attribute('href')
    assert 'resolve_release_id=8' in link.get_attribute('href')
    assert link.is_visible()
    assert page.locator('tbody tr').count()==2,'No line removed after stock check'
    approve=page.locator('[data-rs8-approval-form] button')
    page.locator('input[name="confirm_prechecked"]').check()
    assert approve.is_disabled(),'Shortage must block even when checkbox checked'
    page.set_viewport_size({'width':390,'height':844})
    assert page.locator('.rs8-release-fix-stock').is_visible(),'Fix stock action visible on mobile'
    for selector in ['tbody tr:first-child td:nth-child(1)', 'tbody tr:first-child td:nth-child(2)',
                     'tbody tr:first-child td:nth-child(3)','tbody tr:first-child td:nth-child(4)',
                     'tbody tr:first-child td:nth-child(9)']:
        assert not page.locator('#rs8-release-stock-review '+selector).evaluate('e=>e.classList.contains("rs8-row-detail-cell")'),selector
    assert not errors,errors
    browser.close()
print('PASS browser v6.95: shortage status, Fix stock action, no removal form, approval blocked and mobile visibility')
