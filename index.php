<?php
require_once "Config/db.php";
require_once "Config/auth.php";
require_login();
require_once "Partials/header.php";

$user        = current_user();
$role        = $user['role'] ?? '';
$is_admin    = ($role === 'admin');
$is_gmf_eo   = ($role === 'gmf_staff');
$is_customer = ($role === 'customer');

$filter_category = trim($_GET['category'] ?? '');
$filter_stage    = trim($_GET['stage'] ?? '');
$filter_search   = trim($_GET['q'] ?? '');
$filter_cust_id  = isset($_GET['customer_id']) && is_numeric($_GET['customer_id']) ? (int)$_GET['customer_id'] : 0;

if ($is_customer && !empty($user['customer_id'])) {
    $filter_cust_id = (int)$user['customer_id'];
}

$sql = "SELECT t.*, c.company_name, cp.pic_name, COALESCE(NULLIF(t.engine_scope, ''), cp.engine_scope) AS engine_scope, u.name AS eo_name
        FROM crm_tickets t
        JOIN customers c ON t.customer_id = c.id
        LEFT JOIN customer_pics cp ON t.customer_pic_id = cp.id
        LEFT JOIN users u ON t.created_by_user_id = u.id";

$where  = [];
$params = [];
$types  = "";

if ($is_gmf_eo) {
    $where[]  = "t.created_by_user_id = ?";
    $params[] = (int)$user['id'];
    $types   .= "i";
} elseif ($is_customer && !empty($user['customer_id'])) {
    $where[]  = "t.customer_id = ?";
    $params[] = (int)$user['customer_id'];
    $types   .= "i";
    // Draft / Internal Review murni (belum dikirim ke customer) tidak boleh terlihat oleh customer.
    $where[]  = "(t.flow_stage IN ('3. Sent to Customer', '4. Customer Approved')
                  OR (t.flow_stage = '2. GMF Internal Review' AND t.customer_approval_note IS NOT NULL AND t.customer_approval_note <> ''))";
} elseif ($filter_cust_id > 0) {
    $where[]  = "t.customer_id = ?";
    $params[] = $filter_cust_id;
    $types   .= "i";
}

if ($filter_category !== '') {
    $where[]  = "t.category = ?";
    $params[] = $filter_category;
    $types   .= "s";
}

if ($filter_stage !== '') {
    $where[]  = "t.flow_stage = ?";
    $params[] = $filter_stage;
    $types   .= "s";
}

if ($filter_search !== '') {
    $where[]  = "(t.ticket_number LIKE ? OR t.subject LIKE ? OR t.part_number LIKE ? OR c.company_name LIKE ? OR cp.engine_scope LIKE ?)";
    $like     = "%" . $filter_search . "%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types   .= "sssss";
}

if (!empty($where)) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY t.id DESC";

$tickets = [];
$stmt = $conn->prepare($sql);
if ($stmt) {
    if ($types !== "") {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $tickets[] = $row;
    }
    $stmt->close();
}

$total_cost = 0.0;
$total_tat  = 0;
foreach ($tickets as $tk) {
    $total_cost += (float)($tk['estimated_cost'] ?? 0);

    // Additional TAT hanya dihitung setelah Ticket mencapai tahap
    // Customer Approved. Ticket Draft, Internal Review, dan Sent to
    // Customer tetap menampilkan nilai pengajuan, tetapi belum masuk KPI.
    if (($tk['flow_stage'] ?? '') === '4. Customer Approved') {
        $total_tat += (int)($tk['additional_tat_days'] ?? 0);
    }
}

$export_query = http_build_query(array_filter([
    'q'           => $filter_search,
    'category'    => $filter_category,
    'stage'       => $filter_stage,
    'customer_id' => (!$is_customer && $filter_cust_id > 0) ? $filter_cust_id : '',
], fn($v) => $v !== ''));
$export_url = "export_tickets.php" . ($export_query !== '' ? "?" . $export_query : "");
?>

<div class="card">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
        <div>
            <h2 style="margin:0 0 4px 0;">Rekap Daftar Tiket MRO</h2>
            <small style="color:#64748b;">
                Diskusi, revisi/balasan PIC, dan log aktivitas dikelola di menu <strong>ACTIONS &rarr; Customer</strong> pada Workspace.
            </small>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <a href="landing.php" class="btn" style="background:#e2e8f0; color:#0f172a;">Landing Engine Scope</a>
            <a href="<?= htmlspecialchars($export_url) ?>" class="btn" style="background:#16a34a; color:#ffffff;">Export CSV</a>
            <?php if ($is_gmf_eo || $is_admin): ?>
                <a href="ticket_form.php" class="btn btn-primary">+ Ajukan Tiket Baru</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($_GET['created'])): ?>
        <div style="background:#dcfce7; color:#166534; padding:10px 12px; border-radius:8px; margin-bottom:14px; font-size:13px;">
            Tiket baru berhasil disimpan dan masuk ke daftar rekap.
        </div>
    <?php endif; ?>

    <?php if (!empty($_GET['engine_on_hold'])): ?>
        <div style="background:#fef3c7; color:#92400e; padding:10px 12px; border-radius:8px; margin-bottom:14px; font-size:13px;">
            Perhatian: tiket dibuat pada engine berstatus <strong>On Hold</strong>. Penambahan dan pemulaan gate baru tetap ditangguhkan sampai status mesin dikembalikan ke Open.
        </div>
    <?php endif; ?>

    <div class="kpi-grid" style="margin-bottom:14px;">
        <div class="kpi-box">
            <div class="kpi-label">Total Tiket</div>
            <div class="kpi-value"><?= count($tickets) ?></div>
        </div>
        <div class="kpi-box">
            <div class="kpi-label">Akumulasi Estimasi Biaya</div>
            <div class="kpi-value">$<?= number_format($total_cost, 2) ?></div>
        </div>
        <div class="kpi-box">
            <div class="kpi-label">Akumulasi Tambahan TAT Disetujui</div>
            <div class="kpi-value">+<?= $total_tat ?> hari</div>
        </div>
    </div>

    <form method="GET" style="display:grid; grid-template-columns: repeat(4, 1fr); gap:10px; margin-bottom:14px;">
        <?php if ($filter_cust_id > 0 && !$is_customer): ?>
            <input type="hidden" name="customer_id" value="<?= $filter_cust_id ?>">
        <?php endif; ?>
        <div>
            <input type="text" name="q" value="<?= htmlspecialchars($filter_search) ?>" placeholder="Cari No. Tiket / Subject / PN / Engine...">
        </div>
        <div>
            <select name="category">
                <option value="">Semua Kategori</option>
                <option value="PO Procurement" <?= $filter_category === 'PO Procurement' ? 'selected' : '' ?>>PO Procurement</option>
                <option value="SubCon" <?= $filter_category === 'SubCon' ? 'selected' : '' ?>>SubCon</option>
                <option value="Execution & Finding" <?= $filter_category === 'Execution & Finding' ? 'selected' : '' ?>>Execution &amp; Finding</option>
            </select>
        </div>
        <div>
            <select name="stage">
                <option value="">Semua Tahapan</option>
                <option value="1. Ticketing (Draft/Open)" <?= $filter_stage === '1. Ticketing (Draft/Open)' ? 'selected' : '' ?>>1. Ticketing (Draft/Open)</option>
                <option value="2. GMF Internal Review" <?= $filter_stage === '2. GMF Internal Review' ? 'selected' : '' ?>>2. GMF Internal Review</option>
                <option value="3. Sent to Customer" <?= $filter_stage === '3. Sent to Customer' ? 'selected' : '' ?>>3. Sent to Customer</option>
                <option value="4. Customer Approved" <?= $filter_stage === '4. Customer Approved' ? 'selected' : '' ?>>4. Customer Approved</option>
            </select>
        </div>
        <div style="display:flex; gap:6px;">
            <button type="submit" class="btn btn-primary" style="flex:1;">Filter</button>
            <a href="index.php" class="btn" style="background:#e2e8f0; color:#0f172a;">Reset</a>
        </div>
    </form>

    <table>
        <thead>
            <tr>
                <th>No. Tiket</th>
                <th>Engine Scope</th>
                <th>Customer</th>
                <th>Kategori</th>
                <th>Subject</th>
                <th>Biaya &amp; TAT</th>
                <th>Status</th>
                <th>Workspace</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($tickets)): ?>
                <tr><td colspan="8">Belum ada data tiket yang sesuai filter.</td></tr>
            <?php else: ?>
                <?php foreach ($tickets as $tk): ?>
                    <?php
                    $eng_label = trim((string)($tk['engine_scope'] ?? '')) ?: 'General / Unassigned Engine';
                    $cid_tk    = (int)$tk['customer_id'];
                    $ws_link   = "mro_workspace.php?engine=" . urlencode($eng_label) . "&customer_id=" . $cid_tk . "&tab=action_customer";
                    ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($tk['ticket_number']) ?></strong></td>
                        <td><?= htmlspecialchars($eng_label) ?></td>
                        <td><?= htmlspecialchars($tk['company_name']) ?></td>
                        <td><span class="badge"><?= htmlspecialchars($tk['category']) ?></span></td>
                        <td><?= htmlspecialchars($tk['subject']) ?></td>
                        <td>$<?= number_format((float)$tk['estimated_cost'], 2) ?> <br><small>+<?= (int)$tk['additional_tat_days'] ?> hr</small></td>
                        <td><span class="badge"><?= htmlspecialchars($tk['flow_stage']) ?></span></td>
                        <td>
                            <a href="<?= htmlspecialchars($ws_link) ?>" class="btn btn-primary" style="font-size:11px; padding:5px 8px;">
                                Buka Action Customer &rarr;
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php require_once "Partials/footer.php"; ?>