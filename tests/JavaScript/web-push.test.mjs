import assert from 'node:assert/strict';
import { afterEach, beforeEach, test } from 'node:test';
import { registerHooks } from 'node:module';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { JSDOM } from 'jsdom';
import { Application } from '@hotwired/stimulus';

registerHooks({
    resolve(specifier, context, next) {
        return next(specifier === 'bootstrap' ? 'bootstrap/dist/js/bootstrap.esm.js' : specifier, context);
    },
    load(url, context, next) {
        if (url.includes('/assets/js/') || url.endsWith('/bootstrap.esm.js'))
            return { format: 'module', source: readFileSync(new URL(url), 'utf8'), shortCircuit: true };
        return next(url, context);
    },
});
const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://example.invalid/unishare/compte' });
for (const name of [
    'window',
    'document',
    'Element',
    'HTMLElement',
    'Node',
    'Event',
    'CustomEvent',
    'KeyboardEvent',
    'MouseEvent',
    'MutationObserver',
    'DOMParser',
    'AbortController',
    'DOMException',
    'localStorage',
])
    globalThis[name] = dom.window[name];
Object.defineProperty(globalThis, 'navigator', { value: dom.window.navigator, configurable: true });
globalThis.location = window.location;
globalThis.getComputedStyle = window.getComputedStyle.bind(window);
globalThis.matchMedia = () => Object.assign(new window.EventTarget(), { matches: true });
Object.defineProperty(window, 'isSecureContext', { value: true, configurable: true });
const { default: AppController } = await import('../../assets/js/controllers/app_controller.js');
const flush = () => new Promise((resolve) => setImmediate(resolve));
const enable = () => document.querySelector('[data-push-enable]');
const panel = () => document.querySelector('[data-web-push]');
let app, permissions, subscriptions, unsubscribes, registrations, posts, subscription, updates;
beforeEach(async () => {
    localStorage.clear();
    document.body.dataset.pushAccount = '1';
    document.body.dataset.pushBase = '/unishare/';
    document.body.innerHTML = `<div id="app-shell"><header class="topbar" tabindex="-1"></header><button id="menu-toggle"></button><div class="sidebar"><button id="close-menu"></button><nav id="main-nav"><a href="/compte">Compte</a></nav></div><button id="menu-backdrop"></button><details id="share-page"></details><input id="share-url"><p id="share-status"></p><button id="copy-share-url"></button><button id="back-to-top"></button><main id="app"><section data-web-push data-push-enabled="0" data-push-key="BAAA" data-push-csrf="csrf" data-push-worker="/unishare/push-worker.js" data-push-scope="/unishare/" data-push-enable-url="/unishare/compte/push/activer" data-push-disable-url="/unishare/compte/push/desactiver" data-push-status-url="/unishare/compte/push/etat"><p data-push-status></p><button data-push-enable>Activer</button><button data-push-disable>Desactiver</button></section></main></div>`;
    document.body.dataset.controller = 'app';
    permissions = subscriptions = unsubscribes = updates = 0;
    registrations = [];
    posts = [];
    subscription = {
        toJSON: () => ({ endpoint: 'https://fcm.googleapis.com/fake', keys: {} }),
        unsubscribe: async () => {
            unsubscribes++;
            return true;
        },
    };
    const registration = {
        active: {},
        update: async () => {
            updates++;
        },
        pushManager: {
            getSubscription: async () => null,
            subscribe: async () => {
                subscriptions++;
                return subscription;
            },
        },
        getNotifications: async () => [],
    };
    Object.defineProperty(navigator, 'serviceWorker', {
        configurable: true,
        value: {
            register: async (...args) => {
                registrations.push(args);
                return registration;
            },
            getRegistration: async () => registration,
        },
    });
    window.PushManager = class {};
    window.Notification = {
        requestPermission: async () => {
            permissions++;
            return 'granted';
        },
    };
    globalThis.fetch = async (url, options) => {
        posts.push({ url, options });
        return { ok: true, json: async () => ({ enabled: url.endsWith('activer') && !url.endsWith('desactiver') }) };
    };
    app = Application.start();
    app.register('app', AppController);
    await flush();
});
afterEach(async () => {
    document.body.removeAttribute('data-controller');
    await flush();
    app.stop();
});

test('actual Stimulus integration requests permission only on click and registers the application scope', async () => {
    assert.ok(app.getControllerForElementAndIdentifier(document.body, 'app'));
    assert.equal(permissions, 0);
    enable().click();
    await flush();
    assert.equal(permissions, 1);
    assert.equal(subscriptions, 1);
    assert.deepEqual(registrations, [['/unishare/push-worker.js', { scope: '/unishare/' }]]);
    assert.equal(panel().dataset.pushEnabled, '1');
    const body = new URLSearchParams(posts[0].options.body);
    assert.equal(body.get('_csrf_token'), 'csrf');
    assert.equal(posts[0].options.credentials, 'same-origin');
    assert.equal(posts[0].options.redirect, 'error');
    assert.equal(body.has('user_id'), false);
    document.querySelector('[data-push-disable]').click();
    await flush();
    assert.equal(panel().dataset.pushEnabled, '0');
    assert.match(posts[1].url, /desactiver$/);
});

test('denied permission and unsupported browsers show existing toasts without activation', async () => {
    window.Notification.requestPermission = async () => {
        permissions++;
        return 'denied';
    };
    enable().click();
    await flush();
    assert.equal(posts.length, 0);
    assert.equal(panel().dataset.pushEnabled, '0');
    assert.match(document.querySelector('.toast-error').textContent, /refus/);
    delete window.PushManager;
    enable().click();
    await flush();
    assert.equal(permissions, 1);
    assert.equal(registrations.length, 0);
});

test('a failed API subscription is revoked and never reported enabled', async () => {
    globalThis.fetch = async () => ({ ok: false, json: async () => ({ message: 'Session expired' }) });
    enable().click();
    await flush();
    assert.equal(unsubscribes, 1);
    assert.equal(panel().dataset.pushEnabled, '0');
    assert.match(document.querySelector('.toast-error').textContent, /Session expired/);
});

test('Turbo disconnect cancels pending activation and removes listeners', async () => {
    let answer;
    window.Notification.requestPermission = () =>
        new Promise((resolve) => {
            answer = resolve;
        });
    enable().click();
    document.dispatchEvent(new Event('turbo:before-cache'));
    answer('granted');
    await flush();
    assert.equal(posts.length, 0);
    assert.equal(registrations.length, 0);
    enable().click();
    await flush();
    assert.equal(registrations.length, 0);
});

test('account change clears a previous browser subscription without changing server preferences', async () => {
    document.body.removeAttribute('data-controller');
    await flush();
    localStorage.setItem('unishare-push-account:/unishare/', 'old-user');
    navigator.serviceWorker.getRegistration = async () => ({
        pushManager: { getSubscription: async () => subscription },
        getNotifications: async () => [],
    });
    document.body.dataset.controller = 'app';
    await flush();
    await flush();
    assert.equal(unsubscribes, 1);
    assert.equal(posts.length, 0);
});

test('reusing an existing subscription survives a temporary API failure', async () => {
    const registration = await navigator.serviceWorker.getRegistration();
    registration.pushManager.getSubscription = async () => subscription;
    panel().dataset.pushEnabled = '1';
    globalThis.fetch = async () => ({ ok: false, json: async () => ({ message: 'Temporary failure' }) });
    enable().click();
    await flush();
    assert.equal(subscriptions, 0);
    assert.equal(unsubscribes, 0);
    assert.equal(panel().dataset.pushEnabled, '1');
    assert.match(document.querySelector('.toast-error').textContent, /Temporary failure/);
});

test('an active account without a local subscription shows an explicit reactivation and updates worker without permission', async () => {
    document.body.removeAttribute('data-controller');
    await flush();
    panel().dataset.pushEnabled = '1';
    document.body.dataset.controller = 'app';
    await flush();
    await flush();
    assert.equal(permissions, 0);
    assert.equal(subscriptions, 0);
    assert.equal(registrations.length, 0);
    assert.ok(updates > 0);
    assert.match(document.querySelector('[data-push-status]').textContent, /cet appareil doit être réactivé/);
    assert.match(enable().textContent, /Réactiver/);
});

test('a local subscription missing on the server is offered reactivation without requesting permission', async () => {
    document.body.removeAttribute('data-controller');
    await flush();
    panel().dataset.pushEnabled = '1';
    const registration = await navigator.serviceWorker.getRegistration();
    registration.pushManager.getSubscription = async () => subscription;
    globalThis.fetch = async (url, options) => {
        posts.push({ url, options });
        return { ok: true, json: async () => ({ registered: false }) };
    };
    document.body.dataset.controller = 'app';
    await flush();
    await flush();
    assert.equal(permissions, 0);
    assert.equal(posts.length, 1);
    assert.match(posts[0].url, /etat$/);
    const body = new URLSearchParams(posts[0].options.body);
    assert.deepEqual(JSON.parse(body.get('subscription')), { endpoint: 'https://fcm.googleapis.com/fake' });
    assert.match(document.querySelector('[data-push-status]').textContent, /cet appareil doit être réactivé/);
});

test('a late device status reply cannot undo a successful activation', async () => {
    document.body.removeAttribute('data-controller');
    await flush();
    panel().dataset.pushEnabled = '1';
    const registration = await navigator.serviceWorker.getRegistration();
    registration.pushManager.getSubscription = async () => subscription;
    let finishStatus;
    globalThis.fetch = async (url) => {
        if (url.endsWith('/etat')) {
            return new Promise((resolve) => {
                finishStatus = () => resolve({ ok: true, json: async () => ({ registered: false }) });
            });
        }
        return { ok: true, json: async () => ({ enabled: true }) };
    };
    document.body.dataset.controller = 'app';
    await flush();
    await flush();
    assert.ok(finishStatus);
    enable().click();
    await flush();
    finishStatus();
    await flush();
    assert.match(document.querySelector('[data-push-status]').textContent, /activées sur cet appareil/);
});

test('failed account cleanup keeps the previous identity and can be retried explicitly', async () => {
    document.body.removeAttribute('data-controller');
    await flush();
    localStorage.setItem('unishare-push-account:/unishare/', 'old-user');
    let attempts = 0;
    const old = {
        unsubscribe: async () => {
            if (++attempts === 1) throw new Error('Provider failure');
            return true;
        },
    };
    navigator.serviceWorker.getRegistration = async () => ({
        pushManager: { getSubscription: async () => old },
        getNotifications: async () => [],
    });
    document.body.dataset.controller = 'app';
    await flush();
    await flush();
    assert.equal(localStorage.getItem('unishare-push-account:/unishare/'), 'old-user');
    assert.match(document.querySelector('.toast-error').textContent, /nettoyage.*échoué/);
    assert.equal(posts.length, 0);
    enable().click();
    await flush();
    await flush();
    assert.equal(attempts, 2);
    assert.equal(localStorage.getItem('unishare-push-account:/unishare/'), '1');
    assert.equal(posts.length, 1);
});

test('blocked local storage uses remembered account identity for cleanup', async () => {
    document.body.removeAttribute('data-controller');
    await flush();
    const storage = globalThis.localStorage;
    Object.defineProperty(globalThis, 'localStorage', {
        configurable: true,
        get() {
            throw new DOMException('Blocked', 'SecurityError');
        },
    });
    try {
        navigator.serviceWorker.getRegistration = async () => ({
            pushManager: { getSubscription: async () => subscription },
            getNotifications: async () => [],
        });
        document.body.dataset.pushAccount = '2';
        document.body.dataset.controller = 'app';
        await flush();
        await flush();
        assert.equal(unsubscribes, 1);
        assert.equal(posts.length, 0);
    } finally {
        Object.defineProperty(globalThis, 'localStorage', { configurable: true, value: storage, writable: true });
    }
});

test('service worker shows distinct detailed messages and restricts clicks to its origin and application path', async () => {
    for (const prefix of ['/', '/unishare/']) {
        const listeners = {};
        const shown = [];
        const opened = [];
        let installed = 0,
            claimed = 0;
        const self = {
            skipWaiting: async () => {
                installed++;
            },
            location: { href: `https://example.invalid${prefix}push-worker.js` },
            addEventListener: (name, fn) => {
                listeners[name] = fn;
            },
            registration: { showNotification: async (...args) => shown.push(args) },
            clients: {
                claim: async () => {
                    claimed++;
                },
                matchAll: async () => [],
                openWindow: async (url) => opened.push(url),
            },
        };
        vm.runInNewContext(readFileSync(new URL('../../public/push-worker.js', import.meta.url), 'utf8'), {
            self,
            URL,
        });
        assert.equal(listeners.fetch, undefined);
        let pending;
        listeners.install({
            waitUntil: (value) => {
                pending = value;
            },
        });
        await pending;
        listeners.activate({
            waitUntil: (value) => {
                pending = value;
            },
        });
        await pending;
        assert.equal(installed, 1);
        assert.equal(claimed, 1);
        listeners.push({
            data: {
                json: () => ({
                    id: 51,
                    title: 'Réservation de covoiturage',
                    body: 'Camille a rejoint le trajet aller du 2026-12-03 à 08:15.',
                    url: 'https://evil.invalid/ade?token=secret',
                }),
            },
            waitUntil: (value) => {
                pending = value;
            },
        });
        await pending;
        assert.equal(shown[0][0], 'Réservation de covoiturage');
        assert.match(shown[0][1].body, /Camille.*aller.*08:15/);
        assert.equal(shown[0][1].tag, 'unishare-notification-51');
        assert.equal(shown[0][1].renotify, true);
        assert.equal(shown[0][1].data.url, `https://example.invalid${prefix}notifications`);
        listeners.push({
            data: {
                json: () => ({
                    id: 52,
                    title: 'Covoiturage annulé',
                    body: 'Alex a annulé le trajet retour du 2026-12-03 à 17:15.',
                }),
            },
            waitUntil: (value) => {
                pending = value;
            },
        });
        await pending;
        assert.notEqual(shown[0][0], shown[1][0]);
        listeners.push({
            data: { json: () => ({ id: 53, url: 'https://example.invalid/notifications?message=53' }) },
            waitUntil: (value) => {
                pending = value;
            },
        });
        await pending;
        assert.equal(shown[2][1].data.url, `https://example.invalid${prefix}notifications?message=53`);
        assert.notEqual(shown[0][1].tag, shown[1][1].tag);
        assert.match(shown[1][1].body, /Alex.*retour.*17:15/);
        assert.equal(shown[1][1].renotify, true);
        for (const url of [
            'https://evil.invalid/private',
            'https://example.invalid/unishare-other/private',
            'https://example.invalid/unishare/../private',
        ]) {
            listeners.notificationclick({
                notification: { close() {}, data: { url } },
                waitUntil: (value) => {
                    pending = value;
                },
            });
            await pending;
            if (prefix !== '/' || url.includes('evil.invalid'))
                assert.equal(opened.at(-1), `https://example.invalid${prefix}notifications`);
        }
    }
});

async function usePreferenceCheckbox() {
    document.dispatchEvent(new window.Event('turbo:before-cache'));
    panel().innerHTML =
        '<p data-push-status></p><form><label><input type="checkbox" data-push-toggle>Browser</label><button type="button" data-push-retry hidden>Reactivate</button><button type="submit">Save</button></form>';
    const { initWebPush } = await import('../../assets/js/features/web-push.js');
    initWebPush(new AbortController().signal);
    await flush();
    return panel().querySelector('[data-push-toggle]');
}

test('the notification settings checkbox activates and disables Push with no implicit permission request', async () => {
    const toggle = await usePreferenceCheckbox();
    assert.equal(permissions, 0);
    toggle.click();
    assert.equal(panel().querySelector('button[type="submit"]').disabled, true);
    await flush();
    assert.equal(permissions, 1);
    assert.equal(toggle.checked, true);
    assert.equal(panel().dataset.pushEnabled, '1');
    assert.equal(panel().querySelector('button[type="submit"]').disabled, false);
    toggle.click();
    await flush();
    assert.equal(toggle.checked, false);
    assert.equal(panel().dataset.pushEnabled, '0');
    assert.equal(posts.length, 2);
});

test('the notification checkbox restores the saved state when permission is denied', async () => {
    const toggle = await usePreferenceCheckbox();
    window.Notification.requestPermission = async () => 'denied';
    toggle.click();
    await flush();
    assert.equal(toggle.checked, false);
    assert.equal(posts.length, 0);
    assert.equal(panel().querySelector('button[type="submit"]').disabled, false);
});

test('an account can disable Push from a device without a subscription or browser support', async () => {
    panel().dataset.pushEnabled = '1';
    delete window.PushManager;
    const toggle = await usePreferenceCheckbox();
    assert.equal(toggle.checked, true);
    assert.equal(panel().querySelector('[data-push-retry]').hidden, true);
    toggle.click();
    await flush();
    assert.equal(panel().dataset.pushEnabled, '0');
    assert.equal(permissions, 0);
    assert.deepEqual(
        posts.map(({ url }) => url),
        ['/unishare/compte/push/desactiver'],
    );
});

test('an active account can reactivate a new device without toggling Push off', async () => {
    panel().dataset.pushEnabled = '1';
    const toggle = await usePreferenceCheckbox();
    const retry = panel().querySelector('[data-push-retry]');
    assert.equal(toggle.checked, true);
    assert.equal(retry.hidden, false);
    retry.click();
    await flush();
    assert.equal(permissions, 1);
    assert.equal(toggle.checked, true);
    assert.equal(retry.hidden, true);
    assert.deepEqual(
        posts.map(({ url }) => url),
        ['/unishare/compte/push/activer'],
    );
});
