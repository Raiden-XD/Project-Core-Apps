<?php
require_once "../Config/db.php";
require_once "../Config/auth.php";
require_once "../Config/security.php";
require_once "../Config/eo_scope.php";
require_login();

$user = current_user();
$role = $user['role'] ?? '';

function engine_info_back(string $result): void
{
    $allowed = ['saved', 'invalid', 'denied', 'error', 'dates', 'nocolumns'];
    if (!in_array($result, $allowed, true)) {
        $result = 'error';
    }
    header("Location: ../landing.php?engine_info=" . $result);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: ../landing.php");
    exit;
}
if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit("Invalid security token. Please go back and reload the page.");
}
if (!in_array($role, ['admin', 'gmf_staff'], true)) {
    http_response_code(403);
    exit("Access denied.");
}

$customer_id  = (int)($_POST['customer_id'] ?? 0);
$pic_id       = (int)($_POST['customer_pic_id'] ?? 0);
$engine_scope = trim((string)($_POST['engine_scope'] ?? ''));
if ($customer_id <= 0 || $pic_id < 0 || $engine_scope === '' || mb_strlen($engine_scope) > 100) {
    engine_info_back('invalid');
}

// Hak akses: admin bebas; GMF staff hanya untuk engine pada assignment aktifnya.
if ($role === 'gmf_staff') {
    $scopes = get_eo_scopes($conn, (int)$user['id']);
    if (!eo_can_use_customer_and_engine($scopes, $customer_id, $engine_scope, $pic_id)) {
        engine_info_back('denied');
    }
}

$chk = $conn->prepare("SELECT id FROM customers WHERE id = ? LIMIT 1");
if (!$chk) {
    engine_info_back('error');
}
$chk->bind_param('i', $customer_id);
$chk->execute();
$exists = $chk->get_result()->fetch_assoc();
$chk->close();
if (!$exists) {
    engine_info_back('invalid');
}

// PIC harus milik customer tersebut (0 hanya untuk customer yang belum punya PIC).
if ($pic_id > 0) {
    $chk_pic = $conn->prepare("SELECT id FROM customer_pics WHERE id = ? AND customer_id = ? LIMIT 1");
    if (!$chk_pic) {
        engine_info_back('error');
    }
    $chk_pic->bind_param('ii', $pic_id, $customer_id);
    $chk_pic->execute();
    $pic_ok = $chk_pic->get_result()->fetch_assoc();
    $chk_pic->close();
    if (!$pic_ok) {
        engine_info_back('invalid');
    }
}

$esn = trim((string)($_POST['esn'] ?? ''));
if ($esn !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9 _\/\-]{0,49}$/', $esn)) {
    engine_info_back('invalid');
}
$esn = $esn === '' ? null : $esn;

// Engine Type mengikuti nama Engine Scope. Hanya disimpan bila EO sengaja menggantinya;
// bila sama dengan Engine Scope, disimpan kosong supaya tetap mengikuti data Manage EO.
$engine_type = trim((string)($_POST['engine_type'] ?? ''));
if ($engine_type !== '' && strcasecmp($engine_type, $engine_scope) === 0) {
    $engine_type = '';
}
if ($engine_type !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9 \/\-\.\(\)]{0,29}$/', $engine_type)) {
    engine_info_back('invalid');
}
$engine_type = $engine_type === '' ? null : $engine_type;

$parse_date = function (string $v): ?string {
    $v = trim($v);
    if ($v === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) {
        engine_info_back('invalid');
    }
    return $v;
};
$induction = $parse_date((string)($_POST['induction_date'] ?? ''));
$plan_serv = $parse_date((string)($_POST['plan_serviceable_date'] ?? ''));
if ($induction !== null && $plan_serv !== null && $plan_serv < $induction) {
    engine_info_back('dates');
}

$tier_raw = trim((string)($_POST['priority_tier'] ?? ''));
if ($tier_raw !== '' && !in_array($tier_raw, ['1', '2', '3'], true)) {
    engine_info_back('invalid');
}
$tier = $tier_raw === '' ? null : (int)$tier_raw;
$uid  = (int)$user['id'];

// Workload: Project (bawaan) atau Non-Project (mis. Redel), ditandai manual oleh EO.
$wl_raw = trim((string)($_POST['workload_type'] ?? 'Project'));
if (!in_array($wl_raw, ['Project', 'Non-Project'], true)) {
    engine_info_back('invalid');
}
$is_np = $wl_raw === 'Non-Project' ? 1 : 0;
$np_note = trim((string)($_POST['non_project_note'] ?? ''));
if ($np_note !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9 \/\-\.\(\),]{0,99}$/', $np_note)) {
    engine_info_back('invalid');
}
$np_note = $np_note === '' ? null : $np_note;

try {
    // Varian lengkap (dengan kolom workload). Bila kolom workload belum ada di database,
    // otomatis memakai varian lama supaya simpan data engine tetap berjalan.
    $stmt = $conn->prepare(
        "INSERT INTO engine_projects
            (customer_id, customer_pic_id, engine_scope, esn, engine_type, induction_date, plan_serviceable_date, priority_tier, updated_by, is_non_project, non_project_note)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            esn = VALUES(esn),
            engine_type = VALUES(engine_type),
            induction_date = VALUES(induction_date),
            plan_serviceable_date = VALUES(plan_serviceable_date),
            priority_tier = VALUES(priority_tier),
            updated_by = VALUES(updated_by),
            is_non_project = VALUES(is_non_project),
            non_project_note = VALUES(non_project_note)"
    );
    if ($stmt) {
        $stmt->bind_param('iisssssiiis', $customer_id, $pic_id, $engine_scope, $esn, $engine_type, $induction, $plan_serv, $tier, $uid, $is_np, $np_note);
    } else {
        if (stripos($conn->error, 'Unknown column') === false) {
            error_log('save_engine_info prepare failed: ' . $conn->error);
            engine_info_back('error');
        }
        $stmt = $conn->prepare(
            "INSERT INTO engine_projects
                (customer_id, customer_pic_id, engine_scope, esn, engine_type, induction_date, plan_serviceable_date, priority_tier, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                esn = VALUES(esn),
                engine_type = VALUES(engine_type),
                induction_date = VALUES(induction_date),
                plan_serviceable_date = VALUES(plan_serviceable_date),
                priority_tier = VALUES(priority_tier),
                updated_by = VALUES(updated_by)"
        );
        if (!$stmt) {
            error_log('save_engine_info prepare failed: ' . $conn->error);
            engine_info_back(stripos($conn->error, 'Unknown column') !== false ? 'nocolumns' : 'error');
        }
        $stmt->bind_param('iisssssii', $customer_id, $pic_id, $engine_scope, $esn, $engine_type, $induction, $plan_serv, $tier, $uid);
    }
    $ok = $stmt->execute();
    if (!$ok) {
        error_log('save_engine_info execute failed: ' . $stmt->error);
    }
    $stmt->close();
    engine_info_back($ok ? 'saved' : 'error');
} catch (Throwable $e) {
    error_log('save_engine_info failed: ' . $e->getMessage());
    engine_info_back(stripos($e->getMessage(), 'Unknown column') !== false ? 'nocolumns' : 'error');
}
