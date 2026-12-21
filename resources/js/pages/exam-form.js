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
        skills[0].setCustomValidity(selected ? '' : 'Select at least one skill.');
        form.querySelector('[data-skill-help]').textContent = isFinal
            ? 'Final exams require all four skills.'
            : 'Select one or more skills. Enter marks only for the selected skills.';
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
    skills.forEach(skill => skill.addEventListener('change', update));
    update();
    applyLevelDefault();
}
