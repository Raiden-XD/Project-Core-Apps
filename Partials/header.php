<?php
$user = function_exists('current_user') ? current_user() : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>CRM MRO - Ticketing & Approval</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 24px; background: #f4f6f9; color: #222; }
        h1, h2 { margin-top: 0; }
        .topbar { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; background: #fff; padding: 12px 18px; border-radius: 8px; margin-bottom: 18px; box-shadow: 0 1px 4px rgba(0,0,0,0.08); }
        .card { background: #fff; padding: 18px; border-radius: 8px; margin-bottom: 20px; box-shadow: 0 1px 4px rgba(0,0,0,0.08); }
        .grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
        .kpi-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 16px; }
        .kpi-box { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 14px; }
        .kpi-label { font-size: 12px; color: #555; margin-bottom: 6px; }
        .kpi-value { font-size: 20px; font-weight: bold; color: #111827; }
        label { display: block; font-size: 13px; font-weight: bold; margin-bottom: 4px; }
        input, select, textarea { width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; }
        button, .btn { display: inline-block; padding: 7px 12px; border-radius: 4px; text-decoration: none; font-size: 13px; border: none; cursor: pointer; }
        .btn-primary { background: #1d4ed8; color: #fff; }
        .btn-send { background: #d97706; color: #fff; }
        .btn-approve { background: #15803d; color: #fff; }
        .btn-logout { background: #dc2626; color: #fff; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th, td { border-bottom: 1px solid #e5e7eb; padding: 10px; text-align: left; vertical-align: top; }
        th { background: #f9fafb; }
        .badge { padding: 4px 8px; border-radius: 12px; font-size: 12px; font-weight: bold; background: #e5e7eb; display: inline-block; }
        @media (max-width: 900px) {
            .grid, .kpi-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="topbar">
    <div>
        <strong>CRM MRO</strong> — Ticketing &rarr; GMF &rarr; Customer
    </div>
    <?php if ($user && !empty($user['id'])): ?>
        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
            <span>
                Logged in as: <strong><?= htmlspecialchars($user['name']) ?></strong> (<?= htmlspecialchars($user['role']) ?>)
            </span>
            <a href="landing.php" class="btn btn-primary">Main Menu</a>
            <a href="index.php" class="btn btn-send">Ticket List / Summary</a>
            <?php if (in_array($user['role'], ['admin', 'gmf_staff'], true)): ?>
                <a href="engine_wip.php" class="btn btn-primary">Engine WIP Mapping</a>
            <?php endif; ?>
            <?php if ($user['role'] === 'admin'): ?>
                <a href="manage_customers.php" class="btn btn-primary">+ Customer / PIC</a>
                <a href="manage_eo.php" class="btn btn-send">+ Manage GMF Staff / EO &amp; Scope</a>
            <?php endif; ?>
            <a href="change_password.php" class="btn btn-approve">Change Password</a>
            <a href="logout.php" class="btn btn-logout">Logout</a>
        </div>
    <?php endif; ?>
</div>
