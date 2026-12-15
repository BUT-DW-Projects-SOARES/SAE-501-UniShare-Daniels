const base = new URL('./', self.location.href);
const notificationsUrl = new URL('notifications', base).href;

self.addEventListener('install', (event) => event.waitUntil(self.skipWaiting()));
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let payload = {};
    try {
        payload = event.data?.json() || {};
    } catch {
        /* Un message malformé garde un texte de secours. */
    }
    const id = Number.isSafeInteger(payload.id) && payload.id > 0 ? payload.id : 0;
    const detail = id && typeof payload.url === 'string' && payload.url.endsWith('/notifications?message=' + id);
    event.waitUntil(
        self.registration.showNotification(
            typeof payload.title === 'string' ? payload.title.slice(0, 100) : 'UniShare',
            {
                icon: new URL('push-icon.png', base).href,
                body:
                    typeof payload.body === 'string'
                        ? payload.body.slice(0, 500)
                        : 'Une nouvelle notification est disponible dans votre compte.',
                tag: `unishare-notification-${id}`,
                renotify: true,
                data: { url: detail ? notificationsUrl + '?message=' + id : notificationsUrl },
            },
        ),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    event.waitUntil(
        (async () => {
            const candidate = new URL(event.notification.data?.url || notificationsUrl, base);
            const target =
                candidate.origin === base.origin && candidate.pathname.startsWith(base.pathname)
                    ? candidate.href
                    : notificationsUrl;
            const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
            const client = windows.find((item) => {
                const url = new URL(item.url);
                return url.origin === base.origin && url.pathname.startsWith(base.pathname);
            });
            if (client) {
                await client.navigate(target);
                await client.focus();
            } else await self.clients.openWindow(target);
        })(),
    );
});

self.addEventListener('message', (event) => {
    if (event.data !== 'clear-notifications') return;
    event.waitUntil(self.registration.getNotifications().then((items) => items.forEach((item) => item.close())));
});
