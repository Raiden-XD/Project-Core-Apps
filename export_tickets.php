<?php
require_once "Config/db.php";
require_once "Config/auth.php";
require_once "Config/eo_scope.php";
require_login();

$user = current_user();
$role = $user['role'] ?? '';

$filter_cat  = trim($_GET['category'] ?? '');
$filter_stat = trim($_GET['stage'] ?? '');
// index.php mengirim "customer_id"; "customer" dipertahankan untuk kompatibilitas link lama.
$filter_cust = trim($_GET['customer_id'] ?? ($_GET['customer'] ?? ''));
$search_q    = trim($_GET['q'] ?? '');

$where = [];
$params = [];
$types  = "";

$gmf_scopes = [];
if ($role === 'gmf_staff') {
    $gmf_scopes = get_eo_scopes($conn, (int)$user['id']);
} elseif ($role === 'customer' && !empty($user['customer_id'])) {
    $where[] = "t.customer_id = ?";
    $params[] = (int)$user['customer_id'];
    $types .= "i";
    $where[] = "(t.flow_stage IN ('3. Sent to Customer', '4. Customer Approved')
                  OR (t.flow_stage = '2. GMF Internal Review' AND t.customer_approval_note IS NOT NULL AND t.customer_approval_note <> ''))";
}

if ($filter_cat !== '') {
    $where[] = "t.category = ?";
    $params[] = $filter_cat;
    $types .= "s";
}
if ($filter_stat !== '') {
    $where[] = "t.flow_stage = ?";
    $params[] = $filter_stat;
    $types .= "s";
}
if ($filter_cust !== '' && is_numeric($filter_cust)) {
    $where[] = "t.customer_id = ?";
    $params[] = (int)$filter_cust;
    $types .= "i";
}
if ($search_q !== '') {
    $where[] = "(t.ticket_number LIKE ? OR t.subject LIKE ? OR t.part_number LIKE ? OR t.serial_number LIKE ?)";
    $like = "%" . $search_q . "%";
    array_push($params, $like, $like, $like, $like);
    $types .= "ssss";
}

$sql = "SELECT
            t.ticket_number,
            t.customer_id,
            t.customer_pic_id,
            t.category,
            c.company_name,
            cp.pic_name,
            COALESCE(NULLIF(t.engine_scope, ''), cp.engine_scope) AS engine_scope,
            t.subject,
            t.part_number,
            t.serial_number,
            t.estimated_cost,
            t.additional_tat_days,
            t.flow_stage,
            DATEDIFF(CURDATE(), DATE(t.created_at)) AS aging_days,
            t.created_at
        FROM crm_tickets t
        LEFT JOIN customers c ON t.customer_id = c.id
        LEFT JOIN customer_pics cp ON t.customer_pic_id = cp.id";

if (!empty($where)) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY t.id DESC";

$stmt = $conn->prepare($sql);
if ($stmt && $types !== "") {
    $stmt->bind_param($types, ...$params);
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="rekap_tiket_mro_' . date('Ymd_His') . '.csv"');

// Cegah CSV/Formula injection saat dibuka di Excel: sel teks yang diawali = + - @ diberi tanda petik.
$csv_safe = function ($v) {
    $v = (string)$v;
    return ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v;
};

$out = fopen('php://output', 'w');
fputcsv($out, [
    'Nomor Tiket', 'Kategori', 'Maskapai', 'PIC Customer', 'Engine Scope',
    'Subject', 'Part Number', 'Serial Number', 'Estimasi Biaya (USD)',
    'Tambahan TAT (Hari)', 'Status Alur', 'Aging (Hari)', 'Tanggal Dibuat'
]);

if ($stmt) {
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        if (
            $role === 'gmf_staff' &&
            !eo_can_use_pic(
                $gmf_scopes,
                (int)$row['customer_id'],
                (int)$row['customer_pic_id'],
                (string)($row['engine_scope'] ?? ''),
                (string)($row['category'] ?? '')
            )
        ) {
            continue;
        }
        fputcsv($out, [
            $csv_safe($row['ticket_number']),
            $csv_safe($row['category']),
            $csv_safe($row['company_name'] ?? '-'),
            $csv_safe($row['pic_name'] ?? '-'),
            $csv_safe($row['engine_scope'] ?? '-'),
            $csv_safe($row['subject']),
            $csv_safe($row['part_number'] ?? ''),
            $csv_safe($row['serial_number'] ?? ''),
            number_format((float)($row['estimated_cost'] ?? 0), 2, '.', ''),
            (int)($row['additional_tat_days'] ?? 0),
            $row['flow_stage'],
            max(0, (int)($row['aging_days'] ?? 0)),
            $row['created_at']
        ]);
    }
    $stmt->close();
}

fclose($out);
exit;
