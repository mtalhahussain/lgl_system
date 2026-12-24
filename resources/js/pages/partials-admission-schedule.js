import { initInstallmentRows, minor, renderScheduleTotal } from './schedule-total';

export function init(config) {
    const paymentMode = document.getElementById('fee_mode_installments');
    const scheduleRows = document.getElementById('schedule_rows');
    if (!paymentMode || !scheduleRows) return;
    const form = paymentMode.form;
    scheduleRows.querySelectorAll('[data-installment-rows]').forEach(initInstallmentRows);
    const paymentPlan = document.getElementById('level_payment_plan');
    const isMultiLevel = () => form.elements.multi_level?.value === '1';
    const usesSchedule = () => isMultiLevel()
        ? ['per_level', 'package'].includes(form.elements.plan_payment_mode?.value) : paymentMode.checked;
    // RadioNodeList.value is used for the admission type and package payment choices.
    function showSchedule() {
        const batch = form.elements.batch_id;
        if (batch?.tagName === 'SELECT') {
            batch.required = false;
            if (batch.options[0]?.value === '') {
                batch.options[0].textContent = 'Assign batch later';
            }
        }
        const startingLevel = form.elements.plan_start_level;
        const startingLevelGroup = document.getElementById('plan_start_level_group');
        if (startingLevel && startingLevelGroup) {
            const visible = isMultiLevel() && !batch?.value;
            startingLevelGroup.hidden = !visible;
            startingLevel.disabled = !visible;
        }
        if (paymentPlan) {
            paymentPlan.hidden = isMultiLevel();
            paymentPlan.disabled = false;
        }
        const level = form.elements.course_id;
        const courseGroup = document.getElementById('unassigned_course_group');
        if (level && courseGroup) {
            courseGroup.hidden = isMultiLevel() || Boolean(batch?.value);
            level.disabled = courseGroup.hidden;
        }
        const enabled = usesSchedule();
        scheduleRows.hidden = !usesSchedule();

        // Only the submitted inputs: the date picker copies their state to its visible field.
        scheduleRows.querySelectorAll('[data-installment-row]').forEach((row, index) => {
            row.querySelectorAll('input[name]').forEach(input => {
                input.disabled = !enabled;
                input.required = enabled && index < 2;
            });
        });
        paymentMode.setAttribute('aria-expanded', String(enabled));
    }
    form.addEventListener('change', event => {
        if (event.target.name === 'multi_level') {
            form.querySelectorAll('[name="fee_payment_mode"], [name="plan_payment_mode"]').forEach(input => {
                input.checked = false;
            });
        }
        showSchedule();
    });
    showSchedule();

    const planPreview = document.querySelector('[data-plan-fee-preview]');
    const planLevels = planPreview ? JSON.parse(planPreview.dataset.levelOrder) : [];
    const planCatalogue = planPreview ? JSON.parse(planPreview.dataset.planCatalogue) : [];
    const scheduleTotal = scheduleRows.querySelector('[data-schedule-total]');
    // Amount the custom installments must total, in minor units; NaN while it is not known.
    let scheduleRequired = NaN;
    function updatePlanPreview() {
        if (!planPreview) return;
        planPreview.replaceChildren();
        scheduleRequired = NaN;
        if (!isMultiLevel()) return;
        const fields = form.elements;
        const batch = fields.batch_id.selectedOptions[0];
        const first = fields.batch_id.value ? batch.dataset.level : fields.plan_start_level?.value;
        const from = planLevels.indexOf(first);
        const to = planLevels.indexOf(fields.plan_target_level.value);
        const line = text => {
            const item = document.createElement('p');
            item.className = 'mb-1';
            item.textContent = text;
            planPreview.append(item);
        };
        const money = amount => planPreview.dataset.currency + ' ' + (amount / 100).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        if (from < 0 || to <= from) {
            line('Choose an Up to level after the starting level.');
            return;
        }
        const rows = planLevels.slice(from, to + 1).map((level, index) => ({level,
            fee: index === 0 && fields.batch_id.value ? Number(batch.dataset.levelFee) : planCatalogue.find(course => course.level === level)?.fee,
        }));
        const missing = rows.find(row => !Number.isSafeInteger(row.fee) || row.fee <= 0);
        if (missing) {
            line('Set an active ' + missing.level + ' level with a fee before pricing this plan.');
            return;
        }
        const total = rows.reduce((sum, row) => sum + row.fee, 0);
        line('Normal fees (' + first + ' to ' + planLevels[to] + '): ' + money(total));
        const price = minor(fields.plan_price.value);
        if (!Number.isSafeInteger(price) || price <= 0 || price > total || price > 9999999999) {
            rows.forEach(row => line(row.level + ': normal fee ' + money(row.fee)));
            line(fields.plan_price.value ? 'Package price must be positive and no more than the normal fees total.' : 'Enter package price to see the discount and level shares.');
            return;
        }
        const discount = total - price;
        const basisPoints = Number((BigInt(discount) * 10000n + BigInt(Math.floor(total / 2))) / BigInt(total));
        line('Package price: ' + money(price));
        line('Discount: ' + money(discount) + ' (' + (basisPoints / 100).toFixed(2) + '%)');
        let remaining = price;
        rows.forEach((row, index) => {
            row.share = index === rows.length - 1 ? remaining : Number(BigInt(price) * BigInt(row.fee) / BigInt(total));
            remaining -= row.share;
            line(row.level + ': normal ' + money(row.fee) + ' / package share ' + money(row.share) + ' / discount ' + money(row.fee - row.share));
        });
        if (rows.some(row => row.share <= 0)) {
            line('Increase package price so every level receives a positive share.');
        } else if (fields.plan_payment_mode?.value === 'package') {
            scheduleRequired = price;
            line('Package installments must total ' + money(price) + '.');
        } else if (fields.plan_payment_mode?.value === 'per_level') {
            scheduleRequired = rows[0].share;
            line('First-level installments (' + first + ') must total ' + money(rows[0].share) + '.');
        }
        line('Admission fee is separate and is not included in this discount.');
    }
    form.addEventListener('input', updatePlanPreview);
    form.addEventListener('change', updatePlanPreview);
    updatePlanPreview();

    function updateScheduleTotal() {
        if (!isMultiLevel()) {
            const fields = form.elements;
            const fee = (fields.batch_id?.value ? fields.batch_id : fields.course_id)?.selectedOptions?.[0]?.dataset.levelFee;
            const required = Number(fee ?? NaN) - minor(fields.discount_amount?.value || '0');
            scheduleRequired = required >= 0 ? required : NaN;
        }
        renderScheduleTotal(scheduleTotal, usesSchedule() ? scheduleRequired : NaN);
    }
    form.addEventListener('input', updateScheduleTotal);
    form.addEventListener('change', updateScheduleTotal);
    updateScheduleTotal();

    const preview = document.querySelector('[data-fee-preview]');
    if (!preview) return;
    const money = value => preview.dataset.feePreview + ' ' + (value / 100).toLocaleString('en-US', { minimumFractionDigits: 2 });
    function updatePreview() {
        const fields = form.elements;
        const gross = Number((fields.batch_id.value ? fields.batch_id : fields.course_id)?.selectedOptions[0]?.dataset.levelFee);
        const level = gross - minor(fields.discount_amount.value || '0');
        const admission = minor(fields.admission_fee?.value || '0');
        preview.hidden = !Number.isFinite(level + admission);
        preview.textContent = level < 0 ? 'Discount cannot exceed the level fee.'
            : 'Level payable ' + money(level) + (usesSchedule() ? ' / Custom installment dates' : ' / Full Now')
                + (admission > 0 ? ' / Admission fee ' + money(admission) + ' (separate receipt)' : '');
    }
    form.addEventListener('input', updatePreview);
    form.addEventListener('change', updatePreview);
    updatePreview();
}
