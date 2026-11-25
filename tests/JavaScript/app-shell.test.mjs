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
const { default: FormDialogController } = await import('../../assets/js/controllers/form_dialog_controller.js');
const fixture = () => `
    <div id="app-shell">
        <header class="topbar" tabindex="-1"></header>
        <button id="menu-toggle">Menu</button>
        <div class="sidebar">
            <button id="close-menu">Fermer</button>
            <nav id="main-nav"><a href="/compte">Compte</a><a href="/trajets">Trajets</a></nav>
        </div>
        <button id="menu-backdrop"></button>
        <button id="back-to-top"></button>
        <main id="app"></main>
    </div>
    <details id="share-page">
        <summary>Partager</summary>
        <input id="share-url">
        <p id="share-status"></p>
        <button id="copy-share-url">Copier le lien</button>
    </details>
`;
const flush = () => new Promise((resolve) => setImmediate(resolve));
const find = (id) => document.getElementById(id);
let app, errors, media;
beforeEach(async () => {
    document.body.innerHTML = fixture();
    document.body.dataset.controller = 'app';
    media = Object.assign(new window.EventTarget(), { matches: false });
    globalThis.matchMedia = () => media;
    errors = [];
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
function assertMenu(open) {
    assert.equal(find('app-shell').classList.contains('sidebar-collapsed'), !open);
    assert.equal(document.querySelector('.sidebar').inert, !open);
    assert.equal(document.querySelector('.sidebar').getAttribute('aria-hidden'), String(!open));
    assert.equal(find('menu-toggle').getAttribute('aria-expanded'), String(open));
    assert.equal(find('close-menu').inert, !open);
}
function key(value, shiftKey = false) {
    const event = new KeyboardEvent('keydown', { key: value, shiftKey, bubbles: true, cancelable: true });
    document.activeElement.dispatchEvent(event);
    return event;
}
test('accordions keep their content in flow until close completes and settle before caching', () => {
    find('app').innerHTML = '<details open><summary>Détails</summary><p>Contenu</p></details>';
    const details = find('app').querySelector('details');
    const summary = details.querySelector('summary');
    const motions = [];
    details.getBoundingClientRect = () => ({ height: details.open ? 150 : 50 });
    details.animate = (frames) => {
        const animation = new window.EventTarget();
        animation.cancel = () => {};
        motions.push({ frames, animation });
        return animation;
    };

    summary.click();
    assert.deepEqual(motions[0].frames.height, ['150px', '50px']);
    assert.equal(details.open, true);
    motions[0].animation.dispatchEvent(new Event('finish'));
    assert.equal(details.open, false);
    assert.equal(details.classList.contains('is-disclosure-animating'), false);

    summary.click();
    assert.deepEqual(motions[1].frames.height, ['50px', '150px']);
    document.dispatchEvent(new Event('turbo:before-cache'));
    assert.equal(details.open, true);
    assert.equal(details.classList.contains('is-disclosure-animating'), false);
});

test('mobile menu initializes closed and every closing action restores focus and ARIA', () => {
    assertMenu(false);
    const closures = [
        () => find('close-menu').click(),
        () => find('menu-backdrop').click(),
        () => key('Escape'),
        () => media.dispatchEvent(new Event('change')),
    ];
    for (const close of closures) {
        find('menu-toggle').click();
        assertMenu(true);
        assert.equal(document.activeElement, find('close-menu'));
        close();
        assertMenu(false);
        if (close !== closures.at(-1)) assert.equal(document.activeElement, find('menu-toggle'));
    }
});
test('Tab loops between the close control and the last navigation link only while open', () => {
    const last = document.querySelector('#main-nav a:last-child');
    find('menu-toggle').click();
    assert.equal(key('Tab', true).defaultPrevented, true);
    assert.equal(document.activeElement, last);
    assert.equal(key('Tab').defaultPrevented, true);
    assert.equal(document.activeElement, find('close-menu'));
    assert.equal(key('Tab').defaultPrevented, false);
    key('Escape');
    assert.equal(key('Tab').defaultPrevented, false);
});
test('Stimulus disconnect removes listeners and reconnect installs exactly one handler', async () => {
    const old = app.getControllerForElementAndIdentifier(document.body, 'app');
    document.body.removeAttribute('data-controller');
    await flush();
    assert.equal(old.listeners.signal.aborted, true);
    find('menu-toggle').click();
    assertMenu(false);
    document.body.dataset.controller = 'app';
    await flush();
    await flush();
    let focusCalls = 0;
    const close = find('close-menu');
    const focus = close.focus.bind(close);
    close.focus = (...args) => {
        focusCalls++;
        focus(...args);
    };
    find('menu-toggle').click();
    assert.equal(focusCalls, 1);
    assertMenu(true);
    key('Escape');
    assertMenu(false);
    document.dispatchEvent(new Event('turbo:before-cache'));
    find('menu-toggle').click();
    assertMenu(true);
    assert.equal(focusCalls, 2);
});

test('the shell remains interactive when the server omits the share controls', async () => {
    document.body.removeAttribute('data-controller');
    await flush();
    find('share-page').remove();
    document.body.dataset.controller = 'app';
    await flush();

    find('menu-toggle').click();
    assertMenu(true);
    key('Escape');
    assertMenu(false);
});

test('the share controls copy the current URL on a standard page', async (context) => {
    const copied = [];
    Object.defineProperty(navigator, 'clipboard', {
        configurable: true,
        value: { writeText: async (value) => copied.push(value) },
    });
    context.after(() => delete navigator.clipboard);

    find('copy-share-url').click();
    await flush();

    assert.deepEqual(copied, [location.href]);
    assert.equal(find('share-status').textContent, 'Lien copié.');
});

test('ride edit opens only the selected modal and resets it before Turbo caches the page', async () => {
    const template = readFileSync(new URL('../../templates/trips/_edit.html.twig', import.meta.url), 'utf8');
    const card = (id) =>
        template.replaceAll('{{ ride.id }}', String(id)).replace('{{ ride.heure_depart|slice(0,5) }}', '07:15');
    document.querySelector('#app').innerHTML = card(11) + card(12);
    const [first, second] = document.querySelectorAll('.ride-edit');
    const [firstDialog, secondDialog] = [first, second].map((card) => card.querySelector('dialog'));
    for (const dialog of [firstDialog, secondDialog]) {
        dialog.showModal = () => {
            dialog.open = true;
        };
        dialog.close = () => {
            dialog.open = false;
            dialog.dispatchEvent(new Event('close'));
        };
    }
    app.register('form-dialog', FormDialogController);
    await flush();

    second.querySelector('button').click();
    assert.equal(firstDialog.open, false);
    assert.equal(secondDialog.open, true);
    const time = second.querySelector('[name=departure]');
    time.value = '08:00';
    second.querySelector('button[data-action="form-dialog#close"]').click();
    assert.equal(secondDialog.open, false);
    assert.equal(time.value, '07:15');

    second.querySelector('button').click();
    time.value = '09:00';
    document.dispatchEvent(new Event('turbo:before-cache'));
    assert.equal(secondDialog.open, false);
    assert.equal(time.value, '07:15');
});
