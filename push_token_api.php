<?php
require_once __DIR__ . '/Config/db.php';
require_once __DIR__ . '/Config/auth.php';
require_once __DIR__ . '/Config/security.php';

require_login();

header('Content-Type: application/json; charset=utf-8');

function push_api_reply(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    push_api_reply(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

$input = json_decode((string)file_get_contents('php://input'), true);

if (!is_array($input)) {
    $input = $_POST;
}

if (!verify_csrf_token((string)($input['csrf_token'] ?? ''))) {
    push_api_reply(403, [
        'success' => false,
        'message' => 'Invalid security token. Reload the page.'
    ]);
}

$user = current_user();
$userId = (int)($user['id'] ?? 0);

$action = (string)($input['action'] ?? '');
$token = trim((string)($input['token'] ?? ''));

if ($userId <= 0) {
    push_api_reply(401, [
        'success' => false,
        'message' => 'Invalid login session.'
    ]);
}

if (
    !in_array($action, ['save', 'delete'], true) ||
    $token === '' ||
    strlen($token) > 4096
) {
    push_api_reply(400, [
        'success' => false,
        'message' => 'Invalid token request.'
    ]);
}

$tokenHash = hash('sha256', $token);

if ($action === 'save') {
    $userAgent = substr(
        (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
        0,
        255
    );

    $stmt = $conn->prepare("
        INSERT INTO web_push_tokens
            (user_id, token, token_hash, user_agent, last_seen_at)
        VALUES (?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            user_id = VALUES(user_id),
            token = VALUES(token),
            user_agent = VALUES(user_agent),
            last_seen_at = NOW()
    ");

    if (!$stmt) {
        push_api_reply(500, [
            'success' => false,
            'message' => 'The token table is not available yet. Run the Web Push migration SQL.'
        ]);
    }

    $stmt->bind_param(
        'isss',
        $userId,
        $token,
        $tokenHash,
        $userAgent
    );

    $ok = $stmt->execute();
    $stmt->close();

    push_api_reply($ok ? 200 : 500, [
        'success' => $ok,
        'message' => $ok
            ? 'Device registered successfully.'
            : 'Failed to save the device token.'
    ]);
}

$stmt = $conn->prepare("
    DELETE FROM web_push_tokens
    WHERE user_id = ? AND token_hash = ?
");

if (!$stmt) {
    push_api_reply(500, [
        'success' => false,
        'message' => 'Failed to prepare token deletion.'
    ]);
}

$stmt->bind_param('is', $userId, $tokenHash);

$ok = $stmt->execute();
$stmt->close();

push_api_reply($ok ? 200 : 500, [
    'success' => $ok,
    'message' => $ok ? 'Token removed.' : 'Failed to remove the token.'
]);
