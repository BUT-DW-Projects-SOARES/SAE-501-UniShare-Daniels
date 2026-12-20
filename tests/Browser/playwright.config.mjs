import { defineConfig } from '@playwright/test';

if (!/^[a-f0-9]{16}$/.test(process.env.BROWSER_ID ?? '') || process.env.APP_ENV !== 'test') {
    throw new Error('Démarrer les parcours avec npm run test:browser.');
}

export default defineConfig({
    testMatch: process.env.BROWSER_LOAD === '1' ? 'load.mjs' : '**/*.spec.mjs',
    workers: 1,
    reporter: 'list',
    timeout: 60000,
    outputDir: '../../test-results',
    use: {
        actionTimeout: 10000,
        navigationTimeout: 15000,
        baseURL: 'http://127.0.0.1:8137',
        timezoneId: 'Europe/Paris',
        locale: 'fr-FR',
        serviceWorkers: 'block',
        // Le routage Playwright ne couvre pas les redirections suivantes.
        proxy: { server: 'http://127.0.0.1:1', bypass: '127.0.0.1' },
    },
    projects: [
        ...['chromium', 'firefox', 'webkit'].map((browserName) => ({
            name: browserName,
            use: { browserName, viewport: { width: 1440, height: 900 } },
        })),
        ...['chromium', 'webkit'].map((browserName) => ({
            name: browserName + '-mobile',
            use: { browserName, viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true },
        })),
    ],
});
