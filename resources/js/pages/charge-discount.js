import { minor } from './schedule-total';

export function init(form) {
    const { agreed, paid, current, currency } = form.dataset;
    const input = form.elements.charge_discount;
    const preview = form.querySelector('[data-preview]');
    const save = form.querySelector('button');
    const money = value => currency + ' ' + (value / 100).toLocaleString('en-US', {
        minimumFractionDigits: 2, maximumFractionDigits: 2,
    });
    const update = () => {
        const discount = minor(input.value) + (form.elements.charge_action.value === 'correct' ? 0 : Number(current));
        save.disabled = !input.validity.valid || !Number.isSafeInteger(discount);
        if (save.disabled) {
            preview.textContent = input.value ? 'Enter a discount between ' + money(minor(input.min)) + ' and ' + money(minor(input.max)) + '.' : '';
            return;
        }
        const fee = Number(agreed) - discount;
        const balance = fee - Number(paid);
        preview.textContent = 'Final fee: ' + money(fee) + ' · Remaining: ' + money(balance);
        form.dataset.confirm = 'Change the extra discount from ' + money(Number(current)) + ' to ' + money(discount)
            + '? ' + preview.textContent + (balance === 0 ? '. This clears the balance.' : '.');
    };
    input.addEventListener('input', update);
    update();
}
