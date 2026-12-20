import { test, expect } from '@playwright/test';
import { controls, futureDate } from './calendar.mjs';

test('Mesurer les lectures simultanées du calendrier', async ({ browser, baseURL }) => {
    const users = ['florian.seitz', 'daniels.soares', 'admin'];
    const pages = [];
    const accountIds = new Map();
    const durations = [];
    const rounds = 10;
    let failures = 0;
    const date = futureDate(0);
    const url = baseURL + '/calendrier?vue=jour&date=' + date;
    try {
        for (const user of users) {
            const page = await browser.newPage();
            pages.push(page);
            const { login, errors } = controls(page, baseURL, false);
            await login(page, user);
            expect(errors).toEqual([]);
            const accountId = await page.locator('#app-shell').getAttribute('data-account-id');
            expect(accountId).toMatch(/^[1-9]\d*$/);
            accountIds.set(page, accountId);
        }
        expect(new Set(accountIds.values()).size).toBe(users.length);
        for (let round = 0; round < rounds; round++) {
            let release;
            const start = new Promise((resolve) => {
                release = resolve;
            });
            const requests = pages.map(async (page) => {
                await start;
                const before = performance.now();
                try {
                    const response = await page.request.get(url, { maxRedirects: 0, timeout: 5000 });
                    try {
                        expect(response.status()).toBe(200);
                        expect(response.url()).toBe(url);
                        expect(response.headers()['content-type']).toContain('text/html');
                        const calendar = await page.evaluate(
                            (html) => {
                                // Le contenu du template reste inerte, sans chargement de ressources.
                                const template = document.createElement('template');
                                template.innerHTML = html;
                                const root = template.content;
                                return {
                                    title: root.querySelector('h1')?.textContent.trim(),
                                    account: root.querySelector('#app-shell')?.dataset.accountId,
                                    view: root.querySelector('#date-options summary')?.textContent.trim(),
                                    dates: [...root.querySelectorAll('#week-range time')].map((time) => time.dateTime),
                                };
                            },
                            await response.text(),
                        );
                        expect(calendar).toEqual({
                            title: 'Calendrier',
                            account: accountIds.get(page),
                            view: 'Jour',
                            dates: [date],
                        });
                    } finally {
                        await response.dispose();
                    }
                } finally {
                    durations.push(performance.now() - before);
                }
            });
            release();
            const results = await Promise.allSettled(requests);
            failures += results.filter((result) => result.status === 'rejected').length;
        }
        durations.sort((a, b) => a - b);
        const percentile = (fraction) => Math.round(durations[Math.ceil(fraction * durations.length) - 1]);
        console.log({
            sessions: pages.length,
            vagues: rounds,
            requetes: durations.length,
            erreurs: failures,
            p50_ms: percentile(0.5),
            p95_ms: percentile(0.95),
            max_ms: percentile(1),
        });
        expect(durations).toHaveLength(rounds * users.length);
        expect(failures).toBe(0);
    } finally {
        await Promise.all(pages.map((page) => page.close()));
    }
});
