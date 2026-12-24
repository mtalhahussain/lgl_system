export const minor = value => {
    if (!/^\d+(?:\.\d{0,2})?$/.test(String(value ?? ''))) return NaN;
    const [whole, fraction = ''] = String(value).split('.');
    return Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
};

/** Shows entered total, required total and the difference (minor units) for the installment amounts in a form. */
export function renderScheduleTotal(output, required) {
    if (!output) return;
    const money = value => output.dataset.currency + ' ' + (value / 100).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const amounts = [...output.closest('form').querySelectorAll('[name^="schedule["][name$="[amount]"]')]
        .filter(input => !input.disabled && input.value !== '').map(input => minor(input.value));
    const total = amounts.reduce((sum, amount) => sum + amount, 0);
    output.hidden = !Number.isSafeInteger(required) || !Number.isSafeInteger(total);
    if (output.hidden) return;
    const left = required - total;
    output.textContent = 'Total ' + money(total) + ' / Required ' + money(required) + ' / '
        + (left === 0 ? 'Complete' : left > 0 ? 'Remaining ' + money(left) : 'Too much by ' + money(-left));
    output.classList.toggle('text-success', left === 0);
    output.classList.toggle('text-danger', left < 0);
}

/** "+" shows the next blank installment row; "−" clears a row and moves it to the end. Two rows always stay. */
export function initInstallmentRows(root) {
    const all = () => [...root.querySelectorAll('[data-installment-row]')];
    const fields = row => [...row.querySelectorAll('input[name]')];
    const add = root.querySelector('[data-installment-add]');
    const refresh = () => {
        const rows = all();
        const shown = rows.filter(row => !row.hidden).length;
        rows.forEach((row, index) => {
            row.querySelector('[data-installment-number]').textContent = index + 1;
            const remove = row.querySelector('[data-installment-remove]');
            remove.hidden = shown <= 2;
            remove.setAttribute('aria-label', 'Remove installment ' + (index + 1));
        });
        add.hidden = shown >= rows.length;
    };
    add.addEventListener('click', () => {
        const row = all().find(item => item.hidden);
        if (!row) return;
        row.hidden = false;
        refresh();
        fields(row)[0].focus();
    });
    root.addEventListener('click', event => {
        const row = event.target.closest('[data-installment-remove]')?.closest('[data-installment-row]');
        if (!row || all().filter(item => !item.hidden).length <= 2) return;
        const required = fields(all()[0]).some(input => input.required);
        fields(row).forEach(input => {
            // Date inputs are managed by flatpickr, which also owns the visible text.
            if (input._flatpickr) input._flatpickr.clear();
            else input.value = '';
            input.setCustomValidity('');
        });
        row.querySelectorAll('.text-danger').forEach(message => message.remove());
        row.hidden = true;
        all().at(-1).after(row);
        all().forEach((item, index) => fields(item).forEach(input => { input.required = required && index < 2; }));
        refresh();
        add.focus();
        root.dispatchEvent(new Event('input', {bubbles: true}));
    });
    refresh();
}

/** Forms whose required total is already known (next level of a multi-level plan). */
export function init() {
    document.querySelectorAll('[data-installment-rows]').forEach(initInstallmentRows);
    document.querySelectorAll('[data-schedule-total][data-schedule-required]').forEach(output => {
        const update = () => renderScheduleTotal(output, Number(output.dataset.scheduleRequired));
        output.closest('form').addEventListener('input', update);
        update();
    });
}
