function updateRecipients(select, choices) {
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

export function initCalendar(signal) {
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
    measureRideHeader(signal);
    initCalendarCarousel('calendar-rides-list', 'ride-carousel', signal);
    initCalendarCarousel('presence-colleagues-list', 'presence-carousel', signal);

    const dialog = document.getElementById('dialog');
    const form = document.getElementById('form');
    if (!dialog || !form) return;

    const direction = form.elements.direction;
    const departureField = document.getElementById('departure-time-field');
    const returnField = document.getElementById('return-time-field');
    const departureTime = departureField.querySelector('input');
    const returnTime = returnField.querySelector('input');
    const invitees = document.getElementById('proposal-invitees');
    const capacity = form.elements.capacity;
    const candidates = invitees ? Array.from(invitees.children) : [];
    const drivers = document.getElementById('proposal-drivers');
    const driverField = document.getElementById('proposal-driver');
    const updateRole = () => {
        const passenger = form.elements.role.value === 'passenger';
        driverField.hidden = driverField.disabled = !passenger;
        const driver = passenger ? drivers.querySelector('input:checked')?.value : undefined;
        updateCandidates(invitees, 'proposal-no-invitees', driver);
        form.querySelector('button[type="submit"]').disabled =
            passenger && !document.getElementById('proposal-no-drivers').hidden;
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
        document.getElementById(emptyId).hidden = ranked.some((row) => !row.hidden);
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
        document.getElementById('departure-label').textContent = grouped
            ? 'Heure de départ de l’aller'
            : 'Heure de départ';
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
                document.getElementById('propose-date').textContent = new Date(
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

    document.getElementById('cancel')?.addEventListener('click', () => dialog.close(), { signal });
}

function measureRideHeader(signal) {
    const panel = document.querySelector('.ride-panel');
    const header = panel?.querySelector('.ride-header');
    if (!header || typeof ResizeObserver === 'undefined') return;

    const measure = () => panel.style.setProperty('--ride-header-height', header.getBoundingClientRect().height + 'px');
    const observer = new ResizeObserver(measure);
    measure();
    observer.observe(header);
    signal?.addEventListener('abort', () => observer.disconnect(), { once: true });
}

function initCalendarCarousel(listId, controlsId, signal) {
    const list = document.getElementById(listId);
    const previous = document.getElementById(controlsId + '-prev');
    const next = document.getElementById(controlsId + '-next');
    const position = document.getElementById(controlsId + '-position');
    if (!list || !previous || !next) return;

    const cards = [...list.children];

    function updateControls() {
        const maximum = list.scrollWidth - list.clientWidth;
        previous.setAttribute('aria-disabled', String(list.scrollLeft <= 1));
        next.setAttribute('aria-disabled', String(list.scrollLeft >= maximum - 1));
        if (!position) return;

        const percent = maximum > 0 ? (100 * list.scrollLeft) / maximum : 0;
        position.value = String(percent);
        position.setAttribute('aria-valuetext', Math.round(percent) + ' %');
        position.style.setProperty('--carousel-thumb-width', (100 * list.clientWidth) / (list.scrollWidth || 1) + '%');
    }

    position?.addEventListener(
        'input',
        () => {
            const maximum = list.scrollWidth - list.clientWidth;
            list.scrollTo({ left: (position.valueAsNumber * maximum) / 100, behavior: 'instant' });
        },
        { signal },
    );

    const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
    function move(button, direction) {
        if (button.getAttribute('aria-disabled') === 'true') return;

        const start = cards[0].offsetLeft;
        const nextColumn = cards.find((card) => card.offsetLeft > start);
        if (!nextColumn) return;
        const distance = nextColumn.offsetLeft - start;
        list.scrollBy({ left: direction * distance, behavior: reducedMotion.matches ? 'instant' : 'smooth' });
    }

    previous.addEventListener('click', () => move(previous, -1), { signal });
    next.addEventListener('click', () => move(next, 1), { signal });
    list.addEventListener('scroll', updateControls, { passive: true, signal });
    window.addEventListener('resize', updateControls, { signal });
    updateControls();
}
