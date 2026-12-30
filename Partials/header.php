<?php
$user = function_exists('current_user') ? current_user() : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>CRM MRO - Ticketing & Approval</title>
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <link rel="stylesheet" href="assets/theme.css">
</head>
<body>
<?php
$page = basename($_SERVER['PHP_SELF']);
$menu = ['landing.php'=>'Menu Utama','ticketing_portal.php'=>'Ticketing'];
if ($user && in_array($user['role'], ['admin','gmf_staff'], true)) $menu['engine_wip.php']='Engine WIP';
if ($user && $user['role']==='admin') $menu += ['manage_customers.php'=>'Customer & PIC','manage_eo.php'=>'Staff, EO & Scope'];
$menu['change_password.php']='Ubah Password';
?>
<header class="top">
    <div class="topline">
        <div class="brand"><strong>MRO CRM</strong><span>Ticketing, GMF, dan Customer</span></div>
        <?php if ($user && !empty($user['id'])): ?>
            <div class="who"><?= htmlspecialchars(strtoupper($user['role'])) ?>, <?= htmlspecialchars($user['name']) ?> <a href="logout.php">Keluar</a></div>
        <?php endif; ?>
    </div>
    <?php if ($user && !empty($user['id'])): ?>
        <nav class="nav">
            <?php foreach ($menu as $url => $label): ?>
                <a href="<?= $url ?>" class="<?= $page === $url ? 'active' : '' ?>"><?= htmlspecialchars($label) ?></a>
            <?php endforeach; ?>
        </nav>
    <?php else: ?><div style="height:15px"></div><?php endif; ?>
</header>
