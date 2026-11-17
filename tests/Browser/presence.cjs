const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const base = process.env.UNISHARE_BROWSER_BASE_URL || 'http://127.0.0.1:8011';
assert.match(base, /^http:\/\/(127\.0\.0\.1|localhost):8011$/);

(async () => {
    const browser = await chromium.launch({
        headless: true,
        executablePath: process.env.CHROME_EXECUTABLE || undefined,
        args: ['--disable-gpu'],
    });
    const errors = [];
    const context = await browser.newContext({
        permissions: ['geolocation'],
        geolocation: { latitude: 48.8164, longitude: 7.7868, accuracy: 10 },
        viewport: { width: 1440, height: 1000 },
    });
    const page = await context.newPage();
    page.on('pageerror', (error) => errors.push(error.message));
    let gpsCalls = 0;
    await page.exposeFunction('countGpsRequest', () => {
        gpsCalls++;
    });
    await page.addInitScript(() => {
        const original = navigator.geolocation.getCurrentPosition.bind(navigator.geolocation);
        navigator.geolocation.getCurrentPosition = (...args) => {
            window.countGpsRequest();
            return original(...args);
        };
    });
    const login = async (email) => {
        await page.goto(base + '/connexion', { waitUntil: 'domcontentloaded' });
        await page.locator('#login-email').fill(email);
        await page.locator('#login-password').fill('demo1234');
        await Promise.all([page.waitForURL('**/calendrier'), page.locator('#login-form button').click()]);
        await page.locator('[data-presence-confirm][data-presence-location=iut]').waitFor();
        await page.waitForTimeout(150);
    };
    try {
        await login('admin@sae501.fr');
        assert.equal(gpsCalls, 0);
        await page.locator('[data-presence-confirm][data-presence-location=iut]').click();
        await page.locator('.toast-message').filter({ hasText: 'une heure' }).waitFor();
        assert.equal(await page.locator('.iut-presence-without-ade li').count(), 1);
        assert.equal(await page.locator('.iut-presence-without-ade .presence-track').count(), 0);
        assert.equal(await page.locator('[data-presence-message]').evaluate((e) => document.activeElement === e), true);
        assert.equal(await page.evaluate(() => localStorage.length), 0);
        await page.locator('[data-presence-revoke]').click();
        await page.locator('.toast-message').filter({ hasText: 'retirée' }).waitFor();
        assert.equal(await page.locator('.iut-presence-without-ade li').count(), 0);
        await context.setGeolocation({ latitude: 48.8164, longitude: 7.7868, accuracy: 101 });
        await page.locator('[data-presence-confirm][data-presence-location=iut]').click();
        await page.locator('.toast-message').filter({ hasText: 'imprécise' }).waitFor();
        assert.equal(await page.locator('[data-presence-confirm][data-presence-location=iut]').isEnabled(), true);
        await context.setGeolocation({ latitude: 48.85, longitude: 7.7868, accuracy: 10 });
        await page.locator('[data-presence-confirm][data-presence-location=iut]').click();
        await page.locator('.toast-message').filter({ hasText: 'proximité' }).waitFor();
        const deniedContext = await browser.newContext({ storageState: await context.storageState() });
        const deniedPage = await deniedContext.newPage();
        await deniedContext.grantPermissions([], { origin: base });
        await deniedPage.goto(base + '/calendrier', { waitUntil: 'domcontentloaded' });
        await deniedPage.waitForTimeout(150);
        await deniedPage.locator('[data-presence-confirm][data-presence-location=iut]').click();
        await deniedPage.locator('.toast-message').filter({ hasText: 'refusé' }).waitFor();
        await deniedContext.close();
        await context.setGeolocation({ latitude: 48.8164, longitude: 7.7868, accuracy: 10 });
        await page.setViewportSize({ width: 390, height: 844 });
        await page.evaluate(() => {
            document.body.dataset.theme = 'sombre';
        });
        const sizes = await page
            .locator('[data-presence-confirm], [data-presence-revoke]')
            .evaluateAll((nodes) =>
                nodes
                    .filter((e) => !e.hidden)
                    .map((e) => ({ width: e.getBoundingClientRect().width, height: e.getBoundingClientRect().height })),
            );
        assert.ok(sizes.every((size) => size.width >= 44 && size.height >= 44));
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
        if (process.env.UNISHARE_SCREENSHOT_DIR) {
            await page
                .locator('[data-iut-presence]')
                .screenshot({ path: path.join(process.env.UNISHARE_SCREENSHOT_DIR, 'iut-presence-mobile-dark.png') });
        }
        const beforeTurbo = gpsCalls;
        await Promise.all([page.waitForURL(/date=/, { waitUntil: 'domcontentloaded' }), page.locator('#next').click()]);
        await page.waitForFunction(() => !document.querySelector('[data-presence-confirm]').disabled);
        await page.waitForTimeout(150);
        assert.equal(gpsCalls, beforeTurbo);
        await page.locator('[data-presence-confirm][data-presence-location=iut]').click();
        await page.locator('.toast-message').filter({ hasText: 'une heure' }).waitFor();
        assert.equal(await page.locator('#presence .iut-presence-badge').count(), 0);
        await page.locator('[data-presence-revoke]').click();
        await page.locator('.toast-message').filter({ hasText: 'retirée' }).waitFor();
        for (const email of ['florian.seitz@sae501.fr', 'daniels.soares@sae501.fr']) {
            const token = await page.locator('.logout-form input[name="_csrf_token"]').first().inputValue();
            await page.request.post(base + '/deconnexion', { form: { _csrf_token: token } });
            await login(email);
            await page.locator('[data-presence-confirm][data-presence-location=iut]').click();
            await page.locator('.toast-message').filter({ hasText: 'une heure' }).waitFor();
            await page.locator('[data-presence-revoke]').click();
            await page.locator('.toast-message').filter({ hasText: 'retirée' }).waitFor();
        }
        assert.deepEqual(errors, []);
        console.log(
            'Browser geolocation: success, revoke, uncertainty, distance, denied permission, mobile dark, Turbo and three demos passed.',
        );
    } catch (error) {
        console.error(
            'Browser state:',
            await page.locator('[data-presence-message]').textContent(),
            'URL:',
            page.url(),
            'GPS calls:',
            gpsCalls,
        );
        throw error;
    } finally {
        const token = await page
            .locator('[data-iut-presence]')
            .getAttribute('data-csrf')
            .catch(() => null);
        if (token) await page.request.post(base + '/compte/presence/retirer', { form: { _csrf_token: token } });
        await browser.close();
    }
})().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
