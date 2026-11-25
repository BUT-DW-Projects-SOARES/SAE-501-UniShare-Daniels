let pending = false;

export function confirmAction(message) {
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

        dialog.addEventListener('close', () => finish(dialog.returnValue === 'confirm'), { signal });
        document.addEventListener('turbo:before-render', cancelForNavigation, { signal });
        document.addEventListener('turbo:before-cache', cancelForNavigation, { signal });
        dialog.showModal();
    });
}
