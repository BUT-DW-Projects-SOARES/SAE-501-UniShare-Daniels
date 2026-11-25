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
const { confirmAction, confirmNonTurboForms } = await import('../../assets/js/features/confirmations.js');
const { initPageScrollbar, preservePageScroll } = await import('../../assets/js/core/page-scrollbar.js');
const { configurePageTransitions } = await import('../../assets/js/core/page-transitions.js');
const { initCalendar } = await import('../../assets/js/features/calendar.js');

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

test('a non-Turbo form keeps its submit button and posts only after approval', async () => {
    const dom = openDocument(`
        <form data-turbo="false" data-turbo-confirm="Effacer ?"><button type="submit" name="action" value="delete"></button></form>
        <dialog id="action-confirmation">
            <p id="action-confirmation-message"></p>
            <form method="dialog"><button id="approve" type="submit" value="confirm"></button></form>
        </dialog>
    `);
    const form = document.querySelector('form');
    const dialog = document.querySelector('dialog');
    const submitter = form.querySelector('button');
    const dispatchSubmit = (target, button) =>
        target.dispatchEvent(new window.SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button }));
    const sent = [];
    form.requestSubmit = (button) => {
        if (dispatchSubmit(form, button)) sent.push(button.value);
    };
    dialog.showModal = () => (dialog.open = true);
    dialog.close = (value) => {
        dialog.returnValue = value;
        dialog.open = false;
        dialog.dispatchEvent(new Event('close'));
    };

    confirmNonTurboForms();
    assert.equal(dispatchSubmit(form, submitter), false);
    dialog.close('cancel');
    await Promise.resolve();
    assert.deepEqual(sent, []);

    assert.equal(dispatchSubmit(form, submitter), false);
    dialog.close('confirm');
    await Promise.resolve();
    assert.deepEqual(sent, ['delete']);

    let triggered = false;
    const permission = confirmAction('Activer les notifications ?', () => (triggered = true));
    dispatchSubmit(dialog.querySelector('form'), dialog.querySelector('#approve'));
    assert.equal(triggered, true);
    dialog.close('confirm');
    assert.equal(await permission, true);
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

test('app navigation preserves the position during the render and lets Turbo handle history and anchors', async () => {
    const dom = openDocument('<main>Calendrier</main>');
    const referrer = new URL('https://example.invalid/calendrier');
    const navigator = {
        currentVisit: { action: 'advance', referrer, location: new URL('?vue=jour', referrer) },
    };
    let scrollY = 480;
    const positions = [];
    Object.defineProperty(window, 'scrollY', { get: () => scrollY });
    window.scrollTo = ({ top }) => {
        positions.push(top);
        scrollY = top;
    };
    const beforeRender = (detail) => document.dispatchEvent(new window.CustomEvent('turbo:before-render', { detail }));

    preservePageScroll(navigator);
    const detail = {
        render() {
            scrollY = 320;
        },
    };
    beforeRender(detail);
    assert.equal(navigator.currentVisit.scrolled, true);
    await detail.render(document.body, document.body.cloneNode(true));
    assert.deepEqual(positions, [480]);

    for (const [action, target] of [
        ['restore', '?vue=semaine'],
        ['advance', '#guide'],
        ['advance', '/trajets'],
    ]) {
        navigator.currentVisit = { action, referrer, location: new URL(target, referrer) };
        const render = () => {};
        const navigation = { render };
        beforeRender(navigation);
        assert.equal(navigator.currentVisit.scrolled, undefined);
        assert.equal(navigation.render, render);
    }
    dom.window.close();
});

test('only navigation to another pathname enables the page fade', () => {
    const dom = new JSDOM('<meta name="view-transition" content="same-origin">', {
        url: 'https://example.invalid/calendrier',
    });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    const transition = document.querySelector('meta[name="view-transition"]');
    const visit = (target) =>
        document.dispatchEvent(
            new window.CustomEvent('turbo:visit', { detail: { url: new URL(target, window.location.href).href } }),
        );

    configurePageTransitions();
    for (const target of ['/calendrier', '?date=2026-11-26', '#trajets']) {
        visit(target);
        assert.equal(transition.content, 'none');
    }

    visit('/trajets');
    assert.equal(transition.content, 'same-origin');

    window.history.pushState(null, '', '/trajets');
    document.dispatchEvent(new window.Event('turbo:render'));
    visit('/trajets');
    assert.equal(transition.content, 'none');

    window.history.replaceState(null, '', '/calendrier');
    visit('/calendrier');
    assert.equal(transition.content, 'same-origin');

    dom.window.close();
});
