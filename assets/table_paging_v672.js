'use strict';
/* RS8 v6.93 - consistent "Showing" for all eligible read-only inventory tables.
 * TOP: Showing N-M of T + Rows per page (50/100/200), even for empty lists.
 * BOTTOM: Page N / M, Previous and Next, as in the SQL-paged Movement History.
 * Never removes rows, changes physical stock, or slices exported reports.
 * Editable forms/dialogs are deliberately excluded; they need all rows.
 */
document.addEventListener('DOMContentLoaded', () => {
  // Movement History has SQL pagination. Give it the identical visible range
  // while retaining the true global database count and server-side paging.
  // Global ledger search is now server-side; local toolbar support is retained for legacy fixtures.
  document.querySelectorAll('[data-rs8-server-summary]').forEach(range => {
    const tableId = range.dataset.rs8For;
    const table = tableId ? document.getElementById(tableId) : null;
    if (!table || table.dataset.rs8ServerPaged !== 'yes') return;
    const toolbar = document.querySelector(`[data-filters-for="${CSS.escape(tableId)}"]`);
    const originalRange = range.textContent.trim();
    const total = Number(range.dataset.rs8Total) || 0;
    const loaded = Array.from(table.tBodies?.[0]?.rows || []).filter(row =>
      !row.classList.contains('table-empty-row') && !row.querySelector('td.empty'));
    const update = () => {
      const visible = loaded.filter(row => !row.hidden).length;
      range.textContent = visible === loaded.length
        ? originalRange
        : `Showing ${visible} of ${loaded.length} on this page (${total.toLocaleString('en-US')} matching overall)`;
    };
    if (toolbar) {
      const refresh = () => queueMicrotask(update);
      toolbar.addEventListener('input', refresh);
      toolbar.addEventListener('change', refresh);
      toolbar.querySelector('[data-filter-reset]')?.addEventListener('click', refresh);
    }
    update();
  });

  document.querySelectorAll('.table-wrap table').forEach(table => {
    if (table.dataset.rs8ServerPaged === 'yes') return;
    const tbody = table.tBodies?.[0];
    if (!tbody) return;
    const rows = Array.from(tbody.rows).filter(row => !row.classList.contains('table-empty-row') && !row.querySelector('td.empty'));
    // Empty read-only lists must still show Showing 0-0 of 0. Editable
    // forms/dialogs stay fully visible without client pagination.
    if (table.closest('form,dialog,.swal2-container')) return;
    const wrap = table.closest('.table-wrap');
    if (!wrap) return;
    table.dataset.rs8ClientPagination = 'yes';

    // Header selector: above each table's search/filter toolbar, matching the
    // placement of Movement History's Rows per page control.
    const bar = document.createElement('div');
    bar.className = 'rs8-pagination-bar rs8-client-rows';
    const range = document.createElement('span');
    range.className = 'rs8-page-range';
    range.setAttribute('role', 'status');
    range.setAttribute('aria-live', 'polite');
    const selectLabel = document.createElement('label');
    selectLabel.textContent = 'Rows per page';
    const select = document.createElement('select');
    select.setAttribute('aria-label', 'Rows per page');
    for (const amount of [50, 100, 200]) {
      const option = document.createElement('option');
      option.value = String(amount);
      option.textContent = String(amount);
      select.appendChild(option);
    }
    select.value = '50';
    select.disabled = rows.length === 0;
    selectLabel.appendChild(select);
    bar.append(range, selectLabel);

    // Footer navigation: the same shape/position as Movement History's pager,
    // below the final table row instead of beside the top page-size select.
    const pager = document.createElement('nav');
    pager.className = 'rs8-ledger-pager rs8-client-pager';
    pager.setAttribute('aria-label', (table.id || 'Table') + ' pages');
    const count = document.createElement('span');
    count.className = 'rs8-page-counter';
    const back = document.createElement('button');
    back.type = 'button';
    back.className = 'btn secondary';
    back.textContent = '\u2190 Previous';
    const next = document.createElement('button');
    next.type = 'button';
    next.className = 'btn secondary';
    next.textContent = 'Next \u2192';
    pager.append(count, back, next);

    const toolbar = table.id ? document.querySelector(`[data-filters-for="${CSS.escape(table.id)}"]`) : null;
    if (toolbar && wrap.parentElement?.contains(toolbar)) toolbar.insertAdjacentElement('beforebegin', bar);
    else wrap.insertAdjacentElement('beforebegin', bar);
    wrap.insertAdjacentElement('afterend', pager);

    let page = 1;
    const redraw = () => {
      // A row.hidden flag represents an actual search/filter exclusion. Paging
      // uses a separate CSS class, so scrolling pages cannot alter filter data.
      const matches = rows.filter(row => !row.hidden);
      const per = Number(select.value) || 50;
      const pages = Math.max(1, Math.ceil(matches.length / per));
      page = Math.min(pages, Math.max(1, page));
      const start = (page - 1) * per;
      const end = Math.min(matches.length, start + per);
      const shown = new Set(matches.slice(start, end));
      for (const row of rows) row.classList.toggle('rs8-page-hidden', !row.hidden && !shown.has(row));
      range.textContent = matches.length ? `Showing ${start + 1}-${end} of ${matches.length}` : 'Showing 0-0 of 0';
      count.textContent = `Page ${page} / ${pages}`;
      pager.hidden = pages <= 1;
      back.hidden = page <= 1;
      next.hidden = page >= pages;
      back.disabled = page <= 1;
      next.disabled = page >= pages;
      document.dispatchEvent(new CustomEvent('rs8:pagination-change', {detail: {table: table.id, page, per}}));
    };
    const showPage = direction => {
      page += direction;
      redraw();
      wrap.scrollIntoView({block: 'start', behavior: 'smooth'});
    };
    back.addEventListener('click', () => showPage(-1));
    next.addEventListener('click', () => showPage(1));
    select.addEventListener('change', () => {page = 1; redraw();});
    if (toolbar) {
      // app.js attaches its search/filter handlers earlier; let those update
      // row.hidden before computing the correct count and first page.
      const refresh = () => {page = 1; queueMicrotask(redraw);};
      toolbar.addEventListener('input', refresh);
      toolbar.addEventListener('change', refresh);
      toolbar.querySelector('[data-filter-reset]')?.addEventListener('click', refresh);
    }
    if (table.id) {
      // Also cover legacy table searches without the shared filter toolbar.
      document.querySelectorAll('[data-live-search]').forEach(input => {
        if (input.dataset.liveSearch === table.id) {
          input.addEventListener('input', () => {page = 1; queueMicrotask(redraw);});
        }
      });
    }
    redraw();
  });
});
