import { updateRecipients } from './recipients.js';

export function initProposal(signal) {
    const dialog = document.getElementById('dialog');
    const form = document.getElementById('form');
    if (!dialog || !form) return;

    const direction = form.elements.direction;
    const departureField = form.querySelector('#departure-time-field');
    const returnField = form.querySelector('#return-time-field');
    const departureTime = departureField.querySelector('input');
    const returnTime = returnField.querySelector('input');
    const invitees = form.querySelector('#proposal-invitees');
    const capacity = form.elements.capacity;
    const candidates = invitees ? Array.from(invitees.children) : [];
    const drivers = form.querySelector('#proposal-drivers');
    const driverField = form.querySelector('#proposal-driver');
    const updateRole = () => {
        const passenger = form.elements.role.value === 'passenger';
        driverField.hidden = driverField.disabled = !passenger;
        const driver = passenger ? drivers.querySelector('input:checked')?.value : undefined;
        updateCandidates(invitees, 'proposal-no-invitees', driver);
        form.querySelector('button[type="submit"]').disabled =
            passenger && !form.querySelector('#proposal-no-drivers').hidden;
        validateInvitees();
    };
    const validateInvitees = () => {
        const choices = [...form.querySelectorAll('#proposal-drivers input:checked, #proposal-invitees input:checked')]
            .filter((input) => !input.matches(':disabled'))
            .map((input) => {
                const option = document.createElement('option');
                option.value = input.value;
                option.textContent = input.dataset.name + (input.name === 'driver_id' ? ' (conducteur)' : ' (invité)');
                return option;
            });
        updateRecipients(form.elements.recipient, choices);
        const selected = candidates.filter((row) => !row.hidden && row.querySelector('input').checked).length;
        capacity?.setCustomValidity(
            selected + (driverField.disabled ? 0 : 1) > Number(capacity.value)
                ? 'Prévoyez une place par passager, invitations comprises.'
                : '',
        );
    };
    const updateCandidates = (list, emptyId, excludedId) => {
        if (!list) return;
        const score = (row) => row.getAttribute('data-score-' + direction.value);
        const ranked = [...list.children].sort((a, b) => (score(b) || -1) - (score(a) || -1));
        for (const row of ranked) {
            const percent = score(row);
            const input = row.querySelector('input');
            row.hidden = percent === null || input.value === excludedId;
            input.disabled = row.hidden;
            if (row.hidden) input.checked = false;
            row.querySelector('[data-invite-score]').textContent = percent ? '· ' + percent + ' % compatible' : '';
            list.append(row);
        }
        form.querySelector('#' + emptyId).hidden = ranked.some((row) => !row.hidden);
    };
    const validateTimes = () => {
        const invalidOrder =
            direction.value === 'aller_retour' &&
            departureTime.value &&
            returnTime.value &&
            returnTime.value <= departureTime.value;
        returnTime.setCustomValidity(invalidOrder ? 'Le retour doit partir après l’aller.' : '');
    };
    const updateDirection = () => {
        const grouped = direction.value === 'aller_retour';
        const returnOnly = direction.value === 'retour';
        departureField.hidden = returnOnly;
        departureTime.required = !returnOnly;
        departureTime.disabled = returnOnly;
        returnField.hidden = !grouped && !returnOnly;
        returnTime.required = !returnField.hidden;
        returnTime.disabled = returnField.hidden;
        returnTime.name = returnOnly ? 'departure' : 'return_time';
        form.querySelector('#departure-label').textContent = grouped ? 'Heure de départ de l’aller' : 'Heure de départ';
        validateTimes();
        updateCandidates(drivers, 'proposal-no-drivers');
        updateRole();
    };
    const cleanup = () => {
        dialog.close();
        form.reset();
        updateDirection();
    };
    dialog.addEventListener(
        'close',
        () => {
            form.reset();
            updateDirection();
        },
        { signal },
    );
    for (const radio of form.elements.role) radio.addEventListener('change', updateRole, { signal });
    drivers.addEventListener('change', updateRole, { signal });
    direction.addEventListener('change', updateDirection, { signal });
    invitees?.addEventListener('change', validateInvitees, { signal });
    capacity?.addEventListener('input', validateInvitees, { signal });
    departureTime.addEventListener('input', validateTimes, { signal });
    returnTime.addEventListener('input', validateTimes, { signal });
    document.addEventListener('turbo:before-cache', cleanup, { signal });
    signal?.addEventListener('abort', cleanup, { once: true });
    updateDirection();

    document.querySelectorAll('[data-propose]').forEach((button) => {
        button.addEventListener(
            'click',
            () => {
                form.elements.date.value = button.dataset.propose;
                form.querySelector('#propose-date').textContent = new Date(
                    button.dataset.propose + 'T12:00:00',
                ).toLocaleDateString('fr-FR', {
                    weekday: 'long',
                    day: 'numeric',
                    month: 'long',
                    year: 'numeric',
                });
                dialog.showModal();
            },
            { signal },
        );
    });

    const url = new URL(window.location.href);
    if (url.searchParams.get('creer') === '1' && url.searchParams.get('vue') === 'jour') {
        url.searchParams.delete('creer');
        window.history.replaceState(window.history.state, '', url);
        const button = document.querySelector('[data-propose]');
        if (button?.dataset.propose === url.searchParams.get('date')) button.click();
    }

    form.querySelector('#cancel')?.addEventListener('click', () => dialog.close(), { signal });
}
