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
const twig = readFileSync(new URL('../../templates/calendar/index.html.twig', import.meta.url), 'utf8');
const dialogHtml = twig.slice(twig.indexOf('<dialog'), twig.indexOf('</dialog>') + 9);

test('grouped direction requires a distinct return time and Turbo cleans dialog and listeners', () => {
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
    const returnTime = document.querySelector('#return-time-field input');
    const select = (value) => {
        direction.value = value;
        direction.dispatchEvent(new Event('change'));
    };
    initCalendar(controller.signal);
    assert.equal(direction.value, 'aller_retour');
    assert.equal(returnTime.required, true);
    assert.equal(returnTime.disabled, false);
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
    assert.equal(returnTime.required, true);
    assert.equal(returnTime.disabled, false);
    assert.equal(document.getElementById('departure-time-field').hidden, true);
    select('aller_retour');
    document.dispatchEvent(new Event('turbo:before-cache'));
    assert.equal(dialog.open, false);
    assert.equal(direction.value, 'aller_retour');
    assert.equal(returnTime.required, true);
    select('aller_retour');
    controller.abort();
    assert.equal(dialog.open, false);
    assert.equal(direction.value, 'aller_retour');
    document.querySelector('[data-propose]').click();
    assert.equal(opens, 1);
    initCalendar(new AbortController().signal);
    document.querySelector('[data-propose]').click();
    assert.equal(opens, 2);
    dom.window.close();
});

test('a return publishes the return time as its only departure and keeps both edits when switching', () => {
    const html = dialogHtml.replace('{{ defaultDeparture }}', '07:15').replace('{{ defaultReturn }}', '17:15');
    const dom = new JSDOM(html);
    for (const name of ['window', 'document', 'Event', 'AbortController']) globalThis[name] = dom.window[name];
    const dialog = document.getElementById('dialog');
    dialog.close = () => {};
    const form = document.getElementById('form');
    const direction = form.elements.direction;
    const departureTime = document.querySelector('#departure-time-field input');
    const returnTime = document.querySelector('#return-time-field input');
    const controller = new AbortController();
    direction.value = 'retour';
    initCalendar(controller.signal);
    const fields = () => new dom.window.FormData(form);
    assert.deepEqual(fields().getAll('departure'), ['17:15']);
    assert.equal(fields().get('return_time'), null);
    assert.equal(document.getElementById('departure-time-field').hidden, true);
    assert.equal(returnTime.required, true);
    returnTime.value = '18:45';

    direction.value = 'aller_retour';
    direction.dispatchEvent(new Event('change'));
    departureTime.value = '08:30';
    assert.deepEqual(fields().getAll('departure'), ['08:30']);
    assert.equal(fields().get('return_time'), '18:45');

    direction.value = 'retour';
    direction.dispatchEvent(new Event('change'));
    assert.deepEqual(fields().getAll('departure'), ['18:45']);
    assert.equal(fields().get('return_time'), null);
    controller.abort();
    dom.window.close();
});
