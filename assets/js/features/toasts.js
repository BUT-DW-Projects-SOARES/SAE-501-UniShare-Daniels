import { Toast } from 'bootstrap';

const initialized = new WeakSet();
const listening = new WeakSet();

export function initToasts(signal) {
    if (!listening.has(signal)) {
        listening.add(signal);
        document.addEventListener('unishare:toast', (event) => showToast(event.detail, signal), { signal });
    }
    const container = document.querySelector('.toast-container');
    if (!container) return;

    for (const toast of container.querySelectorAll('[data-toast]')) {
        if (initialized.has(toast)) continue;
        initialized.add(toast);
        const instance = Toast.getOrCreateInstance(toast, { animation: false, autohide: false });
        instance.show();
        let timer;
        const delay = Number(toast.dataset.toastAutohide || 0);

        function clearTimer() {
            window.clearTimeout(timer);
        }

        function dismiss(moveFocus = false) {
            clearTimer();
            if (moveFocus && toast.contains(document.activeElement)) {
                const next = [...container.querySelectorAll('[data-toast]')].find((item) => item !== toast);
                (next?.querySelector('[data-toast-close]') || document.getElementById('app'))?.focus({
                    preventScroll: true,
                });
            }
            instance.hide();
        }

        function scheduleDismissal() {
            clearTimer();
            if (signal.aborted) return;
            if (delay && !toast.matches(':hover') && !toast.contains(document.activeElement)) {
                timer = window.setTimeout(() => dismiss(), delay);
            }
        }

        toast.addEventListener(
            'hidden.bs.toast',
            () => {
                toast.remove();
                if (!container.querySelector('[data-toast]')) container.remove();
            },
            { signal },
        );
        signal.addEventListener('abort', () => instance.dispose(), { once: true });
        toast.querySelector('[data-toast-close]')?.addEventListener('click', () => dismiss(true), { signal });
        toast.addEventListener('pointerenter', clearTimer, { signal });
        toast.addEventListener('pointerleave', scheduleDismissal, { signal });
        toast.addEventListener('focusin', clearTimer, { signal });
        toast.addEventListener('focusout', () => queueMicrotask(scheduleDismissal), { signal });
        signal.addEventListener('abort', clearTimer, { once: true });
        scheduleDismissal();
    }

    document.addEventListener('turbo:before-cache', () => container.remove(), { signal });
}

function showToast(detail, signal) {
    if (signal.aborted || typeof detail?.message !== 'string') return;
    const type = ['success', 'error', 'warning', 'info'].includes(detail.type) ? detail.type : 'info';
    let container = document.querySelector('.toast-container');
    if (!container) {
        container = document.createElement('div');
        container.className = 'toast-container';
        container.setAttribute('aria-label', 'Messages de confirmation et d’erreur');
        document.body.append(container);
    }
    const toast = document.createElement('div');
    toast.className = `toast flash-message toast-${type}`;
    toast.dataset.toast = '';
    toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
    toast.setAttribute('aria-atomic', 'true');
    if (type === 'success' || type === 'info') toast.dataset.toastAutohide = '5000';
    toast.innerHTML =
        '<span class="toast-symbol" aria-hidden="true"><span class="interface-icon"><span class="us"></span></span></span><p class="toast-message"></p><button class="toast-close" type="button" data-toast-close aria-label="Fermer ce message"><span class="interface-icon" aria-hidden="true"><span class="us us-times"></span></span></button>';
    toast
        .querySelector('.toast-symbol .us')
        .classList.add(type === 'success' ? 'us-check-alt' : type === 'info' ? 'us-info' : 'us-circle-exclamation');
    toast.querySelector('.toast-message').textContent = detail.message;
    container.append(toast);
    initToasts(signal);
}
