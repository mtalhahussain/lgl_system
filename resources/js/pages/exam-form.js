export function init(config) {
    const form = config.closest('form');
    const type = form.querySelector('#type');
    const batch = form.querySelector('#batch_id');
    const mode = form.querySelector('#marks_mode');
    const rule = form.querySelector('#pass_rule');
    const percentField = form.querySelector('[data-pass-percent]');
    const totalField = form.querySelector('[data-total-marks]');
    const moduleMarks = form.querySelector('[data-module-marks]');
    const skills = [...form.querySelectorAll('[data-exam-skill]')];
    let final = type.value === 'final';
    let selection = skills.map(skill => !final && skill.checked);
    // A rule chosen by the user (or saved on the exam) is never replaced by a level default.
    let ruleChosen = rule.dataset.ruleChosen === '1';

    function toggle(container, show) {
        container.hidden = !show;
        container.querySelectorAll('input, select').forEach(input => { input.disabled = !show; });
    }

    function setOption(select, value, enabled) {
        const option = select.querySelector(`option[value="${value}"]`);
        if (option) option.disabled = !enabled;
    }

    function updateSkills(total) {
        const isFinal = type.value === 'final';
        if (!final && !total) selection = skills.map(skill => skill.checked);
        skills.forEach((skill, index) => {
            skill.checked = isFinal || selection[index];
            skill.disabled = isFinal || total;
            const row = skill.closest('tr');
            row.querySelectorAll('input:not([type="checkbox"])').forEach(input => {
                input.disabled = total || !skill.checked;
                if (input.type === 'number') input.hidden = !skill.checked;
            });
        });
        final = isFinal;
        const selected = total || skills.some(skill => skill.checked);
        skills[0].setCustomValidity(selected ? '' : 'Select at least one module.');
        form.querySelector('[data-skill-help]').textContent = isFinal
            ? 'Final exams require all four modules.'
            : 'Select one or more modules. Enter marks only for the selected modules.';
    }

    const cents = input => Math.round((Number(input.value) || 0) * 100);
    const plain = value => String(Number((value / 100).toFixed(2)));

    // Explain the chosen rule with the marks currently entered.
    function describeRule() {
        const total = mode.value === 'total';
        const rows = skills.filter(skill => skill.checked).map(skill => skill.closest('tr'));
        const sum = name => rows.reduce((value, row) => value + cents(row.querySelector(`input[name$="[${name}]"]`)), 0);
        const max = total ? cents(form.querySelector('#total_max_marks')) : sum('max_marks');
        const percent = cents(form.querySelector('#pass_percent'));
        const needed = `${plain(Math.ceil(max * percent / 10000))} of ${plain(max)} marks in total (${plain(percent)}%)`;
        const ready = max > 0 && percent > 0;
        const overall = ready ? `at least ${needed}` : 'the overall pass % in total';
        form.querySelector('[data-rule-help]').textContent = {
            each_module: 'The student must reach the passing marks in every module. Failing one module means the exam is failed, even with a high total.',
            overall: total ? `The student needs ${overall}.`
                : `The student needs ${overall}. Low marks in one module are fine if the total is enough.`,
            both: `The student must reach the passing marks in every module and also needs ${overall}.`,
            none: 'Marks are recorded only. The student sees no Pass or Fail.',
        }[rule.value];

        // When the passing marks alone already add up to the overall %, "both" decides nothing extra.
        const passing = sum('passing_marks');
        const redundant = rule.value === 'both' && ready && passing * 10000 >= percent * max;
        const warning = form.querySelector('[data-rule-warning]');
        warning.hidden = !redundant;
        warning.textContent = redundant
            ? `Right now this gives the same result as "Pass every module": passing every module already gives ${plain(Math.floor(passing * 10000 / max))}%. Set a higher overall % to make a difference.`
            : '';
        form.querySelector('[data-passing-note]').hidden = !['overall', 'none'].includes(rule.value);
    }

    function update() {
        const isFinal = type.value === 'final';
        setOption(mode, 'total', !isFinal);
        if (isFinal && mode.value === 'total') mode.value = 'modules';
        const total = mode.value === 'total';

        setOption(rule, 'each_module', !total);
        setOption(rule, 'both', !total);
        setOption(rule, 'none', !isFinal);
        if (total && ['each_module', 'both'].includes(rule.value)) rule.value = 'overall';
        if (isFinal && rule.value === 'none') rule.value = total ? 'overall' : 'each_module';

        moduleMarks.hidden = total;
        toggle(totalField, total);
        toggle(percentField, ['overall', 'both'].includes(rule.value));
        updateSkills(total);
        describeRule();
    }

    function applyLevelDefault() {
        const option = batch.selectedOptions[0];
        if (ruleChosen || !option || !option.dataset.defaultRule) return;
        const preferred = option.dataset.defaultRule;
        const target = rule.querySelector(`option[value="${preferred}"]`);
        rule.value = target && !target.disabled ? preferred : 'overall';
        update();
    }

    type.addEventListener('change', update);
    mode.addEventListener('change', update);
    rule.addEventListener('change', () => { ruleChosen = true; update(); });
    batch.addEventListener('change', applyLevelDefault);
    form.addEventListener('input', describeRule);
    skills.forEach(skill => skill.addEventListener('change', update));
    update();
    applyLevelDefault();
}
