<?php

ob_start();

require_once __DIR__ . "/Config/db.php";
require_once __DIR__ . "/Config/auth.php";
require_once __DIR__ . "/Config/security.php";
require_once __DIR__ . "/Config/eo_scope.php";
require_once __DIR__ . "/Config/storage.php";

require_login();

function download_deny(int $code, string $msg): void
{
    while (ob_get_level() > 0) { ob_end_clean(); }
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($msg);
}

$filename = (string)($_GET['f'] ?? '');

if ($filename === '' || strlen($filename) > 255 || !preg_match('/^[A-Za-z0-9._-]+$/', $filename)) {
    download_deny(404, 'File not found.');
}

$stmt = $conn->prepare("
    SELECT id, customer_id, customer_pic_id, created_by_user_id, engine_scope, category
    FROM crm_tickets
    WHERE attachment_file = ? OR evidence_doc = ? OR technical_attach_doc = ?
    LIMIT 1
");
if (!$stmt) {
    error_log('download.php prepare failed: ' . $conn->error);
    download_deny(500, 'A system error occurred.');
}
$stmt->bind_param('sss', $filename, $filename, $filename);
$stmt->execute();
$res = $stmt->get_result();
$ticket = $res ? $res->fetch_assoc() : null;
$stmt->close();

$user = current_user();
$allowed = false;

if ($ticket) {
    if (is_admin()) {
        $allowed = true;
    } elseif (is_customer()) {
        $allowed = customer_can_access_ticket($ticket);
    } elseif (is_gmf_staff()) {
        if ((int)$ticket['created_by_user_id'] === (int)$user['id']) {
            $allowed = true;
        } else {
            $scopes = get_eo_scopes($conn, (int)$user['id']);
            $allowed = eo_can_use_customer_and_engine(
                $scopes,
                (int)$ticket['customer_id'],
                (string)($ticket['engine_scope'] ?? ''),
                (int)($ticket['customer_pic_id'] ?? 0)
            );
        }
    }
} elseif (is_admin()) {
    $allowed = true;
}

if (!$allowed) {
    download_deny(404, 'File not found.');
}

$file = storage_fetch($conn, $filename);
if (!$file) {
    download_deny(404, 'File not found.');
}

$mime = storage_mime_for($filename);
$inline = in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true);

while (ob_get_level() > 0) { ob_end_clean(); }

header('Content-Type: ' . $mime);
header('Content-Length: ' . strlen($file['content']));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0, must-revalidate');
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $filename . '"');

echo $file['content'];
