export function init(config) {
    const customSchedule = document.getElementById('custom_schedule');
    const scheduleRows = document.getElementById('schedule_rows');
    function showSchedule() {
        scheduleRows.hidden = !customSchedule.checked;
        scheduleRows.querySelectorAll('input').forEach(input => input.disabled = !customSchedule.checked);
    }
    customSchedule.addEventListener('change', showSchedule);
    showSchedule();

    const preview = document.querySelector('[data-fee-preview]');
    if (!preview) return;
    const form = customSchedule.form;
    const minor = value => {
        const [whole, fraction = ''] = (value || '0').split('.');
        return Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
    };
    const money = value => preview.dataset.feePreview + ' ' + (value / 100).toLocaleString('en-US', { minimumFractionDigits: 2 });
    function updatePreview() {
        const fields = form.elements;
        const gross = Number(fields.batch_id.selectedOptions[0]?.dataset.levelFee);
        const level = gross - minor(fields.discount_amount.value);
        const admission = minor(fields.admission_fee?.value);
        preview.hidden = !Number.isFinite(level + admission);
        const first = Math.ceil(level / Number(fields.installments.value));
        preview.textContent = level < 0 ? 'Discount cannot exceed the level fee.'
            : 'Level payable ' + money(level) + (customSchedule.checked ? '' : ' / First installment ' + money(first))
                + (admission > 0 ? ' / Admission fee ' + money(admission) + ' (separate receipt)' : '');
    }
    form.addEventListener('input', updatePreview);
    form.addEventListener('change', updatePreview);
    updatePreview();
}
