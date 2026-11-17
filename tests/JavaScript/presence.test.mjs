import assert from 'node:assert/strict';
import { afterEach, beforeEach, test } from 'node:test';
import { registerHooks } from 'node:module';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import FakeTimers from '@sinonjs/fake-timers';

registerHooks({
    load(url, context, next) {
        if (url.endsWith('/assets/js/features/iut-presence.js')) {
            return { format: 'module', source: readFileSync(new URL(url), 'utf8'), shortCircuit: true };
        }
        return next(url, context);
    },
});
const { initIutPresence } = await import('../../assets/js/features/iut-presence.js');
let dom, listeners, clock, calls, success, failure, options, elapsed, messages;
const panelHtml = (
    expiry = '',
) => `<section data-iut-presence data-presence-server-time="1000" data-confirm-url="/compte/presence/confirmer" data-revoke-url="/compte/presence/retirer" data-csrf="session-token">
<p data-presence-own ${expiry ? `data-presence-expiry="${expiry}"` : ''}>État actuel</p>
<button data-presence-confirm data-presence-location="iut">Je suis à l’IUT</button><button data-presence-confirm data-presence-location="rotonde">Je suis à Rotonde</button><button data-presence-revoke ${expiry ? '' : 'hidden'}>Retirer</button>
<p data-presence-message role="status" tabindex="-1"></p><div class="iut-presence-without-ade"><ul></ul><p data-presence-empty></p></div></section>`;
const el = (name) => document.querySelector(`[data-presence-${name}]`);
beforeEach(() => {
    dom = new JSDOM(`<main id="calendar">${panelHtml()}<div id="presence"></div></main>`, {
        url: 'https://example.invalid/calendrier',
    });
    for (const name of ['window', 'document', 'DOMParser', 'AbortController', 'Event'])
        globalThis[name] = dom.window[name];
    Object.defineProperty(globalThis, 'navigator', { value: dom.window.navigator, configurable: true });
    Object.defineProperty(window, 'isSecureContext', { value: true, configurable: true });
    elapsed = 0;
    globalThis.performance = { now: () => elapsed };
    calls = [];
    messages = [];
    document.addEventListener('unishare:toast', (event) => messages.push(event.detail));
    navigator.geolocation = {
        getCurrentPosition: (ok, error, config) => {
            calls.push('gps');
            success = ok;
            failure = error;
            options = config;
        },
    };
    listeners = new AbortController();
    clock = FakeTimers.withGlobal(window).install({ toFake: ['setInterval', 'clearInterval'] });
    globalThis.fetch = async (url, config) => {
        calls.push({ url, config });
        return {
            ok: true,
            redirected: false,
            json: async () => ({ until: '2026-11-17T22:00:00Z' }),
            text: async () =>
                `<main id="calendar">${panelHtml(4600)}<div id="presence"><p class="iut-presence-badge">Présence signalée</p></div></main>`,
        };
    };
});
afterEach(() => {
    listeners.abort();
    clock.uninstall();
    dom.window.close();
});
const flush = () => new Promise((resolve) => setImmediate(resolve));

test('no GPS on opening, explicit click uses precise fresh position and locks controls', () => {
    initIutPresence(listeners.signal);
    assert.deepEqual(calls, []);
    el('confirm').click();
    assert.deepEqual(options, { enableHighAccuracy: true, maximumAge: 0, timeout: 10000 });
    assert.equal(el('confirm').disabled, true);
    el('confirm').click();
    assert.equal(calls.length, 1);
});

for (const [code, fragment] of [
    [1, 'refusé'],
    [2, 'indisponible'],
    [3, 'trop de temps'],
]) {
    test(`GPS error ${code} uses an error toast and remains retryable without POST`, () => {
        initIutPresence(listeners.signal);
        el('confirm').click();
        failure({ code });
        assert.match(messages.at(-1).message, new RegExp(fragment));
        assert.equal(messages.at(-1).type, 'error');
        assert.equal(el('message').textContent, '');
        assert.equal(el('confirm').disabled, false);
        assert.equal(calls.length, 1);
        el('confirm').click();
        assert.equal(calls.length, 2);
    });
}

test('insecure contexts and unsupported browsers do not ask for GPS', () => {
    Object.defineProperty(window, 'isSecureContext', { value: false });
    initIutPresence(listeners.signal);
    el('confirm').click();
    assert.match(messages.at(-1).message, /HTTPS/);
    assert.equal(calls.length, 0);
    Object.defineProperty(window, 'isSecureContext', { value: true });
    navigator.geolocation = undefined;
    el('confirm').click();
    assert.match(messages.at(-1).message, /ne propose pas/);
});

test('success sends coordinates only in POST with session CSRF, refreshes cards and emits a success toast', async () => {
    initIutPresence(listeners.signal);
    el('confirm').click();
    success({ coords: { latitude: 48.8164, longitude: 7.7868, accuracy: 10 } });
    await flush();
    const sent = calls[1];
    assert.equal(sent.url, '/compte/presence/confirmer');
    assert.equal(sent.config.method, 'POST');
    assert.equal(sent.config.body.get('_csrf_token'), 'session-token');
    assert.equal(sent.config.body.get('latitude'), '48.8164');
    assert.equal(sent.config.body.has('id'), false);
    assert.equal(sent.config.credentials, 'same-origin');
    assert.match(messages.at(-1).message, /une heure/);
    assert.equal(messages.at(-1).type, 'success');
    assert.equal(el('message').textContent, '');
    assert.match(document.querySelector('#presence').textContent, /Présence signalée/);
    assert.equal(el('confirm').disabled, false);
    assert.equal(window.localStorage.length, 0);
});

test('server uncertainty and network failure leave button reusable', async () => {
    globalThis.fetch = async () => ({ ok: false, json: async () => ({ message: 'La position est trop imprécise.' }) });
    initIutPresence(listeners.signal);
    el('confirm').click();
    success({ coords: { latitude: 48.8164, longitude: 7.7868, accuracy: 101 } });
    await flush();
    assert.match(messages.at(-1).message, /imprécise/);
    assert.equal(el('confirm').disabled, false);
    globalThis.fetch = async () => {
        throw new TypeError('Failed to fetch');
    };
    el('confirm').click();
    success({ coords: { latitude: 48.8164, longitude: 7.7868, accuracy: 10 } });
    await flush();
    assert.match(messages.at(-1).message, /Connexion interrompue/);
    assert.equal(el('confirm').disabled, false);
});

for (const reason of ['abort', 'turbo:before-visit', 'turbo:submit-start']) {
    test(`late GPS callback ignored after ${reason}`, async () => {
        initIutPresence(listeners.signal);
        el('confirm').click();
        if (reason === 'abort') listeners.abort();
        else document.dispatchEvent(new Event(reason));
        success({ coords: { latitude: 48.8164, longitude: 7.7868, accuracy: 10 } });
        failure({ code: 1 });
        await flush();
        assert.equal(calls.length, 1);
        assert.doesNotMatch(el('message').textContent, /refusé/);
    });
}

test('revocation sends no coordinates and no GPS request', async () => {
    document.querySelector('[data-iut-presence]').outerHTML = panelHtml(4600);
    initIutPresence(listeners.signal);
    el('revoke').click();
    await flush();
    assert.equal(calls[0].url, '/compte/presence/retirer');
    assert.deepEqual([...calls[0].config.body.keys()], ['_csrf_token']);
});

test('Rotonde sends the chosen place and locks both confirmation buttons', async () => {
    initIutPresence(listeners.signal);
    document.querySelector('[data-presence-location="rotonde"]').click();
    for (const button of document.querySelectorAll('[data-presence-confirm]')) assert.equal(button.disabled, true);
    success({ coords: { latitude: 48.5912264325338, longitude: 7.72610093327335, accuracy: 10 } });
    await flush();
    assert.equal(calls[1].config.body.get('lieu'), 'rotonde');
    assert.equal(calls[1].config.body.get('latitude'), '48.5912264325338');
    for (const button of document.querySelectorAll('[data-presence-confirm]')) assert.equal(button.disabled, false);
});

test('expiration removes own status, cards and list using server time', () => {
    document.querySelector('[data-iut-presence]').outerHTML = panelHtml(1001);
    document.querySelector('.iut-presence-without-ade ul').innerHTML = '<li data-presence-expiry="1001">Collègue</li>';
    document.querySelector('#presence').innerHTML = '<p data-presence-expiry="1001">Présence signalée</p>';
    initIutPresence(listeners.signal);
    assert.equal(el('revoke').hidden, false);
    elapsed = 1001;
    clock.tick(1000);
    assert.equal(el('revoke').hidden, true);
    assert.match(el('own').textContent, /expiré/);
    assert.equal(document.querySelectorAll('[data-presence-expiry]').length, 0);
    assert.equal(el('empty').hidden, false);
});
