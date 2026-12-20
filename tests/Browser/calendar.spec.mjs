import { test, expect } from '@playwright/test';

import { button, controls, fieldsFit, fits, futureDate } from './calendar.mjs';

function scenarioDay(info, scenario) {
    return futureDate(scenario * 7 + info.config.projects.findIndex((project) => project.name === info.project.name));
}

test('Publier un aller-retour, réserver l’aller et consulter les statistiques', async ({
    page: driver,
    browser,
    baseURL,
    isMobile,
}, info) => {
    const date = scenarioDay(info, 0);
    const path = '/calendrier?vue=jour&date=' + date;
    const comment = 'Je vous retrouve à Rotonde le ' + date;
    const note = 'Rendez-vous au parking ' + date;
    const { errors, activate, login, confirm, leg } = controls(driver, baseURL, isMobile);
    if (process.env.CI) console.log('Connexion du conducteur');
    await login(driver, 'florian.seitz');
    for (const url of ['/notifications', '/trajets']) {
        await driver.goto(url);
        const pagination = driver.getByRole('navigation', { name: 'Pagination de l’historique' });
        await fits(driver);
        await activate(pagination.getByRole('link', { name: 'Page suivante' }));
        await expect(pagination.getByText('Page 2', { exact: true })).toBeVisible();
        await fits(driver);
        await activate(pagination.getByRole('link', { name: 'Page précédente' }));
        await expect(pagination.getByText('Page 1', { exact: true })).toBeVisible();
        await fits(driver);
    }
    if (process.env.CI) console.log('Navigation Turbo');
    await driver.goto('/calendrier?vue=semaine&date=' + date);
    await driver.evaluate(() => {
        window.turboVisits = 0;
        document.addEventListener('turbo:load', () => window.turboVisits++);
    });
    await activate(driver.locator('summary').filter({ hasText: 'Semaine' }));
    await activate(driver.getByRole('link', { name: 'Planning', exact: true }));
    const week = driver.getByRole('region', { name: 'Covoiturages de la semaine' });
    await expect(week).toBeVisible();
    await fits(driver);
    if (isMobile)
        expect(
            await week.evaluate(
                (el) => el.scrollWidth > el.clientWidth && ['auto', 'scroll'].includes(getComputedStyle(el).overflowX),
            ),
        ).toBe(true);
    await activate(week.getByRole('link').filter({ has: driver.locator('time[datetime="' + date + '"]') }));
    await expect(driver.locator('#date-options summary')).toHaveText('Jour');
    await expect(driver.locator('#week-range time')).toHaveAttribute('datetime', date);
    await expect.poll(() => driver.evaluate(() => window.turboVisits)).toBeGreaterThanOrEqual(2);
    const create = button(driver, 'Créer un covoiturage');
    const proposal = driver.getByRole('dialog', { name: 'Créer un covoiturage' });
    const role = proposal.getByRole('radio', { name: 'J’ai une voiture' });
    const text = proposal.getByLabel(/Note de trajet/);
    const publications = [];
    driver.on('request', (request) => {
        if (request.method() === 'POST' && new URL(request.url()).pathname === '/trajets/proposer')
            publications.push(request.method());
    });
    if (process.env.CI) console.log('Annulation et publication');
    await activate(create);
    await activate(role);
    await text.fill('Brouillon');
    await activate(button(proposal, 'Annuler'));
    await expect(proposal).toBeHidden();
    expect(publications).toEqual([]);
    await expect(driver.getByText('Aucun covoiturage proposé pour cette date.')).toBeVisible();
    await activate(create);
    await expect(text).toHaveValue('');
    await expect(role).not.toBeChecked();
    await expect(proposal.getByRole('combobox', { name: 'Sens' })).toHaveValue('aller_retour');
    await expect(proposal.getByLabel('Destinataire')).toHaveValue('all');
    await activate(role);
    await proposal.getByLabel('Heure de départ de l’aller').fill('07:30');
    const back = proposal.getByLabel('Heure de départ du retour');
    const warning = proposal.locator('[data-travel-minutes]');
    await back.focus();
    await back.fill('08:04');
    await expect(back).toBeFocused();
    await expect(warning).toBeVisible();
    const status = proposal.locator('[role=status]:has([data-travel-minutes])');
    await expect(status).toHaveAttribute('aria-atomic', 'true');
    await expect(status).toMatchAriaSnapshot(`- status:
  - paragraph: Le retour de 08:04 précède l’arrivée estimée à l’IUT à 08:05 (aller à 07:30). Vous pouvez conserver ces horaires.`);
    await back.fill('08:05');
    await expect(status).toHaveText('');
    await expect(warning).toBeHidden();
    await back.fill('08:04');
    await expect(warning).toBeVisible();
    await text.fill(note);
    await fieldsFit(proposal);
    await fits(driver);
    await activate(button(proposal, 'Enregistrer le covoiturage'));
    await confirm('Publier ce covoiturage ?');
    for (const direction of ['Aller', 'Retour']) {
        await expect(leg(driver, direction)).toContainText(note);
        await expect(leg(driver, direction)).toContainText('Vous conduisez');
    }
    expect(publications).toEqual(['POST']);
    await fits(driver);

    const edit = leg(driver, 'Retour').locator('.ride-edit');
    const editDialog = edit.getByRole('dialog');
    const editTime = editDialog.getByLabel('Heure de départ');
    const editWarning = editDialog.locator('[data-associated-time]');
    await activate(button(edit, 'Modifier le trajet'));
    await expect(editWarning).toContainText('08:05');
    const returnId = (await editDialog.getAttribute('id')).replace('ride-edit-', '');
    await editTime.fill('08:05');
    await expect(editWarning).toBeHidden();
    await activate(button(editDialog, 'Annuler'));
    await expect(editDialog).toBeHidden();
    await activate(button(edit, 'Modifier le trajet'));
    await expect(editTime).toHaveValue('08:04');
    await expect(editWarning).toBeVisible();
    await activate(button(editDialog, 'Annuler'));

    const admin = await browser.newPage();
    try {
        await login(admin, 'admin');
        await admin.goto('/admin/trajets/' + returnId);
        const adminTime = admin.locator('#trip-time');
        const adminWarning = admin.locator('[data-associated-time]');
        await expect(admin.locator('#trip-date, #trip-direction')).toHaveCount(0);
        await adminTime.fill('08:05');
        await expect(adminWarning).toBeHidden();
        await expect(adminWarning).toHaveText('');
        await adminTime.fill('08:04');
        await expect(adminWarning).toBeVisible();
        await expect(adminWarning).toContainText('07:30');
        await expect(adminWarning).toContainText('08:05');
        await activate(admin.getByRole('link', { name: 'Retour aux trajets' }));
        await expect(admin).toHaveURL(/\/admin\/trajets$/);
        await admin.goBack();
        await expect(adminWarning).toBeVisible();
        await adminTime.fill('08:05');
        await expect(admin.locator('[role=status]:has([data-associated-time])')).toHaveText('');
    } finally {
        await admin.close();
    }

    if (process.env.CI) console.log('Réservation et notification');
    const passenger = await browser.newPage();
    try {
        await login(passenger, 'daniels.soares');
        await passenger.goto(path);
        await activate(button(passenger, 'Rejoindre'));
        const join = passenger.getByRole('dialog', { name: 'Rejoindre le covoiturage' });
        await join.getByLabel('Sens du trajet').selectOption('aller');
        await join.getByLabel('Commentaire').fill(comment);
        await fieldsFit(join);
        await fits(passenger);
        await activate(button(join, 'Confirmer la réservation'));
        await expect(leg(passenger, 'Aller')).toContainText('Votre place est réservée.');
        await expect(leg(passenger, 'Retour')).not.toContainText('Votre place est réservée.');
        await expect(button(passenger, 'Rejoindre le retour')).toBeVisible();
        await fits(passenger);
        await passenger.goto('/trajets?page=999');
        const booking = passenger.locator('article.ride-db-card').filter({
            has: passenger.locator('time[datetime="' + date + '"]'),
        });
        await expect(booking.getByText('Réservation confirmée · Passager')).toBeVisible();
        await fits(passenger);
        await driver.goto('/notifications?page=999');
        await expect(driver.getByText(comment, { exact: false })).toBeVisible();
        await fits(driver);
    } finally {
        await passenger.close();
    }

    if (process.env.CI) console.log('Statistiques');
    await driver.goto('/statistiques');
    const tabs = driver.getByRole('navigation', { name: 'Vue des statistiques' });
    const history = driver.getByRole('heading', { name: /Avec qui j’ai covoituré/ });
    const personal = tabs.getByRole('link', { name: 'Moi' });
    await expect(personal).toHaveAttribute('aria-current', 'page');
    await expect(history).toBeVisible();
    await fits(driver);
    const global = tabs.getByRole('link', { name: 'Globale' });
    await activate(global);
    await expect(global).toHaveAttribute('aria-current', 'page');
    await expect(personal).toBeVisible();
    await expect(personal).not.toHaveAttribute('aria-current', 'page');
    await expect(driver.locator('.statistics-history')).toHaveCount(0);
    await expect(history).toHaveCount(0);
    await fits(driver);
    if (process.env.CI) console.log('Déconnexion');
    await driver.evaluate(() => window.scrollTo(0, 0));
    if (isMobile) {
        await activate(button(driver, 'Options du compte'));
        await fieldsFit(driver.getByRole('dialog'));
    }
    await activate(driver.locator(isMobile ? '#mobile-logout' : '#logout'));
    await confirm('Vous déconnecter');
    await expect(driver).toHaveURL(/\/connexion$/);
    await driver.goto('/calendrier');
    await expect(driver).toHaveURL(/\/connexion$/);
    expect(errors).toEqual([]);
});

test('Modifier l’aller après annulation du retour', async ({ page, baseURL, isMobile }, info) => {
    const { errors, activate, login, confirm, leg } = controls(page, baseURL, isMobile);
    await login(page, 'florian.seitz');
    const path = '/calendrier?vue=jour&date=' + scenarioDay(info, 1);
    await page.goto(path);
    await activate(button(page, 'Créer un covoiturage'));
    const proposal = page.getByRole('dialog', { name: 'Créer un covoiturage' });
    await activate(proposal.getByRole('radio', { name: 'J’ai une voiture' }));
    await proposal.getByLabel('Heure de départ de l’aller').fill('08:00');
    await proposal.getByLabel('Heure de départ du retour').fill('17:00');
    await activate(button(proposal, 'Enregistrer le covoiturage'));
    await confirm('Publier ce covoiturage ?');
    await activate(button(leg(page, 'Retour'), 'Supprimer le trajet'));
    await confirm('Annuler ce trajet ?');
    await expect(button(page, 'Supprimer le trajet')).toHaveCount(1);
    await activate(button(page, 'Modifier le trajet'));
    const edit = page.locator('.ride-edit').getByRole('dialog');
    await expect(edit.locator('[data-associated-time]')).toHaveCount(0);
    await edit.getByLabel('Heure de départ').fill('18:00');
    await activate(button(edit, 'Enregistrer le trajet'));
    await confirm('Enregistrer les modifications de ce trajet ?');
    await expect(page).toHaveURL(/\/trajets(\?|$)/);
    await page.goto(path);
    const departure = page.locator('.ride-departure time');
    await expect(departure).toHaveAttribute('datetime', '18:00');
    expect(errors).toEqual([]);
});

test('Refuser l’administration à un enseignant', async ({ page, baseURL, isMobile }, info) => {
    const { errors, login } = controls(page, baseURL, isMobile);
    await login(page, 'daniels.soares');
    const response = await page.request.get('/admin/trajets', { maxRedirects: 0 });
    expect(response.status()).toBe(403);
    const date = scenarioDay(info, 2);
    await page.goto('/calendrier?vue=jour&date=' + date);
    await expect(page.locator('#week-range time')).toHaveAttribute('datetime', date);
    await expect(button(page, 'Créer un covoiturage')).toBeVisible();
    expect(errors).toEqual([]);
});
