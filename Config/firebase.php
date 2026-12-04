<?php

// Semua nilai dibaca dari environment variable (lihat .env.example). Tanpa env, push notification nonaktif.
$firebase_env = static function (string $name, string $default = ''): string {
    $v = getenv($name);
    return ($v === false || $v === '') ? $default : $v;
};

return [
    'enabled' => filter_var($firebase_env('FIREBASE_ENABLED', '0'), FILTER_VALIDATE_BOOLEAN),

    // Firebase Web App config (nilai ini publik; dikirim ke browser lewat firebase_public_config.js.php).
    'api_key'             => $firebase_env('FIREBASE_API_KEY'),
    'auth_domain'         => $firebase_env('FIREBASE_AUTH_DOMAIN'),
    'project_id'          => $firebase_env('FIREBASE_PROJECT_ID'),
    'messaging_sender_id' => $firebase_env('FIREBASE_MESSAGING_SENDER_ID'),
    'app_id'              => $firebase_env('FIREBASE_APP_ID'),
    'vapid_public_key'    => $firebase_env('FIREBASE_VAPID_PUBLIC_KEY'),

    // Service account bersifat RAHASIA: jangan di-commit / jangan masuk image. Isi JSON lewat env.
    'service_account_json' => $firebase_env('FIREBASE_SERVICE_ACCOUNT_JSON'),

    'app_base_url' => $firebase_env('APP_BASE_URL', 'http://localhost/CRM-MRO-fixed'),
];
