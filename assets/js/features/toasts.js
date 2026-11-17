import { Toast } from 'bootstrap';

export function initToasts(signal) {
    const container = document.querySelector('.toast-container');
    if (!container) return;

    for (const toast of container.querySelectorAll('[data-toast]')) {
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
