'use strict';
/* RS8 v6.10 — Global modal backdrop policy.
 * Background taps/clicks are inert. Users close dialogs with visible actions
 * (X/Cancel/Close) or the standard keyboard Escape close request.
 * No inventory or form-submission logic runs in this file.
 */
(() => {
  // All SweetAlert2 confirmations, notices, and form dialogs share the policy.
  // Explicit options in a future module cannot silently opt back into light dismiss.
  let guardedLibrary = null;
  function installSweetAlertGuard() {
    if (!window.Swal || window.Swal === guardedLibrary || typeof window.Swal.mixin !== 'function') return;
    const guardedSwal = window.Swal.mixin({ allowOutsideClick: false });
    const originalFire = guardedSwal.fire;
    if (typeof originalFire === 'function') {
      guardedSwal.fire = function (...args) {
        if (args[0] && typeof args[0] === 'object' && !Array.isArray(args[0])) {
          args[0] = { ...args[0], allowOutsideClick: false };
        }
        return originalFire.apply(this, args);
      };
    }
    guardedLibrary = guardedSwal;
    // The CDN is optional and may finish after a native dialog has opened.
    // Do not switch popup engines in the middle of a native form or confirm:
    // SweetAlert would render underneath the browser's native top layer.
    if (document.querySelector('dialog[open]')) {
      window.Swal = undefined;
      const restoreWhenClosed = () => {
        if (document.querySelector('dialog[open]')) return;
        document.removeEventListener('close', restoreWhenClosed, true);
        window.Swal = guardedSwal;
      };
      document.addEventListener('close', restoreWhenClosed, true);
    } else {
      window.Swal = guardedSwal;
    }
  }
  installSweetAlertGuard();
  document.getElementById('rs8-sweetalert-library')?.addEventListener('load', installSweetAlertGuard, {once:true});

  // Newer browsers understand closedby="closerequest": backdrop light dismiss
  // is disabled, but explicit close() and Escape remain available.
  function protectDialog(dialog) {
    if (!(dialog instanceof HTMLDialogElement)) return;
    if (dialog.getAttribute('closedby') !== 'none') {
      dialog.setAttribute('closedby', 'closerequest');
    }
  }
  document.querySelectorAll('dialog').forEach(protectDialog);
  // Includes dynamically created fallback dialogs when SweetAlert2 is offline.
  const observer = new MutationObserver(mutations => {
    for (const mutation of mutations) {
      for (const node of mutation.addedNodes) {
        if (!(node instanceof Element)) continue;
        if (node.matches('dialog')) protectDialog(node);
        node.querySelectorAll('dialog').forEach(protectDialog);
      }
    }
  });
  observer.observe(document.documentElement, { childList: true, subtree: true });

  // A native <dialog> receives backdrop clicks with target === dialog. Capture
  // before per-modal handlers so none can interpret that tap as permission to
  // close, or forward it to an underlying page control.
  document.addEventListener('click', event => {
    if (event.target instanceof HTMLDialogElement && event.target.open) {
      event.preventDefault();
      event.stopImmediatePropagation();
    }
  }, true);
})();
