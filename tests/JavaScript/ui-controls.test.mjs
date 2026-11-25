import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

registerHooks({
    load(url, context, next) {
        if (url.includes('/assets/js/'))
            return { format: 'module', source: readFileSync(new URL(url), 'utf8'), shortCircuit: true };
        return next(url, context);
    },
});
const { confirmAction } = await import('../../assets/js/features/confirmations.js');
const { initPageScrollbar } = await import('../../assets/js/core/page-scrollbar.js');
const { initCalendar, preserveCalendarScroll } = await import('../../assets/js/features/calendar.js');

function openDocument(html) {
    const dom = new JSDOM(html);
    for (const name of ['window', 'document', 'Event', 'AbortController']) globalThis[name] = dom.window[name];
    return dom;
}

test('the shared confirmation requires explicit approval and cancels on navigation', async () => {
    const dom = openDocument('<dialog id="action-confirmation"><p id="action-confirmation-message"></p></dialog>');
    const dialog = document.querySelector('dialog');
    dialog.showModal = () => (dialog.open = true);
    dialog.close = (value = dialog.returnValue) => {
        dialog.returnValue = value;
        dialog.open = false;
        dialog.dispatchEvent(new Event('close'));
    };

    const approval = confirmAction('<b>Publier ?</b>');
    assert.equal(dialog.querySelector('p').textContent, '<b>Publier ?</b>');
    assert.equal(dialog.querySelector('b'), null);
    assert.equal(await confirmAction('Autre action'), false);
    dialog.close('confirm');
    assert.equal(await approval, true);

    const cancelled = confirmAction('Annuler ?');
    dialog.close();
    assert.equal(await cancelled, false);

    const interrupted = confirmAction('Continuer ?');
    document.dispatchEvent(new Event('turbo:before-render'));
    assert.equal(dialog.open, false);
    assert.equal(await interrupted, false);
    dom.window.close();
});

test('the carousel arrows scroll by one card and reflect the available directions', () => {
    const dom = openDocument(`
        <div id="calendar-rides-list"><article></article><article></article></div>
        <button id="ride-carousel-prev"></button><button id="ride-carousel-next"></button>
        <input id="ride-carousel-position" type="range" max="100" value="0">
    `);
    const list = document.getElementById('calendar-rides-list');
    const previous = document.getElementById('ride-carousel-prev');
    const next = document.getElementById('ride-carousel-next');
    const position = document.getElementById('ride-carousel-position');
    Object.defineProperties(list, { clientWidth: { value: 250 }, scrollWidth: { value: 450 } });
    Object.defineProperty(list.children[1], 'offsetLeft', { value: 225 });
    globalThis.matchMedia = () => ({ matches: true });
    list.scrollTo = ({ left }) => {
        list.scrollLeft = Math.max(0, Math.min(200, left));
        list.dispatchEvent(new Event('scroll'));
    };
    list.scrollBy = ({ left }) => list.scrollTo({ left: list.scrollLeft + left });

    const controller = new AbortController();
    initCalendar(controller.signal);
    assert.equal(previous.getAttribute('aria-disabled'), 'true');
    next.click();
    assert.equal(list.scrollLeft, 200);
    assert.equal(next.getAttribute('aria-disabled'), 'true');
    assert.equal(position.value, '100');
    position.value = '50';
    position.dispatchEvent(new Event('input'));
    assert.equal(list.scrollLeft, 100);
    previous.click();
    assert.equal(list.scrollLeft, 0);
    controller.abort();
    next.click();
    assert.equal(list.scrollLeft, 0);
    dom.window.close();
});

test('the overlay scrollbar drives and follows the native page scroll', () => {
    const dom = openDocument(
        '<body style="--app-accent:#22398e"><input id="page-scrollbar" type="range" hidden></body>',
    );
    const root = document.documentElement;
    const bar = document.getElementById('page-scrollbar');
    let resize;
    globalThis.ResizeObserver = class {
        constructor(update) {
            resize = update;
        }
        observe() {}
        disconnect() {}
    };
    Object.defineProperty(document, 'scrollingElement', { value: root });
    Object.defineProperties(root, { clientHeight: { value: 500 }, scrollHeight: { value: 2500, writable: true } });
    window.scrollTo = ({ top }) => {
        root.scrollTop = top;
        window.dispatchEvent(new Event('scroll'));
    };

    const controller = new AbortController();
    initPageScrollbar(controller.signal);
    assert.equal(bar.hidden, false);
    assert.equal(bar.max, '2000');
    assert.equal(bar.style.getPropertyValue('--scrollbar-thumb-height'), '100px');
    bar.value = '1200';
    bar.dispatchEvent(new Event('input'));
    assert.equal(root.scrollTop, 1200);
    window.scrollTo({ top: 1450 });
    assert.equal(bar.value, '1450');

    root.scrollHeight = 500;
    resize();
    assert.equal(bar.hidden, true);
    controller.abort();
    assert.equal(root.classList.contains('has-page-scrollbar'), false);
    dom.window.close();
});

test('calendar navigation keeps the scroll position and leaves history restoration to Turbo', () => {
    const dom = openDocument('<section id="calendar"></section>');
    const newBody = document.body.cloneNode(true);
    const dispatch = (name, detail) => document.dispatchEvent(new window.CustomEvent(name, { detail }));
    Object.defineProperty(window, 'scrollY', { value: 480 });
    const positions = [];
    window.scrollTo = ({ top }) => positions.push(top);

    preserveCalendarScroll();
    dispatch('turbo:visit', { action: 'advance' });
    dispatch('turbo:before-render', { newBody });
    dispatch('turbo:load');
    dispatch('turbo:visit', { action: 'restore' });
    dispatch('turbo:before-render', { newBody });
    dispatch('turbo:load');
    assert.deepEqual(positions, [480]);
    dom.window.close();
});
