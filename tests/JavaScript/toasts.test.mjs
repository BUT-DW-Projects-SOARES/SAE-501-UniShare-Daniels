import assert from 'node:assert/strict';
import { afterEach, beforeEach, test } from 'node:test';
import { JSDOM } from 'jsdom';
import FakeTimers from '@sinonjs/fake-timers';
import { registerHooks } from 'node:module';
import { readFileSync } from 'node:fs';

// Node charge le même module ESM Bootstrap que l'importmap du navigateur.
registerHooks({
    resolve(specifier, context, next) {
        return next(specifier === 'bootstrap' ? 'bootstrap/dist/js/bootstrap.esm.js' : specifier, context);
    },
    load(url, context, next) {
        if (url.endsWith('/bootstrap.esm.js') || url.endsWith('/assets/js/features/toasts.js')) {
            return { format: 'module', source: readFileSync(new URL(url), 'utf8'), shortCircuit: true };
        }
        return next(url, context);
    },
});

const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://example.invalid' });
for (const name of ['window', 'document', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    globalThis[name] = dom.window[name];
}
globalThis.getComputedStyle = dom.window.getComputedStyle.bind(dom.window);
const { Toast } = await import('bootstrap');
const { initToasts } = await import('../../assets/js/features/toasts.js');
let listeners;
let clock;

beforeEach(() => {
    document.body.innerHTML = '<main id="app" tabindex="-1"></main><div class="toast-container"></div>';
    listeners = new window.AbortController();
    clock = FakeTimers.withGlobal(window).install({ toFake: ['setTimeout', 'clearTimeout'] });
});

afterEach(() => {
    listeners.abort();
    clock.uninstall();
    document.body.replaceChildren();
});

function toast(autohide = true) {
    const element = document.createElement('div');
    element.className = 'toast';
    element.dataset.toast = '';
    if (autohide) element.dataset.toastAutohide = '5000';
    element.innerHTML = '<p>Message</p><button data-toast-close>Fermer</button>';
    document.querySelector('.toast-container').append(element);
    initToasts(listeners.signal);
    return element;
}

test('real Bootstrap shows the toast and dismisses it with focus restoration and DOM removal', () => {
    const element = toast();
    assert.ok(Toast.getInstance(element) instanceof Toast);
    assert.ok(element.classList.contains('show'));
    const close = element.querySelector('button');
    close.focus();
    close.click();
    assert.equal(element.isConnected, false);
    assert.equal(document.querySelector('.toast-container'), null);
    assert.equal(document.activeElement.id, 'app');
});

test('errors persist until explicitly dismissed', () => {
    const element = toast(false);
    clock.tick(60_000);
    assert.ok(element.classList.contains('show'));
    element.querySelector('button').click();
    assert.equal(element.isConnected, false);
});

test('dynamic errors use the same Bootstrap component, official symbols and plain text', () => {
    document.querySelector('.toast-container').remove();
    initToasts(listeners.signal);
    initToasts(listeners.signal);
    document.dispatchEvent(
        new window.CustomEvent('unishare:toast', {
            detail: {
                message: 'Position imprécise <img src=x onerror=alert(1)>',
                type: 'error',
            },
        }),
    );
    const element = document.querySelector('[data-toast]');
    assert.equal(document.querySelectorAll('[data-toast]').length, 1);
    assert.ok(Toast.getInstance(element) instanceof Toast);
    assert.ok(element.classList.contains('show'));
    assert.ok(element.querySelector('.us-circle-exclamation'));
    assert.equal(element.querySelector('img'), null);
    assert.match(element.querySelector('.toast-message').textContent, /<img/);
    clock.tick(60_000);
    assert.ok(element.isConnected);
    element.querySelector('[data-toast-close]').click();
    assert.equal(element.isConnected, false);
});

test('dynamic success autohides and aborted controllers cannot create toasts', () => {
    initToasts(listeners.signal);
    document.dispatchEvent(
        new window.CustomEvent('unishare:toast', { detail: { message: 'Présence signalée.', type: 'success' } }),
    );
    assert.ok(document.querySelector('.toast-success .us-check-alt'));
    clock.tick(5000);
    assert.equal(document.querySelector('[data-toast]'), null);
    listeners.abort();
    document.dispatchEvent(
        new window.CustomEvent('unishare:toast', { detail: { message: 'Trop tard.', type: 'error' } }),
    );
    assert.equal(document.querySelector('[data-toast]'), null);
});

test('hover pauses autohide and leaving restarts the delay', () => {
    const element = toast();
    clock.tick(4000);
    element.dispatchEvent(new Event('pointerenter'));
    clock.tick(10_000);
    assert.ok(element.classList.contains('show'));
    element.dispatchEvent(new Event('pointerleave'));
    clock.tick(4999);
    assert.equal(element.isConnected, true);
    clock.tick(1);
    assert.equal(element.isConnected, false);
});

test('keyboard focus pauses autohide and leaving restarts the delay', async () => {
    const element = toast();
    clock.tick(4000);
    element.querySelector('button').focus();
    clock.tick(10_000);
    assert.ok(element.classList.contains('show'));
    document.getElementById('app').focus();
    await Promise.resolve();
    clock.tick(5000);
    assert.equal(element.isConnected, false);
});

test('Turbo cache cleanup removes messages and releases instances and timers', () => {
    const element = toast();
    document.dispatchEvent(new Event('turbo:before-cache'));
    listeners.abort();
    assert.equal(element.isConnected, false);
    assert.equal(Toast.getInstance(element), null);
    assert.equal(clock.countTimers(), 0);
});
