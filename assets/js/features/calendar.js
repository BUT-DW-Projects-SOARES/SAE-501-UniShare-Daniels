export function initCalendar(signal) {
    document.querySelector('.date-tools input[type="date"]')?.addEventListener(
        'change',
        (event) => {
            if (event.target.value && event.target.validity.valid) event.target.form.requestSubmit();
        },
        { signal },
    );
    const dialog = document.getElementById('dialog');
    const form = document.getElementById('form');
    if (!dialog || !form) return;

    const direction = form.elements.direction;
    const departureField = document.getElementById('departure-time-field');
    const returnField = document.getElementById('return-time-field');
    const departureTime = departureField.querySelector('input');
    const returnTime = returnField.querySelector('input');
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
    };
    const cleanup = () => {
        dialog.close();
        form.reset();
        updateDirection();
    };
    direction.addEventListener('change', updateDirection, { signal });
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
