<?php
require_once "Config/db.php";
require_once "Config/auth.php";
require_once "Config/eo_scope.php";
require_login();
require_once "Partials/header.php";

$user        = current_user();
$role        = $user['role'] ?? '';
$is_admin    = ($role === 'admin');
$is_gmf_eo   = ($role === 'gmf_staff');
$is_customer = ($role === 'customer');

// Kumpulkan daftar scope mesin (customer_id + engine_scope + company_name) sesuai role
$scopes = [];
$scope_map = [];

$add_scope = function ($cid, $company_name, $engine_scope) use (&$scopes, &$scope_map) {
    $cid = (int)$cid;
    $raw = trim((string)$engine_scope);
    $engines = $raw === '' ? ['General / Unassigned Engine'] : eo_parse_engines($raw);
    if (empty($engines)) $engines = ['General / Unassigned Engine'];
    $first_idx = null;
    foreach ($engines as $eng) {
        $display_eng = $eng === 'general / unassigned engine' ? 'General / Unassigned Engine' : $eng;
        $key = $cid . '||' . strtolower($display_eng);
        if (!isset($scope_map[$key])) {
            $idx = count($scopes);
            $scope_map[$key] = $idx;
            $scopes[$idx] = [
                'customer_id' => $cid,
                'company_name' => $company_name ?: '-',
                'engine_scope' => $display_eng,
                'total_tickets' => 0,
                'open_tickets' => 0,
                'total_tat' => 0,
                'total_cost' => 0.0,
                'categories' => ['PO Procurement' => 0, 'SubCon' => 0, 'Execution & Finding' => 0],
                'engine_status' => 'Open',
                'gate_total' => 0,
                'gate_closed' => 0,
                'gate_active' => 0,
                'gate_planned' => 0,
                'actual_tat' => 0,
                'plan_tat' => 0,
                'active_gate_name' => '-',
                'next_gate_name' => '-',
                'approved_additional_tat' => 0,
            ];
        }
        if ($first_idx === null) $first_idx = $scope_map[$key];
    }
    return $first_idx;
};

// Sumber 1: relasi customer_pics & customers sesuai role
if ($is_customer && !empty($user['customer_id']) && !empty($user['customer_pic_id'])) {
    $cid = (int)$user['customer_id'];
    $pic_id = (int)($user['customer_pic_id'] ?? 0);
    $stmt = $conn->prepare("SELECT c.id AS customer_id, c.company_name, cp.engine_scope
                            FROM customers c
                            INNER JOIN customer_pics cp ON cp.customer_id = c.id
                            WHERE c.id = ?
                              AND cp.id = ?
                              AND cp.is_active = 1
                            ORDER BY cp.engine_scope ASC");
    if ($stmt) {
        $stmt->bind_param("ii", $cid, $pic_id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $add_scope($r['customer_id'], $r['company_name'], $r['engine_scope']);
        }
        $stmt->close();
    }
} elseif ($is_gmf_eo) {
    // Semua akun GMF non-admin memakai model akses yang sama: hanya assignment aktifnya.
    // Istilah EO / Staff Internal pada data dummy bukan pembeda hak akses.
    $gmf_scopes = get_eo_scopes($conn, (int)$user['id']);
    foreach ($gmf_scopes as $assignment) {
        $cid = (int)($assignment['customer_id'] ?? 0);
        if ($cid <= 0) {
            continue;
        }
        $company_stmt = $conn->prepare("SELECT company_name FROM customers WHERE id = ? LIMIT 1");
        if ($company_stmt) {
            $company_stmt->bind_param('i', $cid);
            $company_stmt->execute();
            $company_row = $company_stmt->get_result()->fetch_assoc();
            $company_stmt->close();
            $add_scope($cid, $company_row['company_name'] ?? '-', $assignment['engine_scope'] ?? '');
        }
    }
} elseif ($is_admin) {
    // Admin melihat seluruh kombinasi customer + engine_scope
    $res_all = $conn->query("SELECT c.id AS customer_id, c.company_name, cp.engine_scope
                             FROM customers c
                             LEFT JOIN customer_pics cp ON cp.customer_id = c.id
                             ORDER BY c.company_name ASC, cp.engine_scope ASC");
    if ($res_all) {
        while ($r = $res_all->fetch_assoc()) {
            $add_scope($r['customer_id'], $r['company_name'], $r['engine_scope']);
        }
    }
}

// Agregasi data tiket ke masing-masing container engine scope
$t_where = [];
$t_params = [];
$t_types = "";

if ($is_customer && !empty($user['customer_id']) && !empty($user['customer_pic_id'])) {
    $t_where[] = "t.customer_id = ?";
    $t_params[] = (int)$user['customer_id'];
    $t_types .= "i";
    $t_where[] = "t.customer_pic_id = ?";
    $t_params[] = (int)$user['customer_pic_id'];
    $t_types .= "i";
    $t_where[] = "(t.flow_stage IN ('3. Sent to Customer', '4. Customer Approved')
                  OR (t.flow_stage = '2. GMF Internal Review' AND t.customer_approval_note IS NOT NULL AND t.customer_approval_note <> ''))";
}

$sql_tickets = "SELECT t.customer_id, t.customer_pic_id, c.company_name, t.engine_scope, t.category, t.flow_stage,
                       t.additional_tat_days, t.estimated_cost
                FROM crm_tickets t
                JOIN customers c ON t.customer_id = c.id
                LEFT JOIN customer_pics cp ON t.customer_pic_id = cp.id
                WHERE t.engine_scope IS NOT NULL AND TRIM(t.engine_scope) <> ''";
if (!empty($t_where)) {
    $sql_tickets .= " AND " . implode(" AND ", $t_where);
}

$stmt_tk = $conn->prepare($sql_tickets);
if ($stmt_tk) {
    if ($t_types !== "") {
        $stmt_tk->bind_param($t_types, ...$t_params);
    }
    $stmt_tk->execute();
    $res_tk = $stmt_tk->get_result();
    while ($tk = $res_tk->fetch_assoc()) {
        if (
            $is_gmf_eo &&
            !eo_can_use_pic(
                $gmf_scopes ?? [],
                (int)$tk['customer_id'],
                (int)$tk['customer_pic_id'],
                (string)($tk['engine_scope'] ?? ''),
                (string)($tk['category'] ?? '')
            )
        ) {
            continue;
        }
        $idx = $add_scope($tk['customer_id'], $tk['company_name'], $tk['engine_scope']);
        $scopes[$idx]['total_tickets']++;
        if (($tk['flow_stage'] ?? '') !== '4. Customer Approved') {
            $scopes[$idx]['open_tickets']++;
        }
        // Additional TAT baru masuk ringkasan setelah Customer Approved.
        // Ticket yang masih diajukan/revisi tidak dihitung sebagai TAT disetujui.
        if (($tk['flow_stage'] ?? '') === '4. Customer Approved') {
            $scopes[$idx]['total_tat'] += (int)($tk['additional_tat_days'] ?? 0);
        }
        $scopes[$idx]['total_cost'] += (float)($tk['estimated_cost'] ?? 0);
        $cat = $tk['category'] ?? '';
        if (isset($scopes[$idx]['categories'][$cat])) {
            $scopes[$idx]['categories'][$cat]++;
        }
    }
    $stmt_tk->close();
}

// Ambil status Open / On Hold / Closed mesin dari engine_projects bila tersedia
if (!empty($scopes)) {
    $ep_q = $conn->query("SELECT customer_id, engine_scope, engine_status FROM engine_projects");
    if ($ep_q) {
        while ($ep = $ep_q->fetch_assoc()) {
            $key = ((int)$ep['customer_id']) . '||' . strtolower(trim((string)$ep['engine_scope']));
            if (isset($scope_map[$key])) {
                $idx = $scope_map[$key];
                $stored_status = trim((string)($ep['engine_status'] ?? 'Open'));
                // Status yang tersimpan adalah sumber kebenaran. Jangan mengubah Closed
                // menjadi Open berdasarkan jumlah tiket; reopen hanya melalui approval dua pihak.
                $scopes[$idx]['engine_status'] = in_array($stored_status, ['Open', 'On Hold', 'Closed'], true)
                    ? $stored_status
                    : 'Open';
            }
        }
    }
}

// Ringkasan progres pengerjaan per Engine Scope, bukan jumlah Ticket.
if (!empty($scopes)) {
    $gate_q = $conn->query("SELECT customer_id, engine_scope, gate_name, gate_status, plan_days, actual_days, sort_order, id
                            FROM engine_tat_items
                            ORDER BY sort_order ASC, id ASC");
    if ($gate_q) {
        while ($gate = $gate_q->fetch_assoc()) {
            $key = ((int)$gate['customer_id']) . '||' . strtolower(trim((string)$gate['engine_scope']));
            if (!isset($scope_map[$key])) continue;
            $idx = $scope_map[$key];
            $scopes[$idx]['gate_total']++;
            $scopes[$idx]['plan_tat'] += max(0, (int)($gate['plan_days'] ?? 0));
            $scopes[$idx]['actual_tat'] += max(0, (int)($gate['actual_days'] ?? 0));
            $status = (string)($gate['gate_status'] ?? 'Planned');
            if ($status === 'Closed') {
                $scopes[$idx]['gate_closed']++;
            } elseif ($status === 'Active') {
                $scopes[$idx]['gate_active']++;
                $scopes[$idx]['active_gate_name'] = (string)$gate['gate_name'];
            } else {
                $scopes[$idx]['gate_planned']++;
                if ($scopes[$idx]['next_gate_name'] === '-') {
                    $scopes[$idx]['next_gate_name'] = (string)$gate['gate_name'];
                }
            }
        }
    }
}

// Ringkasan KPI atas: status dan progres tahap pengerjaan.
$kpi_engines = count($scopes);
$kpi_open    = 0;
$kpi_hold    = 0;
$kpi_closed  = 0;
$kpi_tickets = 0;
$kpi_stages_done = 0;
$kpi_stages_active = 0;
$kpi_stages_total = 0;
foreach ($scopes as $sc) {
    if ($sc['engine_status'] === 'Closed') {
        $kpi_closed++;
    } elseif ($sc['engine_status'] === 'On Hold') {
        $kpi_hold++;
    } else {
        $kpi_open++;
    }
    $kpi_stages_done += (int)$sc['gate_closed'];
    $kpi_stages_active += (int)$sc['gate_active'];
    $kpi_stages_total += (int)$sc['gate_total'];
}
?>

<style>
    .engine-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; margin-bottom: 20px; }
    .engine-card-link { text-decoration: none; color: inherit; display: block; }
    .engine-card {
        background: #fff;
        border-radius: 10px;
        padding: 20px;
        box-shadow: 0 2px 8px rgba(0,0,0,0.07);
        border-top: 5px solid #0284c7;
        transition: transform 0.15s ease, box-shadow 0.15s ease;
        height: 100%;
        box-sizing: border-box;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
    }
    .engine-card:hover {
        transform: translateY(-3px);
        box-shadow: 0 6px 16px rgba(0,0,0,0.11);
    }
    .engine-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; margin-bottom: 10px; }
    .engine-code { margin: 0; font-size: 18px; font-weight: bold; color: #0f172a; }
    .engine-sub { font-size: 12px; color: #64748b; margin-top: 2px; }
    .status-open { background: #dcfce7; color: #166534; }
    .status-closed { background: #e2e8f0; color: #334155; }
    .status-hold { background: #fef3c7; color: #92400e; }
    .cat-mini-list { list-style: none; padding: 0; margin: 12px 0; font-size: 13px; color: #334155; }
    .cat-mini-list li { display: flex; justify-content: space-between; padding: 4px 0; border-bottom: 1px dashed #f1f5f9; }
    .engine-meta { display: flex; justify-content: space-between; font-size: 12px; color: #475569; margin-bottom: 12px; }
    .engine-footer {
        display: flex; justify-content: space-between; align-items: center;
        border-top: 1px solid #f1f5f9; padding-top: 10px; font-size: 12px; font-weight: 600; color: #0284c7;
    }
    @media (max-width: 900px) {
        .engine-grid { grid-template-columns: 1fr; }
    }
</style>

<div class="card">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
        <div>
            <h2 style="margin:0 0 4px 0;">MRO Engine Workspace — Landing Page</h2>
            <small style="color:#555;">
                Pantau progres pengerjaan setiap <strong>Engine Scope</strong>, mulai dari tahap yang sedang berjalan hingga seluruh Gate selesai.
            </small>
        </div>
        <a href="index.php" class="btn btn-primary">Lihat Semua Tiket &rarr;</a>
    </div>

    <div class="kpi-grid" style="margin-bottom:0;">
        <div class="kpi-box">
            <div class="kpi-label">Total Engine Scope</div>
            <div class="kpi-value"><?= $kpi_engines ?></div>
        </div>
        <div class="kpi-box">
            <div class="kpi-label">Engine Open (Berjalan)</div>
            <div class="kpi-value"><?= $kpi_open ?></div>
        </div>
        <div class="kpi-box">
            <div class="kpi-label">Engine On Hold (Ditangguhkan)</div>
            <div class="kpi-value"><?= $kpi_hold ?></div>
        </div>
        <div class="kpi-box">
            <div class="kpi-label">Engine Closed (Selesai)</div>
            <div class="kpi-value"><?= $kpi_closed ?></div>
        </div>
        <div class="kpi-box">
            <div class="kpi-label">Tahap Pengerjaan Selesai</div>
            <div class="kpi-value"><?= $kpi_stages_done ?> / <?= $kpi_stages_total ?></div>
        </div>
    </div>
</div>

<?php if (empty($scopes)): ?>
    <div class="card">
        <p style="margin:0; color:#475569;">Belum ada <strong>Engine Scope</strong> yang terdaftar untuk akun Anda.</p>
    </div>
<?php else: ?>
    <div class="engine-grid">
        <?php foreach ($scopes as $sc): ?>
            <?php
            $is_closed = ($sc['engine_status'] === 'Closed');
            $is_hold = ($sc['engine_status'] === 'On Hold');
            $top_color = $is_closed ? '#64748b' : ($is_hold ? '#d97706' : '#0284c7');
            $badge_cls = $is_closed ? 'status-closed' : ($is_hold ? 'status-hold' : 'status-open');
            $ws_url    = "mro_workspace.php?engine=" . urlencode($sc['engine_scope']) . "&customer_id=" . (int)$sc['customer_id'];
            ?>
            <a href="<?= htmlspecialchars($ws_url) ?>" class="engine-card-link">
                <div class="engine-card" style="border-top-color: <?= $top_color ?>;">
                    <div>
                        <div class="engine-top">
                            <div>
                                <h3 class="engine-code"><?= htmlspecialchars($sc['engine_scope']) ?></h3>
                                <div class="engine-sub"><?= htmlspecialchars($sc['company_name']) ?></div>
                            </div>
                            <span class="badge <?= $badge_cls ?>"><?= htmlspecialchars($sc['engine_status']) ?></span>
                        </div>

                        <?php $scope_progress = (int)$sc['gate_total'] > 0 ? (int)round(((int)$sc['gate_closed'] / (int)$sc['gate_total']) * 100) : 0; ?>
                        <div style="margin:14px 0 12px;">
                            <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;color:#475569;margin-bottom:6px;">
                                <span>Progres tahapan pengerjaan</span><strong><?= $scope_progress ?>%</strong>
                            </div>
                            <div style="height:9px;background:#e2e8f0;border-radius:99px;overflow:hidden;">
                                <div style="height:100%;width:<?= $scope_progress ?>%;background:#0284c7;border-radius:99px;"></div>
                            </div>
                        </div>
                        <ul class="cat-mini-list">
                            <li><span>Tahap selesai</span><strong><?= (int)$sc['gate_closed'] ?> / <?= (int)$sc['gate_total'] ?></strong></li>
                            <li><span>Tahap sedang berjalan</span><strong><?= htmlspecialchars($sc['active_gate_name']) ?></strong></li>
                            <li><span>Tahap berikutnya</span><strong><?= htmlspecialchars($sc['next_gate_name']) ?></strong></li>
                        </ul>
                    </div>

                    <div>
                        <div class="engine-meta">
                            <span>Additional TAT disetujui: <strong>+<?= (int)$sc['total_tat'] ?> hari</strong></span>
                            <span>Tiket: <strong><?= (int)$sc['total_tickets'] ?></strong></span>
                        </div>
                        <div class="engine-footer">
                            <span>Buka Engine Overview</span>
                            <span>&rarr;</span>
                        </div>
                    </div>
                </div>
            </a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php require_once "Partials/footer.php"; ?>
