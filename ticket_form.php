<?php
require_once "Config/db.php";
require_once "Config/auth.php";
require_once "Config/security.php";
require_once "Config/eo_scope.php";
require_once "Config/storage.php";

require_login();

$user = current_user();
$role = $user['role'] ?? '';
$is_admin = ($role === 'admin');

/*
 * Semua akun GMF non-admin menggunakan hak akses berbasis assignment aktif.
 * Istilah EO dan Staff GMF Internal pada data dummy tidak membedakan
 * model akses; hanya Admin yang memiliki akses keseluruhan.
 */
$is_gmf_eo = false;
if ($role === 'gmf_staff') {
    $eo_check = $conn->prepare("
        SELECT id
        FROM eo_assignments
        WHERE user_id = ? AND is_active = 1
        LIMIT 1
    ");

    if (!$eo_check) {
        // Gagal memeriksa assignment: tutup akses dengan menerapkan filter EO.
        error_log('Failed to check EO assignment: ' . $conn->error);
        $is_gmf_eo = true;
    } else {
        $eo_user_id = (int)($user['id'] ?? 0);
        $eo_check->bind_param('i', $eo_user_id);
        if (!$eo_check->execute()) {
            error_log('Failed to run EO assignment check: ' . $eo_check->error);
            $is_gmf_eo = true;
        } else {
            $eo_check_result = $eo_check->get_result();
            $is_gmf_eo = ($eo_check_result && $eo_check_result->num_rows > 0);
        }
        $eo_check->close();
    }
}
$actor_label = ($user['name'] ?? 'User') . " (" . $role . ")";

if (!$is_admin && !$is_gmf_eo) {
    header("Location: landing.php");
    exit;
}

$allowed_categories = [
    'PO Procurement',
    'SubCon',
    'Execution & Finding'
];

$category = trim($_GET['category'] ?? ($_POST['category'] ?? 'PO Procurement'));

if (!in_array($category, $allowed_categories, true)) {
    $category = 'PO Procurement';
}

/*
|--------------------------------------------------------------------------
| HELPER UPLOAD FILE
|--------------------------------------------------------------------------
*/

$handle_upload = function (string $field_name, string &$err_msg) use ($conn): ?string {
    if (
        empty($_FILES[$field_name]) ||
        ($_FILES[$field_name]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE
    ) {
        return null;
    }

    if (($_FILES[$field_name]['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        $err_msg = "An error occurred while uploading the file.";
        return null;
    }

    $max_size = storage_max_bytes();

    if ((int)$_FILES[$field_name]['size'] > $max_size) {
        $err_msg = "Maximum file size is " . storage_max_label() . ".";
        return null;
    }

    $allowed_ext = [
        'pdf',
        'jpg',
        'jpeg',
        'png',
        'doc',
        'docx',
        'xls',
        'xlsx'
    ];

    $original_name = (string)($_FILES[$field_name]['name'] ?? '');
    $extension = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

    if (!in_array($extension, $allowed_ext, true)) {
        $err_msg = "File format is not allowed.";
        return null;
    }

    // Disk container tidak permanen: lampiran disimpan di database (lihat Config/storage.php).
    $filename = "ticket_" . bin2hex(random_bytes(6)) . "_" . time() . "." . $extension;

    if (!storage_save_upload($conn, $_FILES[$field_name]['tmp_name'], $filename, (int)(current_user()['id'] ?? 0) ?: null)) {
        $err_msg = "Failed to save the attachment. Please try again or contact the Admin.";
        return null;
    }

    return $filename;
};

/*
|--------------------------------------------------------------------------
| AMBIL ASSIGNMENT EO
|--------------------------------------------------------------------------
*/

$eo_scopes = [];
$eo_customer_ids = [];

if ($is_gmf_eo) {
    $eo_scopes = get_eo_scopes(
        $conn,
        (int)$user['id'],
        $category
    );

    foreach ($eo_scopes as $scope) {
        $customer_id_scope = (int)($scope['customer_id'] ?? 0);

        if ($customer_id_scope > 0) {
            $eo_customer_ids[$customer_id_scope] = true;
        }
    }
}

/*
|--------------------------------------------------------------------------
| AMBIL DATA CUSTOMER
|--------------------------------------------------------------------------
*/

$customers = [];

$customer_query = $conn->query("
    SELECT id, company_name
    FROM customers
    ORDER BY company_name ASC
");

if ($customer_query) {
    while ($row = $customer_query->fetch_assoc()) {
        $customer_id_row = (int)$row['id'];

        if (
            $is_gmf_eo &&
            !isset($eo_customer_ids[$customer_id_row])
        ) {
            continue;
        }

        $customers[] = $row;
    }
}

/*
|--------------------------------------------------------------------------
| AMBIL CUSTOMER PIC
|--------------------------------------------------------------------------
| EO hanya melihat PIC yang sesuai dengan assignment aktif.
|--------------------------------------------------------------------------
*/

$pics = [];

$pic_query = $conn->query("
    SELECT
        id,
        customer_id,
        pic_name,
        engine_scope
    FROM customer_pics
    WHERE is_active = 1
    ORDER BY pic_name ASC
");

if ($pic_query) {
    while ($pic = $pic_query->fetch_assoc()) {
        $pic_id = (int)$pic['id'];
        $pic_customer_id = (int)$pic['customer_id'];
        $pic_engine_scope = (string)($pic['engine_scope'] ?? '');

        if ($is_gmf_eo) {
            $allowed = false;
            foreach (eo_parse_engines($pic_engine_scope) as $one_engine_scope) {
                if (eo_can_use_customer_and_engine(
                    $eo_scopes,
                    $pic_customer_id,
                    $one_engine_scope,
                    $pic_id
                )) {
                    $allowed = true;
                    break;
                }
            }

            if (!$allowed) {
                continue;
            }
        }

        $pics[] = $pic;
    }
}

$error_msg = '';
$success_msg = '';
$engine_on_hold_warning = false;

/*
|--------------------------------------------------------------------------
| PROSES SUBMIT TIKET
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {

        $error_msg = "Invalid security token. Please reload the page.";

    } else {

        $category = trim($_POST['category'] ?? 'PO Procurement');

        if (!in_array($category, $allowed_categories, true)) {
            $category = 'PO Procurement';
            $error_msg = "Invalid ticket category.";
        }

        $customer_id = (int)($_POST['customer_id'] ?? 0);
        $customer_pic_id = (int)($_POST['customer_pic_id'] ?? 0);
        $selected_engine_scope = trim((string)($_POST['engine_scope'] ?? ''));

        $subject = trim($_POST['subject'] ?? '');
        $description = trim($_POST['description'] ?? '');

        $part_number = trim($_POST['part_number'] ?? '');
        $serial_number = trim($_POST['serial_number'] ?? '');

        $estimated_cost = (float)($_POST['estimated_cost'] ?? 0);
        $add_tat_days = max(0, (int)($_POST['additional_tat_days'] ?? 0));

        /*
        |--------------------------------------------------------------------------
        | FIELD PO PROCUREMENT
        |--------------------------------------------------------------------------
        */

        $part_on_pn = trim($_POST['part_on_pn'] ?? '');
        $part_on_sn = trim($_POST['part_on_sn'] ?? '');

        $part_off_pn = trim($_POST['part_off_pn'] ?? '');
        $part_off_sn = trim($_POST['part_off_sn'] ?? '');

        $part_condition = trim($_POST['part_condition'] ?? '');

        $contract_raw = trim($_POST['contract_status'] ?? '');

        $contract_status = in_array(
            $contract_raw,
            ['NTE', 'NPPA'],
            true
        ) ? $contract_raw : '';

        /*
        |--------------------------------------------------------------------------
        | FIELD SUBCON
        |--------------------------------------------------------------------------
        */

        $vendor_name = trim($_POST['vendor_name'] ?? '');

        $review_raw = trim($_POST['contract_review_status'] ?? '');

        $contract_review_status = in_array(
            $review_raw,
            ['Under Contract Review', 'Approved'],
            true
        ) ? $review_raw : '';

        /*
        |--------------------------------------------------------------------------
        | FIELD EXECUTION & FINDING
        |--------------------------------------------------------------------------
        */

        $change_scenario = trim($_POST['change_scenario'] ?? '');

        /*
        |--------------------------------------------------------------------------
        | VALIDASI INPUT
        |--------------------------------------------------------------------------
        */

        if ($error_msg === '') {

            if ($customer_id <= 0) {
                $error_msg = "Customer is required.";
            } elseif ($customer_pic_id <= 0) {
                $error_msg = "Customer PIC is required.";
            } elseif ($selected_engine_scope === '') {
                $error_msg = "Engine Scope is required.";
            } elseif ($subject === '') {
                $error_msg = "Ticket subject is required.";
            } elseif ($description === '') {
                $error_msg = "Ticket description is required.";
            } elseif ($estimated_cost < 0) {
                $error_msg = "Estimated Cost cannot be negative.";
            } elseif (
                $category === 'PO Procurement' &&
                $contract_status === ''
            ) {
                $error_msg = "Select the contract status: NTE or NPPA.";
            } elseif (
                $category === 'SubCon' &&
                $contract_review_status === ''
            ) {
                $error_msg = "Select the Contract Review status.";
            }
        }

        /*
        |--------------------------------------------------------------------------
        | VALIDASI CUSTOMER PIC
        |--------------------------------------------------------------------------
        */

        $pic_engine_scope = '';

        if ($error_msg === '') {

            $stmt_pic = $conn->prepare("
                SELECT id, customer_id, engine_scope
                FROM customer_pics
                WHERE id = ?
                  AND customer_id = ?
                  AND is_active = 1
                LIMIT 1
            ");

            if (!$stmt_pic) {

                $error_msg = "Failed to validate the Customer PIC.";

            } else {

                $stmt_pic->bind_param(
                    "ii",
                    $customer_pic_id,
                    $customer_id
                );

                $stmt_pic->execute();

                $pic_data = $stmt_pic->get_result()->fetch_assoc();

                $stmt_pic->close();

                if (!$pic_data) {

                    $error_msg = "The Customer PIC is not valid for the selected Customer.";

                } else {

                    $pic_engine_scope = (string)($pic_data['engine_scope'] ?? '');
                    if (!in_array(eo_normalize_scope($selected_engine_scope), array_map('eo_normalize_scope', eo_parse_engines($pic_engine_scope)), true)) {
                        $error_msg = "The selected Engine Scope is not registered for that Customer PIC.";
                    }
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | VALIDASI PENUGASAN EO
        |--------------------------------------------------------------------------
        */

        if ($error_msg === '' && $is_gmf_eo) {

            $eo_scopes = get_eo_scopes(
                $conn,
                (int)$user['id'],
                $category
            );

            $eo_allowed = eo_can_use_customer_and_engine(
                $eo_scopes,
                $customer_id,
                $selected_engine_scope,
                $customer_pic_id
            );

            if (!$eo_allowed) {
                $error_msg = "The Customer PIC or engine is not part of your EO assignment for the {$category} category.";
            }
        }

        /*
        |--------------------------------------------------------------------------
        | VALIDASI STATUS MESIN
        |--------------------------------------------------------------------------
        | Closed: tiket baru diblokir.
        | On Hold: tiket tetap boleh dibuat, tetapi pengguna diberi peringatan.
        */

        if ($error_msg === '') {
            $status_stmt = $conn->prepare("SELECT engine_status FROM engine_projects
                WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) LIMIT 1");
            if ($status_stmt) {
                $status_stmt->bind_param('iis', $customer_id, $customer_pic_id, $selected_engine_scope);
                $status_stmt->execute();
                $status_row = $status_stmt->get_result()->fetch_assoc();
                $status_stmt->close();
                $selected_engine_status = trim((string)($status_row['engine_status'] ?? 'Open'));
                if ($selected_engine_status === 'Closed') {
                    $error_msg = 'The engine is Closed. New tickets cannot be created until the engine is reopened.';
                } elseif ($selected_engine_status === 'On Hold') {
                    $engine_on_hold_warning = true;
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | OTOMATIS MENGHUBUNGKAN TICKET DENGAN GATE YANG SEDANG AKTIF
        |--------------------------------------------------------------------------
        | Gate tidak dipilih manual. Sistem mengambil Gate Active dari
        | Customer, PIC, dan Engine Scope yang sudah lolos validasi di atas.
        */

        $active_gate_id = null;

        if ($error_msg === '') {

            $gate_stmt = $conn->prepare("
                SELECT id
                FROM engine_tat_items
                WHERE customer_id = ?
                  AND customer_pic_id = ?
                  AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?))
                  AND gate_status = 'Active'
                ORDER BY actual_start DESC, id DESC
                LIMIT 1
            ");

            if (!$gate_stmt) {
                error_log('Failed to prepare the Active Gate lookup: ' . $conn->error);
                $error_msg = 'The system failed to check the running Gate.';
            } else {
                $gate_stmt->bind_param('iis', $customer_id, $customer_pic_id, $selected_engine_scope);

                if (!$gate_stmt->execute()) {
                    error_log('Failed to run the Active Gate lookup: ' . $gate_stmt->error);
                    $error_msg = 'The system failed to check the running Gate.';
                } else {
                    $active_gate = $gate_stmt->get_result()->fetch_assoc();
                    if ($active_gate) {
                        $active_gate_id = (int)$active_gate['id'];
                    }
                }

                $gate_stmt->close();
            }

            if ($error_msg === '' && $add_tat_days > 0 && $active_gate_id === null) {
                $error_msg = 'Additional TAT can only be requested when there is an Active Gate on this Engine Scope.';
            }
        }

        /*
        |--------------------------------------------------------------------------
        | SUSUN PART ON / PART OFF
        |--------------------------------------------------------------------------
        */

        $on_parts = [];

        if ($part_on_pn !== '') {
            $on_parts[] = "PN: {$part_on_pn}";
        }

        if ($part_on_sn !== '') {
            $on_parts[] = "SN: {$part_on_sn}";
        }

        $off_parts = [];

        if ($part_off_pn !== '') {
            $off_parts[] = "PN: {$part_off_pn}";
        }

        if ($part_off_sn !== '') {
            $off_parts[] = "SN: {$part_off_sn}";
        }

        $part_on_off_text = '';

        if ($category === 'PO Procurement') {

            $on_str = !empty($on_parts)
                ? implode(" | ", $on_parts)
                : "-";

            $off_str = !empty($off_parts)
                ? implode(" | ", $off_parts)
                : "-";

            $part_on_off_text = "Part On ({$on_str}) || Part Off ({$off_str})";

            if ($part_number === '' && $part_on_pn !== '') {
                $part_number = $part_on_pn;
            }

            if ($serial_number === '' && $part_on_sn !== '') {
                $serial_number = $part_on_sn;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | UPLOAD FILE
        |--------------------------------------------------------------------------
        */

        $upload_err = '';

        $evidence_doc_file = null;
        $technical_doc_file = null;

        if ($error_msg === '' && $category === 'PO Procurement') {

            $evidence_doc_file = $handle_upload(
                'evidence_doc',
                $upload_err
            );

            if ($upload_err !== '') {
                $error_msg = $upload_err;
            }
        }

        if ($error_msg === '' && $category === 'SubCon') {

            $technical_doc_file = $handle_upload(
                'technical_attach_doc',
                $upload_err
            );

            if ($upload_err !== '') {
                $error_msg = $upload_err;
            }
        }

        $legacy_attach = $evidence_doc_file ?: $technical_doc_file;

        /*
        |--------------------------------------------------------------------------
        | SIMPAN TIKET
        |--------------------------------------------------------------------------
        */

        if ($error_msg === '') {

            $ticket_number = "TKT-" .
                date("Ymd") . "-" .
                strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));

            $flow_stage = "2. GMF Internal Review";

            $created_by = (int)$user['id'];

            $pic_val = $customer_pic_id;

            $cols = [
                'ticket_number',
                'customer_id',
                'customer_pic_id',
                'engine_scope',
                'gate_id',
                'created_by_user_id',
                'category',
                'subject',
                'description',
                'part_number',
                'serial_number',
                'part_on_off',
                'part_condition',
                'contract_status',
                'vendor_name',
                'change_scenario',
                'estimated_cost',
                'additional_tat_days',
                'attachment_file',
                'flow_stage'
            ];

            $vals = [
                $ticket_number,
                $customer_id,
                $pic_val,
                $selected_engine_scope,
                $active_gate_id,
                $created_by,
                $category,
                $subject,
                $description,
                $part_number,
                $serial_number,
                $part_on_off_text,
                $part_condition,
                $contract_status,
                $vendor_name,
                $change_scenario,
                $estimated_cost,
                $add_tat_days,
                $legacy_attach,
                $flow_stage
            ];

            $extra_map = [
                'part_on_pn' => $part_on_pn,
                'part_on_sn' => $part_on_sn,
                'part_off_pn' => $part_off_pn,
                'part_off_sn' => $part_off_sn,
                'evidence_doc' => $evidence_doc_file,
                'contract_review_status' => $contract_review_status,
                'technical_attach_doc' => $technical_doc_file
            ];

            foreach ($extra_map as $column => $value) {
                $cols[] = $column;
                $vals[] = $value;
            }

            $bind_types = '';

            foreach ($vals as $value) {

                if (is_int($value) || $value === null) {
                    $bind_types .= 'i';
                } elseif (is_float($value)) {
                    $bind_types .= 'd';
                } else {
                    $bind_types .= 's';
                }
            }

            $placeholders = implode(
                ', ',
                array_fill(0, count($cols), '?')
            );

            $sql_insert = "
                INSERT INTO crm_tickets
                (" . implode(', ', $cols) . ")
                VALUES ({$placeholders})
            ";

            $stmt_insert = $conn->prepare($sql_insert);

            if (!$stmt_insert) {

                $error_msg = "Failed to prepare the ticket query: " . $conn->error;

            } else {

                $stmt_insert->bind_param(
                    $bind_types,
                    ...$vals
                );

                if ($stmt_insert->execute()) {

                    $new_ticket_id = (int)$stmt_insert->insert_id;

                    $stmt_insert->close();

                

                    $log_note = "{$category} ticket created ({$ticket_number})";

                    if ($category === 'PO Procurement') {
                        $log_note .= " | Contract: {$contract_status}";
                    }

                    if ($category === 'SubCon') {
                        $log_note .= " | Contract Review: {$contract_review_status}";
                    }

                    $log_stmt = $conn->prepare("
                        INSERT INTO ticket_logs
                        (
                            ticket_id,
                            stage_changed_to,
                            action_note,
                            updated_by
                        )
                        VALUES (?, ?, ?, ?)
                    ");

                    if ($log_stmt) {

                        $log_stmt->bind_param(
                            "isss",
                            $new_ticket_id,
                            $flow_stage,
                            $log_note,
                            $actor_label
                        );

                        $log_stmt->execute();
                        $log_stmt->close();
                    }

                    header(
                        "Location: index.php?customer_id=" .
                        $customer_id .
                        "&created=1" .
                        ($engine_on_hold_warning ? "&engine_on_hold=1" : "")
                    );

                    exit;

                } else {

                    $error_msg = "Failed to save the ticket: " . $stmt_insert->error;

                    $stmt_insert->close();
                }
            }
        }
    }
}

require_once "Partials/header.php";
?>

<div class="card">

    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">

        <div>
            <h2 style="margin:0 0 4px 0;">
                Ticket Submission Form — <?= htmlspecialchars($category) ?>
            </h2>

            <small style="color:#64748b;">
                Choose a work category to create a new ticket.
            </small>
        </div>

        <a href="ticketing_portal.php" class="btn btn-primary">
            &larr; Back to Ticket List
        </a>

    </div>

    <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px;">

        <?php foreach ($allowed_categories as $cat_opt): ?>

            <a
                href="ticket_form.php?category=<?= urlencode($cat_opt) ?>"
                class="btn <?= $category === $cat_opt ? 'btn-primary' : '' ?>"
                style="<?= $category === $cat_opt ? '' : 'background:#e2e8f0; color:#0f172a;' ?>"
            >
                <?= htmlspecialchars($cat_opt) ?>
            </a>

        <?php endforeach; ?>

    </div>

    <?php if ($error_msg !== ''): ?>

        <div style="background:#fee2e2; color:#991b1b; padding:12px; border-radius:8px; margin-bottom:14px;">
            <?= htmlspecialchars($error_msg) ?>
        </div>

    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data">

        <?= csrf_field() ?>

        <input
            type="hidden"
            name="category"
            value="<?= htmlspecialchars($category) ?>"
        >

        <div class="grid" style="grid-template-columns:1fr 1fr; gap:12px;">

            <div>

                <label>Customer / Airline *</label>

                <select
                    id="customer_select"
                    name="customer_id"
                    required
                    onchange="filterPicsByCustomer()"
                >

                    <option value="">-- Select Customer --</option>

                    <?php foreach ($customers as $c): ?>

                        <option
                            value="<?= (int)$c['id'] ?>"
                            <?= ((int)($_POST['customer_id'] ?? 0) === (int)$c['id']) ? 'selected' : '' ?>
                        >
                            <?= htmlspecialchars($c['company_name']) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <div>

                <label>Customer PIC *</label>

                <select
                    id="pic_select"
                    name="customer_pic_id"
                    required
                    onchange="showSelectedEngine()"
                >


                    <option value="">-- Select Customer PIC --</option>

                    <?php foreach ($pics as $p): ?>

                        <option
                            value="<?= (int)$p['id'] ?>"
                            data-customer="<?= (int)$p['customer_id'] ?>"
                            data-engine="<?= htmlspecialchars($p['engine_scope'] ?? '', ENT_QUOTES) ?>"
                            <?= ((int)($_POST['customer_pic_id'] ?? 0) === (int)$p['id']) ? 'selected' : '' ?>
                        >
                            <?= htmlspecialchars($p['pic_name']) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <label style="display:block; margin-top:10px;">Engine Scope *</label>
                <select id="engine_scope_select" name="engine_scope" required>
                    <option value="">-- Select Engine Scope --</option>
                </select>
                <small id="engine_info" style="display:block; margin-top:6px; color:#64748b;">Select a PIC first.</small>

            </div>

        </div>

        <div class="grid" style="grid-template-columns:2fr 1fr 1fr; gap:12px; margin-top:12px;">

            <div>

                <label>Subject / Ticket Summary *</label>

                <input
                    type="text"
                    name="subject"
                    required
                    value="<?= htmlspecialchars($_POST['subject'] ?? '') ?>"
                    placeholder="Short summary of the request..."
                >

            </div>

            <div>

                <label>Estimated Cost ($)</label>

                <input
                    type="number"
                    step="0.01"
                    min="0"
                    name="estimated_cost"
                    value="<?= htmlspecialchars($_POST['estimated_cost'] ?? '0') ?>"
                >

            </div>

            <div>

                <label>Additional TAT (Days)</label>

                <input
                    type="number"
                    min="0"
                    name="additional_tat_days"
                    value="<?= htmlspecialchars($_POST['additional_tat_days'] ?? '0') ?>"
                >

            </div>

        </div>

        <?php if ($category === 'PO Procurement'): ?>

            <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px; margin-top:14px;">

                <h3 style="margin:0 0 10px 0; font-size:15px;">
                    Detail PO Procurement
                </h3>

                <div class="grid" style="grid-template-columns:1fr 1fr; gap:14px;">

                    <div style="background:#fff; border:1px solid #cbd5e1; border-radius:8px; padding:12px;">

                        <strong style="display:block; margin-bottom:8px; color:#0369a1;">
                            Part On
                        </strong>

                        <label>Part On — Part Number (PN)</label>

                        <input
                            type="text"
                            name="part_on_pn"
                            value="<?= htmlspecialchars($_POST['part_on_pn'] ?? '') ?>"
                            placeholder="e.g. 3051234-01"
                        >

                        <label style="margin-top:8px;">
                            Part On — Serial Number (SN)
                        </label>

                        <input
                            type="text"
                            name="part_on_sn"
                            value="<?= htmlspecialchars($_POST['part_on_sn'] ?? '') ?>"
                            placeholder="e.g. SN-ON-001"
                        >

                    </div>

                    <div style="background:#fff; border:1px solid #cbd5e1; border-radius:8px; padding:12px;">

                        <strong style="display:block; margin-bottom:8px; color:#b45309;">
                            Part Off
                        </strong>

                        <label>Part Off — Part Number (PN)</label>

                        <input
                            type="text"
                            name="part_off_pn"
                            value="<?= htmlspecialchars($_POST['part_off_pn'] ?? '') ?>"
                            placeholder="e.g. 3051234-01"
                        >

                        <label style="margin-top:8px;">
                            Part Off — Serial Number (SN)
                        </label>

                        <input
                            type="text"
                            name="part_off_sn"
                            value="<?= htmlspecialchars($_POST['part_off_sn'] ?? '') ?>"
                            placeholder="e.g. SN-OFF-001"
                        >

                    </div>

                </div>

                <div class="grid" style="grid-template-columns:1fr 1fr 1fr; gap:12px; margin-top:12px;">

                    <div>

                        <label>Part Condition</label>

                        <input
                            type="text"
                            name="part_condition"
                            value="<?= htmlspecialchars($_POST['part_condition'] ?? '') ?>"
                            placeholder="New / OHC / SV"
                        >

                    </div>

                    <div>

                        <label>COS &amp; Status Contract *</label>

                        <select name="contract_status" required>

                            <option value="">-- Select NTE / NPPA --</option>

                            <option value="NTE" <?= (($_POST['contract_status'] ?? '') === 'NTE') ? 'selected' : '' ?>>
                                NTE
                            </option>

                            <option value="NPPA" <?= (($_POST['contract_status'] ?? '') === 'NPPA') ? 'selected' : '' ?>>
                                NPPA
                            </option>

                        </select>

                    </div>

                    <div>

                        <label>Attach Evidence Doc</label>

                        <input
                            type="file"
                            name="evidence_doc"
                            accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx"
                        >

                    </div>

                </div>

            </div>

        <?php elseif ($category === 'SubCon'): ?>

            <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px; margin-top:14px;">

                <h3 style="margin:0 0 10px 0; font-size:15px;">
                    Detail SubCon Repair
                </h3>

                <div class="grid" style="grid-template-columns:1fr 1fr; gap:12px;">

                    <div>

                        <label>Part Number (PN)</label>

                        <input
                            type="text"
                            name="part_number"
                            value="<?= htmlspecialchars($_POST['part_number'] ?? '') ?>"
                            placeholder="Part number"
                        >

                    </div>

                    <div>

                        <label>Serial Number (SN)</label>

                        <input
                            type="text"
                            name="serial_number"
                            value="<?= htmlspecialchars($_POST['serial_number'] ?? '') ?>"
                            placeholder="Serial number"
                        >

                    </div>

                </div>

                <div class="grid" style="grid-template-columns:1fr 1fr 1fr; gap:12px; margin-top:12px;">

                    <div>

                        <label>Vendor / Workshop</label>

                        <input
                            type="text"
                            name="vendor_name"
                            value="<?= htmlspecialchars($_POST['vendor_name'] ?? '') ?>"
                            placeholder="SubCon vendor name"
                        >

                    </div>

                    <div>

                        <label>Status per Contract Review *</label>

                        <select name="contract_review_status" required>

                            <option value="">-- Select Review Status --</option>

                            <option value="Under Contract Review" <?= (($_POST['contract_review_status'] ?? '') === 'Under Contract Review') ? 'selected' : '' ?>>
                                Under Contract Review
                            </option>

                            <option value="Approved" <?= (($_POST['contract_review_status'] ?? '') === 'Approved') ? 'selected' : '' ?>>
                                Approved
                            </option>

                        </select>

                    </div>

                    <div>

                        <label>Technical Attach Doc</label>

                        <input
                            type="file"
                            name="technical_attach_doc"
                            accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx"
                        >

                    </div>

                </div>

            </div>

        <?php else: ?>

            <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px; margin-top:14px;">

                <h3 style="margin:0 0 10px 0; font-size:15px;">
                    Detail Execution &amp; Finding
                </h3>

                <div class="grid" style="grid-template-columns:1fr 1fr 1fr; gap:12px;">

                    <div>

                        <label>Part Number (PN)</label>

                        <input
                            type="text"
                            name="part_number"
                            value="<?= htmlspecialchars($_POST['part_number'] ?? '') ?>"
                            placeholder="Related part number"
                        >

                    </div>

                    <div>

                        <label>Serial Number (SN)</label>

                        <input
                            type="text"
                            name="serial_number"
                            value="<?= htmlspecialchars($_POST['serial_number'] ?? '') ?>"
                            placeholder="Related serial number"
                        >

                    </div>

                    <div>

                        <label>Change Scenario (WS / TAT / Cost)</label>

                        <input
                            type="text"
                            name="change_scenario"
                            value="<?= htmlspecialchars($_POST['change_scenario'] ?? '') ?>"
                            placeholder="e.g. Add Workscope + TAT"
                        >

                    </div>

                </div>

            </div>

        <?php endif; ?>

        <div style="margin-top:14px;">

            <label>Description / Technical Details *</label>

            <textarea
                name="description"
                rows="4"
                required
                placeholder="Describe the finding details, procurement/subcon needs, or technical notes..."
            ><?= htmlspecialchars($_POST['description'] ?? '') ?></textarea>

        </div>

        <div style="margin-top:16px;">

            <button type="submit" class="btn btn-primary">
                Save &amp; Submit Ticket
            </button>

        </div>

    </form>

</div>

<script>
function filterPicsByCustomer() {

    const customerElement = document.getElementById('customer_select');
    const picElement = document.getElementById('pic_select');

    if (!customerElement || !picElement) {
        return;
    }

    const selectedCustomer = customerElement.value;
    let selectedIsValid = false;

    for (const option of picElement.options) {

        if (option.value === '') {
            continue;
        }

        const optionCustomer = option.getAttribute('data-customer') || '';

        const isMatch = (
            selectedCustomer !== '' &&
            optionCustomer === selectedCustomer
        );

        option.hidden = !isMatch;

        if (isMatch && option.selected) {
            selectedIsValid = true;
        }
    }

    if (!selectedIsValid) {
        picElement.value = '';
    }

    showSelectedEngine();
}

function showSelectedEngine() {
    const picElement = document.getElementById('pic_select');
    const engineElement = document.getElementById('engine_scope_select');
    const infoElement = document.getElementById('engine_info');
    if (!picElement || !engineElement || !infoElement) return;

    const selectedOption = picElement.options[picElement.selectedIndex];
    const previousValue = engineElement.value;
    engineElement.innerHTML = '<option value="">-- Select Engine Scope --</option>';
    if (!selectedOption || !selectedOption.value) {
        infoElement.textContent = 'Select a PIC first.';
        return;
    }

    const raw = selectedOption.getAttribute('data-engine') || '';
    const engines = raw.trim().toLowerCase() === 'general / unassigned engine'
        ? ['General / Unassigned Engine']
        : raw.split(/[\/,;|]+/).map(v => v.trim()).filter(Boolean);
    const unique = [...new Map(engines.map(v => [v.toLowerCase(), v])).values()];
    unique.forEach(engine => {
        const option = document.createElement('option');
        option.value = engine;
        option.textContent = engine;
        if (engine.toLowerCase() === previousValue.toLowerCase() || engine.toLowerCase() === <?= json_encode(strtolower((string)($_POST['engine_scope'] ?? ''))) ?>) option.selected = true;
        engineElement.appendChild(option);
    });
    infoElement.textContent = unique.length ? 'Select one of the Engine Scopes owned by this PIC.' : 'Engine Scope has not been set.';
}

document.addEventListener('DOMContentLoaded', function () {

    filterPicsByCustomer();
    showSelectedEngine();

});
</script>

<?php require_once "Partials/footer.php"; ?>
