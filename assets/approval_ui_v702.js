'use strict';
// UI only. All inventory, evidence, reason and role checks remain server-side.
function rs8InitCancellationForms(doc, win) {
    const number = n => n.toLocaleString('en-US');
    doc.querySelectorAll('form').forEach(form => {
        const approve = form.querySelector('[data-void-approve], [data-rs8-review-approve], [data-void-request], [data-cancel-submit]');
        if (!approve) return;
        const preview = form.querySelector('[data-void-preview]');
        const confirm = form.querySelector('[data-void-confirm], [data-rs8-void-review-check]');
        const requestOnly = approve.hasAttribute('data-void-request');
        const needsPreview = !!confirm && !requestOnly;
        const remarks = form.querySelector('[name="review_note"], [name="cancel_reason"]');
        const mode = preview?.querySelector('[data-void-mode]');
        const recordConfirm = preview?.querySelector('[data-void-record-confirm]');
        const message = form.querySelector('[data-void-form-message]');
        const lines = preview ? [...preview.querySelectorAll('[data-void-line]')] : [];
        if (message) {
            if (!message.id) message.id = 'rs8-cancel-status-' + (++rs8InitCancellationForms.sequence);
            approve.setAttribute('aria-describedby', message.id);
        }
        const sync = () => {
            const record = mode?.value === 'record_only';
            let complete = true, waiting = 0, mismatch = 0, blocked = 0, evidenceMissing = 0;
            preview?.querySelectorAll('[data-void-record-only]').forEach(el => {
                el.hidden = !record;
                el.querySelectorAll('input').forEach(input => { input.disabled = !record; });
            });
            lines.forEach(line => {
                const stock = Number(line.dataset.stock);
                const delta = record ? 0 : Number(line.dataset.delta);
                const reserved = Number(line.dataset.reserved);
                const target = stock + delta;
                const needs = record || line.dataset.requiresCount === '1';
                const invalidStock = !Number.isSafeInteger(target) || target < 0 || target > 2147483647 || (delta < 0 && target < reserved);
                line.querySelector('[data-void-target]').textContent = number(target);
                line.querySelector('[data-void-delta]').textContent = (delta > 0 ? '+' : '') + number(delta);
                line.querySelector('[data-void-stock-error]').hidden = !invalidStock;
                if (invalidStock) blocked++;
                const wrap = line.querySelector('[data-void-count-wrap]');
                const count = line.querySelector('[data-void-count]');
                const countMsg = line.querySelector('[data-void-count-message]');
                const status = line.querySelector('[data-void-line-status]');
                if (wrap) wrap.hidden = !needs;
                if (count) count.disabled = !needs;
                const valid = !needs || (!!count && /^\d{1,10}$/.test(count.value) && Number(count.value) <= 2147483647 && Number(count.value) === target);
                const wrong = needs && !!count && count.value !== '' && !valid;
                if (count) count.setAttribute('aria-invalid', wrong ? 'true' : 'false');
                if (needs && !valid) {
                    if (!count || count.value === '') waiting++;
                    else mismatch++;
                }
                if (countMsg) countMsg.textContent = !needs ? '' : !count || count.value === '' ? 'Enter the actual verified quantity for this discrepancy.' : valid ? 'Verified quantity matches the selected resolution.' : 'Verified quantity does not match the selected resolution.';
                status.className = 'pill ' + (needs && !valid ? 'warning' : 'success');
                status.textContent = needs ? (valid ? 'Reconciled' : 'Reconciliation required') : line.dataset.verifiedSource === '1' ? 'Existing verified record' : 'Ledger review';
                const evidence = line.querySelector('[data-void-evidence]');
                if (record && (!evidence || !/^\s*[1-9][0-9]{0,17}(?:\s*,\s*[1-9][0-9]{0,17})*\s*$/.test(evidence.value))) evidenceMissing++;
                complete = complete && valid && !invalidStock;
            });
            const reasonOK = !!remarks && remarks.value.trim().length >= 8 && (remarks.maxLength < 0 || remarks.value.length <= remarks.maxLength);
            const recordOK = !record || (!!recordConfirm?.checked && evidenceMissing === 0);
            const confirmed = !confirm || confirm.checked;
            const previewOK = !needsPreview || !!preview;
            const ready = reasonOK && confirmed && previewOK && complete && recordOK;
            approve.disabled = !ready;
            const unposted = form.classList.contains('rs8-unposted-cancel-form');
            const missingReason = unposted ? 'Enter at least 8 characters to enable cancellation.' : 'Enter a reason (at least 8 characters) to enable ' + (requestOnly || approve.hasAttribute('data-cancel-submit') ? 'this action.' : 'approval.');
            const hint = !reasonOK ? missingReason :
                !previewOK ? 'Approval blocked: stock preview unavailable. Reload the request.' :
                blocked ? 'Approval blocked: insufficient unreserved stock or invalid projected balance.' :
                mismatch ? 'Reconcile ' + mismatch + ' flagged product/bin quantity difference(s) before approval.' :
                waiting ? 'Additional reconciliation is required for ' + waiting + ' flagged product/bin line(s). Review the verified quantities.' :
                evidenceMissing ? 'Enter correction movement IDs for every affected line.' :
                !recordOK ? 'Confirm the record-only correction evidence.' :
                !confirmed ? 'Confirm that the original posting and supporting records have been reviewed.' :
                unposted ? (form.querySelector('[name="cancel_direct"][value="yes"]') ? 'Ready to cancel.' : 'Ready to submit cancellation request.') :
                requestOnly ? 'Ready to submit to Admin for review.' : 'Ready to continue. The server will validate the decision.';
            if (message) {
                message.textContent = hint;
                message.dataset.state = ready ? 'ready' : (!previewOK || blocked || mismatch ? 'blocked' : 'waiting');
            }
        };
        form.addEventListener('input', sync);
        form.addEventListener('change', sync);
        form.addEventListener('reset', () => win.requestAnimationFrame(sync));
        win.addEventListener('pageshow', sync);
        sync();
    });
}
rs8InitCancellationForms.sequence = 0;
document.addEventListener('DOMContentLoaded', () => rs8InitCancellationForms(document, window));
