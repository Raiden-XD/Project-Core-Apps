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
        $error = "Token keamanan tidak valid.";
    } else {
        $company_name = trim($_POST['company_name'] ?? '');
        if ($company_name === '') {
            $error = "Nama maskapai / customer wajib diisi.";
        } else {
            $stmt = $conn->prepare("INSERT INTO customers (company_name) VALUES (?)");
            if ($stmt) {
                $stmt->bind_param("s", $company_name);
                if ($stmt->execute()) {
                    $message = "Maskapai <strong>" . htmlspecialchars($company_name) . "</strong> berhasil ditambahkan.";
                } else {
                    $error = "Gagal menambahkan maskapai.";
                }
                $stmt->close();
            }
        }
    }
}

// Tambah PIC & akun login customer
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_pic'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = "Token keamanan tidak valid.";
    } else {
        $customer_id  = (int)($_POST['customer_id'] ?? 0);
        $pic_name     = trim($_POST['pic_name'] ?? '');
        $pic_email    = trim($_POST['pic_email'] ?? '');
        $engine_scope = trim($_POST['engine_scope'] ?? '');
        $temp_pass    = trim($_POST['temp_password'] ?? '123456');

        if ($customer_id <= 0 || $pic_name === '' || $pic_email === '' || strlen($temp_pass) < 6) {
            $error = "Lengkapi maskapai, nama PIC, email PIC, dan password minimal 6 karakter.";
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
                    $message = "PIC <strong>" . htmlspecialchars($pic_name) . "</strong> berhasil ditambahkan.";
                } else {
                    $error = "Gagal menyimpan data PIC.";
                }
                $stmt->close();
            }
        }
    }
}

// Edit data PIC & tambah engine_scope baru tanpa menimpa engine sebelumnya
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_pic'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = "Token keamanan tidak valid.";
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
                    $message = "Data PIC #" . $pic_id . " berhasil diperbarui. Engine Scope tersimpan: <strong>" . htmlspecialchars($final_engine_scope ?: '-') . "</strong> (engine lama tidak ditimpa).";
                } else {
                    $error = "Gagal memperbarui data PIC.";
                }
                $upd->close();
            }
        } else {
            $error = "Nama PIC wajib diisi saat mengedit data PIC.";
        }
    }
}

// Reset password akun user oleh admin
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_user_password'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = "Token keamanan tidak valid.";
    } else {
        $target_email = trim($_POST['target_email'] ?? '');
        $new_pass     = trim($_POST['new_password'] ?? '');

        if ($target_email !== '' && strlen($new_pass) >= 6) {
            $new_hash = password_hash($new_pass, PASSWORD_DEFAULT);
            $rst = $conn->prepare("UPDATE users SET password = ? WHERE email = ?");
            if ($rst) {
                $rst->bind_param("ss", $new_hash, $target_email);
                if ($rst->execute() && $rst->affected_rows > 0) {
                    $message = "Password akun <strong>" . htmlspecialchars($target_email) . "</strong> berhasil direset.";
                } else {
                    $error = "Akun dengan email tersebut tidak ditemukan.";
                }
                $rst->close();
            }
        } else {
            $error = "Pilih/masukkan email akun dan password baru minimal 6 karakter.";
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
    <h2>1. Tambah Maskapai / Customer</h2>
    <form method="POST">
        <?= csrf_field() ?>
        <div class="grid">
            <div style="grid-column: span 2;">
                <label>Nama Maskapai / Customer</label>
                <input type="text" name="company_name" required placeholder="Contoh: Garuda Indonesia">
            </div>
            <div style="display:flex; align-items:flex-end;">
                <button type="submit" name="add_customer" class="btn-primary">+ Simpan Maskapai</button>
            </div>
        </div>
    </form>
</div>

<div class="card">
    <h2>2. Tambah PIC &amp; Akun Login Customer</h2>
    <form method="POST">
        <?= csrf_field() ?>
        <div class="grid">
            <div>
                <label>Maskapai / Customer</label>
                <select name="customer_id" required>
                    <option value="">-- Pilih Maskapai --</option>
                    <?php foreach ($customers as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['company_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Nama PIC</label>
                <input type="text" name="pic_name" required placeholder="Contoh: Budi Santoso">
            </div>
            <div>
                <label>Email Login PIC</label>
                <input type="email" name="pic_email" required placeholder="Contoh: budi.pic@maskapai.local">
            </div>
            <div>
                <label>Engine Scope</label>
                <input type="text" name="engine_scope" placeholder="Contoh: CFM56-7B / V2500">
            </div>
            <div>
                <label>Password Awal</label>
                <input type="text" name="temp_password" value="123456" required>
            </div>
            <div style="display:flex; align-items:flex-end;">
                <button type="submit" name="add_pic" class="btn-approve">+ Tambah PIC</button>
            </div>
        </div>
    </form>
</div>

<div class="card">
    <h2>3. Edit PIC &amp; Tambah Engine Scope</h2>
    <small style="color:#64748b; display:block; margin-bottom:10px;">
        Setiap Engine Scope akan ditampilkan sebagai container terpisah. Engine lama tetap dipertahankan; pisahkan beberapa scope dengan koma atau garis miring.
    </small>
    <form method="POST">
        <?= csrf_field() ?>
        <div class="grid">
            <div>
                <label>Pilih PIC yang Akan Diedit</label>
                <select name="pic_id" id="edit_pic_select" required>
                    <option value="">-- Pilih PIC --</option>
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
                <label>Nama PIC</label>
                <input type="text" name="pic_name" id="edit_pic_name" required>
            </div>
            <div>
                <label>Engine Scope Baru (Ditambahkan)</label>
                <input type="text" name="engine_scope" id="edit_pic_engine" placeholder="Kosongkan jika tidak menambah engine baru">
            </div>
            <div style="display:flex; align-items:center; gap:8px; padding-top:16px;">
                <input type="checkbox" name="is_active" id="edit_pic_active" value="1" style="width:auto;" checked>
                <label for="edit_pic_active" style="margin:0;">PIC Aktif</label>
            </div>
            <div style="grid-column: span 2; display:flex; align-items:flex-end;">
                <button type="submit" name="update_pic" class="btn-send">Simpan Perubahan PIC</button>
            </div>
        </div>
        <div style="margin-top:8px; font-size:12px; color:#475569;">
            Daftar Engine Scope PIC saat ini: <strong id="edit_pic_current_engine">-</strong>
        </div>
    </form>
</div>

<div class="card">
    <h2>4. Reset Password Akun User (Admin)</h2>
    <form method="POST">
        <?= csrf_field() ?>
        <div class="grid">
            <div>
                <label>Pilih Akun User</label>
                <select name="target_email" required>
                    <option value="">-- Pilih Akun --</option>
                    <?php foreach ($users_list as $ul): ?>
                        <option value="<?= htmlspecialchars($ul['email'], ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($ul['name']) ?> (<?= htmlspecialchars($ul['role']) ?> — <?= htmlspecialchars($ul['email']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Password Baru (Min. 6 karakter)</label>
                <input type="text" name="new_password" required placeholder="Masukkan password baru">
            </div>
            <div style="display:flex; align-items:flex-end;">
                <button type="submit" name="reset_user_password" class="btn-logout">Reset Password</button>
            </div>
        </div>
    </form>
</div>

<div class="card">
    <h2>Daftar PIC Terdaftar</h2>
    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Maskapai</th>
                <th>Nama PIC</th>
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
                        <span class="badge" style="background:#dcfce7; color:#166534;">Aktif</span>
                    <?php else: ?>
                        <span class="badge" style="background:#fee2e2; color:#991b1b;">Nonaktif</span>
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
