<?php
header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$config = require __DIR__ . '/Config/firebase.php';

$public = [
    'enabled' => !empty($config['enabled']),
    'apiKey' => (string)($config['api_key'] ?? ''),
    'authDomain' => (string)($config['auth_domain'] ?? ''),
    'projectId' => (string)($config['project_id'] ?? ''),
    'messagingSenderId' => (string)($config['messaging_sender_id'] ?? ''),
    'appId' => (string)($config['app_id'] ?? ''),
    'vapidPublicKey' => (string)($config['vapid_public_key'] ?? ''),
];

echo 'self.CRM_FIREBASE_CONFIG = ' .
    json_encode(
        $public,
        JSON_UNESCAPED_SLASHES |
        JSON_HEX_TAG |
        JSON_HEX_AMP |
        JSON_HEX_APOS |
        JSON_HEX_QUOT
    ) . ';';
