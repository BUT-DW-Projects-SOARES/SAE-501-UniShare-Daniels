const base = new URL('./', self.location.href);
const notificationsUrl = new URL('notifications', base).href;

self.addEventListener('push', (event) => {
    event.waitUntil(
        self.registration.showNotification('UniShare', {
            icon: new URL('push-icon.png', base).href,
            body: 'Une nouvelle notification est disponible dans votre compte.',
            tag: 'unishare-notification',
            data: { url: notificationsUrl },
        }),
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
