import { expect } from '@playwright/test';

function futureDate(offset) {
    const today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Paris' });
    const day = new Date(today);
    day.setUTCDate(day.getUTCDate() + 8 - day.getUTCDay() + offset);
    return day.toISOString().slice(0, 10);
}

function button(scope, name) {
    return scope.getByRole('button', { name, exact: true });
}

async function fits(page) {
    await expect
        .poll(() => page.evaluate(() => document.documentElement.scrollWidth - innerWidth))
        .toBeLessThanOrEqual(0);
}

async function fieldsFit(dialog) {
    await expect(dialog).toBeVisible();
    expect(
        await dialog.evaluate((el) => {
            const bounds = el.getBoundingClientRect();
            if (bounds.left < 0 || bounds.right > innerWidth) return ['Modale hors écran'];
            return [...el.querySelectorAll('input,select,textarea,button')]
                .filter((field) => {
                    const rect = field.getBoundingClientRect();
                    return rect.width && (rect.left < bounds.left - 1 || rect.right > bounds.right + 1);
                })
                .map((field) => field.name || field.textContent.trim());
        }),
    ).toEqual([]);
}

function controls(driver, baseURL, isMobile) {
    const errors = [];
    const activate = async (locator) => {
        await expect(locator).toBeVisible();
        if (isMobile) await locator.tap();
        else await locator.click();
    };
    async function login(page, user) {
        await page.exposeFunction('reportCsp', (directive) => errors.push('CSP ' + directive));
        await page.addInitScript(() => {
            document.addEventListener('securitypolicyviolation', (event) => {
                window.reportCsp(event.effectiveDirective + ' ' + event.blockedURI.split(':')[0]);
            });
        });
        page.on('pageerror', (error) => errors.push(error.message));
        page.on('response', (response) => {
            if (response.status() >= 500) errors.push(response.status() + ' ' + new URL(response.url()).pathname);
        });
        await page.context().route('**/*', (route) => {
            if (new URL(route.request().url()).origin === baseURL) return route.continue();
            errors.push('Requête externe bloquée');
            return route.abort();
        });
        await page.goto('/calendrier');
        if (isMobile) {
            expect(page.viewportSize().width).toBe(390);
            // WebKit peut signaler zéro point malgré les événements tactiles émulés.
            const email = page.getByLabel('Adresse e-mail');
            await email.evaluate((field) => {
                field.addEventListener('touchstart', () => (field.dataset.touched = 'yes'), { once: true });
            });
            await email.tap();
            await expect(email).toHaveAttribute('data-touched', 'yes');
        }
        await expect(page).toHaveURL(/\/connexion$/);
        await fits(page);
        await page.getByLabel('Adresse e-mail').fill(user + '@sae501.fr');
        await page.getByLabel('Mot de passe', { exact: true }).fill('demo1234');
        await activate(button(page, 'Se connecter'));
        await expect(page.getByRole('heading', { name: 'Calendrier' })).toBeVisible();
        await fits(page);
    }
    async function confirm(message) {
        const dialog = driver.getByRole('dialog', { name: 'Confirmer l’action' });
        await expect(dialog).toContainText(message);
        await fieldsFit(dialog);
        await activate(button(dialog, 'Confirmer'));
    }

    const leg = (page, name) =>
        page
            .locator('article')
            .filter({ has: page.getByRole('heading', { name, exact: true }) })
            .filter({ hasNot: page.locator('article') });
    return { errors, activate, login, confirm, leg };
}

export { button, controls, fieldsFit, fits, futureDate };
