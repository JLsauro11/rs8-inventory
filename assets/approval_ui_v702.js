'use strict';
// UI convenience only: PHP revalidates stock, evidence, role and preview under locks.
document.addEventListener('DOMContentLoaded', () => {
    const number = n => n.toLocaleString('en-US');
    document.querySelectorAll('form').forEach(form => {
        const preview = form.querySelector('[data-void-preview]');
        const confirm = form.querySelector('[data-void-confirm], [data-rs8-void-review-check]');
        const approve = form.querySelector('[data-void-approve], [data-rs8-review-approve]');
        if (!confirm || !approve) return;
        const remarks = form.querySelector('[name="review_note"], [name="cancel_reason"]');
        if (!preview) {
            // Unavailable stock preview must never enable approval; rejection remains possible.
            approve.disabled = true;
            return;
        }
        const mode = preview.querySelector('[data-void-mode]');
        const recount = preview.querySelector('[data-void-recount]');
        const recordConfirm = preview.querySelector('[data-void-record-confirm]');
        const message = preview.querySelector('[data-void-form-message]');
        const lines = [...preview.querySelectorAll('[data-void-line]')];
        const sync = () => {
            const record = mode && mode.value === 'record_only';
            let complete = true;
            let waiting = 0;
            let mismatch = 0;
            let blocked = 0;
            let evidenceMissing = 0;
            preview.querySelectorAll('[data-void-record-only]').forEach(el => {
                el.hidden = !record;
                el.querySelectorAll('input').forEach(input => {input.disabled = !record;});
            });
            lines.forEach(line => {
                const stock = Number(line.dataset.stock);
                const delta = record ? 0 : Number(line.dataset.delta);
                const reserved = Number(line.dataset.reserved);
                const target = stock + delta;
                const needs = record || (recount && recount.checked) || line.dataset.requiresCount === '1';
                const invalidStock = target < 0 || target > 2147483647 || (delta < 0 && target < reserved);
                line.querySelector('[data-void-target]').textContent = number(target);
                line.querySelector('[data-void-delta]').textContent = (delta > 0 ? '+' : '') + number(delta);
                line.querySelector('[data-void-stock-error]').hidden = !invalidStock;
                if (invalidStock) blocked++;
                const wrap = line.querySelector('[data-void-count-wrap]');
                const count = line.querySelector('[data-void-count]');
                const countMsg = line.querySelector('[data-void-count-message]');
                const status = line.querySelector('[data-void-line-status]');
                wrap.hidden = !needs;
                count.disabled = !needs;
                // Do not set required: the separate Reject button must work without counts.
                const valid = !needs || (/^\d{1,10}$/.test(count.value) && Number(count.value) <= 2147483647 && Number(count.value) === target);
                const wrong = needs && count.value !== '' && !valid;
                count.setAttribute('aria-invalid', wrong ? 'true' : 'false');
                if (needs && !valid) {
                    if (count.value === '') waiting++; else mismatch++;
                }
                countMsg.textContent = !needs ? 'No new physical count required.' : count.value === '' ? 'Enter actual verified count.' : valid ? 'Count matches selected resolution.' : 'Count does not match selected resolution.';
                status.className = 'pill ' + (needs && !valid ? 'warning' : 'success');
                status.textContent = needs ? (valid ? 'Count verified' : 'Count required') : line.dataset.verifiedSource === '1' ? 'Existing verified record' : 'Ledger review';
                const evidence = line.querySelector('[data-void-evidence]');
                if (record && (!evidence || !/^\s*[1-9][0-9]{0,17}(?:\s*,\s*[1-9][0-9]{0,17})*\s*$/.test(evidence.value))) evidenceMissing++;
                complete = complete && valid && !invalidStock;
            });
            const reasonOK = !remarks || remarks.value.trim().length >= 8;
            const recordOK = !record || (recordConfirm && recordConfirm.checked && evidenceMissing === 0);
            const ready = complete && reasonOK && confirm.checked && recordOK;
            approve.disabled = !ready;
            const hint = blocked ? 'Approval blocked: insufficient unreserved stock or invalid projected balance.' :
                mismatch ? mismatch + ' physical count(s) do not match the selected resolution.' :
                waiting ? 'Enter verified physical quantities for ' + waiting + ' required line(s).' :
                evidenceMissing ? 'Enter correction movement IDs for every affected line.' :
                !reasonOK ? 'Enter review remarks / supporting evidence (at least 8 characters).' :
                !recordOK ? 'Confirm the record-only correction evidence.' :
                !confirm.checked ? 'Confirm the original posting and supporting records.' :
                'Ready for Admin approval. The server will recheck the live stock and evidence.';
            if (message) {
                message.textContent = hint;
                message.dataset.state = ready ? 'ready' : (blocked || mismatch ? 'blocked' : 'waiting');
            }
        };
        form.addEventListener('input', sync);
        form.addEventListener('change', sync);
        window.addEventListener('pageshow', sync);
        sync();
    });
});
