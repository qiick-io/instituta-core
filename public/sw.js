// Shows push notifications and opens their page. It caches nothing.

const DECISION_ID =
    /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const SETTINGS_PATH = '/settings/profile#phone-notifications';

/** The message never decides the address: only a set ID, or no ID for a test message, leads anywhere. */
function pathFor(id) {
    if (id === undefined) {
        return SETTINGS_PATH;
    }

    return typeof id === 'string' && DECISION_ID.test(id)
        ? `/review/decisions/${id}`
        : null;
}

function readMessage(data) {
    try {
        const message = data.json();

        if (
            typeof message.title === 'string' &&
            typeof message.body === 'string' &&
            pathFor(message.id) !== null
        ) {
            return message;
        }
    } catch {
        // Browsers require a notification for every push, also for one that cannot be read.
    }

    return { title: 'Instituta', body: '', id: null };
}

self.addEventListener('push', (event) => {
    const { title, body, id } = readMessage(event.data);

    event.waitUntil(
        self.registration.showNotification(title, {
            body,
            icon: '/apple-touch-icon.png',
            // The same list never shows twice.
            tag: id ?? undefined,
            data: { id },
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const path = pathFor(event.notification.data?.id);

    if (path !== null) {
        // A new window keeps a draft in an open one.
        event.waitUntil(self.clients.openWindow(path));
    }
});
