import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';
import { JSDOM } from 'jsdom';

registerHooks({
    load(url, context, next) {
        if (url.includes('/assets/js/'))
            return { format: 'module', source: readFileSync(new URL(url), 'utf8'), shortCircuit: true };
        return next(url, context);
    },
});
const { initCalendar } = await import('../../assets/js/features/calendar.js');
const twig = readFileSync(new URL('../../templates/calendar/_proposal.html.twig', import.meta.url), 'utf8');
const dialogHtml = twig
    .slice(twig.indexOf('<dialog'), twig.indexOf('</dialog>') + 9)
    .replace("{% include 'trips/_timing.html.twig' only %}", '<p data-travel-minutes="35" hidden></p>');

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
    select('retour');
    const label = document.getElementById('departure-label');
    dialog.remove();
    controller.abort();
    assert.equal(label.textContent, 'Heure de départ de l’aller');
    document.body.append(dialog);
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

test('invitation suggestions follow the direction ranking and respect capacity', () => {
    const html = dialogHtml.replace(
        /<fieldset class="proposal-invitations"[\s\S]*?<\/fieldset>/,
        `<fieldset>
            <div id="proposal-invitees">
                <label data-score-aller="35" data-score-retour="100" data-score-aller_retour="68">
                    <input type="checkbox" name="invitees[]" value="1"><span data-invite-score></span>
                </label>
                <label data-score-aller="95">
                    <input type="checkbox" name="invitees[]" value="2"><span data-invite-score></span>
                </label>
                <label data-score-aller="85" data-score-retour="65" data-score-aller_retour="75">
                    <input type="checkbox" name="invitees[]" value="3"><span data-invite-score></span>
                </label>
            </div>
            <p id="proposal-no-invitees" hidden>Aucun collègue</p>
        </fieldset>`,
    );
    const dom = new JSDOM(html);
    for (const name of ['window', 'document', 'Event', 'AbortController']) globalThis[name] = dom.window[name];
    const controller = new AbortController();
    const { direction, capacity } = document.getElementById('form').elements;
    const select = (value) => {
        direction.value = value;
        direction.dispatchEvent(new Event('change'));
    };
    const visible = () => [...document.querySelectorAll('#proposal-invitees label:not([hidden]) input')];
    initCalendar(controller.signal);
    document.querySelector('[name=role][value=driver]').click();
    assert.deepEqual(
        visible().map((input) => input.value),
        ['3', '1'],
    );

    select('aller');
    assert.deepEqual(
        visible().map((input) => input.value),
        ['2', '3', '1'],
    );
    visible()[0].click();
    visible()[1].click();
    capacity.value = '1';
    capacity.dispatchEvent(new Event('input'));
    assert.equal(capacity.validity.customError, true);

    select('retour');
    assert.deepEqual(
        visible().map((input) => input.value),
        ['1', '3'],
    );
    assert.equal(capacity.validity.customError, false);
    assert.equal(document.querySelector('#proposal-invitees input[value="2"]').checked, false);

    document.getElementById('dialog').close = () => {};
    controller.abort();
    dom.window.close();
});

test('passenger selects an available driver and Turbo resets the role', () => {
    const dom = new JSDOM(
        dialogHtml.replace(
            /<div id="proposal-drivers">[^]*?<\/div>/,
            '<div id="proposal-drivers"><label data-score-aller=""><input type="radio" name="driver_id" value="5" required><span data-invite-score></span></label></div>',
        ),
    );
    for (const name of ['window', 'document', 'Event', 'AbortController']) globalThis[name] = dom.window[name];
    document.querySelector('dialog').close = () => {};
    const form = document.getElementById('form');
    const { direction, role, capacity } = form.elements;
    const note = form.elements.note;
    assert.equal(note.maxLength, 300);
    note.value = 'Parking';
    const invitations = form.querySelector('#proposal-invitees');
    invitations.innerHTML = [5, 6]
        .map(
            (id) =>
                '<label data-score-aller="80"><input type="checkbox" name="invitees[]" value="' +
                id +
                '"><span data-invite-score></span></label>',
        )
        .join('');
    const [same, other] = invitations.querySelectorAll('input');
    const driver = document.querySelector('#proposal-drivers input');
    const field = document.getElementById('proposal-driver');
    initCalendar(new AbortController().signal);
    assert.equal(field.disabled, true);
    role[1].click();
    assert.equal(field.disabled, false);
    const section = invitations.closest('fieldset');
    assert.equal(section.hidden || section.disabled, false);
    assert.equal(section.previousElementSibling, field);
    assert.ok(field.previousElementSibling.matches('.proposal-role'));
    assert.ok(section.nextElementSibling.matches('.actions'));
    direction.value = 'aller';
    direction.dispatchEvent(new Event('change'));
    assert.equal(driver.disabled, false);
    same.click();
    other.click();
    assert.equal(capacity.validity.customError, true);
    driver.click();
    assert.equal(same.checked, false);
    assert.equal(same.disabled, true);
    assert.equal(capacity.validity.customError, false);
    assert.deepEqual(new dom.window.FormData(form).getAll('invitees[]'), ['6']);
    const recipient = form.elements.recipient;
    assert.deepEqual(
        [...recipient.options].map((option) => option.value),
        ['all', '5', '6'],
    );
    recipient.value = '5';
    role[0].click();
    assert.equal(recipient.value, '');
    assert.equal(recipient.validity.valueMissing, true);
    assert.equal(section.hidden || section.disabled, false);
    assert.equal(same.disabled, false);
    assert.equal(other.checked, true);
    role[1].click();
    assert.equal(driver.checked, true);
    direction.value = 'retour';
    direction.dispatchEvent(new Event('change'));
    assert.equal(form.querySelector('button[type="submit"]').disabled, true);
    assert.equal(driver.checked, false);
    assert.equal(driver.disabled, true);
    document.dispatchEvent(new Event('turbo:before-cache'));
    assert.equal(field.disabled, true);
    assert.equal(role.value, '');
    assert.equal(note.value, '');
    dom.window.close();
});

test('contact resets the recipient and private draft on closing and before Turbo caching', async () => {
    const { initDisclosures } = await import('../../assets/js/features/disclosures.js');
    const card = readFileSync(new URL('../../templates/trips/_card.html.twig', import.meta.url), 'utf8');
    const partial = readFileSync(
        new URL('../../templates/partials/_ride_recipient.html.twig', import.meta.url),
        'utf8',
    );
    const dom = new JSDOM(
        card
            .slice(card.indexOf('<details class="trip-card-contact"'))
            .replace(/{% include .*ride_recipient.*%}/, partial),
    );
    for (const name of ['document', 'Event', 'AbortController']) globalThis[name] = dom.window[name];
    globalThis.matchMedia = () => ({ matches: true, addEventListener() {} });
    const controller = new AbortController();
    initDisclosures(controller.signal);
    const contact = document.querySelector('details');
    const recipient = contact.querySelector('select');
    for (const event of ['toggle', 'turbo:before-cache']) {
        contact.open = true;
        recipient.selectedIndex = 1;
        contact.querySelector('textarea').value = 'Privé';
        if (event === 'toggle') contact.open = false;
        (event === 'toggle' ? contact : document).dispatchEvent(new Event(event));
        contact.open = true;
        assert.equal(recipient.value, 'all');
        assert.equal(contact.querySelector('textarea').value, '');
    }
    controller.abort();
    dom.window.close();
});

test('grouped bookings restrict individual choices to the selected legs and reset on reopening', () => {
    const dom = new JSDOM(
        '<form><select name="join_direction"><option>aller_retour</option><option>aller</option></select><select name="recipient" required><option value="all">Tout le monde</option><option value="1">Conducteur</option><option value="2" data-directions="aller">Passager</option></select></form>',
    );
    for (const name of ['document', 'Event', 'AbortController']) globalThis[name] = dom.window[name];
    initCalendar(new AbortController().signal);
    const form = document.querySelector('form');
    const { join_direction: direction, recipient } = form.elements;
    assert.equal(recipient.querySelectorAll('option:not(:disabled)').length, 2);
    direction.value = 'aller';
    direction.dispatchEvent(new Event('change'));
    recipient.value = '2';
    assert.equal(recipient.value, '2');
    direction.value = 'aller_retour';
    direction.dispatchEvent(new Event('change'));
    assert.equal(recipient.validity.valueMissing, true);
    form.reset();
    assert.equal(recipient.value, 'all');
    document.dispatchEvent(new Event('turbo:before-cache'));
    assert.equal(recipient.options.length, 3);
    dom.window.close();
});

test('week creation opens once and preserves the Turbo history entry on return', () => {
    const dom = new JSDOM(`<button data-propose="2099-11-18">Proposer</button>${dialogHtml}`, {
        url: 'https://example.test/calendrier?date=2099-11-18&vue=jour&creer=1',
    });
    for (const name of ['window', 'document', 'Event', 'AbortController']) globalThis[name] = dom.window[name];
    const dialog = document.getElementById('dialog');
    let opens = 0;
    dialog.showModal = () => {
        dialog.open = true;
        opens++;
    };
    dialog.close = () => {
        dialog.open = false;
    };
    window.history.replaceState({ turbo: 'initial' }, '', window.location.href);
    const controller = new AbortController();
    initCalendar(controller.signal);
    assert.equal(opens, 1);
    assert.equal(document.getElementById('form').elements.date.value, '2099-11-18');
    assert.equal(window.location.search, '?date=2099-11-18&vue=jour');
    assert.deepEqual(window.history.state, { turbo: 'initial' });
    document.dispatchEvent(new Event('turbo:before-cache'));
    controller.abort();
    initCalendar(new AbortController().signal);
    assert.equal(opens, 1);
    assert.equal(dialog.open, false);
    dom.window.close();
});

test('both carousels work without a proposal dialog and disconnect before Turbo reconnects', (t) => {
    const carousels = [
        ['calendar-rides-list', 'ride-carousel'],
        ['presence-colleagues-list', 'presence-carousel'],
    ];
    const dom = new JSDOM(
        '<section class="ride-panel"><div class="ride-header"></div></section>' +
            carousels
                .map(
                    ([list, controls]) => `
        <div id="${list}"><article></article><article></article></div>
        <button id="${controls}-prev"></button>
        <button id="${controls}-next"></button>
    `,
                )
                .join(''),
    );
    for (const name of ['window', 'document', 'AbortController']) globalThis[name] = dom.window[name];
    t.after(() => dom.window.close());
    globalThis.matchMedia = () => ({ matches: true });
    t.after(() => delete globalThis.matchMedia);

    const header = document.querySelector('.ride-header');
    const originalObserver = globalThis.ResizeObserver;
    const observers = [];
    globalThis.ResizeObserver = class {
        observe(target) {
            assert.equal(target, header);
            observers.push(this);
        }
        disconnect() {
            assert.equal(observers.pop(), this);
        }
    };
    t.after(() => {
        if (originalObserver === undefined) delete globalThis.ResizeObserver;
        else globalThis.ResizeObserver = originalObserver;
    });

    const moves = [];
    for (const [id] of carousels) {
        const list = document.getElementById(id);
        Object.defineProperty(list, 'scrollWidth', { value: 400 });
        Object.defineProperty(list, 'clientWidth', { value: 200 });
        Object.defineProperty(list.lastElementChild, 'offsetLeft', { value: 200 });
        list.scrollBy = (options) => moves.push({ id, ...options });
    }
    const advance = () => {
        for (const [, controls] of carousels) document.getElementById(controls + '-next').click();
    };
    const expected = carousels.map(([id]) => ({ id, left: 200, behavior: 'instant' }));
    for (let visit = 0; visit < 2; visit++) {
        const controller = new AbortController();
        initCalendar(controller.signal);
        assert.equal(observers.length, 1);
        advance();
        assert.deepEqual(moves.splice(0), expected);
        controller.abort();
        assert.equal(observers.length, 0);
        advance();
        assert.deepEqual(moves, []);
    }
});

test('linked edits compare both directions in Paris and clear on reset', async (t) => {
    const dom = new JSDOM();
    t.after(() => dom.window.close());
    for (const name of ['window', 'document', 'Event', 'AbortController']) globalThis[name] = dom.window[name];
    for (const [direction, date, linked, safe, short] of [
        ['aller', '2027-01-03', '08:35:00', '08:00', '08:01'],
        ['retour', '2027-01-03', '08:00:00', '08:35', '08:34'],
        ['retour', '2027-03-28', '01:50:00', '03:25', '03:24'],
        ['retour', '2027-10-31', '01:50:00', '02:05', '01:55'],
    ]) {
        document.body.innerHTML =
            '<form><input name="date" value="' +
            date +
            '"><input name="direction" value="' +
            direction +
            '"><input type="time" value="' +
            safe +
            '"><p data-travel-minutes="35" data-associated-time="' +
            linked +
            '" data-associated-date="' +
            date +
            '" data-direction="' +
            direction +
            '">' +
            '</p></form>';
        const controller = new AbortController();
        initCalendar(controller.signal);
        const warning = document.querySelector('p');
        const field = document.querySelector('[type=time]');
        assert.equal(warning.hidden, true);
        field.value = short;
        field.dispatchEvent(new Event('input', { bubbles: true }));
        assert.equal(warning.hidden, false);
        assert.equal(field.checkValidity(), true);
        if (date === '2027-03-28') assert.match(warning.textContent, /03:25/);
        field.form.reset();
        await Promise.resolve();
        assert.equal(warning.hidden, true);
        assert.equal(warning.textContent, '');
        field.value = short;
        field.dispatchEvent(new Event('input', { bubbles: true }));
        assert.match(warning.textContent, /Vous pouvez conserver ces horaires/);
        field.defaultValue = short;
        document.addEventListener('turbo:before-cache', () => field.form.reset(), { once: true });
        document.dispatchEvent(new Event('turbo:before-cache'));
        await Promise.resolve();
        assert.equal(warning.hidden, true);
        assert.equal(warning.textContent, '');
        controller.abort();
    }
});

test('linked admin edits announce once for input and change', (t) => {
    const dom = new JSDOM(`<form>
        <input type="hidden" name="date" value="2027-01-03">
        <input type="hidden" name="sens" value="aller">
        <input type="time" name="heure" value="08:00">
        <div role="status"><p data-travel-minutes="35" data-associated-time="08:35:00"
            data-associated-date="2027-01-03" data-direction="aller" hidden></p></div>
    </form>`);
    t.after(() => dom.window.close());
    for (const name of ['window', 'document', 'Event', 'AbortController']) globalThis[name] = dom.window[name];
    const controller = new AbortController();
    initCalendar(controller.signal);
    const warning = document.querySelector('p');
    const field = document.forms[0].elements.heure;
    const observer = new dom.window.MutationObserver(() => {});
    observer.observe(warning, { childList: true, characterData: true, subtree: true });
    field.value = '08:01';
    for (const type of ['input', 'change']) field.dispatchEvent(new Event(type, { bubbles: true }));
    assert.equal(observer.takeRecords().length, 1);
    observer.disconnect();
    assert.equal(warning.hidden, false);
    assert.match(warning.textContent, /08:36/);
    field.value = '08:00';
    field.dispatchEvent(new Event('input', { bubbles: true }));
    assert.equal(warning.hidden, true);
    assert.equal(warning.textContent, '');
    controller.abort();
});
