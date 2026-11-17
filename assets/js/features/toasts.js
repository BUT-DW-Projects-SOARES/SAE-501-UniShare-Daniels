export function initToasts(signal) {
    const container = document.querySelector('.toast-container');
    if (!container) return;

    for (const toast of container.querySelectorAll('[data-toast]')) {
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
            toast.remove();
            if (!container.querySelector('[data-toast]')) container.remove();
        }

        function scheduleDismissal() {
            clearTimer();
            if (delay && !toast.matches(':hover') && !toast.contains(document.activeElement)) {
                timer = window.setTimeout(() => dismiss(), delay);
            }
        }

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
