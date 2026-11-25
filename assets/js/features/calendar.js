export function initCalendar(signal) {
    initRideCarousel(signal);

    const dialog = document.getElementById('dialog');
    const form = document.getElementById('form');
    if (!dialog || !form) return;

    const direction = form.elements.direction;
    const departureField = document.getElementById('departure-time-field');
    const returnField = document.getElementById('return-time-field');
    const departureTime = departureField.querySelector('input');
    const returnTime = returnField.querySelector('input');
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
    direction.addEventListener('change', updateDirection, { signal });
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

    document.getElementById('cancel')?.addEventListener('click', () => dialog.close(), { signal });
}

function initRideCarousel(signal) {
    const list = document.getElementById('calendar-rides-list');
    const previous = document.getElementById('ride-carousel-prev');
    const next = document.getElementById('ride-carousel-next');
    const position = document.getElementById('ride-carousel-position');
    if (!list || !previous || !next || !position) return;

    function updateControls() {
        const maximum = list.scrollWidth - list.clientWidth;
        previous.setAttribute('aria-disabled', String(list.scrollLeft <= 1));
        next.setAttribute('aria-disabled', String(list.scrollLeft >= maximum - 1));
        const percent = maximum > 0 ? (100 * list.scrollLeft) / maximum : 0;
        position.value = String(percent);
        position.setAttribute('aria-valuetext', Math.round(percent) + ' %');
        position.style.setProperty('--carousel-thumb-width', (100 * list.clientWidth) / (list.scrollWidth || 1) + '%');
    }

    position.addEventListener(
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

        const distance = list.children[1].offsetLeft - list.children[0].offsetLeft;
        list.scrollBy({ left: direction * distance, behavior: reducedMotion.matches ? 'instant' : 'smooth' });
    }

    previous.addEventListener('click', () => move(previous, -1), { signal });
    next.addEventListener('click', () => move(next, 1), { signal });
    list.addEventListener('scroll', updateControls, { passive: true, signal });
    window.addEventListener('resize', updateControls, { signal });
    updateControls();
}

export function preserveCalendarScroll() {
    let restoreHistory = false;
    let position = null;

    document.addEventListener('turbo:visit', ({ detail }) => {
        restoreHistory = detail.action === 'restore';
        position = null;
    });
    document.addEventListener('turbo:before-render', ({ detail }) => {
        if (!restoreHistory && document.getElementById('calendar') && detail.newBody.querySelector('#calendar')) {
            position = window.scrollY;
        }
    });
    document.addEventListener('turbo:load', () => {
        if (position !== null) window.scrollTo({ top: position, behavior: 'instant' });
        position = null;
        restoreHistory = false;
    });
}
