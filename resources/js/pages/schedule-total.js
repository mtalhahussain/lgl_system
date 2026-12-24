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

/** Forms whose required total is already known (next level of a multi-level plan). */
export function init() {
    document.querySelectorAll('[data-schedule-total][data-schedule-required]').forEach(output => {
        const update = () => renderScheduleTotal(output, Number(output.dataset.scheduleRequired));
        output.closest('form').addEventListener('input', update);
        update();
    });
}
