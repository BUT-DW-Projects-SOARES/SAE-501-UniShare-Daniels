export function updateRecipients(select, choices) {
    const current = select.value;
    const group = select.querySelector('option[value="all"]');
    group.defaultSelected = true;
    select.replaceChildren(group, ...choices);
    if (!current || (!choices.some((option) => option.value === current) && current !== 'all')) {
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = 'Choisissez à nouveau un destinataire';
        placeholder.hidden = true;
        select.prepend(placeholder);
        select.value = '';
    } else {
        select.value = current;
    }
}

export function initBookingRecipients(signal) {
    for (const direction of document.querySelectorAll('select[name="join_direction"]')) {
        const select = direction.form.elements.recipient;
        const options = Array.from(select.options).slice(1);
        const refresh = (value) => {
            const choices = options.filter((option) => {
                if (!option.dataset.directions) return true;
                const legs = option.dataset.directions.split(' ');
                return value === 'aller_retour' ? legs.length === 2 : legs.includes(value);
            });
            for (const option of options) option.disabled = option.hidden = !choices.includes(option);
            updateRecipients(select, choices);
            // Turbo conserve aussi les passagers disponibles sur un seul sens.
            for (const option of options) {
                if (!option.disabled) continue;
                option.selected = false;
                select.append(option);
            }
        };
        direction.addEventListener('change', () => refresh(direction.value), { signal });
        direction.form.addEventListener(
            'reset',
            () => {
                select.value = 'all';
                refresh(direction.options[0].value);
            },
            { signal },
        );
        document.addEventListener('turbo:before-cache', () => direction.form.reset(), { signal });
        refresh(direction.value);
    }
}
