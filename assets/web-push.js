
(function () {
    'use strict';

    const button = document.getElementById('enableWebPush');
    if (!button) return;

    const config = window.CRM_WEB_PUSH || {};

    if (!config.enabled) {
        button.disabled = true;
        button.textContent = 'Firebase belum dikonfigurasi';
        return;
    }

    if (!('serviceWorker' in navigator) || !('Notification' in window)) {
        button.disabled = true;
        button.textContent = 'Browser tidak mendukung Web Push';
        return;
    }

    async function registerPush() {
        try {
            button.disabled = true;
            button.textContent = 'Mengaktifkan...';

            const permission = await Notification.requestPermission();

            if (permission !== 'granted') {
                throw new Error('Izin notifikasi tidak diberikan.');
            }

            const registration = await navigator.serviceWorker.register(
                config.serviceWorkerUrl
            );

            const firebaseApp = await import(
                'https://www.gstatic.com/firebasejs/10.13.2/firebase-app.js'
            );

            const firebaseMessaging = await import(
                'https://www.gstatic.com/firebasejs/10.13.2/firebase-messaging.js'
            );

            const app = firebaseApp.initializeApp(config.firebase);

            const messaging = firebaseMessaging.getMessaging(app);

            const token = await firebaseMessaging.getToken(messaging, {
                vapidKey: config.vapidPublicKey,
                serviceWorkerRegistration: registration
            });

            if (!token) {
                throw new Error('Token perangkat tidak berhasil dibuat.');
            }

            const response = await fetch(config.tokenApiUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    action: 'save',
                    token: token,
                    csrf_token: config.csrfToken
                })
            });

            const result = await response.json();

            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Gagal menyimpan token.');
            }

            button.textContent = 'Notifikasi Aktif';
            button.classList.add('web-push-enabled');

            alert('Notifikasi Web Push berhasil diaktifkan.');

        } catch (error) {
            console.error('CRM Web Push:', error);
            button.disabled = false;
            button.textContent = 'Aktifkan Notifikasi';

            alert(
                'Gagal mengaktifkan notifikasi: ' +
                (error.message || 'Kesalahan tidak diketahui.')
            );
        }
    }

    button.addEventListener('click', registerPush);
})();
