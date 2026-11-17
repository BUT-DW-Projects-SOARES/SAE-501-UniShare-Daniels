export function initIutPresence(signal) {
    const panel = document.querySelector('[data-iut-presence]');
    if (!panel) return;
    const confirms = [...panel.querySelectorAll('[data-presence-confirm]')];
    const revoke = panel.querySelector('[data-presence-revoke]');
    const message = panel.querySelector('[data-presence-message]');
    const own = panel.querySelector('[data-presence-own]');
    let busy = false;
    const requests = new AbortController();
    const requestSignal = requests.signal;
    const started = performance.now();
    const serverTime = Number(panel.dataset.presenceServerTime) * 1000;
    const alive = () => !signal.aborted && !requestSignal.aborted && panel.isConnected;
    const announce = (text, focus = true) => {
        if (!alive()) return;
        message.textContent = focus ? '' : text;
        if (focus)
            document.dispatchEvent(
                new window.CustomEvent('unishare:toast', { detail: { message: text, type: 'error' } }),
            );
    };
    const unlock = () => {
        busy = false;
        confirms.forEach((button) => {
            button.disabled = false;
        });
        revoke.disabled = false;
        panel.removeAttribute('aria-busy');
    };
    const lock = () => {
        busy = true;
        confirms.forEach((button) => {
            button.disabled = true;
        });
        revoke.disabled = true;
        panel.setAttribute('aria-busy', 'true');
    };
    const expire = () => {
        const now = serverTime + performance.now() - started;
        document.querySelectorAll('[data-presence-expiry]').forEach((element) => {
            if (Number(element.dataset.presenceExpiry) * 1000 > now) return;
            if (element === own) {
                delete own.dataset.presenceExpiry;
                own.textContent = 'Votre présence signalée a expiré.';
                revoke.hidden = true;
            } else {
                element.remove();
            }
        });
        const list = panel.querySelector('.iut-presence-without-ade ul');
        panel.querySelector('[data-presence-empty]').hidden = list.children.length > 0;
    };
    expire();
    const timer = window.setInterval(expire, 1000);
    const stop = () => {
        signal.removeEventListener('abort', stop);
        requests.abort();
        window.clearInterval(timer);
        unlock();
    };
    signal.addEventListener('abort', stop, { once: true });
    document.addEventListener('turbo:before-visit', stop, { signal: requestSignal });
    document.addEventListener('turbo:submit-start', stop, { signal: requestSignal });
    window.addEventListener('pagehide', stop, { signal: requestSignal });
    const send = async (url, body = {}) => {
        if (!alive()) return;
        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                redirect: 'error',
                cache: 'no-store',
                signal: requestSignal,
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
                body: new URLSearchParams({ _csrf_token: panel.dataset.csrf, ...body }),
            });
            if (!alive()) return;
            const result = await response.json();
            if (!alive()) return;
            if (!response.ok) throw new Error(result.message || 'La présence n’a pas pu être mise à jour.');
            // Le rendu serveur replace aussi les badges et la liste sans cours.
            const current = await fetch(window.location.href, {
                credentials: 'same-origin',
                cache: 'no-store',
                signal: requestSignal,
            });
            if (!alive()) return;
            if (!current.ok || current.redirected)
                throw new Error('Rechargez le calendrier pour actualiser votre présence.');
            const html = new DOMParser().parseFromString(await current.text(), 'text/html');
            if (!alive()) return;
            const updated = html.querySelector('[data-iut-presence]');
            const cards = html.querySelector('#presence');
            if (!updated || !cards) throw new Error('Rechargez le calendrier pour actualiser votre présence.');
            stop();
            panel.replaceWith(updated);
            document.querySelector('#presence')?.replaceWith(cards);
            initIutPresence(signal);
            const feedback = updated.querySelector('[data-presence-message]');
            feedback.textContent = '';
            const confirmation = result.until
                ? `Votre présence à ${result.label || 'l’IUT'} a été signalée pour une heure.`
                : 'Votre présence a été retirée.';
            document.dispatchEvent(
                new window.CustomEvent('unishare:toast', { detail: { message: confirmation, type: 'success' } }),
            );
        } catch (error) {
            if (!alive()) return;
            announce(
                error instanceof Error && error.message && error.message !== 'Failed to fetch'
                    ? error.message
                    : 'Connexion interrompue ou session expirée. Rechargez la page pour réessayer.',
            );
        } finally {
            if (alive()) unlock();
        }
    };
    confirms.forEach((confirm) =>
        confirm.addEventListener(
            'click',
            () => {
                if (busy || !alive()) return;
                if (!window.isSecureContext) {
                    announce(
                        'La géolocalisation nécessite HTTPS ou localhost. Ouvrez le site dans un contexte sécurisé.',
                    );
                    return;
                }
                if (!navigator.geolocation) {
                    announce('Ce navigateur ne propose pas la géolocalisation. Le calendrier ADE reste disponible.');
                    return;
                }
                lock();
                announce('Recherche ponctuelle de votre position…', false);
                try {
                    navigator.geolocation.getCurrentPosition(
                        (position) => {
                            if (!alive()) return;
                            const { latitude, longitude, accuracy } = position.coords;
                            void send(panel.dataset.confirmUrl, {
                                latitude,
                                longitude,
                                accuracy,
                                lieu: confirm.dataset.presenceLocation || 'iut',
                            });
                        },
                        (error) => {
                            if (!alive()) return;
                            const errors = {
                                1: 'Vous avez refusé la géolocalisation. Vous pouvez modifier l’autorisation dans votre navigateur puis réessayer.',
                                2: 'Votre position est indisponible. Vérifiez la localisation de votre appareil puis réessayez.',
                                3: 'La recherche de position a pris trop de temps. Réessayez près d’une fenêtre ou à l’extérieur.',
                            };
                            unlock();
                            announce(errors[error.code] || 'Impossible de déterminer votre position. Réessayez.');
                        },
                        { enableHighAccuracy: true, maximumAge: 0, timeout: 10000 },
                    );
                } catch {
                    unlock();
                    announce(
                        'La géolocalisation est indisponible. Vérifiez les autorisations du navigateur puis réessayez.',
                    );
                }
            },
            { signal: requestSignal },
        ),
    );
    revoke.addEventListener(
        'click',
        () => {
            if (busy || !alive()) return;
            lock();
            announce('Retrait de votre présence…', false);
            void send(panel.dataset.revokeUrl);
        },
        { signal: requestSignal },
    );
}
