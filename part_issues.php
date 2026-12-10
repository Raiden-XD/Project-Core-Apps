<?php
require_once __DIR__ . '/Config/db.php';
require_once __DIR__ . '/Config/auth.php';
require_once __DIR__ . '/Config/security.php';
require_once __DIR__ . '/Config/eo_scope.php';
require_login();

$user = current_user();
$role = (string)($user['role'] ?? '');
$is_admin = $role === 'admin';
$is_gmf = $role === 'gmf_staff';
$is_customer = $role === 'customer';
$can_create = $is_admin || $is_gmf;
$actor = trim((string)($user['name'] ?? 'User'));
$requested_customer = (int)($_GET['customer_id'] ?? $_POST['customer_id'] ?? 0);
$requested_pic = (int)($_GET['pic_id'] ?? $_POST['customer_pic_id'] ?? 0);
$requested_engine = trim((string)($_GET['engine'] ?? $_POST['engine_scope'] ?? ''));
$requested_gate = (int)($_GET['gate_id'] ?? $_POST['gate_id'] ?? 0);
$flash = '';
$error = '';

$gmf_scopes = $is_gmf ? get_eo_scopes($conn, (int)$user['id']) : [];

function part_issue_scope_allowed(mysqli $conn, array $user, string $role, array $gmf_scopes, int $customer_id, string $engine_scope, int $req_pic_id = 0): bool {
    if ($customer_id <= 0 || trim($engine_scope) === '') return false;
    if ($role === 'admin') return true;
    if ($role === 'gmf_staff') return eo_can_use_customer_and_engine($gmf_scopes, $customer_id, $engine_scope, $req_pic_id);
    if ($role !== 'customer' || (int)($user['customer_id'] ?? 0) !== $customer_id || empty($user['customer_pic_id'])) return false;

    $pic_id = (int)$user['customer_pic_id'];
    // Container dipisah per PIC: PIC hanya boleh mengakses part issue miliknya sendiri.
    if ($req_pic_id !== $pic_id) return false;
    $q = $conn->prepare('SELECT engine_scope, engine_or_scope FROM customer_pics WHERE id = ? AND customer_id = ? AND is_active = 1 LIMIT 1');
    if (!$q) return false;
    $q->bind_param('ii', $pic_id, $customer_id);
    $q->execute();
    $pic = $q->get_result()->fetch_assoc();
    $q->close();
    if (!$pic) return false;
    $raw = trim((string)($pic['engine_scope'] ?? ''));
    if ($raw === '') $raw = trim((string)($pic['engine_or_scope'] ?? ''));
    if ($raw === '') $raw = trim((string)($user['engine_scope'] ?? ''));
    if ($raw === '') return false;
    return eo_engine_matches($raw, $engine_scope);
}

$has_table = false;
$check = $conn->query("SHOW TABLES LIKE 'part_issues'");
$has_table = $check && $check->num_rows > 0;
if (!$has_table) {
    http_response_code(500);
    exit('The part_issues table is not available yet. Run migration_part_management.sql first.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = 'Invalid form session. Reload the page and try again.';
    } elseif (!$can_create) {
        http_response_code(403);
        exit('Customer PIC accounts can only view the part findings history.');
    } else {
        $customer_id = (int)($_POST['customer_id'] ?? 0);
        $post_pic_id = (int)($_POST['customer_pic_id'] ?? 0);
        $engine_scope = trim((string)($_POST['engine_scope'] ?? ''));
        $gate_id = (int)($_POST['gate_id'] ?? 0);
        $part_number = strtoupper(trim((string)($_POST['part_number'] ?? '')));
        $serial_number = strtoupper(trim((string)($_POST['serial_number'] ?? '')));
        $part_name = trim((string)($_POST['part_name'] ?? ''));
        $defect_category = trim((string)($_POST['defect_category'] ?? ''));
        $part_condition = trim((string)($_POST['part_condition'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));

        if (!part_issue_scope_allowed($conn, $user, $role, $gmf_scopes, $customer_id, $engine_scope, $post_pic_id)) {
            $error = 'You do not have access to that Engine Scope.';
        } elseif ($gate_id <= 0 || $part_number === '' || $part_name === '' || $defect_category === '' || $part_condition === '' || $description === '') {
            $error = 'Complete the active Gate, Part Number, part name, finding category, condition, and problem description.';
        } else {
            $gate_q = $conn->prepare("SELECT id FROM engine_tat_items WHERE id = ? AND customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) AND gate_status = 'Active' LIMIT 1");
            $gate_q->bind_param('iiis', $gate_id, $customer_id, $post_pic_id, $engine_scope);
            $gate_q->execute();
            $gate_ok = (bool)$gate_q->get_result()->fetch_assoc();
            $gate_q->close();
            if (!$gate_ok) {
                $error = 'Findings can only be recorded on a Gate that is Active and matches the Engine Scope.';
            } else {
                $ins = $conn->prepare("INSERT INTO part_issues (customer_id, customer_pic_id, engine_scope, gate_id, part_number, serial_number, part_name, defect_category, part_condition, description, status, reported_by_user_id, reported_by_name) VALUES (?, ?, ?, ?, ?, NULLIF(?, ''), ?, ?, ?, ?, 'Open', ?, ?)");
                if (!$ins) {
                    $error = 'Failed to prepare saving the finding: ' . htmlspecialchars($conn->error);
                } else {
                    $uid = (int)$user['id'];
                    $ins->bind_param('iisissssssis', $customer_id, $post_pic_id, $engine_scope, $gate_id, $part_number, $serial_number, $part_name, $defect_category, $part_condition, $description, $uid, $actor);
                    if ($ins->execute()) {
                        $new_id = (int)$ins->insert_id;
                        $flash = 'Part finding #' . $new_id . ' recorded successfully.';
                        $requested_customer = $customer_id;
                        $requested_pic = $post_pic_id;
                        $requested_engine = $engine_scope;
                        $requested_gate = $gate_id;
                    } else {
                        $error = 'Failed to save the part finding: ' . htmlspecialchars($ins->error);
                    }
                    $ins->close();
                }
            }
        }
    }
}

$issues = [];
$res = $conn->query('SELECT p.*, c.company_name, g.gate_name FROM part_issues p LEFT JOIN customers c ON c.id = p.customer_id LEFT JOIN engine_tat_items g ON g.id = p.gate_id ORDER BY p.created_at DESC, p.id DESC LIMIT 1000');
if ($res) {
    while ($row = $res->fetch_assoc()) {
        if (part_issue_scope_allowed($conn, $user, $role, $gmf_scopes, (int)$row['customer_id'], (string)$row['engine_scope'], (int)$row['customer_pic_id'])) {
            $issues[] = $row;
        }
    }
}

$active_gates = [];
if ($requested_customer > 0 && $requested_engine !== '' && $can_create && part_issue_scope_allowed($conn, $user, $role, $gmf_scopes, $requested_customer, $requested_engine, $requested_pic)) {
    $qg = $conn->prepare("SELECT id, gate_name FROM engine_tat_items WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) AND gate_status = 'Active' ORDER BY sort_order, id");
    $qg->bind_param('iis', $requested_customer, $requested_pic, $requested_engine);
    $qg->execute();
    $rg = $qg->get_result();
    while ($g = $rg->fetch_assoc()) $active_gates[] = $g;
    $qg->close();
}

$page_title = 'Part Issue Tracking';
include __DIR__ . '/Partials/header.php';
?>
<style>
.part-wrap{max-width:1200px;margin:24px auto;padding:0 18px}.part-card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;margin-bottom:16px;box-shadow:0 2px 8px rgba(15,23,42,.04)}.part-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.part-grid label{display:block;font-size:12px;font-weight:700;color:#475569;margin-bottom:5px}.part-grid input,.part-grid select,.part-grid textarea{width:100%;box-sizing:border-box;padding:9px;border:1px solid #cbd5e1;border-radius:7px}.part-grid .full{grid-column:1/-1}.part-table{width:100%;border-collapse:collapse;font-size:13px}.part-table th,.part-table td{padding:10px;border-bottom:1px solid #e2e8f0;text-align:left;vertical-align:top}.part-table th{background:#f8fafc;color:#475569}.part-alert{padding:11px 13px;border-radius:8px;margin-bottom:12px;background:#ecfdf5;color:#166534}.part-error{background:#fef2f2;color:#991b1b}.part-muted{font-size:12px;color:#64748b}@media(max-width:700px){.part-grid{grid-template-columns:1fr}.part-table{display:block;overflow-x:auto}}
</style>
<div class="part-wrap">
    <div style="display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:14px">
        <div><h2 style="margin:0">PART ISSUE TRACKING</h2><div class="part-muted">Recording of part findings during the Engine MRO process and tracing of history across Engines.</div></div>
        <a href="<?= htmlspecialchars('mro_workspace.php?engine=' . urlencode($requested_engine) . '&customer_id=' . $requested_customer . '&pic_id=' . $requested_pic . '&tab=work_center_diary&gate_id=' . $requested_gate) ?>" style="text-decoration:none">← Kembali ke Work Daily</a>
    </div>
    <?php if ($flash): ?><div class="part-alert"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="part-alert part-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <?php if ($can_create): ?>
    <section class="part-card">
        <h3 style="margin:0 0 5px">Record Part Findings</h3>
        <p class="part-muted">Engine and Gate follow the Work Daily context that was opened. This finding stands alone and does not automatically create a Ticket.</p>
        <?php if (!$active_gates): ?>
            <p class="part-muted">There is no Active Gate in this Engine context, or no Engine context has been selected. Open Part Issue Tracking from Work Daily on a Gate that is Active.</p>
        <?php else: ?>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="customer_id" value="<?= (int)$requested_customer ?>">
            <input type="hidden" name="customer_pic_id" value="<?= (int)$requested_pic ?>">
            <input type="hidden" name="engine_scope" value="<?= htmlspecialchars($requested_engine) ?>">
            <div class="part-grid">
                <div><label>Active Gate</label><select name="gate_id" required><?php foreach ($active_gates as $gate): ?><option value="<?= (int)$gate['id'] ?>" <?= (int)$gate['id'] === $requested_gate ? 'selected' : '' ?>><?= htmlspecialchars($gate['gate_name']) ?></option><?php endforeach; ?></select></div>
                <div><label>Part Number (PN)</label><input name="part_number" maxlength="100" required placeholder="e.g. 1234M56P01"></div>
                <div><label>Serial Number (SN)</label><input name="serial_number" maxlength="100" placeholder="Fill in if the part has an SN"></div>
                <div><label>Part Name</label><input name="part_name" maxlength="180" required placeholder="Component name"></div>
                <div><label>Finding Category</label><select name="defect_category" required><option value="">Select category</option><option>Crack</option><option>Wear</option><option>Corrosion</option><option>Damage</option><option>Out of Tolerance</option><option>Missing</option><option>Other</option></select></div>
                <div><label>Part Condition</label><select name="part_condition" required><option value="">Select condition</option><option>Unserviceable</option><option>Requires Inspection</option><option>Repairable</option><option>Scrap Candidate</option><option>Unknown</option></select></div>
                <div class="full"><label>Problem / Finding Description</label><textarea name="description" rows="3" required placeholder="Describe the damage location, inspection results, dimensions if any, or the actual condition of the part."></textarea></div>
            </div>
            <button type="submit" style="margin-top:12px;background:#0369a1;color:#fff;border:0;border-radius:7px;padding:10px 16px;font-weight:700;cursor:pointer">Save Part Finding</button>
        </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="part-card">
        <h3 style="margin:0 0 4px">Cross-Engine Findings History</h3>
        <p class="part-muted">Searching by PN shows the same part type. The same PN + SN indicates the history of the same physical unit. Data is limited to the Engine Scopes this account may access.</p>
        <div style="margin-bottom:12px"><input id="partSearch" type="search" placeholder="Search PN, SN, part name, Engine, or finding description..." style="width:min(100%,520px);padding:10px;border:1px solid #cbd5e1;border-radius:7px"></div>
        <div style="overflow-x:auto"><table class="part-table" id="partTable"><thead><tr><th>Date</th><th>Engine / Gate</th><th>PN / SN</th><th>Part</th><th>Finding</th><th>Condition</th><th>Status</th><th>Reported By</th></tr></thead><tbody>
        <?php if (!$issues): ?><tr><td colspan="8">No part findings exist for the accessible Engine Scopes yet.</td></tr><?php else: foreach ($issues as $issue): ?>
        <tr><td><?= htmlspecialchars(date('d M Y', strtotime($issue['created_at']))) ?></td><td><strong><?= htmlspecialchars($issue['engine_scope']) ?></strong><br><?= htmlspecialchars($issue['company_name'] ?? '-') ?><br><span class="part-muted"><?= htmlspecialchars($issue['gate_name'] ?? 'Gate tidak tersedia') ?></span></td><td><strong><?= htmlspecialchars($issue['part_number']) ?></strong><br><span class="part-muted">SN: <?= htmlspecialchars($issue['serial_number'] ?: '-') ?></span></td><td><?= htmlspecialchars($issue['part_name']) ?></td><td><strong><?= htmlspecialchars($issue['defect_category']) ?></strong><br><?= nl2br(htmlspecialchars($issue['description'])) ?></td><td><?= htmlspecialchars($issue['part_condition']) ?></td><td><?= htmlspecialchars($issue['status']) ?></td><td><?= htmlspecialchars($issue['reported_by_name']) ?></td></tr>
        <?php endforeach; endif; ?>
        </tbody></table></div>
    </section>
</div>
<script>
document.getElementById('partSearch')?.addEventListener('input',function(){const q=this.value.toLowerCase();document.querySelectorAll('#partTable tbody tr').forEach(row=>row.style.display=row.innerText.toLowerCase().includes(q)?'':'none');});
</script>
<?php include __DIR__ . '/Partials/footer.php'; ?>
