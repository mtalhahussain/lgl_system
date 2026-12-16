export function init(config) {
    const form = config.closest('form');
    const type = form.querySelector('#type');
    const skills = [...form.querySelectorAll('[data-exam-skill]')];
    let final = type.value === 'final';
    let selection = skills.map(skill => !final && skill.checked);

    function update() {
        const isFinal = type.value === 'final';
        if (!final) selection = skills.map(skill => skill.checked);
        skills.forEach((skill, index) => {
            skill.checked = isFinal || selection[index];
            skill.disabled = isFinal;
            const row = skill.closest('tr');
            row.querySelectorAll('input:not([type="checkbox"])').forEach(input => {
                input.disabled = !skill.checked;
                if (input.type === 'number') input.hidden = !skill.checked;
            });
        });
        final = isFinal;
        const selected = skills.some(skill => skill.checked);
        skills[0].setCustomValidity(selected ? '' : 'Select at least one skill.');
        form.querySelector('[data-skill-help]').textContent = isFinal
            ? 'Final exams require all four skills.'
            : 'Select one or more skills. Enter marks only for the selected skills.';
    }
    type.addEventListener('change', update);
    skills.forEach(skill => skill.addEventListener('change', update));
    update();
}
