import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';
import { JSDOM } from 'jsdom';

registerHooks({
    load(url, context, next) {
        if (url.endsWith('/assets/js/features/calendar.js'))
            return { format: 'module', source: readFileSync(new URL(url), 'utf8'), shortCircuit: true };
        return next(url, context);
    },
});
const { initCalendar } = await import('../../assets/js/features/calendar.js');

test('grouped direction requires a distinct return time and Turbo cleans dialog and listeners', () => {
    const twig = readFileSync(new URL('../../templates/calendar/index.html.twig', import.meta.url), 'utf8');
    const dialogHtml = twig.slice(twig.indexOf('<dialog'), twig.indexOf('</dialog>') + 9);
    const dom = new JSDOM(`<button data-propose="2099-11-18">Proposer</button>${dialogHtml}`);
    for (const name of ['window', 'document', 'Event', 'AbortController']) globalThis[name] = dom.window[name];
    const controller = new AbortController();
    const dialog = document.getElementById('dialog');
    let opens = 0;
    dialog.showModal = () => {
        dialog.open = true;
        opens++;
    };
    dialog.close = () => {
        dialog.open = false;
    };
    const form = document.getElementById('form');
    const direction = form.elements.direction;
    const returnTime = form.elements.return_time;
    const select = (value) => {
        direction.value = value;
        direction.dispatchEvent(new Event('change'));
    };
    initCalendar(controller.signal);
    assert.equal(returnTime.required, false);
    assert.equal(returnTime.disabled, true);
    document.querySelector('[data-propose]').click();
    assert.equal(form.elements.date.value, '2099-11-18');
    assert.equal(dialog.open, true);
    select('aller_retour');
    assert.equal(returnTime.required, true);
    assert.equal(returnTime.disabled, false);
    assert.equal(document.getElementById('return-time-field').hidden, false);
    assert.equal(document.getElementById('departure-label').textContent, 'Heure de départ de l’aller');
    returnTime.value = '';
    assert.equal(returnTime.checkValidity(), false);
    select('retour');
    assert.equal(returnTime.required, false);
    assert.equal(returnTime.disabled, true);
    assert.equal(document.getElementById('return-time-field').hidden, true);
    select('aller_retour');
    document.dispatchEvent(new Event('turbo:before-cache'));
    assert.equal(dialog.open, false);
    assert.equal(direction.value, 'aller');
    assert.equal(returnTime.required, false);
    select('aller_retour');
    controller.abort();
    assert.equal(dialog.open, false);
    assert.equal(direction.value, 'aller');
    document.querySelector('[data-propose]').click();
    assert.equal(opens, 1);
    initCalendar(new AbortController().signal);
    document.querySelector('[data-propose]').click();
    assert.equal(opens, 2);
    dom.window.close();
});
