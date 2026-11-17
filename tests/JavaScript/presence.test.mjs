import assert from 'node:assert/strict';
import { afterEach, beforeEach, test } from 'node:test';
import { registerHooks } from 'node:module';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import FakeTimers from '@sinonjs/fake-timers';

registerHooks({
    load(url, context, next) {
        if (url.endsWith('/assets/js/features/iut-presence.js'))
            return { format: 'module', source: readFileSync(new URL(url), 'utf8'), shortCircuit: true };
        return next(url, context);
    },
});
const { initIutPresence } = await import('../../assets/js/features/iut-presence.js');
const NativeDate = Date;
let dom, listeners, clock, calls, success, failure, options, elapsed, messages, state, serverTime, visible;
const panelHtml = (
    expiry = '',
    label = 'IUT de Haguenau',
    colleague = '',
) => `<div data-iut-presence data-presence-server-time="${serverTime}" data-confirm-url="/compte/presence/confirmer" data-revoke-url="/compte/presence/retirer" data-csrf="session-token">
<p data-presence-own ${expiry ? `data-presence-expiry="${expiry}"` : ''}>${expiry ? label : 'État actuel'}</p>
<button data-presence-confirm data-presence-location="iut">Je suis à l’IUT</button><button data-presence-confirm data-presence-location="rotonde">Je suis à Rotonde</button><button data-presence-revoke ${expiry ? '' : 'hidden'}>Retirer</button>
<p data-presence-message role="status"></p><div class="iut-presence-without-ade"><ul>${colleague ? `<li data-presence-expiry="5000"><a href="/compte">${colleague}</a></li>` : ''}</ul><p data-presence-empty></p></div></div>`;
const el = (name) => document.querySelector(`[data-presence-${name}]`);
const html = (colleague = '') =>
    `<main id="calendar">${panelHtml(state.until ? NativeDate.parse(state.until) / 1000 : '', state.label, colleague)}<div id="presence">${colleague ? `<span data-presence-expiry="5000">Badge ${colleague}</span>` : ''}</div></main>`;
const position = () => success({ coords: { latitude: 48.8164, longitude: 7.7868, accuracy: 10 } });
const flush = () => new Promise((resolve) => setImmediate(resolve));
const advance = async (ms) => {
    elapsed += ms;
    await clock.tickAsync(ms);
    await flush();
};
beforeEach(() => {
    serverTime = 1000;
    state = { until: null, lieu: null, label: null };
    visible = 'visible';
    dom = new JSDOM(html() + '<button id="elsewhere">Autre action</button>', {
        url: 'https://example.invalid/calendrier',
    });
    for (const name of ['window', 'document', 'DOMParser', 'AbortController', 'Event', 'DOMException'])
        globalThis[name] = dom.window[name];
    Object.defineProperty(globalThis, 'navigator', { value: dom.window.navigator, configurable: true });
    Object.defineProperty(window, 'isSecureContext', { value: true, configurable: true });
    Object.defineProperty(document, 'visibilityState', { get: () => visible, configurable: true });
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
    clock = FakeTimers.withGlobal(window).install({
        now: 1000000,
        toFake: ['Date', 'setTimeout', 'clearTimeout', 'setInterval', 'clearInterval'],
    });
    globalThis.Date = window.Date;
    globalThis.fetch = async (url, config) => {
        calls.push({ url, config });
        if (config.method === 'POST') {
            state = url.endsWith('retirer')
                ? { until: null, lieu: null, label: null }
                : {
                      until: '1970-01-01T01:16:40Z',
                      lieu: config.body.get('lieu'),
                      label: config.body.get('lieu') === 'rotonde' ? 'Rotonde P+R' : 'IUT de Haguenau',
                  };
            return { ok: true, json: async () => state };
        }
        return { ok: true, text: async () => html() };
    };
});
afterEach(() => {
    listeners.abort();
    clock.uninstall();
    globalThis.Date = NativeDate;
    dom.window.close();
});

test('opening never invokes GPS; a click requests a fresh precise position and locks both buttons', () => {
    initIutPresence(listeners.signal);
    assert.deepEqual(calls, []);
    el('confirm').click();
    assert.deepEqual(options, { enableHighAccuracy: true, maximumAge: 0, timeout: 10000 });
    for (const button of document.querySelectorAll('[data-presence-confirm]')) assert.equal(button.disabled, true);
    el('confirm').click();
    assert.equal(calls.length, 1);
});
for (const [code, fragment] of [
    [1, 'refusé'],
    [2, 'indisponible'],
    [3, 'trop de temps'],
])
    test(`GPS error ${code} is accessible and retryable`, () => {
        initIutPresence(listeners.signal);
        el('confirm').click();
        failure({ code });
        assert.match(messages.at(-1).message, new RegExp(fragment));
        assert.equal(messages.at(-1).type, 'error');
        assert.equal(el('confirm').disabled, false);
        el('confirm').click();
        assert.equal(calls.length, 2);
    });
test('insecure context and unavailable GPS never request a position', () => {
    Object.defineProperty(window, 'isSecureContext', { value: false });
    initIutPresence(listeners.signal);
    el('confirm').click();
    assert.match(messages.at(-1).message, /HTTPS/);
    Object.defineProperty(window, 'isSecureContext', { value: true });
    navigator.geolocation = undefined;
    el('confirm').click();
    assert.match(messages.at(-1).message, /ne propose pas/);
    assert.equal(calls.length, 0);
});
test('Rotonde POST contains session CSRF and coordinates only in its body, preserving controls and keyboard focus', async () => {
    initIutPresence(listeners.signal);
    const button = document.querySelector('[data-presence-location="rotonde"]');
    button.focus();
    button.click();
    position();
    await flush();
    const sent = calls[1];
    assert.equal(sent.url, '/compte/presence/confirmer');
    assert.equal(sent.config.body.get('_csrf_token'), 'session-token');
    assert.equal(sent.config.body.get('lieu'), 'rotonde');
    assert.equal(sent.config.body.get('latitude'), '48.8164');
    assert.equal(sent.config.body.has('id'), false);
    assert.equal(sent.config.credentials, 'same-origin');
    assert.equal(button, document.querySelector('[data-presence-location="rotonde"]'));
    assert.equal(document.activeElement, button);
    assert.equal(el('revoke').hidden, false);
    assert.match(messages.at(-1).message, /Rotonde/);
    assert.equal(window.localStorage.length, 0);
});
test('withdrawal restores focus to an available confirmation control and sends no GPS', async () => {
    document.querySelector('[data-iut-presence]').outerHTML = panelHtml(4600);
    initIutPresence(listeners.signal);
    el('revoke').focus();
    el('revoke').click();
    await flush();
    assert.equal(calls[0].url, '/compte/presence/retirer');
    assert.deepEqual([...calls[0].config.body.keys()], ['_csrf_token']);
    assert.equal(document.activeElement, el('confirm'));
    assert.equal(el('revoke').hidden, true);
});
test('asynchronous completion never steals focus moved elsewhere', async () => {
    const normal = fetch;
    let resolvePost;
    globalThis.fetch = (url, config) =>
        config.method === 'POST'
            ? new Promise((resolve) => {
                  resolvePost = () => resolve(normal(url, config));
              })
            : normal(url, config);
    initIutPresence(listeners.signal);
    el('confirm').focus();
    el('confirm').click();
    position();
    document.querySelector('#elsewhere').focus();
    resolvePost();
    await flush();
    assert.equal(document.activeElement.id, 'elsewhere');
});
for (const stalled of ['post', 'get', 'body'])
    test(`${stalled} has an abortable deadline and ignores late responses`, async () => {
        const normal = fetch;
        let resolveLate, pendingSignal;
        globalThis.fetch = (url, config) => {
            if ((stalled === 'post' && config.method === 'POST') || (stalled !== 'post' && !config.method)) {
                pendingSignal = config.signal;
                if (stalled === 'body')
                    return Promise.resolve({
                        ok: true,
                        text: () =>
                            new Promise((resolve) => {
                                resolveLate = () => resolve(html('Late'));
                            }),
                    });
                return new Promise((resolve) => {
                    resolveLate = () =>
                        resolve(
                            config.method
                                ? { ok: true, json: async () => ({ until: '1970-01-01T01:16:40Z', label: 'Late' }) }
                                : { ok: true, text: async () => html('Late') },
                        );
                });
            }
            return normal(url, config);
        };
        initIutPresence(listeners.signal);
        el('confirm').click();
        position();
        await flush();
        await advance(12000);
        assert.equal(pendingSignal.aborted, true);
        assert.equal(el('confirm').disabled, false);
        assert.match(messages.at(-1).message, /trop de temps/);
        if (stalled !== 'post') {
            assert.equal(el('revoke').hidden, false);
            assert.match(el('own').textContent, /IUT/);
        }
        const count = messages.length;
        resolveLate();
        await flush();
        assert.equal(messages.length, count);
        assert.doesNotMatch(document.querySelector('#presence').textContent, /Late/);
    });
test('POST success survives failed refresh with a usable withdrawal and separate warning', async () => {
    const normal = fetch;
    globalThis.fetch = (url, config) =>
        config.method ? normal(url, config) : Promise.reject(new TypeError('Failed to fetch'));
    initIutPresence(listeners.signal);
    el('confirm').click();
    position();
    await flush();
    assert.equal(el('revoke').hidden, false);
    assert.equal(el('revoke').disabled, false);
    assert.match(el('own').textContent, /IUT/);
    assert.deepEqual(
        messages.map((m) => m.type),
        ['success', 'warning'],
    );
    el('revoke').click();
    await flush();
    assert.equal(el('revoke').hidden, true);
    assert.equal(ownExpiry(), undefined);
});
const ownExpiry = () => el('own').dataset.presenceExpiry;
test('server validation and transport failures keep the action retryable', async () => {
    globalThis.fetch = async () => ({ ok: false, json: async () => ({ message: 'La position est trop imprécise.' }) });
    initIutPresence(listeners.signal);
    el('confirm').click();
    position();
    await flush();
    assert.match(messages.at(-1).message, /imprécise/);
    assert.equal(el('confirm').disabled, false);
    globalThis.fetch = async () => {
        throw new TypeError('Failed to fetch');
    };
    el('confirm').click();
    position();
    await flush();
    assert.match(messages.at(-1).message, /Connexion interrompue/);
});
for (const eventName of ['turbo:before-visit', 'turbo:submit-start', 'turbo:before-cache'])
    test(`${eventName} does not leave a canceled navigation inert`, async () => {
        initIutPresence(listeners.signal);
        const event = new Event(eventName, { cancelable: true });
        event.preventDefault();
        document.dispatchEvent(event);
        el('confirm').click();
        position();
        await flush();
        assert.equal(el('revoke').hidden, false);
    });
test('real disconnect ignores late GPS and HTTP callbacks', async () => {
    initIutPresence(listeners.signal);
    el('confirm').click();
    listeners.abort();
    position();
    failure({ code: 1 });
    await flush();
    assert.deepEqual(calls, ['gps']);
    assert.equal(messages.length, 0);
});
test('a suspended BFCache page resumes with elapsed expiration and a fresh bounded GET, never GPS', async () => {
    document.querySelector('[data-iut-presence]').outerHTML = panelHtml(1002);
    initIutPresence(listeners.signal);
    window.dispatchEvent(new Event('pagehide'));
    await advance(5000);
    const event = new Event('pageshow');
    Object.defineProperty(event, 'persisted', { value: true });
    window.dispatchEvent(event);
    assert.equal(el('revoke').hidden, true);
    await flush();
    assert.equal(calls.filter((call) => call === 'gps').length, 0);
    assert.equal(calls.length, 1);
});
test('BFCache expiration includes wall-clock time even when the performance clock was frozen', async () => {
    document.querySelector('[data-iut-presence]').outerHTML = panelHtml(1002);
    initIutPresence(listeners.signal);
    window.dispatchEvent(new Event('pagehide'));
    await clock.tickAsync(5000);
    const event = new Event('pageshow');
    Object.defineProperty(event, 'persisted', { value: true });
    window.dispatchEvent(event);
    assert.equal(ownExpiry(), undefined);
});
test('visible periodic refresh sees other users additions and withdrawals without GPS or focus disruption', async () => {
    globalThis.fetch = async () => ({ ok: true, text: async () => html(state.colleague || '') });
    initIutPresence(listeners.signal);
    document.querySelector('#elsewhere').focus();
    state.colleague = 'Collègue';
    await advance(30000);
    assert.match(document.querySelector('.iut-presence-without-ade ul').textContent, /Collègue/);
    assert.match(document.querySelector('#presence').textContent, /Collègue/);
    assert.equal(document.activeElement.id, 'elsewhere');
    assert.equal(calls.includes('gps'), false);
    state.colleague = '';
    await advance(30000);
    assert.equal(document.querySelector('.iut-presence-without-ade ul').children.length, 0);
    assert.equal(document.querySelector('#presence').textContent, '');
});
test('hidden pages do not poll and visibility restoration resynchronizes server state', async () => {
    initIutPresence(listeners.signal);
    visible = 'hidden';
    await advance(60000);
    assert.equal(calls.length, 0);
    visible = 'visible';
    document.dispatchEvent(new Event('visibilitychange'));
    await flush();
    assert.equal(calls.length, 1);
});
test('an in-flight poll cannot overwrite a pending user action and polling skips GPS acquisition', async () => {
    const normal = fetch;
    let resolvePoll;
    globalThis.fetch = (url, config) =>
        !config.method
            ? new Promise((resolve) => {
                  resolvePoll = () => resolve({ ok: true, text: async () => html('Obsolète') });
              })
            : normal(url, config);
    initIutPresence(listeners.signal);
    await advance(30000);
    el('confirm').click();
    resolvePoll();
    await flush();
    await advance(30000);
    assert.doesNotMatch(document.querySelector('#presence').textContent, /Obsolète/);
    assert.deepEqual(calls, ['gps']);
});
test('expiration removes status, current lists and today badges with the server anchor', async () => {
    document.querySelector('[data-iut-presence]').outerHTML = panelHtml(1001);
    document.querySelector('.iut-presence-without-ade ul').innerHTML = '<li data-presence-expiry="1001">Collègue</li>';
    document.querySelector('#presence').innerHTML = '<p data-presence-expiry="1001">Présence signalée</p>';
    initIutPresence(listeners.signal);
    await advance(1001);
    assert.equal(el('revoke').hidden, true);
    assert.match(el('own').textContent, /expiré/);
    assert.equal(document.querySelectorAll('[data-presence-expiry]').length, 0);
});

test('actual disconnect aborts an HTTP request and its late success cannot update the new page', async () => {
    let finish, requestSignal;
    globalThis.fetch = (url, config) => {
        calls.push(url);
        requestSignal = config.signal;
        return new Promise((resolve) => {
            finish = resolve;
        });
    };
    initIutPresence(listeners.signal);
    el('confirm').click();
    position();
    await flush();
    listeners.abort();
    assert.equal(requestSignal.aborted, true);
    finish({ ok: true, json: async () => ({ until: '1970-01-01T01:16:40Z', lieu: 'iut', label: 'Late' }) });
    await flush();
    assert.equal(calls.length, 2);
    assert.equal(messages.length, 0);
    assert.equal(ownExpiry(), undefined);
});
test('pagehide aborts active transport and a restored page remains interactive', async () => {
    const normal = fetch;
    let oldSignal;
    globalThis.fetch = (url, config) => {
        oldSignal = config.signal;
        return new Promise(() => {});
    };
    initIutPresence(listeners.signal);
    el('confirm').click();
    position();
    await flush();
    window.dispatchEvent(new Event('pagehide'));
    assert.equal(oldSignal.aborted, true);
    globalThis.fetch = normal;
    const event = new Event('pageshow');
    Object.defineProperty(event, 'persisted', { value: true });
    window.dispatchEvent(event);
    await flush();
    el('confirm').click();
    position();
    await flush();
    assert.equal(el('revoke').hidden, false);
    assert.equal(el('confirm').disabled, false);
});
test('a timed-out background refresh recovers at the next bounded visible poll', async () => {
    const normal = fetch;
    globalThis.fetch = () => new Promise(() => {});
    initIutPresence(listeners.signal);
    await advance(30000);
    await advance(12000);
    assert.match(el('message').textContent, /temporairement/);
    assert.equal(el('confirm').disabled, false);
    globalThis.fetch = normal;
    await advance(18000);
    assert.equal(calls.length, 1);
    assert.equal(el('message').textContent, '');
});
test('refresh updates the server clock without moving it backwards or extending expiration', async () => {
    state = { until: '1970-01-01T00:16:45Z', lieu: 'iut', label: 'IUT' };
    document.querySelector('[data-iut-presence]').outerHTML = panelHtml(1005);
    initIutPresence(listeners.signal);
    serverTime = 1004;
    document.dispatchEvent(new Event('visibilitychange'));
    await flush();
    await advance(1001);
    assert.equal(ownExpiry(), undefined);
    serverTime = 1000;
    document.dispatchEvent(new Event('visibilitychange'));
    await flush();
    assert.equal(ownExpiry(), undefined);
});
test('restoring a blurred initiating keyboard control preserves its equivalent after refresh', async () => {
    initIutPresence(listeners.signal);
    const button = document.querySelector('[data-presence-location="rotonde"]');
    button.focus();
    button.click();
    button.blur();
    position();
    await flush();
    assert.equal(document.activeElement, button);
});
