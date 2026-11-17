const initialized = new WeakSet();
let accountCleanup = Promise.resolve();

function cleanPreviousAccount() {
    if (!window.isSecureContext || !('serviceWorker' in navigator)) return;
    const base = document.body.dataset.pushBase;
    if (!base) return;
    const key = `unishare-push-account:${base}`;
    const account = document.body.dataset.pushAccount || '';
    try {
        const previous = localStorage.getItem(key);
        localStorage.setItem(key, account);
        if (previous && previous !== account) {
            accountCleanup = accountCleanup
                .then(async () => {
                    const registration = await navigator.serviceWorker.getRegistration(base);
                    const subscription = await registration?.pushManager.getSubscription();
                    await subscription?.unsubscribe();
                    const items = await registration?.getNotifications();
                    items?.forEach((item) => item.close());
                })
                .catch(() => {});
        }
    } catch {
        /* Le mode prive peut interdire le stockage local. */
    }
}

export function initWebPush(signal) {
    cleanPreviousAccount();
    const panel = document.querySelector('[data-web-push]');
    if (!panel || initialized.has(panel) || signal.aborted) return;
    initialized.add(panel);
    const enable = panel.querySelector('[data-push-enable]');
    const disable = panel.querySelector('[data-push-disable]');
    const status = panel.querySelector('[data-push-status]');
    const lifetime = new AbortController();
    const alive = () => !lifetime.signal.aborted && panel.isConnected;
    let busy = false;
    const toast = (message, type = 'error') => {
        if (alive()) document.dispatchEvent(new window.CustomEvent('unishare:toast', { detail: { message, type } }));
    };
    const supported = () =>
        window.isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    const post = async (url, subscription) => {
        const timeout = new AbortController();
        const cancel = () => timeout.abort();
        lifetime.signal.addEventListener('abort', cancel, { once: true });
        const timer = window.setTimeout(cancel, 12000);
        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
                body: new URLSearchParams({
                    _csrf_token: panel.dataset.pushCsrf,
                    subscription: JSON.stringify(subscription || {}),
                }),
                signal: timeout.signal,
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'Notifications Push indisponibles.');
            return result;
        } finally {
            window.clearTimeout(timer);
            lifetime.signal.removeEventListener('abort', cancel);
        }
    };
    const apply = (enabled) => {
        panel.dataset.pushEnabled = enabled ? '1' : '0';
        status.textContent = enabled
            ? 'Notifications Push activées pour votre compte.'
            : 'Notifications Push désactivées.';
    };
    const perform = async (activate) => {
        if (!alive() || busy) return;
        if (activate && !supported()) {
            toast('Les notifications Push nécessitent un navigateur compatible et HTTPS ou localhost.');
            return;
        }
        if (activate && !panel.dataset.pushKey) {
            toast('Les notifications Push sont temporairement indisponibles.');
            return;
        }
        busy = true;
        enable.disabled = disable.disabled = true;
        try {
            let registration;
            if (activate) {
                // Le navigateur doit recevoir la demande dans le gestionnaire du clic.
                const permission = await window.Notification.requestPermission();
                if (!alive()) return;
                if (permission !== 'granted')
                    throw new Error(
                        'Autorisation refusée. Modifiez les permissions du site dans votre navigateur pour réessayer.',
                    );
                await accountCleanup;
                if (!alive()) return;
                registration = await navigator.serviceWorker.register(panel.dataset.pushWorker, {
                    scope: panel.dataset.pushScope,
                });
                if (!registration.active)
                    await new Promise((resolve, reject) => {
                        const worker = registration.installing || registration.waiting;
                        let timer;
                        const cleanup = () => {
                            window.clearTimeout(timer);
                            worker?.removeEventListener('statechange', done);
                            lifetime.signal.removeEventListener('abort', cancel);
                        };
                        const cancel = () => {
                            cleanup();
                            reject(new DOMException('Activation interrompue.', 'AbortError'));
                        };
                        const done = () => {
                            if (worker?.state === 'activated') {
                                cleanup();
                                resolve();
                            } else if (!worker || worker.state === 'redundant') {
                                cleanup();
                                reject(new Error('Installation Push indisponible. Réessayez.'));
                            }
                        };
                        timer = window.setTimeout(() => {
                            cleanup();
                            reject(new Error('Installation Push indisponible. Réessayez.'));
                        }, 10000);
                        lifetime.signal.addEventListener('abort', cancel, { once: true });
                        worker?.addEventListener('statechange', done);
                        if (!alive()) cancel();
                        else done();
                    });
                if (!alive()) return;
                let subscription = await registration.pushManager.getSubscription();
                if (!subscription || panel.dataset.pushEnabled !== '1') {
                    if (subscription) await subscription.unsubscribe();
                    const raw = atob(panel.dataset.pushKey.replace(/-/g, '+').replace(/_/g, '/'));
                    subscription = await registration.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: Uint8Array.from(raw, (c) => c.charCodeAt(0)),
                    });
                }
                if (!alive()) {
                    await subscription.unsubscribe();
                    return;
                }
                try {
                    const result = await post(panel.dataset.pushEnableUrl, subscription.toJSON());
                    if (alive()) apply(result.enabled);
                } catch (error) {
                    await subscription.unsubscribe();
                    throw error;
                }
            } else {
                const result = await post(panel.dataset.pushDisableUrl);
                if (alive()) apply(result.enabled);
                if ('serviceWorker' in navigator) {
                    registration = await navigator.serviceWorker.getRegistration(panel.dataset.pushScope);
                    const subscription = await registration?.pushManager.getSubscription();
                    await subscription?.unsubscribe();
                    const notifications = await registration?.getNotifications();
                    notifications?.forEach((item) => item.close());
                }
            }
            toast(
                activate
                    ? 'Notifications Push activées. Votre préférence e-mail est conservée.'
                    : 'Notifications Push désactivées. Votre préférence e-mail est conservée.',
                'success',
            );
        } catch (error) {
            toast(error.message || 'Connexion interrompue. Rechargez la page pour vérifier votre préférence Push.');
        } finally {
            busy = false;
            enable.disabled = disable.disabled = false;
        }
    };
    enable.addEventListener('click', () => void perform(true), { signal: lifetime.signal });
    disable.addEventListener('click', () => void perform(false), { signal: lifetime.signal });
    const dispose = () => {
        lifetime.abort();
        signal.removeEventListener('abort', dispose);
        initialized.delete(panel);
    };
    signal.addEventListener('abort', dispose, { once: true });
    document.addEventListener('turbo:before-cache', dispose, { once: true, signal: lifetime.signal });
    apply(panel.dataset.pushEnabled === '1');
}
