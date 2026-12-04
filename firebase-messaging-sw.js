
importScripts('https://www.gstatic.com/firebasejs/10.13.2/firebase-app-compat.js');
importScripts('https://www.gstatic.com/firebasejs/10.13.2/firebase-messaging-compat.js');
importScripts('./firebase_public_config.js.php');

if (self.CRM_FIREBASE_CONFIG && self.CRM_FIREBASE_CONFIG.enabled) {
    firebase.initializeApp({
        apiKey: self.CRM_FIREBASE_CONFIG.apiKey,
        authDomain: self.CRM_FIREBASE_CONFIG.authDomain,
        projectId: self.CRM_FIREBASE_CONFIG.projectId,
        messagingSenderId: self.CRM_FIREBASE_CONFIG.messagingSenderId,
        appId: self.CRM_FIREBASE_CONFIG.appId
    });

    const messaging = firebase.messaging();

    messaging.onBackgroundMessage(function (payload) {
        const notification = payload.notification || {};
        const data = payload.data || {};

        const title = notification.title || 'CRM MRO Ticketing';

        const options = {
            body: notification.body || 'Ada aktivitas baru pada tiket Anda.',
            data: {
                link: data.link || './landing.php'
            },
            tag: data.tag || 'crm-mro-notification',
            renotify: true
        };

        self.registration.showNotification(title, options);
    });
}

self.addEventListener('notificationclick', function (event) {
    event.notification.close();

    const target =
        (event.notification.data && event.notification.data.link) ||
        './landing.php';

    event.waitUntil(
        clients.matchAll({
            type: 'window',
            includeUncontrolled: true
        }).then(function (windowClients) {
            for (const client of windowClients) {
                if ('focus' in client) {
                    client.navigate(target);
                    return client.focus();
                }
            }

            if (clients.openWindow) {
                return clients.openWindow(target);
            }
        })
    );
});
