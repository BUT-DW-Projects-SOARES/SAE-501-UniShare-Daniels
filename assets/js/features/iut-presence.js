const initialized = new WeakMap();
const REQUEST_TIMEOUT = 12000;
const REFRESH_INTERVAL = 30000;

export function initIutPresence(signal) {
    const panel = document.querySelector('[data-iut-presence]');
    if (!panel || signal.aborted || initialized.has(panel)) return;
    const confirms = [...panel.querySelectorAll('[data-presence-confirm]')];
    const revoke = panel.querySelector('[data-presence-revoke]');
    const own = panel.querySelector('[data-presence-own]');
    const message = panel.querySelector('[data-presence-message]');
    const lifetime = new AbortController();
    const pending = new Set();
    let anchor = Number(panel.dataset.presenceServerTime) * 1000;
    let anchorPerformance = performance.now();
    let anchorWall = Date.now();
    let lastNow = anchor;
    let busy = false;
    let paused = false;
    let revision = 0;
    let focusTicket = null;
    let poll = null;
    let expiryTimer, refreshTimer, gpsTimer;
    const alive = () => !signal.aborted && !lifetime.signal.aborted && panel.isConnected && !paused;
    const now = () => {
        lastNow = Math.max(lastNow, anchor + Math.max(performance.now() - anchorPerformance, Date.now() - anchorWall));
        return lastNow;
    };
    const toast = (text, type = 'error') => {
        if (alive())
            document.dispatchEvent(new window.CustomEvent('unishare:toast', { detail: { message: text, type } }));
    };
    const unlock = () => {
        window.clearTimeout(gpsTimer);
        busy = false;
        confirms.forEach((button) => {
            button.disabled = false;
        });
        revoke.disabled = false;
        panel.removeAttribute('aria-busy');
        if (
            alive() &&
            focusTicket &&
            [focusTicket, document.body, document.documentElement].includes(document.activeElement)
        ) {
            (focusTicket.hidden ? confirms[0] : focusTicket)?.focus({ preventScroll: true });
        }
        focusTicket = null;
    };
    const expire = () => {
        const current = now();
        document.querySelectorAll('[data-presence-expiry]').forEach((element) => {
            if (Number(element.dataset.presenceExpiry) * 1000 > current) return;
            if (element === own) {
                delete own.dataset.presenceExpiry;
                own.textContent = 'Votre présence signalée a expiré.';
                revoke.hidden = true;
            } else element.remove();
        });
        const list = panel.querySelector('.iut-presence-without-ade ul');
        panel.querySelector('[data-presence-empty]').hidden = list.children.length > 0;
    };
    const aborted = () => new DOMException('Requête interrompue.', 'AbortError');
    const request = async (url, options, format, scope = lifetime.signal) => {
        const controller = new AbortController();
        let timer, cancel;
        try {
            return await new Promise((resolve, reject) => {
                cancel = () => {
                    controller.abort();
                    reject(aborted());
                };
                lifetime.signal.addEventListener('abort', cancel, { once: true });
                pending.add(cancel);
                scope.addEventListener('abort', cancel, { once: true });
                if (lifetime.signal.aborted || scope.aborted) {
                    cancel();
                    return;
                }
                timer = window.setTimeout(() => {
                    controller.abort();
                    const error = new Error(
                        'La connexion a pris trop de temps. Réessayez ou actualisez le calendrier.',
                    );
                    error.name = 'TimeoutError';
                    reject(error);
                }, REQUEST_TIMEOUT);
                void (async () => {
                    const response = await fetch(url, {
                        credentials: 'same-origin',
                        cache: 'no-store',
                        redirect: 'error',
                        ...options,
                        signal: controller.signal,
                    });
                    const body = format === 'json' ? await response.json() : await response.text();
                    if (!response.ok || response.redirected)
                        throw new Error(
                            body?.message ||
                                'Connexion interrompue ou session expirée. Rechargez la page pour réessayer.',
                        );
                    return body;
                })().then(resolve, reject);
            });
        } finally {
            window.clearTimeout(timer);
            lifetime.signal.removeEventListener('abort', cancel);
            pending.delete(cancel);
            scope.removeEventListener('abort', cancel);
        }
    };
    const applyOwn = (result) => {
        const expiry = result.until ? Date.parse(result.until) : NaN;
        if (Number.isFinite(expiry)) {
            own.dataset.presenceExpiry = String(expiry / 1000);
            const hour = new Intl.DateTimeFormat('fr-FR', {
                timeZone: 'Europe/Paris',
                hour: '2-digit',
                minute: '2-digit',
            }).format(expiry);
            own.textContent = `Présence signalée : ${result.label || 'IUT de Haguenau'}, jusqu’à ${hour} (heure de Paris).`;
            revoke.hidden = false;
        } else {
            delete own.dataset.presenceExpiry;
            own.textContent = 'Vous n’avez pas signalé de présence actuelle.';
            revoke.hidden = true;
        }
        expire();
    };
    const refresh = async (expectedRevision, scope = lifetime.signal) => {
        const content = await request(window.location.href, {}, 'text', scope);
        if (!alive() || expectedRevision !== revision || scope.aborted) return;
        const html = new DOMParser().parseFromString(content, 'text/html');
        const updated = html.querySelector('[data-iut-presence]');
        const cards = html.querySelector('#presence');
        const updatedOwn = updated?.querySelector('[data-presence-own]');
        const updatedList = updated?.querySelector('.iut-presence-without-ade ul');
        const serverTime = Number(updated?.dataset.presenceServerTime) * 1000;
        if (!updatedOwn || !updatedList || !cards || !Number.isFinite(serverTime))
            throw new Error('Actualisation du calendrier indisponible. Réessayez.');
        anchor = Math.max(now(), serverTime);
        anchorPerformance = performance.now();
        anchorWall = Date.now();
        panel.dataset.presenceServerTime = updated.dataset.presenceServerTime;
        panel.dataset.csrf = updated.dataset.csrf;
        own.textContent = updatedOwn.textContent;
        if (updatedOwn.dataset.presenceExpiry) own.dataset.presenceExpiry = updatedOwn.dataset.presenceExpiry;
        else delete own.dataset.presenceExpiry;
        revoke.hidden = !own.dataset.presenceExpiry;
        const list = panel.querySelector('.iut-presence-without-ade ul');
        if (!list.contains(document.activeElement)) list.replaceChildren(...updatedList.childNodes);
        const oldCards = document.querySelector('#presence');
        if (oldCards && !oldCards.contains(document.activeElement)) oldCards.replaceChildren(...cards.childNodes);
        expire();
        message.textContent = '';
    };
    const backgroundRefresh = async () => {
        if (!alive() || busy || poll || document.visibilityState !== 'visible') return;
        const scope = new AbortController();
        poll = scope;
        try {
            await refresh(revision, scope.signal);
        } catch {
            if (alive() && !scope.signal.aborted && !busy)
                message.textContent = 'L’actualisation des présences est temporairement indisponible.';
        } finally {
            if (poll === scope) poll = null;
        }
    };
    const begin = (control) => {
        poll?.abort();
        poll = null;
        revision++;
        busy = true;
        focusTicket = document.activeElement === control ? control : null;
        confirms.forEach((button) => {
            button.disabled = true;
        });
        revoke.disabled = true;
        panel.setAttribute('aria-busy', 'true');
        return revision;
    };
    const send = async (url, body, action) => {
        if (!alive() || action !== revision) return;
        let confirmed = false;
        try {
            const result = await request(
                url,
                {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
                    body: new URLSearchParams({ _csrf_token: panel.dataset.csrf, ...body }),
                },
                'json',
            );
            if (!alive() || action !== revision) return;
            applyOwn(result);
            confirmed = true;
            message.textContent = '';
            toast(
                result.until
                    ? `Votre présence à ${result.label || 'l’IUT'} a été signalée pour une heure.`
                    : 'Votre présence a été retirée.',
                'success',
            );
            await refresh(action);
        } catch (error) {
            if (!alive() || action !== revision) return;
            const detail =
                error.name === 'TimeoutError'
                    ? error.message
                    : 'Connexion interrompue ou session expirée. Rechargez la page pour réessayer.';
            toast(
                confirmed
                    ? `Votre présence a bien été mise à jour, mais l’actualisation des autres présences a échoué. ${detail}`
                    : error.message === 'Failed to fetch'
                      ? detail
                      : error.message || detail,
                confirmed ? 'warning' : 'error',
            );
            message.textContent = '';
        } finally {
            if (alive() && action === revision) unlock();
        }
    };
    confirms.forEach((confirm) =>
        confirm.addEventListener(
            'click',
            () => {
                if (busy || !alive()) return;
                if (!window.isSecureContext) {
                    toast('La géolocalisation nécessite HTTPS ou localhost. Ouvrez le site dans un contexte sécurisé.');
                    return;
                }
                if (!navigator.geolocation) {
                    toast('Ce navigateur ne propose pas la géolocalisation. Le calendrier ADE reste disponible.');
                    return;
                }
                const action = begin(confirm);
                message.textContent = 'Recherche ponctuelle de votre position…';
                const failed = (error) => {
                    if (!alive() || action !== revision) return;
                    revision++;
                    unlock();
                    message.textContent = '';
                    const errors = {
                        1: 'Vous avez refusé la géolocalisation. Vous pouvez modifier l’autorisation dans votre navigateur puis réessayer.',
                        2: 'Votre position est indisponible. Vérifiez la localisation de votre appareil puis réessayez.',
                        3: 'La recherche de position a pris trop de temps. Réessayez près d’une fenêtre ou à l’extérieur.',
                    };
                    toast(errors[error.code] || 'Impossible de déterminer votre position. Réessayez.');
                };
                gpsTimer = window.setTimeout(() => failed({ code: 3 }), 11000);
                try {
                    navigator.geolocation.getCurrentPosition(
                        (position) => {
                            if (!alive() || action !== revision) return;
                            window.clearTimeout(gpsTimer);
                            const { latitude, longitude, accuracy } = position.coords;
                            void send(
                                panel.dataset.confirmUrl,
                                { latitude, longitude, accuracy, lieu: confirm.dataset.presenceLocation || 'iut' },
                                action,
                            );
                        },
                        failed,
                        { enableHighAccuracy: true, maximumAge: 0, timeout: 10000 },
                    );
                } catch {
                    failed({ code: 2 });
                }
            },
            { signal: lifetime.signal },
        ),
    );
    revoke.addEventListener(
        'click',
        () => {
            if (busy || !alive()) return;
            const action = begin(revoke);
            message.textContent = 'Retrait de votre présence…';
            void send(panel.dataset.revokeUrl, {}, action);
        },
        { signal: lifetime.signal },
    );
    document.addEventListener(
        'focusin',
        (event) => {
            if (busy && event.target !== focusTicket) focusTicket = null;
        },
        { signal: lifetime.signal },
    );
    const clearTimers = () => {
        window.clearInterval(expiryTimer);
        window.clearInterval(refreshTimer);
        window.clearTimeout(gpsTimer);
    };
    const startTimers = () => {
        clearTimers();
        expiryTimer = window.setInterval(() => {
            if (!panel.isConnected) dispose();
            else expire();
        }, 1000);
        refreshTimer = window.setInterval(backgroundRefresh, REFRESH_INTERVAL);
    };
    const pause = () => {
        paused = true;
        revision++;
        poll?.abort();
        poll = null;
        for (const cancel of pending) cancel();
        clearTimers();
        unlock();
    };
    const dispose = () => {
        paused = true;
        revision++;
        lifetime.abort();
        clearTimers();
        unlock();
        signal.removeEventListener('abort', dispose);
        initialized.delete(panel);
    };
    window.addEventListener('pagehide', pause, { signal: lifetime.signal });
    window.addEventListener(
        'pageshow',
        (event) => {
            if (!event.persisted || signal.aborted || !panel.isConnected) return;
            paused = false;
            expire();
            startTimers();
            void backgroundRefresh();
        },
        { signal: lifetime.signal },
    );
    document.addEventListener(
        'visibilitychange',
        () => {
            if (document.visibilityState === 'visible') {
                expire();
                void backgroundRefresh();
            } else poll?.abort();
        },
        { signal: lifetime.signal },
    );
    signal.addEventListener('abort', dispose, { once: true });
    initialized.set(panel, dispose);
    expire();
    startTimers();
}
