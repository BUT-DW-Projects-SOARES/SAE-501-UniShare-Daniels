import { updateRecipients } from './recipients.js';

const paris = new Intl.DateTimeFormat('fr-FR', {
    timeZone: 'Europe/Paris',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23',
});

const displayTime = new Intl.DateTimeFormat('fr-FR', {
    timeZone: 'Europe/Paris',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
});

function instant(date, time) {
    if (!date || !time) return NaN;
    const clock = time.length === 5 ? time + ':00' : time;
    const local = Date.parse(date + 'T' + clock + 'Z');
    if (!Number.isFinite(local)) return NaN;
    // Comme RideRules, retenir l’heure d’hiver en cas de doublon et exclure l’heure inexistante.
    for (const offset of [1, 2]) {
        const timestamp = local - offset * 3600000;
        if (paris.format(timestamp) === clock) return timestamp;
    }
    return NaN;
}

function warn(warning, date, departure, back) {
    const start = instant(date, departure);
    const end = instant(date, back);
    const arrival = start + Number(warning.dataset.travelMinutes) * 60000;
    const message =
        end > start && end < arrival
            ? `Le retour de ${displayTime.format(end)} précède l’arrivée estimée à l’IUT à ${displayTime.format(arrival)} (aller à ${displayTime.format(start)}). Vous pouvez conserver ces horaires.`
            : '';
    setWarning(warning, message);
}

function setWarning(warning, message) {
    // Une seule mutation par annonce, même quand input et change se suivent.
    warning.hidden = !message;
    if (warning.textContent !== message) warning.textContent = message;
}

function initEdits(signal) {
    for (const warning of document.querySelectorAll('[data-associated-time]')) {
        const form = warning.closest('form');
        const { associatedTime, associatedDate, direction } = warning.dataset;
        let cleared = false;
        const update = () => {
            if (cleared) return;
            const date = form.elements.date.value;
            const time = form.querySelector('input[type="time"]').value;
            if (date !== associatedDate || (form.elements.sens ?? form.elements.direction).value !== direction) {
                setWarning(warning, '');
                return;
            }
            if (direction === 'aller') warn(warning, date, time, associatedTime);
            else warn(warning, date, associatedTime, time);
        };
        form.addEventListener('input', update, { signal });
        form.addEventListener('change', update, { signal });
        form.addEventListener('reset', () => queueMicrotask(update), { signal });
        const clear = () => {
            cleared = true;
            setWarning(warning, '');
        };
        document.addEventListener('turbo:before-cache', clear, { signal });
        signal?.addEventListener('abort', clear, { once: true });
        update();
    }
}

export function initProposal(signal) {
    initEdits(signal);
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
    const warning = form.querySelector('[data-travel-minutes]');
    const validateTimes = () => {
        const invalidOrder =
            direction.value === 'aller_retour' &&
            departureTime.value &&
            returnTime.value &&
            returnTime.value <= departureTime.value;
        warn(
            warning,
            form.elements.date.value,
            departureTime.value,
            direction.value === 'aller_retour' ? returnTime.value : '',
        );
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
                validateTimes();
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
