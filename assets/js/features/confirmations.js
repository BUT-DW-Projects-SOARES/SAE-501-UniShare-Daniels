let pending = false;

export function confirmAction(message, onConfirm) {
    const dialog = document.getElementById('action-confirmation');
    if (!dialog || pending || dialog.open || typeof dialog.showModal !== 'function') return Promise.resolve(false);

    dialog.querySelector('#action-confirmation-message').textContent = message;
    dialog.returnValue = '';
    pending = true;

    return new Promise((resolve) => {
        const controller = new AbortController();
        const { signal } = controller;
        function finish(confirmed) {
            controller.abort();
            pending = false;
            resolve(confirmed);
        }
        function cancelForNavigation() {
            finish(false);
            dialog.close();
        }

        if (onConfirm) {
            dialog.addEventListener(
                'submit',
                ({ submitter }) => {
                    if (submitter?.value === 'confirm') onConfirm();
                },
                { signal },
            );
        }
        dialog.addEventListener('close', () => finish(dialog.returnValue === 'confirm'), { signal });
        document.addEventListener('turbo:before-render', cancelForNavigation, { signal });
        document.addEventListener('turbo:before-cache', cancelForNavigation, { signal });
        dialog.showModal();
    });
}

export function confirmNonTurboForms() {
    const approved = new WeakSet();
    document.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!form.matches('form[data-turbo="false"]') || approved.has(form) || event.defaultPrevented) return;

        const { submitter } = event;
        const message = submitter?.getAttribute('data-turbo-confirm') ?? form.getAttribute('data-turbo-confirm');
        if (!message) return;

        event.preventDefault();
        if (!(await confirmAction(message)) || !form.isConnected) return;

        approved.add(form);
        try {
            form.requestSubmit(submitter ?? undefined);
        } finally {
            approved.delete(form);
        }
    });
}
