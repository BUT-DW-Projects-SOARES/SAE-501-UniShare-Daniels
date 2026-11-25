import { confirmAction } from './confirmations.js';

const initialized = new WeakSet();
let accountCleanup = Promise.resolve();

const rememberedAccounts = new Map();

function cleanPreviousAccount() {
    if (!window.isSecureContext || !('serviceWorker' in navigator)) return Promise.resolve(true);
    const base = document.body.dataset.pushBase;
    if (!base) return Promise.resolve(true);
    const key = `unishare-push-account:${base}`;
    const account = document.body.dataset.pushAccount || '';
    accountCleanup = accountCleanup.then(async () => {
        if ((document.body.dataset.pushAccount || '') !== account) return false;
        let previous;
        try {
            previous = localStorage.getItem(key);
        } catch {
            previous = rememberedAccounts.get(key);
        }
        try {
            if (previous && previous !== account) {
                const registration = await navigator.serviceWorker.getRegistration(base);
                const subscription = await registration?.pushManager.getSubscription();
                if (subscription && (await subscription.unsubscribe()) === false) throw new Error();
                const items = await registration?.getNotifications();
                items?.forEach((item) => item.close());
            }
            if ((document.body.dataset.pushAccount || '') !== account) return false;
            rememberedAccounts.set(key, account);
            try {
                localStorage.setItem(key, account);
            } catch {
                /* La mémoire du module couvre le stockage bloqué. */
            }
            return true;
        } catch {
            document.dispatchEvent(
                new window.CustomEvent('unishare:toast', {
                    detail: {
                        message:
                            'Le nettoyage des notifications du compte précédent a échoué. Réessayez avant d’activer cet appareil.',
                        type: 'error',
                    },
                }),
            );
            return false;
        }
    });
    return accountCleanup;
}

export function initWebPush(signal) {
    cleanPreviousAccount();
    const panel = document.querySelector('[data-web-push]');
    if (!panel || initialized.has(panel) || signal.aborted) return;
    initialized.add(panel);
    const toggle = panel.querySelector('[data-push-toggle]');
    const enable = panel.querySelector('[data-push-enable]') || toggle;
    const disable = panel.querySelector('[data-push-disable]') || toggle;
    const retry = panel.querySelector('[data-push-retry]');
    const controls = new Set([toggle, enable, disable, retry].filter(Boolean));
    const status = panel.querySelector('[data-push-status]');
    const preferenceButtons = panel.querySelectorAll('button[type="submit"]');
    const lifetime = new AbortController();
    const alive = () => !lifetime.signal.aborted && panel.isConnected;
    let busy = false;
    let deviceActive = false;
    let revision = 0;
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
    const apply = (enabled, registered = enabled) => {
        panel.dataset.pushEnabled = enabled ? '1' : '0';
        deviceActive = enabled && registered;
        if (toggle) toggle.checked = enabled;
        if (retry) retry.hidden = !enabled || deviceActive || !supported() || !panel.dataset.pushKey;
        if (!toggle)
            enable.textContent = enabled && !deviceActive ? 'Réactiver sur cet appareil' : 'Activer sur cet appareil';
        if (!enabled) status.textContent = 'Notifications Push désactivées.';
        else if (deviceActive) status.textContent = 'Notifications Push activées sur cet appareil.';
        else if (supported())
            status.textContent = 'Push est activé pour votre compte, mais cet appareil doit être réactivé.';
        else status.textContent = 'Push est activé pour votre compte. Cet appareil ne peut pas recevoir les alertes.';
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
        ++revision;
        busy = true;
        controls.forEach((control) => (control.disabled = true));
        preferenceButtons.forEach((button) => {
            button.disabled = true;
        });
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
                if (!(await cleanPreviousAccount()))
                    throw new Error('Réessayez le nettoyage des notifications du compte précédent.');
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
                let created = false;
                if (!subscription) {
                    const raw = atob(panel.dataset.pushKey.replace(/-/g, '+').replace(/_/g, '/'));
                    subscription = await registration.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: Uint8Array.from(raw, (c) => c.charCodeAt(0)),
                    });
                    created = true;
                }
                if (!alive()) {
                    if (created) await subscription.unsubscribe();
                    return;
                }
                try {
                    const result = await post(panel.dataset.pushEnableUrl, subscription.toJSON());
                    if (alive()) apply(result.enabled);
                } catch (error) {
                    if (created) await subscription.unsubscribe();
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
            controls.forEach((control) => (control.disabled = false));
            preferenceButtons.forEach((button) => {
                button.disabled = false;
            });
        }
    };
    const confirmChange = (activate) => {
        if (!alive() || busy) return;

        const start = () =>
            void perform(activate).finally(() => {
                if (toggle && alive()) toggle.checked = panel.dataset.pushEnabled === '1';
            });
        const message = activate ? panel.dataset.pushConfirmEnable : panel.dataset.pushConfirmDisable;
        if (!message) {
            start();
            return;
        }
        if (toggle) toggle.checked = panel.dataset.pushEnabled === '1';
        // Le clic sur Confirmer fournit le geste requis pour la demande de permission.
        void confirmAction(message, start);
    };
    if (toggle) {
        toggle.addEventListener('change', () => confirmChange(toggle.checked), { signal: lifetime.signal });
    } else {
        enable.addEventListener('click', () => confirmChange(true), { signal: lifetime.signal });
        disable.addEventListener('click', () => confirmChange(false), { signal: lifetime.signal });
    }
    retry?.addEventListener('click', () => confirmChange(true), { signal: lifetime.signal });
    const dispose = () => {
        lifetime.abort();
        signal.removeEventListener('abort', dispose);
        initialized.delete(panel);
    };
    signal.addEventListener('abort', dispose, { once: true });
    document.addEventListener('turbo:before-cache', dispose, { once: true, signal: lifetime.signal });
    apply(panel.dataset.pushEnabled === '1', false);
    const checkRevision = revision;
    void accountCleanup.then(async (cleaned) => {
        if (!cleaned || !alive() || !supported()) return;
        try {
            const registration = await navigator.serviceWorker.getRegistration(panel.dataset.pushScope);
            await registration?.update?.();
            const subscription = await registration?.pushManager.getSubscription();
            if (!alive() || busy || panel.dataset.pushEnabled !== '1') return;
            const result = subscription
                ? await post(panel.dataset.pushStatusUrl, {
                      endpoint: subscription.endpoint ?? subscription.toJSON().endpoint,
                  })
                : { registered: false };
            if (alive() && !busy && revision === checkRevision && panel.dataset.pushEnabled === '1')
                apply(true, result.registered === true);
        } catch {
            if (alive() && !busy && revision === checkRevision)
                status.textContent = 'Vérification de cet appareil indisponible. Vous pouvez réessayer l’activation.';
        }
    });
}
