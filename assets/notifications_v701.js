document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('rs8-delete-notifications');
    if (!form) return;
    const choices = [...document.querySelectorAll('[data-notice-choice]')];
    const count = document.querySelector('[data-notice-count]');
    const clear = document.querySelector('[data-notice-clear]');
    const update = () => {
        const selected = choices.filter(box => box.checked).length;
        if (count) count.textContent = selected + ' selected';
        const submit = form.querySelector('button[type="submit"]');
        if (submit) submit.disabled = selected === 0 || selected > 990;
        if (clear) clear.disabled = selected === 0;
        if (count && selected > 990) count.textContent += ' (select at most 990 per batch)';
    };
    choices.forEach(box => box.addEventListener('change', update));
    document.querySelector('[data-notice-select-visible]')?.addEventListener('click', () => {
        choices.forEach(box => {
            const row = box.closest('tr');
            if (row && !row.hidden && !row.classList.contains('rs8-page-hidden') && row.getClientRects().length) box.checked = true;
        });
        update();
    });
    document.querySelector('[data-notice-clear]')?.addEventListener('click', () => {
        choices.forEach(box => { box.checked = false; });
        update();
    });
    update();
});
