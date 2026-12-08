<?php
require_once "Config/db.php";
require_once "Config/auth.php";
require_once "Config/security.php";
require_once "Config/eo_scope.php";
require_login();

$user = current_user();
if (($user['role'] ?? '') !== 'admin') {
    header("Location: landing.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit("Invalid security token. Please reload the page.");
}

$message = "";
$error = "";

$norm = function (string $value): string {
    return function_exists('mb_strtolower')
        ? mb_strtolower(trim($value), 'UTF-8')
        : strtolower(trim($value));
};

$engine_key = function (int $customer_id, string $engine) use ($norm): string {
    return $customer_id . '||' . $norm($engine);
};

// Customer dengan nama maskapai sama dipetakan ke satu ID utama.
$customers = [];
$name_to_canon_id = [];

$cust_q = $conn->query("
    SELECT MIN(id) AS id, company_name
    FROM customers
    GROUP BY LOWER(TRIM(company_name))
    ORDER BY company_name ASC
");

if ($cust_q) {
    while ($c = $cust_q->fetch_assoc()) {
        $customers[] = [
            'id' => (int)$c['id'],
            'company_name' => (string)$c['company_name']
        ];

        $name_to_canon_id[$norm((string)$c['company_name'])] = (int)$c['id'];
    }
}

$row_to_canon_id = [];

$all_cust_q = $conn->query("SELECT id, company_name");

if ($all_cust_q) {
    while ($ac = $all_cust_q->fetch_assoc()) {
        $key = $norm((string)$ac['company_name']);

        if (isset($name_to_canon_id[$key])) {
            $row_to_canon_id[(int)$ac['id']] = $name_to_canon_id[$key];
        }
    }
}

// Mengambil seluruh data PIC.
$load_pic_rows = function () use ($conn, $row_to_canon_id): array {
    $rows = [];

    $q = $conn->query("
        SELECT id, customer_id, pic_name, engine_scope, is_active
        FROM customer_pics
        ORDER BY pic_name ASC, id ASC
    ");

    if ($q) {
        while ($p = $q->fetch_assoc()) {
            $raw_customer_id = (int)$p['customer_id'];
            $canonical_id = $row_to_canon_id[$raw_customer_id] ?? $raw_customer_id;

            $rows[] = [
                'id' => (int)$p['id'],
                'customer_id' => $canonical_id,
                'pic_name' => (string)$p['pic_name'],
                'engine_scope' => trim((string)($p['engine_scope'] ?? '')),
                'is_active' => (int)($p['is_active'] ?? 1)
            ];
        }
    }

    return $rows;
};

// Mengambil seluruh penugasan EO yang masih aktif.
$load_active_assignments = function () use ($conn, $row_to_canon_id): array {
    $rows = [];

    $q = $conn->query("
        SELECT
            ea.id,
            ea.user_id,
            ea.customer_id,
            ea.customer_pic_id,
            ea.engine_scope,
            cp.engine_scope AS pic_engine_scope
        FROM eo_assignments ea
        LEFT JOIN customer_pics cp
            ON cp.id = ea.customer_pic_id
        WHERE ea.is_active = 1
    ");

    if ($q) {
        while ($a = $q->fetch_assoc()) {
            $raw_customer_id = (int)$a['customer_id'];
            $canonical_id = $row_to_canon_id[$raw_customer_id] ?? $raw_customer_id;

            $engines = eo_parse_engines((string)($a['engine_scope'] ?? ''));

            if (empty($engines)) {
                $engines = eo_parse_engines((string)($a['pic_engine_scope'] ?? ''));
            }

            $rows[] = [
                'id' => (int)$a['id'],
                'user_id' => (int)$a['user_id'],
                'customer_id' => $canonical_id,
                'customer_pic_id' => !empty($a['customer_pic_id'])
                    ? (int)$a['customer_pic_id']
                    : 0,
                'engines' => $engines
            ];
        }
    }

    return $rows;
};

// Validasi benturan penugasan berdasarkan Engine,
// bukan berdasarkan PIC.
//
// Dengan demikian satu PIC boleh memiliki beberapa EO
// selama Engine yang ditugaskan berbeda.
$find_conflict = function (
    int $customer_id,
    int $pic_id,
    string $engine,
    int $exclude_assignment_id = 0
) use ($load_active_assignments, $engine_key): array {

    $active = $load_active_assignments();

    $requested_engine_key = $engine_key($customer_id, $engine);

    foreach ($active as $a) {

        if ((int)$a['id'] === $exclude_assignment_id) {
            continue;
        }

        if ((int)$a['customer_id'] !== $customer_id) {
            continue;
        }

        foreach ($a['engines'] as $assigned_engine) {

            if (
                $engine_key($customer_id, (string)$assigned_engine)
                === $requested_engine_key
            ) {
                return [
                    'type' => 'engine',
                    'assignment_id' => (int)$a['id']
                ];
            }
        }
    }

    return [];
};

$pic_rows = $load_pic_rows();

// ======================================================
// 1. MEMBUAT AKUN GMF STAFF / EO
// ======================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_eo_account'])) {

    $eo_name = trim($_POST['eo_name'] ?? '');
    $eo_email = trim($_POST['eo_email'] ?? '');
    $eo_pass = (string)($_POST['eo_password'] ?? '');

    if (
        $eo_name === '' ||
        !filter_var($eo_email, FILTER_VALIDATE_EMAIL) ||
        strlen($eo_pass) < 6
    ) {
        $error = "Please enter a name, a valid email address, and a password of at least 6 characters.";

    } else {

        $cek = $conn->prepare("
            SELECT id
            FROM users
            WHERE email = ?
            LIMIT 1
        ");

        if (!$cek) {

            $error = "Query failed: " . htmlspecialchars($conn->error);

        } else {

            $cek->bind_param("s", $eo_email);
            $cek->execute();

            if ($cek->get_result()->num_rows > 0) {

                $error = "This email address is already registered in the system.";

            } else {

                $hash = password_hash($eo_pass, PASSWORD_DEFAULT);
                $role_value = 'gmf_staff';

                $ins = $conn->prepare("
                    INSERT INTO users (name, email, password, role)
                    VALUES (?, ?, ?, ?)
                ");

                if (!$ins) {

                    $error = "Failed to prepare account insertion: " . htmlspecialchars($conn->error);

                } else {

                    $ins->bind_param(
                        "ssss",
                        $eo_name,
                        $eo_email,
                        $hash,
                        $role_value
                    );

                    if ($ins->execute()) {
                        $message = "GMF Staff / EO account created successfully.";
                    } else {
                        $error = "Failed to save account: " . htmlspecialchars($ins->error);
                    }

                    $ins->close();
                }
            }

            $cek->close();
        }
    }
}

// ======================================================
// 2. AKTIF / NONAKTIF PENUGASAN
// ======================================================

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['toggle_assign']) &&
    ctype_digit((string)$_POST['toggle_assign'])
) {

    $aid = (int)$_POST['toggle_assign'];

    $q = $conn->prepare("
        SELECT
            id,
            customer_id,
            customer_pic_id,
            engine_scope,
            is_active
        FROM eo_assignments
        WHERE id = ?
        LIMIT 1
    ");

    if ($q) {

        $q->bind_param("i", $aid);
        $q->execute();

        $assignment = $q->get_result()->fetch_assoc();

        $q->close();

        if (!$assignment) {

            $error = "Assignment not found.";

        } elseif ((int)$assignment['is_active'] === 1) {

            $off = $conn->prepare("
                UPDATE eo_assignments
                SET is_active = 0
                WHERE id = ?
                AND is_active = 1
            ");

            if ($off) {

                $off->bind_param("i", $aid);

                if ($off->execute()) {

                    $message = "Assignment #" . $aid .
                        " has been deactivated. The PIC and Engine can be selected again.";

                } else {

                    $error = "Failed to deactivate assignment.";
                }

                $off->close();
            }

        } else {

            $raw_cid = (int)$assignment['customer_id'];

            $canonical_cid = $row_to_canon_id[$raw_cid] ?? $raw_cid;

            $pic_id = !empty($assignment['customer_pic_id'])
                ? (int)$assignment['customer_pic_id']
                : 0;

            $engines = eo_parse_engines(
                (string)($assignment['engine_scope'] ?? '')
            );

            $engine = $engines[0] ?? '';

            $conflict = [];

            foreach ($engines as $assigned_engine) {

                $conflict = $find_conflict(
                    $canonical_cid,
                    0,
                    (string)$assigned_engine,
                    $aid
                );

                if (!empty($conflict)) {
                    break;
                }
            }

            if (!empty($conflict)) {

                $error = "One of the Engines in this assignment already has an active EO in another assignment.";

            } else {

                $on = $conn->prepare("
                    UPDATE eo_assignments
                    SET is_active = 1
                    WHERE id = ?
                    AND is_active = 0
                ");

                if ($on) {

                    $on->bind_param("i", $aid);

                    if ($on->execute()) {
                        $message = "Assignment #" . $aid . " has been reactivated.";
                    } else {
                        $error = "Failed to reactivate assignment.";
                    }

                    $on->close();
                }
            }
        }
    }
}

// ======================================================
// 3. MENYIMPAN PENUGASAN EO BARU
// ======================================================

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['save_eo_assignment'])
) {

    $eo_user_id = (int)($_POST['user_id'] ?? 0);

    $customer_id = (int)($_POST['customer_id'] ?? 0);

    $pic_id = !empty($_POST['customer_pic_id'])
        ? (int)$_POST['customer_pic_id']
        : 0;

    $engine_scope = trim((string)($_POST['engine_scope'] ?? ''));

    $category = trim((string)($_POST['category'] ?? ''));

    $selected_engines = eo_parse_engines($engine_scope);

    // Satu penugasan hanya untuk satu Engine.
    $engine_scope = (count($selected_engines) === 1)
        ? $selected_engines[0]
        : '';

    $cat_val = in_array(
        $category,
        ['PO Procurement', 'SubCon', 'Execution & Finding'],
        true
    ) ? $category : null;

    // Validasi akun EO.
    $role_check = $conn->prepare("
        SELECT id
        FROM users
        WHERE id = ?
        AND role = 'gmf_staff'
        LIMIT 1
    ");

    $selected_user_is_gmf = false;

    if ($role_check && $eo_user_id > 0) {

        $role_check->bind_param("i", $eo_user_id);
        $role_check->execute();

        $selected_user_is_gmf = (
            $role_check->get_result()->num_rows === 1
        );

        $role_check->close();
    }

    // Validasi customer.
    $customer_exists = false;

    foreach ($customers as $customer) {

        if ((int)$customer['id'] === $customer_id) {

            $customer_exists = true;
            break;
        }
    }

    // Validasi PIC berdasarkan customer.
    $pic_row = null;

    if ($pic_id > 0) {

        foreach ($pic_rows as $p) {

            if (
                (int)$p['id'] === $pic_id &&
                (int)$p['customer_id'] === $customer_id
            ) {

                $pic_row = $p;
                break;
            }
        }
    }

    if (
        !$selected_user_is_gmf ||
        !$customer_exists ||
        $engine_scope === ''
    ) {

        $error = "Select a GMF Staff / EO account, an airline, and one valid Engine Scope.";

    } elseif (
        $pic_id > 0 &&
        (!$pic_row || (int)$pic_row['is_active'] !== 1)
    ) {

        $error = "The PIC is invalid, inactive, or does not belong to the selected airline.";

    } elseif (
        $pic_id > 0 &&
        !in_array(
            $norm($engine_scope),
            array_map(
                $norm,
                eo_parse_engines((string)$pic_row['engine_scope'])
            ),
            true
        )
    ) {

        $error = "The selected Engine is not included in this PIC’s Engine Scope.";

    } else {

        // PENTING:
        // Pemeriksaan benturan hanya berdasarkan Engine.
        // PIC yang sama boleh memiliki beberapa penugasan EO
        // selama Engine yang ditugaskan berbeda.

        $conflict = $find_conflict(
            $customer_id,
            $pic_id,
            $engine_scope
        );

        if (!empty($conflict)) {

            $error = "This Engine already has an active EO. Deactivate its previous assignment before assigning a new EO.";

        } else {

            $pic_value = ($pic_id > 0) ? $pic_id : null;

            $stmt = $conn->prepare("
                INSERT INTO eo_assignments
                    (
                        user_id,
                        customer_id,
                        customer_pic_id,
                        engine_scope,
                        category,
                        can_access_all_customers,
                        is_active
                    )
                VALUES (?, ?, ?, ?, ?, 0, 1)
            ");

            if (!$stmt) {

                $error = "Failed to prepare assignment: " .
                    htmlspecialchars($conn->error);

            } else {

                $stmt->bind_param(
                    "iiiss",
                    $eo_user_id,
                    $customer_id,
                    $pic_value,
                    $engine_scope,
                    $cat_val
                );

                if ($stmt->execute()) {

                    $message = "GMF Staff / EO scope saved successfully. This Engine is now locked against assignment to another EO. The PIC can still be assigned to a different Engine.";

                } else {

                    $error = "Failed to save assignment: " .
                        htmlspecialchars($stmt->error);
                }

                $stmt->close();
            }
        }
    }
}

// ======================================================
// 4. MEMUAT ULANG PENUGASAN AKTIF
// ======================================================

$active_assignments = $load_active_assignments();

$assigned_engine_keys = [];

foreach ($active_assignments as $a) {

    foreach ($a['engines'] as $engine) {

        $assigned_engine_keys[
            $engine_key(
                (int)$a['customer_id'],
                (string)$engine
            )
        ] = true;
    }
}

// ======================================================
// 5. MEMBUAT DAFTAR PIC DAN ENGINE YANG TERSEDIA
// ======================================================

$engines_by_customer = [];
$pics_by_customer = [];
$pic_engine_options = [];

foreach ($pic_rows as $p) {

    if ((int)$p['is_active'] !== 1) {
        continue;
    }

    $cid = (int)$p['customer_id'];

    $pic_engines = eo_parse_engines(
        (string)$p['engine_scope']
    );

    $free_pic_engines = [];

    foreach ($pic_engines as $engine) {

        $key = $engine_key($cid, $engine);

        // Hanya Engine yang sudah ditugaskan yang disembunyikan.
        // PIC tidak otomatis disembunyikan hanya karena salah satu
        // Engine miliknya sudah mendapatkan EO.

        if (isset($assigned_engine_keys[$key])) {
            continue;
        }

        $free_pic_engines[] = $engine;

        $engines_by_customer[$cid][$norm($engine)] = $engine;
    }

    // PIC tetap muncul jika masih memiliki minimal satu Engine bebas.
    if (!empty($free_pic_engines)) {

        $pics_by_customer[$cid][] = [
            'id' => (int)$p['id'],
            'pic_name' => $p['pic_name'],
            'engines' => array_values($free_pic_engines)
        ];

        $pic_engine_options[(int)$p['id']] =
            array_values($free_pic_engines);
    }
}

// Mengubah daftar Engine menjadi array biasa.
foreach ($engines_by_customer as $cid => $engine_map) {

    $engines_by_customer[$cid] = array_values($engine_map);
}

// ======================================================
// 6. MEMUAT DAFTAR AKUN EO
// ======================================================

$eo_users = [];

$eo_q = $conn->query("
    SELECT id, name, email
    FROM users
    WHERE role = 'gmf_staff'
    ORDER BY name ASC
");

if ($eo_q) {

    while ($u = $eo_q->fetch_assoc()) {
        $eo_users[] = $u;
    }
}

// ======================================================
// 7. MEMUAT DAFTAR SELURUH PENUGASAN
// ======================================================

$assignments = $conn->query("
    SELECT
        ea.*,
        u.name AS eo_name,
        u.email AS eo_email,
        c.company_name,
        cp.pic_name,
        cp.engine_scope AS pic_engine
    FROM eo_assignments ea
    JOIN users u
        ON ea.user_id = u.id
    JOIN customers c
        ON ea.customer_id = c.id
    LEFT JOIN customer_pics cp
        ON ea.customer_pic_id = cp.id
    ORDER BY u.name ASC, ea.id DESC
");

require_once "Partials/header.php";
?>

<?php if ($message): ?>

<div class="card" style="background:#dcfce7;color:#166534;padding:12px;">
    <?= htmlspecialchars($message) ?>
</div>

<?php endif; ?>

<?php if ($error): ?>

<div class="card" style="background:#fee2e2;color:#991b1b;padding:12px;">
    <?= htmlspecialchars($error) ?>
</div>

<?php endif; ?>


<!-- ==================================================
     1. TAMBAH AKUN GMF STAFF / EO
=================================================== -->

<div class="card">

    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;gap:10px;flex-wrap:wrap;">

        <h2 style="margin:0;">
            1. Add GMF Staff / EO Account
        </h2>

        <a href="index.php" class="btn btn-primary">
            &larr; Back to Ticket List
        </a>

    </div>

    <form method="POST">

        <?= csrf_field() ?>

        <div class="grid">

            <div>
                <label>GMF Staff / EO Name</label>

                <input
                    type="text"
                    name="eo_name"
                    required
                    placeholder="Example: Raka GMF"
                >
            </div>

            <div>
                <label>GMF Staff / EO Login Email</label>

                <input
                    type="email"
                    name="eo_email"
                    required
                    placeholder="Example: raka.eo@gmf.local"
                >
            </div>

            <div>
                <label>Initial Password (Min. 6 characters)</label>

                <input
                    type="password"
                    name="eo_password"
                    required
                    minlength="6"
                    value="123456"
                >
            </div>

        </div>

        <br>

        <button
            type="submit"
            name="add_eo_account"
            class="btn-approve"
        >
            + Create GMF Staff / EO Account
        </button>

    </form>

</div>


<!-- ==================================================
     2. ATUR SCOPE PENUGASAN
=================================================== -->

<div class="card">

    <h2 style="margin-top:0;">
        2. Configure GMF Staff / EO Assignment Scope
    </h2>

    <p style="font-size:13px;color:#475569;margin-top:-4px;">

        Each Engine can have only one active EO assignment.
        A PIC can have multiple Engines, and each Engine
        can be assigned to a different EO.

    </p>

    <form method="POST">

        <?= csrf_field() ?>

        <div class="grid">

            <div>

                <label>GMF Staff / EO Account</label>

                <select name="user_id" required>

                    <option value="">
                        -- Select GMF Staff / EO Account --
                    </option>

                    <?php foreach ($eo_users as $eu): ?>

                        <option value="<?= (int)$eu['id'] ?>">

                            <?= htmlspecialchars($eu['name']) ?>
                            (<?= htmlspecialchars($eu['email']) ?>)

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <div>

                <label>Airline / Customer</label>

                <select
                    name="customer_id"
                    id="eo_customer_select"
                    required
                >

                    <option value="">
                        -- Select Airline --
                    </option>

                    <?php foreach ($customers as $c): ?>

                        <option value="<?= (int)$c['id'] ?>">

                            <?= htmlspecialchars($c['company_name']) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <div>

                <label>Customer PIC (Optional)</label>

                <select
                    name="customer_pic_id"
                    id="eo_pic_select"
                >

                    <option value="">
                        -- Select a PIC with available Engines --
                    </option>

                </select>

            </div>


            <div>

                <label>Engine Scope</label>

                <select
                    name="engine_scope"
                    id="eo_engine_select"
                    required
                >

                    <option value="">
                        -- Select an unassigned Engine --
                    </option>

                </select>

            </div>


            <div>

                <label>Category (Optional)</label>

                <select name="category">

                    <option value="">
                        -- All Categories --
                    </option>

                    <option value="PO Procurement">
                        PO Procurement
                    </option>

                    <option value="SubCon">
                        SubCon
                    </option>

                    <option value="Execution & Finding">
                        Execution &amp; Finding
                    </option>

                </select>

            </div>

        </div>

        <br>

        <button
            type="submit"
            name="save_eo_assignment"
            class="btn-primary"
        >
            + Save GMF Staff / EO Scope
        </button>

    </form>

</div>


<!-- ==================================================
     3. DAFTAR AKUN GMF STAFF / EO
=================================================== -->

<div class="card">

    <h2>
        GMF Staff / EO Account List
    </h2>

    <table>

        <thead>

            <tr>
                <th>ID</th>
                <th>GMF Staff / EO Name</th>
                <th>Email Login</th>
            </tr>

        </thead>

        <tbody>

        <?php if (empty($eo_users)): ?>

            <tr>
                <td colspan="3">
                    No GMF Staff / EO accounts have been registered.
                </td>
            </tr>

        <?php else: ?>

            <?php foreach ($eo_users as $eu): ?>

                <tr>

                    <td>
                        <?= (int)$eu['id'] ?>
                    </td>

                    <td>
                        <strong>
                            <?= htmlspecialchars($eu['name']) ?>
                        </strong>
                    </td>

                    <td>
                        <?= htmlspecialchars($eu['email']) ?>
                    </td>

                </tr>

            <?php endforeach; ?>

        <?php endif; ?>

        </tbody>

    </table>

</div>


<!-- ==================================================
     4. DAFTAR SCOPE GMF STAFF / EO
=================================================== -->

<div class="card">

    <h2>
        GMF Staff / EO Scope List
    </h2>

    <table>

        <thead>

            <tr>

                <th>GMF Staff / EO</th>
                <th>Airline / Customer</th>
                <th>PIC Scope</th>
                <th>Engine Scope</th>
                <th>Category</th>
                <th>Status</th>
                <th>Action</th>

            </tr>

        </thead>

        <tbody>

        <?php if ($assignments): ?>

            <?php while ($a = $assignments->fetch_assoc()): ?>

                <tr>

                    <td>

                        <strong>
                            <?= htmlspecialchars($a['eo_name']) ?>
                        </strong>

                        <br>

                        <small>
                            <?= htmlspecialchars($a['eo_email']) ?>
                        </small>

                    </td>


                    <td>

                        <strong>
                            <?= htmlspecialchars($a['company_name']) ?>
                        </strong>

                    </td>


                    <td>

                        <?php if (!empty($a['pic_name'])): ?>

                            <?= htmlspecialchars($a['pic_name']) ?>

                            <?php if (!empty($a['pic_engine'])): ?>

                                <br>

                                <small>
                                    (<?= htmlspecialchars($a['pic_engine']) ?>)
                                </small>

                            <?php endif; ?>

                        <?php else: ?>

                            <small style="color:#6b7280;">
                                All PICs within Engine Scope
                            </small>

                        <?php endif; ?>

                    </td>


                    <td>

                        <?= htmlspecialchars(
                            $a['engine_scope'] ?: 'All Engines'
                        ) ?>

                    </td>


                    <td>

                        <?= htmlspecialchars(
                            $a['category'] ?: 'All Categories'
                        ) ?>

                    </td>


                    <td>

                        <?php if ((int)$a['is_active'] === 1): ?>

                            <span
                                class="badge"
                                style="background:#dcfce7;color:#166534;"
                            >
                                Active
                            </span>

                        <?php else: ?>

                            <span
                                class="badge"
                                style="background:#fee2e2;color:#991b1b;"
                            >
                                Inactive
                            </span>

                        <?php endif; ?>

                    </td>


                    <td>

                        <form method="POST" style="margin:0;">

                            <?= csrf_field() ?>

                            <input
                                type="hidden"
                                name="toggle_assign"
                                value="<?= (int)$a['id'] ?>"
                            >

                            <button
                                type="submit"
                                class="btn btn-send"
                                style="font-size:12px;"
                            >

                                <?= (
                                    (int)$a['is_active'] === 1
                                ) ? 'Deactivate' : 'Activate' ?>

                            </button>

                        </form>

                    </td>

                </tr>

            <?php endwhile; ?>

        <?php else: ?>

            <tr>

                <td colspan="7">
                    No GMF Staff / EO assignment scopes are available.
                </td>

            </tr>

        <?php endif; ?>

        </tbody>

    </table>

</div>


<!-- ==================================================
     5. JAVASCRIPT DROPDOWN PIC DAN ENGINE
=================================================== -->

<script>

const eoPicsByCustomer = <?= json_encode(
    $pics_by_customer,
    JSON_UNESCAPED_UNICODE |
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_AMP |
    JSON_HEX_QUOT
) ?>;

const eoEnginesByCustomer = <?= json_encode(
    $engines_by_customer,
    JSON_UNESCAPED_UNICODE |
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_AMP |
    JSON_HEX_QUOT
) ?>;


const eoPicSelect = document.getElementById('eo_pic_select');

const eoCustomerSelect = document.getElementById('eo_customer_select');

const eoEngineSelect = document.getElementById('eo_engine_select');


// Membuat option dropdown.
function addOption(select, value, label) {

    const option = document.createElement('option');

    option.value = value;

    option.textContent = label;

    select.appendChild(option);
}


// Menampilkan Engine berdasarkan PIC yang dipilih.
function renderEngineOptions(customerId, selectedPicId = '') {

    eoEngineSelect.innerHTML = '';

    addOption(
        eoEngineSelect,
        '',
        '-- Select an unassigned Engine --'
    );

    let engines = eoEnginesByCustomer[customerId] || [];


    // Jika PIC dipilih, tampilkan hanya Engine milik PIC tersebut.
    if (selectedPicId) {

        const pic = (eoPicsByCustomer[customerId] || []).find(
            item => String(item.id) === String(selectedPicId)
        );

        engines = pic ? pic.engines : [];

    }


    engines.forEach(engine => {

        addOption(
            eoEngineSelect,
            engine,
            engine
        );

    });

}


// Menampilkan seluruh PIC yang masih memiliki Engine tersedia.
function renderPicOptions(customerId) {

    eoPicSelect.innerHTML = '';

    addOption(
        eoPicSelect,
        '',
        '-- Optional PIC --'
    );

    const pics = eoPicsByCustomer[customerId] || [];


    pics.forEach(pic => {

        addOption(
            eoPicSelect,
            pic.id,
            pic.pic_name
        );

    });


    // Jika PIC belum dipilih, tampilkan Engine yang tersedia
    // dari seluruh PIC dalam maskapai tersebut.
    renderEngineOptions(customerId);

}


// Ketika maskapai berubah.
eoCustomerSelect.addEventListener('change', function () {

    renderPicOptions(this.value);

});


// Ketika PIC berubah.
eoPicSelect.addEventListener('change', function () {

    renderEngineOptions(
        eoCustomerSelect.value,
        this.value
    );

});

</script>


<?php require_once "Partials/footer.php"; ?>
