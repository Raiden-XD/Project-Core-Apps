<?php
require_once "Config/db.php";
require_once "Config/auth.php";
require_once "Config/eo_scope.php";
require_login();

$user  = current_user();
$role  = $user['role'] ?? '';
$is_admin  = ($role === 'admin');
$is_gmf_eo = ($role === 'gmf_staff');
if (!$is_admin && !$is_gmf_eo) {
    http_response_code(403);
    exit("Access denied. This page is only available to GMF staff and admins.");
}

// ---- Filter WIP / Closed (default: WIP only)
$has_filter  = isset($_GET['f']);
$show_wip    = !$has_filter || isset($_GET['wip']);
$show_closed = $has_filter && isset($_GET['closed']);

$scopes = $is_gmf_eo ? get_eo_scopes($conn, (int)$user['id']) : [];

// ---- Engine data
$engines = [];
$load_error = '';
try {
    $res = $conn->query(
        "SELECT ep.customer_id, ep.customer_pic_id, cpw.pic_name, ep.engine_scope, ep.engine_status, ep.esn, ep.engine_type,
                ep.induction_date, ep.plan_serviceable_date, ep.priority_tier, c.company_name
         FROM engine_projects ep
         JOIN customers c ON c.id = ep.customer_id
         LEFT JOIN customer_pics cpw ON cpw.id = ep.customer_pic_id
         WHERE (ep.esn IS NOT NULL AND ep.esn <> '') OR ep.priority_tier IS NOT NULL"
    );
    if (!$res) {
        $load_error = 'Engine information columns are not available yet. Run the engine info SQL first.';
    } else {
        while ($r = $res->fetch_assoc()) {
            $cid = (int)$r['customer_id'];
            if ($is_gmf_eo && !eo_can_use_customer_and_engine($scopes, $cid, (string)$r['engine_scope'], (int)$r['customer_pic_id'])) {
                continue;
            }
            $r['key'] = $cid . '||' . ((int)$r['customer_pic_id']) . '||' . strtolower(trim((string)$r['engine_scope']));
            $engines[$r['key']] = $r;
        }
    }
} catch (Throwable $e) {
    error_log('engine_wip load failed: ' . $e->getMessage());
    $load_error = 'Engine information columns are not available yet. Run the engine info SQL first.';
}

// ---- Gate status per engine
$gate_info = [];
try {
    $gq = $conn->query("SELECT customer_id, customer_pic_id, engine_scope, gate_name, gate_status, sort_order, id FROM engine_tat_items ORDER BY sort_order ASC, id ASC");
    if ($gq) {
        while ($g = $gq->fetch_assoc()) {
            $k = ((int)$g['customer_id']) . '||' . ((int)$g['customer_pic_id']) . '||' . strtolower(trim((string)$g['engine_scope']));
            if (!isset($engines[$k])) continue;
            if (!isset($gate_info[$k])) {
                $gate_info[$k] = ['total' => 0, 'closed' => 0, 'active' => '', 'next' => ''];
            }
            $gate_info[$k]['total']++;
            if ($g['gate_status'] === 'Closed') {
                $gate_info[$k]['closed']++;
            } elseif ($g['gate_status'] === 'Active' && $gate_info[$k]['active'] === '') {
                $gate_info[$k]['active'] = (string)$g['gate_name'];
            } elseif ($g['gate_status'] === 'Planned' && $gate_info[$k]['next'] === '') {
                $gate_info[$k]['next'] = (string)$g['gate_name'];
            }
        }
    }
} catch (Throwable $e) {
    error_log('engine_wip gates failed: ' . $e->getMessage());
}

$status_text = function (array $e) use ($gate_info): string {
    $st = (string)($e['engine_status'] ?? 'Open');
    $gi = $gate_info[$e['key']] ?? null;
    if ($st === 'Closed') return 'Closed';
    $gate = '';
    if ($gi) {
        if ($gi['active'] !== '') {
            $gate = $gi['active'];
        } elseif ($gi['total'] > 0 && $gi['closed'] === $gi['total']) {
            $gate = 'All gates completed';
        } elseif ($gi['next'] !== '') {
            $gate = 'Waiting: ' . $gi['next'];
        }
    }
    if ($gate === '') $gate = 'No gate planned';
    return $st === 'On Hold' ? 'On Hold — ' . $gate : $gate;
};

// ---- Apply filter and group by tier
$tiers = [1 => [], 2 => [], 3 => [], 0 => []];
$ga = 0;
$non_ga = 0;
foreach ($engines as $e) {
    $is_closed = ((string)$e['engine_status'] === 'Closed');
    if (($is_closed && !$show_closed) || (!$is_closed && !$show_wip)) continue;
    $t = (int)($e['priority_tier'] ?? 0);
    if (!isset($tiers[$t])) $t = 0;
    $tiers[$t][] = $e;
    if (stripos((string)$e['company_name'], 'garuda') !== false) $ga++; else $non_ga++;
}
foreach ($tiers as $t => $list) {
    usort($list, function ($a, $b) {
        $pa = $a['plan_serviceable_date'] ?: '9999-12-31';
        $pb = $b['plan_serviceable_date'] ?: '9999-12-31';
        return [$pa, (string)$a['esn']] <=> [$pb, (string)$b['esn']];
    });
    $tiers[$t] = $list;
}
$total = $ga + $non_ga;
$fmt = function (?string $d): string {
    return $d ? date('d-M-y', strtotime($d)) : '';
};

require_once "Partials/header.php";
?>

<style>
    .wip-head { display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:16px; }
    .wip-title { margin:0; font-size:26px; color:#1f2937; }
    .wip-filters { display:flex; gap:16px; align-items:center; font-size:14px; }
    .wip-layout { display:grid; grid-template-columns: 1fr 280px; gap:18px; margin-top:16px; align-items:start; }
    .wip-tier { border-radius:10px; padding:12px 14px; margin-bottom:14px; }
    .wip-tier h3 { margin:0 0 8px 0; color:#075985; font-size:18px; display:flex; align-items:center; gap:10px; }
    .wip-count { font-size:22px; color:#111827; }
    .wip-table-wrap { overflow-x:auto; }
    .wip-table { width:100%; border-collapse:collapse; font-size:13px; min-width:640px; }
    .wip-table th { text-align:left; padding:6px 8px; border-bottom:1px solid #cbd5e1; color:#334155; }
    .wip-table td { padding:6px 8px; border-bottom:1px solid rgba(148,163,184,.3); }
    .wip-empty { color:#64748b; font-size:13px; padding:6px 2px; }
    .wip-side { background:#fff; border-radius:10px; padding:16px; box-shadow:0 2px 8px rgba(0,0,0,.07); text-align:center; }
    .wip-legend { display:flex; justify-content:center; gap:14px; font-size:13px; margin-top:8px; }
    .wip-dot { display:inline-block; width:10px; height:10px; border-radius:50%; margin-right:5px; }
    @media (max-width: 900px) { .wip-layout { grid-template-columns: 1fr; } }
</style>

<div class="card">
    <div class="wip-head">
        <div>
            <h2 class="wip-title">Engine WIP Production Priority Mapping</h2>
            <small style="color:#64748b;">Engines that have an ESN or a priority tier set on the Landing page. Status follows the gate that is currently Active.</small>
        </div>
        <form method="GET" class="wip-filters">
            <input type="hidden" name="f" value="1">
            <label><input type="checkbox" name="closed" value="1" <?= $show_closed ? 'checked' : '' ?> onchange="this.form.submit()"> Closed</label>
            <label><input type="checkbox" name="wip" value="1" <?= $show_wip ? 'checked' : '' ?> onchange="this.form.submit()"> WIP</label>
        </form>
    </div>
    <?php if ($load_error !== ''): ?>
        <div style="margin-top:12px;padding:10px 12px;background:#fef2f2;color:#991b1b;border-radius:8px;"><?= htmlspecialchars($load_error) ?></div>
    <?php endif; ?>
</div>

<div class="wip-layout">
    <div>
        <?php
        $tier_defs = [
            1 => ['1<sup>st</sup> Tier Priority Project Engine', '#ffffff', '#e2e8f0'],
            2 => ['2<sup>nd</sup> Tier Priority Project Engine', '#fff8e1', '#fde68a'],
            3 => ['3<sup>rd</sup> Tier Priority Project Engine', '#fdeee8', '#fdba9b'],
            0 => ['Not Prioritized', '#f1f5f9', '#cbd5e1'],
        ];
        foreach ($tier_defs as $tn => $def):
            $list = $tiers[$tn];
            if ($tn === 0 && !$list) continue;
        ?>
            <div class="wip-tier" style="background:<?= $def[1] ?>; border:1px solid <?= $def[2] ?>;">
                <h3><span><?= $def[0] ?></span><span class="wip-count"><?= count($list) ?></span></h3>
                <?php if (!$list): ?>
                    <div class="wip-empty">No engines in this tier.</div>
                <?php else: ?>
                    <div class="wip-table-wrap">
                        <table class="wip-table">
                            <thead><tr>
                                <th>Customer</th><th>ESN</th><th>Engine Type</th><th>Ind. Date</th><th>Plan Serv Date</th><th>Status</th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($list as $e): ?>
                                <tr>
                                    <td><?= htmlspecialchars((string)$e['company_name']) ?><?= !empty($e['pic_name']) ? '<br><small>PIC: ' . htmlspecialchars((string)$e['pic_name']) . '</small>' : '' ?></td>
                                    <td><?= htmlspecialchars((string)$e['esn']) ?></td>
                                    <td><?= htmlspecialchars((string)$e['engine_type']) ?></td>
                                    <td><?= htmlspecialchars($fmt($e['induction_date'])) ?></td>
                                    <td><?= htmlspecialchars($fmt($e['plan_serviceable_date'])) ?></td>
                                    <td>
                                        <a href="mro_workspace.php?engine=<?= urlencode((string)$e['engine_scope']) ?>&amp;customer_id=<?= (int)$e['customer_id'] ?>&amp;pic_id=<?= (int)$e['customer_pic_id'] ?>" style="color:inherit;">
                                            <?= htmlspecialchars($status_text($e)) ?>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="wip-side">
        <strong>GA vs Non GA</strong>
        <?php if ($total === 0): ?>
            <div class="wip-empty" style="margin-top:12px;">No data.</div>
        <?php else: ?>
            <?php
            $r = 40; $circ = 2 * M_PI * $r;
            $ga_len = $circ * ($ga / $total);
            $ga_pct = (int)round(($ga / $total) * 100);
            ?>
            <svg viewBox="0 0 120 120" width="180" height="180" style="margin-top:8px;">
                <circle cx="60" cy="60" r="<?= $r ?>" fill="none" stroke="#4a5a8a" stroke-width="22"></circle>
                <?php if ($ga > 0): ?>
                <circle cx="60" cy="60" r="<?= $r ?>" fill="none" stroke="#6bbf59" stroke-width="22"
                        stroke-dasharray="<?= round($ga_len, 2) ?> <?= round($circ, 2) ?>"
                        transform="rotate(-90 60 60)"></circle>
                <?php endif; ?>
            </svg>
            <div class="wip-legend">
                <span><span class="wip-dot" style="background:#6bbf59;"></span>GA <?= $ga ?> (<?= $ga_pct ?>%)</span>
                <span><span class="wip-dot" style="background:#4a5a8a;"></span>Non GA <?= $non_ga ?> (<?= 100 - $ga_pct ?>%)</span>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once "Partials/footer.php"; ?>
