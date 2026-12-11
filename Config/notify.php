<?php

require_once __DIR__ . '/eo_scope.php';
function notify_env(array $names, string $default = ''): string
{
    foreach ($names as $n) {
        $v = getenv($n);
        if ($v !== false && trim((string)$v) !== '') {
            return trim((string)$v);
        }
    }
    return $default;
}

function notify_stage_label(string $status): string
{
    return $status === 'Open' ? 'Active' : $status;
}

function notify_enqueue(mysqli $conn, string $event, string $email, string $subject, string $body, ?int $user_id = null): void
{
    $email = trim($email);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    try {
        $stmt = $conn->prepare("INSERT INTO notification_outbox (channel, event_type, recipient_user_id, recipient_email, subject, body) VALUES ('email', ?, ?, ?, ?, ?)");
        if (!$stmt) {
            error_log('notify_enqueue prepare failed: ' . $conn->error);
            return;
        }
        $stmt->bind_param('sisss', $event, $user_id, $email, $subject, $body);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('notify_enqueue failed: ' . $e->getMessage());
    }
}

function notify_body(string $name, string $line): string
{
    $url = rtrim(notify_env(['APP_URL', 'APP_BASE_URL']), '/');
    $name = trim($name) !== '' ? trim($name) : 'Sir/Madam';
    return "Dear " . $name . ",\n\n" . $line . "\n\n"
        . "Please sign in to the CRM-MRO application to see the details"
        . ($url !== '' ? ":\n" . $url : ".") . "\n\n"
        . "This is an automated email, please do not reply.";
}

function notify_load_ticket(mysqli $conn, int $ticket_id): ?array
{
    $stmt = $conn->prepare("SELECT t.id, t.ticket_number, t.customer_id, t.customer_pic_id, t.category,
            COALESCE(NULLIF(t.engine_scope, ''), cp.engine_scope) AS engine_scope
        FROM crm_tickets t
        LEFT JOIN customer_pics cp ON cp.id = t.customer_pic_id
        WHERE t.id = ? LIMIT 1");
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $ticket_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function notify_ticket_sent(mysqli $conn, int $ticket_id): void
{
    try {
        $t = notify_load_ticket($conn, $ticket_id);
        if (!$t) return;
        $no = (string)($t['ticket_number'] ?? ('#' . $ticket_id));
        $eng = trim((string)$t['engine_scope']);
        $subject = '[CRM-MRO] Ticket ' . $no . ' is awaiting your approval';
        $line = 'Ticket ' . $no . ($eng !== '' ? ' for engine ' . $eng : '') . ' has been sent and is awaiting your approval.';
        $sent = [];
        $pic_id = (int)$t['customer_pic_id'];
        if ($pic_id > 0) {
            $q = $conn->prepare("SELECT id, name, email FROM users WHERE role = 'customer' AND customer_pic_id = ?");
            $q->bind_param('i', $pic_id);
            $q->execute();
            $rs = $q->get_result();
            while ($u = $rs->fetch_assoc()) {
                $k = strtolower(trim((string)$u['email']));
                if ($k === '' || isset($sent[$k])) continue;
                $sent[$k] = true;
                notify_enqueue($conn, 'ticket_sent', (string)$u['email'], $subject, notify_body((string)$u['name'], $line), (int)$u['id']);
            }
            $q->close();
            if (!$sent) {
                $q = $conn->prepare("SELECT pic_name, pic_email FROM customer_pics WHERE id = ? LIMIT 1");
                $q->bind_param('i', $pic_id);
                $q->execute();
                $p = $q->get_result()->fetch_assoc();
                $q->close();
                if ($p && trim((string)$p['pic_email']) !== '') {
                    notify_enqueue($conn, 'ticket_sent', (string)$p['pic_email'], $subject, notify_body((string)$p['pic_name'], $line));
                }
            }
        }
        notify_flush_after_response($conn);
    } catch (Throwable $e) {
        error_log('notify_ticket_sent failed: ' . $e->getMessage());
    }
}

function notify_ticket_approved(mysqli $conn, int $ticket_id): void
{
    try {
        $t = notify_load_ticket($conn, $ticket_id);
        if (!$t) return;
        $no = (string)($t['ticket_number'] ?? ('#' . $ticket_id));
        $eng = trim((string)$t['engine_scope']);
        $subject = '[CRM-MRO] Ticket ' . $no . ' has been approved by the Customer';
        $line = 'Ticket ' . $no . ($eng !== '' ? ' for engine ' . $eng : '') . ' has been approved by the Customer.';
        $rs = $conn->query("SELECT id, name, email FROM users WHERE role = 'gmf_staff'");
        if (!$rs) return;
        $sent = [];
        while ($u = $rs->fetch_assoc()) {
            $scopes = get_eo_scopes($conn, (int)$u['id']);
            if (!$scopes || !eo_can_use_pic($scopes, (int)$t['customer_id'], (int)$t['customer_pic_id'], (string)$t['engine_scope'], (string)$t['category'])) {
                continue;
            }
            $k = strtolower(trim((string)$u['email']));
            if ($k === '' || isset($sent[$k])) continue;
            $sent[$k] = true;
            notify_enqueue($conn, 'ticket_approved', (string)$u['email'], $subject, notify_body((string)$u['name'], $line), (int)$u['id']);
        }
        notify_flush_after_response($conn);
    } catch (Throwable $e) {
        error_log('notify_ticket_approved failed: ' . $e->getMessage());
    }
}

function notify_engine_status(mysqli $conn, int $customer_id, string $engine_scope, string $old, string $new, int $customer_pic_id = 0): void
{
    try {
        if ($old === $new) return;
        $subject = '[CRM-MRO] Engine ' . $engine_scope . ' status: ' . notify_stage_label($new);
        $line = 'The status of engine ' . $engine_scope . ' changed from ' . notify_stage_label($old) . ' to ' . notify_stage_label($new) . '.';
        $q = $conn->prepare("SELECT u.id, u.name, u.email, cp.engine_scope AS pic_scope
            FROM users u
            JOIN customer_pics cp ON cp.id = u.customer_pic_id AND cp.customer_id = u.customer_id
            WHERE u.role = 'customer' AND u.customer_id = ?" . ($customer_pic_id > 0 ? " AND u.customer_pic_id = ?" : ""));
        if (!$q) return;
        // Container engine dipisah per PIC: hanya akun PIC pemilik container yang diberi tahu.
        if ($customer_pic_id > 0) {
            $q->bind_param('ii', $customer_id, $customer_pic_id);
        } else {
            $q->bind_param('i', $customer_id);
        }
        $q->execute();
        $rs = $q->get_result();
        $sent = [];
        while ($u = $rs->fetch_assoc()) {
            $match = false;
            foreach (eo_parse_engines((string)($u['pic_scope'] ?? '')) as $e) {
                if (strcasecmp(trim($e), trim($engine_scope)) === 0) { $match = true; break; }
            }
            $k = strtolower(trim((string)$u['email']));
            if (!$match || $k === '' || isset($sent[$k])) continue;
            $sent[$k] = true;
            notify_enqueue($conn, 'engine_status', (string)$u['email'], $subject, notify_body((string)$u['name'], $line), (int)$u['id']);
        }
        $q->close();
        notify_flush_after_response($conn);
    } catch (Throwable $e) {
        error_log('notify_engine_status failed: ' . $e->getMessage());
    }
}

/** Kirim setelah halaman selesai dikirim ke browser, supaya pengguna tidak menunggu. */
function notify_flush_after_response(mysqli $conn): void
{
    static $registered = false;
    if ($registered) return;
    $registered = true;
    register_shutdown_function(function () use ($conn) {
        try {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            notify_flush($conn, 10);
        } catch (Throwable $e) {
            error_log('notify_flush failed: ' . $e->getMessage());
        }
    });
}

function notify_has_provider(): bool
{
    return (getenv('MS_TENANT_ID') && getenv('MS_CLIENT_ID') && getenv('MS_CLIENT_SECRET') && getenv('MS_MAIL_SENDER'))
        || (getenv('BREVO_API_KEY') && notify_env(['MAIL_FROM', 'BREVO_SENDER_EMAIL']) !== '');
}

function notify_flush(mysqli $conn, int $limit = 10): void
{
    // Belum ada pengaturan email: biarkan pesan menunggu di antrean (tidak dihitung gagal).
    if (!notify_has_provider()) {
        return;
    }
    $limit = max(1, min(50, $limit));
    $rs = $conn->query("SELECT id, recipient_email, subject, body, attempts FROM notification_outbox
        WHERE channel = 'email' AND status IN ('pending','failed') AND attempts < 5
        ORDER BY id ASC LIMIT " . $limit);
    if (!$rs) return;
    $rows = $rs->fetch_all(MYSQLI_ASSOC);
    foreach ($rows as $r) {
        $to = (string)$r['recipient_email'];
        $subj = (string)$r['subject'];
        $body = (string)$r['body'];
        $test_to = trim((string)getenv('NOTIFY_TEST_RECIPIENT'));
        if ($test_to !== '' && filter_var($test_to, FILTER_VALIDATE_EMAIL)) {
            // Mode uji: kirim hanya ke alamat uji, penerima asli dicatat di isi email.
            $body = "[TEST MODE] Original recipient: " . $to . "\n\n" . $body;
            $subj = '[TEST] ' . $subj;
            $to = $test_to;
        }
        [$ok, $err] = notify_send_email($to, $subj, $body);
        $id = (int)$r['id'];
        if ($ok) {
            $conn->query("UPDATE notification_outbox SET status = 'sent', attempts = attempts + 1, last_error = NULL, sent_at = NOW() WHERE id = " . $id);
        } else {
            $st = $conn->prepare("UPDATE notification_outbox SET status = 'failed', attempts = attempts + 1, last_error = ? WHERE id = ?");
            $err = mb_substr($err, 0, 480);
            $st->bind_param('si', $err, $id);
            $st->execute();
            $st->close();
        }
    }
}

/** @return array{0:bool,1:string} */
function notify_send_email(string $to, string $subject, string $body): array
{
    $errors = [];
    if (getenv('MS_TENANT_ID') && getenv('MS_CLIENT_ID') && getenv('MS_CLIENT_SECRET') && getenv('MS_MAIL_SENDER')) {
        [$ok, $err] = notify_send_graph($to, $subject, $body);
        if ($ok) return [true, ''];
        $errors[] = 'Outlook: ' . $err;
    }
    if (getenv('BREVO_API_KEY') && notify_env(['MAIL_FROM', 'BREVO_SENDER_EMAIL']) !== '') {
        [$ok, $err] = notify_send_brevo($to, $subject, $body);
        if ($ok) return [true, ''];
        $errors[] = 'Brevo: ' . $err;
    }
    if (!$errors) {
        $errors[] = 'No email sending configuration yet (MS_* or BREVO_API_KEY + MAIL_FROM/BREVO_SENDER_EMAIL)';
    }
    return [false, implode(' | ', $errors)];
}

/** @return array{0:int,1:string} status HTTP dan isi balasan */
function notify_http_post(string $url, array $headers, string $payload): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return [$code, $res === false ? $err : (string)$res];
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $payload,
        'timeout' => 10, 'ignore_errors' => true,
    ]]);
    $res = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach (($http_response_header ?? []) as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
    }
    return [$code, $res === false ? 'request failed' : (string)$res];
}

/** @return array{0:bool,1:string} */
function notify_send_graph(string $to, string $subject, string $body): array
{
    static $token = null, $token_exp = 0;
    if ($token === null || time() > $token_exp) {
        $tenant = rawurlencode((string)getenv('MS_TENANT_ID'));
        [$code, $res] = notify_http_post(
            "https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/token",
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query([
                'client_id' => (string)getenv('MS_CLIENT_ID'),
                'client_secret' => (string)getenv('MS_CLIENT_SECRET'),
                'scope' => 'https://graph.microsoft.com/.default',
                'grant_type' => 'client_credentials',
            ])
        );
        $j = json_decode($res, true);
        if ($code !== 200 || empty($j['access_token'])) {
            return [false, 'token HTTP ' . $code . ' ' . substr((string)($j['error_description'] ?? $res), 0, 200)];
        }
        $token = $j['access_token'];
        $token_exp = time() + max(60, (int)($j['expires_in'] ?? 3600) - 120);
    }
    $sender = rawurlencode((string)getenv('MS_MAIL_SENDER'));
    $payload = json_encode([
        'message' => [
            'subject' => $subject,
            'body' => ['contentType' => 'Text', 'content' => $body],
            'toRecipients' => [['emailAddress' => ['address' => $to]]],
        ],
        'saveToSentItems' => false,
    ], JSON_UNESCAPED_UNICODE);
    [$code, $res] = notify_http_post(
        "https://graph.microsoft.com/v1.0/users/{$sender}/sendMail",
        ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        (string)$payload
    );
    return $code === 202 ? [true, ''] : [false, 'sendMail HTTP ' . $code . ' ' . substr($res, 0, 200)];
}

/** @return array{0:bool,1:string} */
function notify_send_brevo(string $to, string $subject, string $body): array
{
    $payload = json_encode([
        'sender' => ['email' => notify_env(['MAIL_FROM', 'BREVO_SENDER_EMAIL']), 'name' => notify_env(['MAIL_FROM_NAME', 'BREVO_SENDER_NAME'], 'CRM-MRO')],
        'to' => [['email' => $to]],
        'subject' => $subject,
        'textContent' => $body,
    ], JSON_UNESCAPED_UNICODE);
    [$code, $res] = notify_http_post(
        (getenv('BREVO_API_URL') ?: 'https://api.brevo.com/v3/smtp/email'),
        ['api-key: ' . (string)getenv('BREVO_API_KEY'), 'Content-Type: application/json', 'Accept: application/json'],
        (string)$payload
    );
    return ($code === 201 || $code === 200) ? [true, ''] : [false, 'HTTP ' . $code . ' ' . substr($res, 0, 200)];
}
