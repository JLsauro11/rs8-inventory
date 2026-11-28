'use strict';
// The existing PHP handler remains authoritative for approval and stock confirmation.
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.rs8-cancel-review-form').forEach(form => {
        const verify = form.querySelector('[data-rs8-void-review-check]');
        const approve = form.querySelector('[data-rs8-review-approve]');
        if (!verify || !approve) return;
        const sync = () => { approve.disabled = !verify.checked; };
        verify.addEventListener('change', sync);
        window.addEventListener('pageshow', sync);
        sync();
    });
});
