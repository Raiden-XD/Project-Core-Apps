
<?php
require_once "Config/db.php";
require_once "Config/auth.php";
require_once "Config/security.php";
require_login();

$user = current_user();
if (($user['role'] ?? '') !== 'admin') {
    header("Location: landing.php");
    exit;
}

$message = "";
$error   = "";

// Helper gabung daftar engine tanpa menimpa/menghapus engine lama
$append_engine_scope = function (string $existing_scope, string $new_scope): string {
    $items = [];
    foreach ([$existing_scope, $new_scope] as $chunk) {
        if ($chunk === '') {
            continue;
        }
        foreach (explode(',', $chunk) as $part) {
            $clean = trim($part);
            if ($clean === '') {
                continue;
            }
            $dup = false;
            foreach ($items as $seen) {
                if (strcasecmp($seen, $clean) === 0) {
                    $dup = true;
                    break;
                }
            }
            if (!$dup) {
                $items[] = $clean;
            }
        }
    }
    return implode(', ', $items);
};

// Tambah Customer baru
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_customer'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = "Invalid security token.";
    } else {
        $company_name = trim($_POST['company_name'] ?? '');
        if ($company_name === '') {
            $error = "Airline / customer name is required.";
        } else {
            $stmt = $conn->prepare("INSERT INTO customers (company_name) VALUES (?)");
            if ($stmt) {
                $stmt->bind_param("s", $company_name);
                if ($stmt->execute()) {
                    $message = "Airline <strong>" . htmlspecialchars($company_name) . "</strong> has been added.";
                } else {
                    $error = "Failed to add airline.";
                }
                $stmt->close();
            }
        }
    }
}

// Tambah PIC & akun login customer
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_pic'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = "Invalid security token.";
    } else {
        $customer_id  = (int)($_POST['customer_id'] ?? 0);
        $pic_name     = trim($_POST['pic_name'] ?? '');
        $pic_email    = trim($_POST['pic_email'] ?? '');
        $engine_scope = trim($_POST['engine_scope'] ?? '');
        $temp_pass    = trim($_POST['temp_password'] ?? '123456');

        if ($customer_id <= 0 || $pic_name === '' || $pic_email === '' || strlen($temp_pass) < 6) {
            $error = "Please complete the airline, PIC name, PIC email, and password (at least 6 characters).";
        } else {
            $stmt = $conn->prepare("INSERT INTO customer_pics (customer_id, pic_name, engine_scope, is_active) VALUES (?, ?, ?, 1)");
            if ($stmt) {
                $stmt->bind_param("iss", $customer_id, $pic_name, $engine_scope);
                if ($stmt->execute()) {
                    $cek_u = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
                    if ($cek_u) {
                        $cek_u->bind_param("s", $pic_email);
                        $cek_u->execute();
                        if ($cek_u->get_result()->num_rows === 0) {
                            $hash = password_hash($temp_pass, PASSWORD_DEFAULT);
                            $role = 'customer';
                            $ins_u = $conn->prepare("INSERT INTO users (name, email, password, role, customer_id) VALUES (?, ?, ?, ?, ?)");
                            if ($ins_u) {
                                $ins_u->bind_param("ssssi", $pic_name, $pic_email, $hash, $role, $customer_id);
                                $ins_u->execute();
                                $ins_u->close();
                            }
                        }
                        $cek_u->close();
                    }
                    $message = "PIC <strong>" . htmlspecialchars($pic_name) . "</strong> has been added.";
                } else {
                    $error = "Failed to save PIC details.";
                }
                $stmt->close();
            }
        }
    }
}

// Edit data PIC & tambah engine_scope baru tanpa menimpa engine sebelumnya
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_pic'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = "Invalid security token.";
    } else {
        $pic_id         = (int)($_POST['pic_id'] ?? 0);
        $pic_name       = trim($_POST['pic_name'] ?? '');
        $new_engine_inp = trim($_POST['engine_scope'] ?? '');
        $is_active      = isset($_POST['is_active']) ? 1 : 0;

        if ($pic_id > 0 && $pic_name !== '') {
            $q_cur = $conn->prepare("SELECT engine_scope FROM customer_pics WHERE id = ? LIMIT 1");
            $existing_engine = '';
            if ($q_cur) {
                $q_cur->bind_param("i", $pic_id);
                $q_cur->execute();
                $row_cur = $q_cur->get_result()->fetch_assoc();
                if ($row_cur) {
                    $existing_engine = trim((string)($row_cur['engine_scope'] ?? ''));
                }
                $q_cur->close();
            }

            // Engine lama di database tidak ditimpa; engine baru digabung ke daftar yang sudah ada
            $final_engine_scope = ($new_engine_inp !== '')
                ? $append_engine_scope($existing_engine, $new_engine_inp)
                : $existing_engine;

            $upd = $conn->prepare("UPDATE customer_pics SET pic_name = ?, engine_scope = ?, is_active = ? WHERE id = ?");
            if ($upd) {
                $upd->bind_param("ssii", $pic_name, $final_engine_scope, $is_active, $pic_id);
                if ($upd->execute()) {
                    $message = "PIC #" . $pic_id . " has been updated. Saved Engine Scope: <strong>" . htmlspecialchars($final_engine_scope ?: '-') . "</strong> (existing engines are preserved).";
                } else {
                    $error = "Failed to update PIC details.";
                }
                $upd->close();
            }
        } else {
            $error = "PIC name is required when editing PIC details.";
        }
    }
}

// Reset password akun user oleh admin
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_user_password'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = "Invalid security token.";
    } else {
        $target_email = trim($_POST['target_email'] ?? '');
        $new_pass     = trim($_POST['new_password'] ?? '');

        if ($target_email !== '' && strlen($new_pass) >= 6) {
            $new_hash = password_hash($new_pass, PASSWORD_DEFAULT);
            $rst = $conn->prepare("UPDATE users SET password = ? WHERE email = ?");
            if ($rst) {
                $rst->bind_param("ss", $new_hash, $target_email);
                if ($rst->execute() && $rst->affected_rows > 0) {
                    $message = "Password for account <strong>" . htmlspecialchars($target_email) . "</strong> has been reset.";
                } else {
                    $error = "No account was found with that email address.";
                }
                $rst->close();
            }
        } else {
            $error = "Select or enter an account email and a new password (at least 6 characters).";
        }
    }
}

$customers = [];
$cust_q = $conn->query("SELECT id, company_name FROM customers ORDER BY company_name ASC");
if ($cust_q) {
    while ($c = $cust_q->fetch_assoc()) {
        $customers[] = $c;
    }
}

$pics = [];
$pics_q = $conn->query("SELECT cp.*, c.company_name
                        FROM customer_pics cp
                        LEFT JOIN customers c ON cp.customer_id = c.id
                        ORDER BY c.company_name ASC, cp.pic_name ASC");
if ($pics_q) {
    while ($p = $pics_q->fetch_assoc()) {
        $pics[] = $p;
    }
}

$users_list = [];
$u_q = $conn->query("SELECT id, name, email, role FROM users ORDER BY role ASC, name ASC");
if ($u_q) {
    while ($u = $u_q->fetch_assoc()) {
        $users_list[] = $u;
    }
}

require_once "Partials/header.php";
?>

<?php if ($message): ?>
<div class="card" style="background:#dcfce7; color:#166534; padding:12px;">
    <?= $message ?>
</div>
<?php endif; ?>

<?php if ($error): ?>
<div class="card" style="background:#fee2e2; color:#991b1b; padding:12px;">
    <?= htmlspecialchars($error) ?>
</div>
<?php endif; ?>

<div class="card">
    <h2>1. Add Airline / Customer</h2>
    <form method="POST">
        <?= csrf_field() ?>
        <div class="grid">
            <div style="grid-column: span 2;">
                <label>Airline / Customer Name</label>
                <input type="text" name="company_name" required placeholder="e.g. Garuda Indonesia">
            </div>
            <div style="display:flex; align-items:flex-end;">
                <button type="submit" name="add_customer" class="btn-primary">+ Save Airline</button>
            </div>
        </div>
    </form>
</div>

<div class="card">
    <h2>2. Add PIC &amp; Customer Login Account</h2>
    <form method="POST">
        <?= csrf_field() ?>
        <div class="grid">
            <div>
                <label>Airline / Customer</label>
                <select name="customer_id" required>
                    <option value="">-- Select Airline --</option>
                    <?php foreach ($customers as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['company_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>PIC Name</label>
                <input type="text" name="pic_name" required placeholder="e.g. Budi Santoso">
            </div>
            <div>
                <label>PIC Login Email</label>
                <input type="email" name="pic_email" required placeholder="e.g. budi.pic@airline.local">
            </div>
            <div>
                <label>Engine Scope</label>
                <input type="text" name="engine_scope" placeholder="e.g. CFM56-7B / V2500">
            </div>
            <div>
                <label>Initial Password</label>
                <input type="text" name="temp_password" value="123456" required>
            </div>
            <div style="display:flex; align-items:flex-end;">
                <button type="submit" name="add_pic" class="btn-approve">+ Add PIC</button>
            </div>
        </div>
    </form>
</div>

<div class="card">
    <h2>3. Edit PIC &amp; Add Engine Scope</h2>
    <small style="color:#64748b; display:block; margin-bottom:10px;">
        Each Engine Scope is displayed in a separate container. Existing engines are preserved; separate multiple scopes with a comma or slash.
    </small>
    <form method="POST">
        <?= csrf_field() ?>
        <div class="grid">
            <div>
                <label>Select PIC to Edit</label>
                <select name="pic_id" id="edit_pic_select" required>
                    <option value="">-- Select PIC --</option>
                    <?php foreach ($pics as $p): ?>
                        <option value="<?= (int)$p['id'] ?>"
                                data-name="<?= htmlspecialchars($p['pic_name'], ENT_QUOTES, 'UTF-8') ?>"
                                data-engine="<?= htmlspecialchars($p['engine_scope'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                data-active="<?= (int)($p['is_active'] ?? 1) ?>">
                            <?= htmlspecialchars(($p['company_name'] ?? '-') . ' — ' . $p['pic_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>PIC Name</label>
                <input type="text" name="pic_name" id="edit_pic_name" required>
            </div>
            <div>
                <label>New Engine Scope (Additional)</label>
                <input type="text" name="engine_scope" id="edit_pic_engine" placeholder="Leave blank if you are not adding a new engine">
            </div>
            <div style="display:flex; align-items:center; gap:8px; padding-top:16px;">
                <input type="checkbox" name="is_active" id="edit_pic_active" value="1" style="width:auto;" checked>
                <label for="edit_pic_active" style="margin:0;">PIC Active</label>
            </div>
            <div style="grid-column: span 2; display:flex; align-items:flex-end;">
                <button type="submit" name="update_pic" class="btn-send">Save PIC Changes</button>
            </div>
        </div>
        <div style="margin-top:8px; font-size:12px; color:#475569;">
            Current PIC Engine Scope: <strong id="edit_pic_current_engine">-</strong>
        </div>
    </form>
</div>

<div class="card">
    <h2>4. Reset User Account Password (Admin)</h2>
    <form method="POST">
        <?= csrf_field() ?>
        <div class="grid">
            <div>
                <label>Select User Account</label>
                <select name="target_email" required>
                    <option value="">-- Select Account --</option>
                    <?php foreach ($users_list as $ul): ?>
                        <option value="<?= htmlspecialchars($ul['email'], ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($ul['name']) ?> (<?= htmlspecialchars($ul['role']) ?> — <?= htmlspecialchars($ul['email']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>New Password (Min. 6 characters)</label>
                <input type="text" name="new_password" required placeholder="Enter new password">
            </div>
            <div style="display:flex; align-items:flex-end;">
                <button type="submit" name="reset_user_password" class="btn-logout">Reset Password</button>
            </div>
        </div>
    </form>
</div>

<div class="card">
    <h2>Registered PIC List</h2>
    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Airline</th>
                <th>PIC Name</th>
                <th>Engine Scope</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($pics as $p): ?>
            <tr>
                <td><?= (int)$p['id'] ?></td>
                <td><?= htmlspecialchars($p['company_name'] ?? '-') ?></td>
                <td><strong><?= htmlspecialchars($p['pic_name']) ?></strong></td>
                <td><?= htmlspecialchars($p['engine_scope'] ?: '-') ?></td>
                <td>
                    <?php if ((int)($p['is_active'] ?? 1) === 1): ?>
                        <span class="badge" style="background:#dcfce7; color:#166534;">Active</span>
                    <?php else: ?>
                        <span class="badge" style="background:#fee2e2; color:#991b1b;">Inactive</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<script>
const editPicSelect       = document.getElementById('edit_pic_select');
const editPicName         = document.getElementById('edit_pic_name');
const editPicEngine       = document.getElementById('edit_pic_engine');
const editPicActive       = document.getElementById('edit_pic_active');
const editPicCurrentEng   = document.getElementById('edit_pic_current_engine');

if (editPicSelect) {
    editPicSelect.addEventListener('change', function () {
        const opt = this.options[this.selectedIndex];
        if (!opt || !opt.value) {
            editPicName.value = '';
            editPicEngine.value = '';
            editPicActive.checked = true;
            if (editPicCurrentEng) editPicCurrentEng.textContent = '-';
            return;
        }
        editPicName.value = opt.dataset.name || '';
        editPicEngine.value = '';
        editPicActive.checked = (opt.dataset.active === '1');
        if (editPicCurrentEng) editPicCurrentEng.textContent = opt.dataset.engine || '-';
    });
}
</script>

<?php require_once "Partials/footer.php"; ?>
