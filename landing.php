<?php
require_once "Config/db.php";
require_once "Config/auth.php";
require_once "Config/eo_scope.php";
require_once "Config/security.php";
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

// Container engine = customer + PIC + engine scope. Dua PIC dari customer yang sama dengan nama engine
// yang sama tetap menjadi dua container terpisah (gate, TAT, status, diary, ticket tidak bercampur).
$add_scope = function ($cid, $pic_id, $company_name, $engine_scope, $pic_name = '') use (&$scopes, &$scope_map) {
    $cid = (int)$cid;
    $pic_id = (int)$pic_id;
    $raw = trim((string)$engine_scope);
    $engines = $raw === '' ? ['General / Unassigned Engine'] : eo_parse_engines($raw);
    if (empty($engines)) $engines = ['General / Unassigned Engine'];
    $first_idx = null;
    foreach ($engines as $eng) {
        $display_eng = $eng === 'general / unassigned engine' ? 'General / Unassigned Engine' : $eng;
        $key = $cid . '||' . $pic_id . '||' . strtolower($display_eng);
        if (!isset($scope_map[$key])) {
            $idx = count($scopes);
            $scope_map[$key] = $idx;
            $scopes[$idx] = [
                'customer_id' => $cid,
                'customer_pic_id' => $pic_id,
                'pic_name' => (string)$pic_name,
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
    $stmt = $conn->prepare("SELECT c.id AS customer_id, c.company_name, cp.id AS pic_id, cp.pic_name, cp.engine_scope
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
            $add_scope($r['customer_id'], $r['pic_id'], $r['company_name'], $r['engine_scope'], $r['pic_name']);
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
            foreach (eo_expand_assignment_pics($conn, $assignment) as $pc) {
                $add_scope($cid, $pc['customer_pic_id'], $company_row['company_name'] ?? '-', implode(', ', $pc['engines']), $pc['pic_name']);
            }
        }
    }
} elseif ($is_admin) {
    // Admin melihat seluruh kombinasi customer + engine_scope
    $res_all = $conn->query("SELECT c.id AS customer_id, c.company_name, cp.id AS pic_id, cp.pic_name, cp.engine_scope
                             FROM customers c
                             LEFT JOIN customer_pics cp ON cp.customer_id = c.id AND cp.is_active = 1
                             ORDER BY c.company_name ASC, cp.pic_name ASC, cp.engine_scope ASC");
    if ($res_all) {
        while ($r = $res_all->fetch_assoc()) {
            $add_scope($r['customer_id'], (int)($r['pic_id'] ?? 0), $r['company_name'], $r['engine_scope'], (string)($r['pic_name'] ?? ''));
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

$sql_tickets = "SELECT t.customer_id, t.customer_pic_id, c.company_name, cp.pic_name, t.engine_scope, t.category, t.flow_stage,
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
        $idx = $add_scope($tk['customer_id'], $tk['customer_pic_id'], $tk['company_name'], $tk['engine_scope'], (string)($tk['pic_name'] ?? ''));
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
    $ep_q = $conn->query("SELECT customer_id, customer_pic_id, engine_scope, engine_status FROM engine_projects");
    if ($ep_q) {
        while ($ep = $ep_q->fetch_assoc()) {
            $key = ((int)$ep['customer_id']) . '||' . ((int)$ep['customer_pic_id']) . '||' . strtolower(trim((string)$ep['engine_scope']));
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

// Engine info (ESN, Engine Type, tanggal, tier). Kolom ini opsional: bila belum ada di database, dilewati.
$can_edit_info = ($is_admin || $is_gmf_eo);
if (!empty($scopes)) {
    try {
        $ei_q = $conn->query("SELECT customer_id, customer_pic_id, engine_scope, esn, engine_type, induction_date, plan_serviceable_date, priority_tier FROM engine_projects");
        if ($ei_q) {
            while ($ei = $ei_q->fetch_assoc()) {
                $key = ((int)$ei['customer_id']) . '||' . ((int)$ei['customer_pic_id']) . '||' . strtolower(trim((string)$ei['engine_scope']));
                if (isset($scope_map[$key])) {
                    $idx = $scope_map[$key];
                    $scopes[$idx]['esn'] = (string)($ei['esn'] ?? '');
                    $scopes[$idx]['engine_type'] = (string)($ei['engine_type'] ?? '');
                    $scopes[$idx]['induction_date'] = (string)($ei['induction_date'] ?? '');
                    $scopes[$idx]['plan_serviceable_date'] = (string)($ei['plan_serviceable_date'] ?? '');
                    $scopes[$idx]['priority_tier'] = (string)($ei['priority_tier'] ?? '');
                }
            }
        }
    } catch (Throwable $e) {
        error_log('landing engine info load failed: ' . $e->getMessage());
    }

    // Workload (Project / Non-Project): kolom opsional, dilewati bila belum ada di database.
    try {
        $wl_q = $conn->query("SELECT customer_id, customer_pic_id, engine_scope, is_non_project, non_project_note FROM engine_projects");
        if ($wl_q) {
            while ($wl = $wl_q->fetch_assoc()) {
                $key = ((int)$wl['customer_id']) . '||' . ((int)$wl['customer_pic_id']) . '||' . strtolower(trim((string)$wl['engine_scope']));
                if (isset($scope_map[$key])) {
                    $idx = $scope_map[$key];
                    $scopes[$idx]['is_non_project'] = (int)($wl['is_non_project'] ?? 0);
                    $scopes[$idx]['non_project_note'] = (string)($wl['non_project_note'] ?? '');
                }
            }
        }
    } catch (Throwable $e) {
        error_log('landing workload load failed: ' . $e->getMessage());
    }
}

// Ringkasan progres pengerjaan per Engine Scope, bukan jumlah Ticket.
if (!empty($scopes)) {
    $gate_q = $conn->query("SELECT customer_id, customer_pic_id, engine_scope, gate_name, gate_status, plan_days, actual_days, sort_order, id
                            FROM engine_tat_items
                            ORDER BY sort_order ASC, id ASC");
    if ($gate_q) {
        while ($gate = $gate_q->fetch_assoc()) {
            $key = ((int)$gate['customer_id']) . '||' . ((int)$gate['customer_pic_id']) . '||' . strtolower(trim((string)$gate['engine_scope']));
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
    .engine-wrap { display: flex; flex-direction: column; gap: 8px; }
    .engine-wrap .engine-card-link { flex: 1; }
    .engine-info-list { list-style: none; margin: 10px 0 0 0; padding: 10px 0 0 0; border-top: 1px dashed #cbd5e1; font-size: 12px; }
    .engine-info-list li { display: flex; justify-content: space-between; gap: 8px; padding: 2px 0; color: #475569; }
    .engine-edit { background: #fff; border-radius: 8px; box-shadow: 0 1px 4px rgba(0,0,0,0.08); padding: 8px 12px; font-size: 13px; }
    .engine-edit summary { cursor: pointer; color: #0369a1; font-weight: 600; }
    .ei-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 10px; margin: 10px 0; }
    .ei-grid label { display: flex; flex-direction: column; gap: 3px; font-size: 12px; color: #475569; }
    .ei-grid input, .ei-grid select { padding: 6px 8px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px; }
</style>

<?php
$ei_msgs = [
    'saved'     => ['#dcfce7', '#166534', 'Engine info saved.'],
    'invalid'   => ['#fef2f2', '#991b1b', 'Invalid engine info. Please check the values and try again.'],
    'dates'     => ['#fef2f2', '#991b1b', 'Plan Serviceable Date cannot be earlier than the Induction Date.'],
    'denied'    => ['#fef2f2', '#991b1b', 'You are not assigned to that engine.'],
    'nocolumns' => ['#fef2f2', '#991b1b', 'Engine info columns are not available in the database yet. Run the engine info SQL first.'],
    'error'     => ['#fef2f2', '#991b1b', 'Failed to save the engine info.'],
];
$ei_flash = $_GET['engine_info'] ?? '';
if (isset($ei_msgs[$ei_flash])):
?>
    <div style="margin-bottom:14px;padding:10px 14px;border-radius:8px;background:<?= $ei_msgs[$ei_flash][0] ?>;color:<?= $ei_msgs[$ei_flash][1] ?>;"><?= htmlspecialchars($ei_msgs[$ei_flash][2]) ?></div>
<?php endif; ?>

<div class="card">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
        <div>
            <h2 style="margin:0 0 4px 0;">MRO Engine Workspace — Landing Page</h2>
            <small style="color:#555;">
                Track the work progress of each <strong>Engine Scope</strong>, from the gate currently in progress until all Gates are completed.
            </small>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <?php if ($can_edit_info): ?>
                <a href="engine_wip.php" class="btn btn-send">Engine WIP Priority Mapping &rarr;</a>
            <?php endif; ?>
            <a href="index.php" class="btn btn-primary">View All Tickets &rarr;</a>
        </div>
    </div>

    <div class="kpi-grid" style="margin-bottom:0;">
        <div class="kpi-box">
            <div class="kpi-label">Total Engine Scope</div>
            <div class="kpi-value"><?= $kpi_engines ?></div>
        </div>
        <div class="kpi-box">
            <div class="kpi-label">Engine Open (In Progress)</div>
            <div class="kpi-value"><?= $kpi_open ?></div>
        </div>
        <div class="kpi-box">
            <div class="kpi-label">Engine On Hold</div>
            <div class="kpi-value"><?= $kpi_hold ?></div>
        </div>
        <div class="kpi-box">
            <div class="kpi-label">Engine Closed (Completed)</div>
            <div class="kpi-value"><?= $kpi_closed ?></div>
        </div>
        <div class="kpi-box">
            <div class="kpi-label">Gates Completed</div>
            <div class="kpi-value"><?= $kpi_stages_done ?> / <?= $kpi_stages_total ?></div>
        </div>
    </div>
</div>

<?php if (empty($scopes)): ?>
    <div class="card">
        <p style="margin:0; color:#475569;">No <strong>Engine Scope</strong> is registered for your account yet.</p>
    </div>
<?php else: ?>
    <div class="engine-grid">
        <?php foreach ($scopes as $sc): ?>
            <?php
            $is_closed = ($sc['engine_status'] === 'Closed');
            $is_hold = ($sc['engine_status'] === 'On Hold');
            $top_color = $is_closed ? '#64748b' : ($is_hold ? '#d97706' : '#0284c7');
            $badge_cls = $is_closed ? 'status-closed' : ($is_hold ? 'status-hold' : 'status-open');
            $ws_url    = "mro_workspace.php?engine=" . urlencode($sc['engine_scope']) . "&customer_id=" . (int)$sc['customer_id'] . "&pic_id=" . (int)$sc['customer_pic_id'];
            ?>
            <div class="engine-wrap">
            <a href="<?= htmlspecialchars($ws_url) ?>" class="engine-card-link">
                <div class="engine-card" style="border-top-color: <?= $top_color ?>;">
                    <div>
                        <div class="engine-top">
                            <div>
                                <h3 class="engine-code"><?= htmlspecialchars($sc['engine_scope']) ?></h3>
                                <div class="engine-sub"><?= htmlspecialchars($sc['company_name']) ?><?= $sc['pic_name'] !== '' ? ' · PIC: ' . htmlspecialchars($sc['pic_name']) : '' ?></div>
                            </div>
                            <span class="badge <?= $badge_cls ?>"><?= htmlspecialchars($sc['engine_status']) ?></span>
                        </div>

                        <?php $scope_progress = (int)$sc['gate_total'] > 0 ? (int)round(((int)$sc['gate_closed'] / (int)$sc['gate_total']) * 100) : 0; ?>
                        <div style="margin:14px 0 12px;">
                            <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;color:#475569;margin-bottom:6px;">
                                <span>Work progress</span><strong><?= $scope_progress ?>%</strong>
                            </div>
                            <div style="height:9px;background:#e2e8f0;border-radius:99px;overflow:hidden;">
                                <div style="height:100%;width:<?= $scope_progress ?>%;background:#0284c7;border-radius:99px;"></div>
                            </div>
                        </div>
                        <ul class="cat-mini-list">
                            <li><span>Gates completed</span><strong><?= (int)$sc['gate_closed'] ?> / <?= (int)$sc['gate_total'] ?></strong></li>
                            <li><span>Gate in progress</span><strong><?= htmlspecialchars($sc['active_gate_name']) ?></strong></li>
                            <li><span>Next gate</span><strong><?= htmlspecialchars($sc['next_gate_name']) ?></strong></li>
                        </ul>
                        <?php
                        $fmt_d = function ($d) { return $d !== '' && $d !== null ? date('d M Y', strtotime($d)) : '-'; };
                        $tier_lbl = ['1' => '1st', '2' => '2nd', '3' => '3rd'];
                        $et_stored = (string)($sc['engine_type'] ?? '');
                        $et_val = $et_stored !== '' ? $et_stored : eo_engine_type_from_scope((string)$sc['engine_scope']);
                        ?>
                        <ul class="engine-info-list">
                            <li><span>ESN</span><strong><?= htmlspecialchars(($sc['esn'] ?? '') !== '' ? $sc['esn'] : '-') ?></strong></li>
                            <li><span>Engine Type</span><strong><?= htmlspecialchars($et_val !== '' ? $et_val : '-') ?></strong></li>
                            <li><span>Induction Date</span><strong><?= htmlspecialchars($fmt_d($sc['induction_date'] ?? '')) ?></strong></li>
                            <li><span>Plan Serviceable Date</span><strong><?= htmlspecialchars($fmt_d($sc['plan_serviceable_date'] ?? '')) ?></strong></li>
                            <?php if ($can_edit_info): ?>
                                <li><span>Priority Tier</span><strong><?= htmlspecialchars($tier_lbl[$sc['priority_tier'] ?? ''] ?? '-') ?></strong></li>
                                <li><span>Workload</span><strong><?= !empty($sc['is_non_project']) ? 'Non-Project' . (($sc['non_project_note'] ?? '') !== '' ? ' (' . htmlspecialchars($sc['non_project_note']) . ')' : '') : 'Project' ?></strong></li>
                            <?php endif; ?>
                        </ul>
                    </div>

                    <div>
                        <div class="engine-meta">
                            <span>Approved Additional TAT: <strong>+<?= (int)$sc['total_tat'] ?> days</strong></span>
                            <span>Tickets: <strong><?= (int)$sc['total_tickets'] ?></strong></span>
                        </div>
                        <div class="engine-footer">
                            <span>Open Engine Overview</span>
                            <span>&rarr;</span>
                        </div>
                    </div>
                </div>
            </a>
            <?php if ($can_edit_info): ?>
                <details class="engine-edit">
                    <summary>Edit Engine Info</summary>
                    <form method="POST" action="Actions/save_engine_info.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="customer_id" value="<?= (int)$sc['customer_id'] ?>">
                        <input type="hidden" name="customer_pic_id" value="<?= (int)$sc['customer_pic_id'] ?>">
                        <input type="hidden" name="engine_scope" value="<?= htmlspecialchars($sc['engine_scope']) ?>">
                        <div class="ei-grid">
                            <label>Customer
                                <input type="text" value="<?= htmlspecialchars($sc['company_name']) ?>" readonly>
                            </label>
                            <label>ESN
                                <input type="text" name="esn" maxlength="50" value="<?= htmlspecialchars($sc['esn'] ?? '') ?>" placeholder="e.g. 01234">
                            </label>
                            <label>Engine Type
                                <?php if ($et_stored === '' && $et_val !== ''): ?>
                                    <small style="color:#0369a1;">Auto-filled from Engine Scope</small>
                                <?php endif; ?>
                                <input type="text" name="engine_type" value="<?= htmlspecialchars($et_val) ?>" placeholder="Follows the Engine Scope">
                            </label>
                            <label>Priority Tier
                                <select name="priority_tier">
                                    <option value="">Not set</option>
                                    <?php foreach (['1' => '1st Tier', '2' => '2nd Tier', '3' => '3rd Tier'] as $tv => $tl): ?>
                                        <option value="<?= $tv ?>" <?= ($sc['priority_tier'] ?? '') === (string)$tv ? 'selected' : '' ?>><?= $tl ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>Workload Type
                                <select name="workload_type">
                                    <option value="Project" <?= empty($sc['is_non_project']) ? 'selected' : '' ?>>Project</option>
                                    <option value="Non-Project" <?= !empty($sc['is_non_project']) ? 'selected' : '' ?>>Non-Project</option>
                                </select>
                            </label>
                            <label>Non-Project Note
                                <input type="text" name="non_project_note" maxlength="100" value="<?= htmlspecialchars($sc['non_project_note'] ?? '') ?>" placeholder="e.g. Redel">
                            </label>
                            <label>Induction Date
                                <input type="date" name="induction_date" value="<?= htmlspecialchars($sc['induction_date'] ?? '') ?>">
                            </label>
                            <label>Plan Serviceable Date
                                <input type="date" name="plan_serviceable_date" value="<?= htmlspecialchars($sc['plan_serviceable_date'] ?? '') ?>">
                            </label>
                        </div>
                        <button type="submit" class="btn btn-primary">Save Engine Info</button>
                    </form>
                </details>
            <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php require_once "Partials/footer.php"; ?>
