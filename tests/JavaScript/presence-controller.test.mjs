import assert from 'node:assert/strict';
import { afterEach, beforeEach, test } from 'node:test';
import { registerHooks } from 'node:module';
import { readFileSync } from 'node:fs';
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
const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://example.invalid/calendrier' });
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
])
    globalThis[name] = dom.window[name];
Object.defineProperty(globalThis, 'navigator', { value: dom.window.navigator, configurable: true });
globalThis.location = window.location;
globalThis.getComputedStyle = window.getComputedStyle.bind(window);
globalThis.matchMedia = () => Object.assign(new window.EventTarget(), { matches: true });
Object.defineProperty(window, 'isSecureContext', { value: true });
const { default: AppController } = await import('../../assets/js/controllers/app_controller.js');
const fixture = () =>
    `<div id="app-shell"><header class="topbar" tabindex="-1"></header><button id="menu-toggle"></button><div class="sidebar"><button id="close-menu"></button><nav id="main-nav"><a href="/compte">Compte</a></nav></div><button id="menu-backdrop"></button><details id="share-page"></details><input id="share-url"><p id="share-status"></p><button id="copy-share-url"></button><button id="back-to-top"></button><main id="app"><div data-iut-presence data-presence-server-time="${Date.now() / 1000}" data-confirm-url="/compte/presence/confirmer" data-revoke-url="/compte/presence/retirer" data-csrf="session-token"><p data-presence-own></p><button data-presence-confirm data-presence-location="iut">IUT</button><button data-presence-confirm data-presence-location="rotonde">Rotonde</button><button data-presence-revoke hidden>Retirer</button><p data-presence-message role="status"></p><div class="iut-presence-without-ade"><ul></ul><p data-presence-empty></p></div></div><div id="presence"></div></main></div>`;
const flush = () => new Promise((resolve) => setImmediate(resolve));
let app, gpsCalls, callbacks, errors, posts;
beforeEach(async () => {
    document.body.innerHTML = fixture();
    document.body.dataset.controller = 'app';
    gpsCalls = 0;
    callbacks = [];
    errors = [];
    posts = 0;
    navigator.geolocation = {
        getCurrentPosition: (success, failure, options) => {
            gpsCalls++;
            callbacks.push({ success, failure, options });
        },
    };
    globalThis.fetch = async () => {
        posts++;
        throw new Error('Unexpected request');
    };
    app = Application.start();
    app.handleError = (error) => errors.push(error);
    app.register('app', AppController);
    await flush();
    await flush();
});
afterEach(async () => {
    document.body.removeAttribute('data-controller');
    await flush();
    app.stop();
    document.body.replaceChildren();
    assert.deepEqual(errors, []);
});

test('the actual Stimulus app controller activates presence without GPS on connect', () => {
    assert.ok(app.getControllerForElementAndIdentifier(document.body, 'app') instanceof AppController);
    assert.equal(gpsCalls, 0);
    document.querySelector('[data-presence-location="rotonde"]').click();
    assert.equal(gpsCalls, 1);
    assert.deepEqual(callbacks[0].options, { enableHighAccuracy: true, maximumAge: 0, timeout: 10000 });
    callbacks[0].failure({ code: 1 });
    assert.match(document.querySelector('.toast-error').textContent, /refusé/);
    assert.equal(document.querySelector('[data-presence-confirm]').disabled, false);
});
test('canceled Turbo navigation retains activation; actual body replacement disconnects and reconnects', async () => {
    for (const type of ['turbo:before-visit', 'turbo:submit-start', 'turbo:before-cache']) {
        const event = new Event(type, { cancelable: true });
        event.preventDefault();
        document.dispatchEvent(event);
        document.querySelector('[data-presence-confirm]').click();
        callbacks.at(-1).failure({ code: 2 });
    }
    assert.equal(gpsCalls, 3);
    document.querySelector('[data-presence-confirm]').click();
    const pending = callbacks.at(-1);
    const oldController = app.getControllerForElementAndIdentifier(document.body, 'app');
    const body = document.createElement('body');
    body.dataset.controller = 'app';
    body.innerHTML = fixture();
    document.body.replaceWith(body);
    await flush();
    await flush();
    assert.equal(oldController.listeners.signal.aborted, true);
    pending.success({ coords: { latitude: 48.8164, longitude: 7.7868, accuracy: 10 } });
    await flush();
    assert.equal(posts, 0);
    assert.equal(gpsCalls, 4);
    document.querySelector('[data-presence-location="rotonde"]').click();
    assert.equal(gpsCalls, 5);
    callbacks.at(-1).failure({ code: 3 });
    assert.equal(document.querySelectorAll('.toast-error').length, 1);
});
test('real Stimulus disconnect and reconnect on the same element leaves exactly one active handler', async () => {
    document.querySelector('[data-presence-confirm]').click();
    const pending = callbacks.at(-1);
    document.body.removeAttribute('data-controller');
    await flush();
    pending.failure({ code: 1 });
    assert.equal(document.querySelector('.toast-error'), null);
    document.body.dataset.controller = 'app';
    await flush();
    await flush();
    document.querySelector('[data-presence-location="rotonde"]').click();
    assert.equal(gpsCalls, 2);
    callbacks.at(-1).failure({ code: 1 });
    assert.equal(document.querySelectorAll('.toast-error').length, 1);
});
test('the installed real Stimulus version matches the application importmap', () => {
    const dependencies = JSON.parse(
        readFileSync(new URL('../../package.json', import.meta.url), 'utf8'),
    ).devDependencies;
    const importmap = readFileSync(new URL('../../importmap.php', import.meta.url), 'utf8');
    assert.equal(
        dependencies['@hotwired/stimulus'],
        /'@hotwired\/stimulus'\s*=>\s*\[\s*'version'\s*=>\s*'([^']+)'/.exec(importmap)[1],
    );
});
