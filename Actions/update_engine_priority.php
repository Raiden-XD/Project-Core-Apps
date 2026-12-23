<?php
require_once "../Config/db.php";
require_once "../Config/auth.php";
require_once "../Config/security.php";
require_once "../Config/eo_scope.php";
require_login();

$user = current_user();
$role = $user['role'] ?? '';

/** Kembali ke Engine WIP dengan filter (Closed / WIP) yang sama. */
function priority_back(string $result): void
{
    $allowed = ['saved', 'invalid', 'denied', 'error', 'nocolumns'];
    if (!in_array($result, $allowed, true)) {
        $result = 'error';
    }
    $qs = ['wm' => $result];
    if (isset($_POST['f'])) {
        $qs['f'] = '1';
        if (isset($_POST['wip'])) $qs['wip'] = '1';
        if (isset($_POST['closed'])) $qs['closed'] = '1';
    }
    header("Location: ../engine_wip.php?" . http_build_query($qs));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: ../engine_wip.php");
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
$move_to      = (string)($_POST['move_to'] ?? '');
if ($customer_id <= 0 || $pic_id < 0 || $engine_scope === '' || mb_strlen($engine_scope) > 100
    || !in_array($move_to, ['1', '2', '3', 'np'], true)) {
    priority_back('invalid');
}

// Hak akses: admin bebas; GMF staff hanya untuk engine pada penugasan aktifnya.
if ($role === 'gmf_staff') {
    $scopes = get_eo_scopes($conn, (int)$user['id']);
    if (!eo_can_use_customer_and_engine($scopes, $customer_id, $engine_scope, $pic_id)) {
        priority_back('denied');
    }
}

$uid = (int)$user['id'];
try {
    $find = $conn->prepare("SELECT id FROM engine_projects WHERE customer_id = ? AND customer_pic_id = ? AND engine_scope = ? LIMIT 1");
    if (!$find) {
        priority_back('error');
    }
    $find->bind_param('iis', $customer_id, $pic_id, $engine_scope);
    $find->execute();
    $row = $find->get_result()->fetch_assoc();
    $find->close();
    if (!$row) {
        priority_back('invalid');
    }
    $id = (int)$row['id'];

    if ($move_to === 'np') {
        $stmt = $conn->prepare("UPDATE engine_projects SET is_non_project = 1, updated_by = ? WHERE id = ?");
        if (!$stmt) {
            error_log('update_engine_priority prepare failed: ' . $conn->error);
            priority_back(stripos($conn->error, 'Unknown column') !== false ? 'nocolumns' : 'error');
        }
        $stmt->bind_param('ii', $uid, $id);
    } else {
        $tier = (int)$move_to;
        // Pindah ke tier: juga mengembalikan engine ke Project (bila kolom workload sudah ada).
        $stmt = $conn->prepare("UPDATE engine_projects SET priority_tier = ?, is_non_project = 0, updated_by = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param('iii', $tier, $uid, $id);
        } else {
            if (stripos($conn->error, 'Unknown column') === false) {
                error_log('update_engine_priority prepare failed: ' . $conn->error);
                priority_back('error');
            }
            $stmt = $conn->prepare("UPDATE engine_projects SET priority_tier = ?, updated_by = ? WHERE id = ?");
            if (!$stmt) {
                priority_back('error');
            }
            $stmt->bind_param('iii', $tier, $uid, $id);
        }
    }
    $ok = $stmt->execute();
    if (!$ok) {
        error_log('update_engine_priority execute failed: ' . $stmt->error);
    }
    $stmt->close();
    priority_back($ok ? 'saved' : 'error');
} catch (Throwable $e) {
    error_log('update_engine_priority failed: ' . $e->getMessage());
    priority_back(stripos($e->getMessage(), 'Unknown column') !== false ? 'nocolumns' : 'error');
}
