<?php
require_once "../Config/db.php";
require_once "../Config/auth.php";
require_once "../Config/security.php";
require_once "../Config/eo_scope.php";
require_once "../Config/storage.php";

require_login();

$user = current_user();

if (($user['role'] ?? '') !== 'gmf_staff') {
    header("Location: ../index.php");
    exit;
}

function revise_back(): void
{
    $to = (string)($_POST['return_to'] ?? '');

    if (
        $to !== '' &&
        preg_match('/^mro_workspace\.php\?[A-Za-z0-9_%&=.+\-]*$/', $to)
    ) {
        header("Location: ../" . $to);
    } else {
        header("Location: ../index.php");
    }

    exit;
}

function handle_revise_upload(string $field_name): ?string
{
    global $conn;

    if (
        !isset($_FILES[$field_name]) ||
        !is_array($_FILES[$field_name]) ||
        ($_FILES[$field_name]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    ) {
        return null;
    }

    $file = $_FILES[$field_name];

    // Batas ukuran dari Config/storage.php (UPLOAD_MAX_MB, default 4 MB).
    if (
        (int)$file['size'] <= 0 ||
        (int)$file['size'] > storage_max_bytes()
    ) {
        return null;
    }

    $allowed_mimes = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp'
    ];

    $extension = strtolower(
        pathinfo($file['name'], PATHINFO_EXTENSION)
    );

    if (!array_key_exists($extension, $allowed_mimes)) {
        return null;
    }

    if (!class_exists('finfo')) {
        return null;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);

    if ($mime !== $allowed_mimes[$extension]) {
        return null;
    }

    $safe_name = 'REV_' .
        date('Ymd_His') . '_' .
        bin2hex(random_bytes(5)) . '.' .
        $extension;

    if (!storage_save_upload($conn, $file['tmp_name'], $safe_name, (int)(current_user()['id'] ?? 0) ?: null)) {
        return null;
    }

    return $safe_name;
}

if (
    $_SERVER['REQUEST_METHOD'] !== 'POST' ||
    !isset($_POST['revise_ticket'])
) {
    revise_back();
}

if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid security token. Please reload the page.');
}

$id = (int)($_POST['id'] ?? 0);
$uid = (int)($user['id'] ?? 0);

$part_number = trim((string)($_POST['part_number'] ?? ''));
$serial_number = trim((string)($_POST['serial_number'] ?? ''));
$subject = trim((string)($_POST['subject'] ?? ''));
$description = trim((string)($_POST['description'] ?? ''));

$estimated_cost = max(
    0,
    (float)($_POST['estimated_cost'] ?? 0)
);

$additional_tat = max(
    0,
    (int)($_POST['additional_tat_days'] ?? 0)
);

if (
    $id <= 0 ||
    $uid <= 0 ||
    $subject === '' ||
    $description === ''
) {
    revise_back();
}

/*
|--------------------------------------------------------------------------
| AMBIL DATA TICKET
|--------------------------------------------------------------------------
| engine_scope diambil langsung dari crm_tickets.
| Jika kosong, gunakan Engine Scope milik Customer PIC.
| gate_id dipertahankan jika Ticket sudah pernah terhubung ke Gate.
*/

$check = $conn->prepare("
    SELECT
        t.id,
        t.flow_stage,
        t.customer_id,
        t.customer_pic_id,
        t.category,
        t.engine_scope,
        t.gate_id,
        COALESCE(
            NULLIF(TRIM(t.engine_scope), ''),
            cp.engine_scope
        ) AS resolved_engine_scope
    FROM crm_tickets t
    LEFT JOIN customer_pics cp
        ON cp.id = t.customer_pic_id
    WHERE t.id = ?
      AND t.flow_stage IN (
          '1. Ticketing (Draft/Open)',
          '2. GMF Internal Review',
          '3. Sent to Customer'
      )
    LIMIT 1
");

if (!$check) {
    error_log(
        'revise_ticket check prepare failed: ' . $conn->error
    );
    revise_back();
}

$check->bind_param('i', $id);

if (!$check->execute()) {
    error_log(
        'revise_ticket check execute failed: ' . $check->error
    );
    $check->close();
    revise_back();
}

$current_ticket = $check->get_result()->fetch_assoc();
$check->close();

if (!$current_ticket) {
    revise_back();
}

/*
|--------------------------------------------------------------------------
| VALIDASI SCOPE EO
|--------------------------------------------------------------------------
*/

$eo_scopes = get_eo_scopes($conn, $uid);

if (!eo_can_use_pic(
    $eo_scopes,
    (int)$current_ticket['customer_id'],
    (int)$current_ticket['customer_pic_id'],
    (string)($current_ticket['resolved_engine_scope'] ?? ''),
    (string)($current_ticket['category'] ?? '')
)) {
    revise_back();
}

$stage_now = (string)$current_ticket['flow_stage'];

$customer_id = (int)$current_ticket['customer_id'];
$customer_pic_id = (int)$current_ticket['customer_pic_id'];

$engine_scope = trim(
    (string)($current_ticket['resolved_engine_scope'] ?? '')
);

/*
|--------------------------------------------------------------------------
| HUBUNGKAN TICKET DENGAN GATE ACTIVE
|--------------------------------------------------------------------------
| Tidak ada pemilihan Gate manual.
|
| Aturan:
| 1. Jika Ticket sudah memiliki gate_id, pertahankan relasinya.
| 2. Jika belum memiliki gate_id, cari Gate Active.
| 3. Pencarian dibatasi berdasarkan Customer, PIC, dan Engine Scope.
| 4. Jika Additional TAT diajukan tetapi tidak ada Gate Active,
|    proses revisi dihentikan.
| 5. Pencarian Gate tetap dilakukan meskipun Additional TAT = 0,
|    agar Ticket tetap terhubung dengan Gate yang sedang berjalan.
*/

$ticket_gate_id = !empty($current_ticket['gate_id'])
    ? (int)$current_ticket['gate_id']
    : null;

if ($ticket_gate_id === null && $engine_scope !== '') {

    $gate_check = $conn->prepare("
        SELECT id
        FROM engine_tat_items
        WHERE customer_id = ?
          AND customer_pic_id = ?
          AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?))
          AND gate_status = 'Active'
        ORDER BY actual_start DESC, id DESC
        LIMIT 1
    ");

    if (!$gate_check) {
        error_log(
            'revise_ticket gate lookup prepare failed: ' .
            $conn->error
        );
        revise_back();
    }

    $gate_check->bind_param(
        'iis',
        $customer_id,
        $customer_pic_id,
        $engine_scope
    );

    if (!$gate_check->execute()) {
        error_log(
            'revise_ticket gate lookup execute failed: ' .
            $gate_check->error
        );
        $gate_check->close();
        revise_back();
    }

    $active_gate = $gate_check->get_result()->fetch_assoc();
    $gate_check->close();

    if ($active_gate) {
        $ticket_gate_id = (int)$active_gate['id'];
    } elseif ($additional_tat > 0) {
        // Additional TAT tidak boleh diajukan tanpa Gate Active.
        revise_back();
    }
}

if ($additional_tat > 0 && $ticket_gate_id === null) {
    revise_back();
}

/*
|--------------------------------------------------------------------------
| UPLOAD LAMPIRAN REVISI
|--------------------------------------------------------------------------
*/

$new_file = handle_revise_upload('attachment_file');

/*
|--------------------------------------------------------------------------
| UPDATE DATA TICKET
|--------------------------------------------------------------------------
| gate_id hanya diperbarui jika sebelumnya belum terhubung.
| Nilai Additional TAT menggantikan nilai lama, bukan menambahkannya.
*/

$sets = [
    'part_number = ?',
    'serial_number = ?',
    'subject = ?',
    'description = ?',
    'estimated_cost = ?',
    'additional_tat_days = ?'
];

$types = 'ssssdi';

$params = [
    $part_number,
    $serial_number,
    $subject,
    $description,
    $estimated_cost,
    $additional_tat
];

if (
    $ticket_gate_id !== null &&
    empty($current_ticket['gate_id'])
) {
    $sets[] = 'gate_id = ?';
    $types .= 'i';
    $params[] = $ticket_gate_id;
}

if ($new_file !== null) {
    $sets[] = 'attachment_file = ?';
    $types .= 's';
    $params[] = $new_file;
}

$sql = "
    UPDATE crm_tickets
    SET " . implode(', ', $sets) . "
    WHERE id = ?
      AND flow_stage = ?
";

$types .= 'is';

$params[] = $id;
$params[] = $stage_now;

$stmt = $conn->prepare($sql);

if (!$stmt) {
    error_log(
        'revise_ticket update prepare failed: ' . $conn->error
    );
    revise_back();
}

$stmt->bind_param($types, ...$params);

if (!$stmt->execute()) {
    error_log(
        'revise_ticket update execute failed: ' . $stmt->error
    );
    $stmt->close();
    revise_back();
}

$affected_rows = $stmt->affected_rows;
$stmt->close();

/*
|--------------------------------------------------------------------------
| CATAT LOG REVISI
|--------------------------------------------------------------------------
*/

if ($affected_rows > 0) {

    $actor = ($user['name'] ?? 'User') .
        ' (' . ($user['role'] ?? '') . ')';

    $parts = [
        'PN: ' . ($part_number !== '' ? $part_number : '-'),
        'SN: ' . ($serial_number !== '' ? $serial_number : '-'),
        'Subject: ' . $subject,
        'Est. Cost: $' . number_format($estimated_cost, 2),
        '+TAT requested: ' . $additional_tat . ' days',
        'Gate ID: ' . ($ticket_gate_id !== null ? $ticket_gate_id : '-')
    ];

    if ($new_file !== null) {
        $parts[] = 'Revision attachment: ' . $new_file;
    }

    $log_note = '[EO TECHNICAL DATA REVISION] ' .
        implode(' | ', $parts);

    $log = $conn->prepare("
        INSERT INTO ticket_logs
            (ticket_id, stage_changed_to, action_note, updated_by)
        VALUES (?, ?, ?, ?)
    ");

    if ($log) {
        $log->bind_param(
            'isss',
            $id,
            $stage_now,
            $log_note,
            $actor
        );

        if (!$log->execute()) {
            error_log(
                'Failed to save the revise_ticket log: ' .
                $log->error
            );
        }

        $log->close();
    }
}

revise_back();
