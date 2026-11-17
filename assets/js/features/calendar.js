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
