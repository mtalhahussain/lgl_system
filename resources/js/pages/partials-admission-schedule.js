export function init(config) {
    const paymentMode = document.getElementById('installments');
    const scheduleRows = document.getElementById('schedule_rows');
    if (!paymentMode || !scheduleRows) return;
    const form = paymentMode.form;
    const usesSchedule = () => paymentMode.value === 'installments'
        && !(form.elements.multi_level?.value === '1' && form.elements.plan_payment_mode?.value === 'upfront');
    // RadioNodeList.value is used for the admission type and package payment choices.
    function showSchedule() {
        const enabled = usesSchedule();
        scheduleRows.hidden = !enabled;
        scheduleRows.querySelectorAll('input').forEach((input, index) => {
            input.disabled = !enabled;
            input.required = enabled && Boolean(form.elements.batch_id?.value) && index < 4;
        });
        paymentMode.setAttribute('aria-expanded', String(enabled));
    }
    form.addEventListener('change', showSchedule);
    showSchedule();

    const preview = document.querySelector('[data-fee-preview]');
    if (!preview) return;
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
        preview.textContent = level < 0 ? 'Discount cannot exceed the level fee.'
            : 'Level payable ' + money(level) + (usesSchedule() ? ' / Custom installment dates' : ' / Full Pay')
                + (admission > 0 ? ' / Admission fee ' + money(admission) + ' (separate receipt)' : '');
    }
    form.addEventListener('input', updatePreview);
    form.addEventListener('change', updatePreview);
    updatePreview();
}
