'use strict';
/**
 * RS8 v6.71 - Receiving/Releasing quantity wheel guard.
 *
 * Chromium can increment/decrement a focused <input type="number"> when
 * the user scrolls over it. Blur before the wheel event's browser default
 * action so the quantity stays unchanged and the page/dialog scrolls normally.
 *
 * The Receiving and Releasing entry forms are moved into a SweetAlert popup
 * outside <main>, so check the current page once and delegate on document.
 * Delegation also covers OCR lines and dynamically added manual item rows.
 */
(() => {
  const page = document.querySelector('main[data-rs8-page]');
  if (!page || !['receivings', 'receiving', 'releasings', 'releasing', 'adjustments', 'adjustment'].includes(page.dataset.rs8Page)) return;

  document.addEventListener('wheel', () => {
    const focused = document.activeElement;
    if (focused?.tagName === 'INPUT' && focused.type === 'number') {
      focused.blur();
    }
  }, { capture: true, passive: true });
})();
