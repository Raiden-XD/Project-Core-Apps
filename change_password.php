<?php
require_once "Config/db.php";
require_once "Config/auth.php";
require_login();

$user    = current_user();
$user_id = (int)$user['id'];
$message = "";
$error   = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current_pass = $_POST['current_password'] ?? '';
    $new_pass     = $_POST['new_password'] ?? '';
    $confirm_pass = $_POST['confirm_password'] ?? '';

    if (strlen($new_pass) < 6) {
        $error = "New password must be at least 6 characters.";
    } elseif ($new_pass !== $confirm_pass) {
        $error = "New password confirmation does not match.";
    } else {
        $stmt = $conn->prepare("SELECT password FROM users WHERE id = ? LIMIT 1");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();

        if (!$row || !password_verify($current_pass, $row['password'])) {
            $error = "Current password is incorrect.";
        } else {
            $new_hash = password_hash($new_pass, PASSWORD_DEFAULT);
            $upd = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
            $upd->bind_param("si", $new_hash, $user_id);
            if ($upd->execute()) {
                $message = "Password updated successfully.";
            } else {
                $error = "Failed to update password.";
            }
            $upd->close();
        }
        $stmt->close();
    }
}

require_once "Partials/header.php";
?>

<div class="card" style="max-width: 480px;">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
        <h2 style="margin:0;">Change Password</h2>
        <a href="index.php" class="btn btn-primary">&larr; Back</a>
    </div>

    <?php if ($message): ?>
        <div style="background:#dcfce7; color:#166534; padding:10px; border-radius:6px; margin-bottom:12px;"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div style="background:#fee2e2; color:#991b1b; padding:10px; border-radius:6px; margin-bottom:12px;"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST">
        <div style="margin-bottom:12px;">
            <label>Current Password</label>
            <input type="password" name="current_password" required>
        </div>
        <div style="margin-bottom:12px;">
            <label>New Password (min. 6 characters)</label>
            <input type="password" name="new_password" required>
        </div>
        <div style="margin-bottom:14px;">
            <label>Confirm New Password</label>
            <input type="password" name="confirm_password" required>
        </div>
        <button type="submit" name="change_password" class="btn-primary">Save New Password</button>
    </form>
</div>

<?php require_once "Partials/footer.php"; ?>
