<?php
require_once "Config/db.php";
require_once "Config/auth.php";
require_once "Config/security.php";
require_once "Config/eo_scope.php";
require_once "Config/notify.php";
require_once "Config/storage.php";
require_login();

$user        = current_user();
$role        = $user['role'] ?? '';
$is_admin    = ($role === 'admin');
$is_gmf_eo   = ($role === 'gmf_staff');
$is_customer = ($role === 'customer');
$can_edit    = ($is_admin || $is_gmf_eo);
$actor_label = ($user['name'] ?? 'User') . " (" . $role . ")";

$engine_scope     = trim($_GET['engine'] ?? '');
$customer_id      = isset($_GET['customer_id']) && is_numeric($_GET['customer_id']) ? (int)$_GET['customer_id'] : 0;
// Container engine = customer + PIC + engine scope. Setiap PIC memiliki container sendiri.
$customer_pic_id  = isset($_GET['pic_id']) && is_numeric($_GET['pic_id']) ? (int)$_GET['pic_id'] : 0;
$active_tab       = trim($_GET['tab'] ?? 'work_center_diary');
$selected_gate_id = isset($_GET['gate_id']) && is_numeric($_GET['gate_id']) ? (int)$_GET['gate_id'] : 0;

$allowed_tabs = [
    'tat_items',
    'work_center_diary',
    'project_management',
    'llp_replacement',
    'workscope',
    'action_customer',
    'action_internal',
];
if (!in_array($active_tab, $allowed_tabs, true)) {
    $active_tab = 'tat_items';
}

if ($is_customer && !empty($user['customer_id'])) {
    $customer_id = (int)$user['customer_id'];
    // Akun Customer hanya boleh membuka container milik PIC-nya sendiri.
    $customer_pic_id = (int)($user['customer_pic_id'] ?? 0);
}

if ($customer_id <= 0 || $engine_scope === '') {
    header("Location: landing.php");
    exit;
}

// PIC pada URL harus benar-benar milik customer tersebut. pic_id = 0 hanya sah untuk customer
// yang belum memiliki PIC sama sekali (container "tanpa PIC", hanya admin).
if ($customer_pic_id > 0) {
    $q_pic_chk = $conn->prepare("SELECT id FROM customer_pics WHERE id = ? AND customer_id = ? LIMIT 1");
    $pic_valid = false;
    if ($q_pic_chk) {
        $q_pic_chk->bind_param('ii', $customer_pic_id, $customer_id);
        $q_pic_chk->execute();
        $pic_valid = (bool)$q_pic_chk->get_result()->fetch_assoc();
        $q_pic_chk->close();
    }
    if (!$pic_valid) {
        header("Location: landing.php");
        exit;
    }
} elseif (!$is_admin) {
    header("Location: landing.php");
    exit;
}

// Semua akun GMF non-admin hanya dapat membuka engine yang ada pada assignment aktifnya.
// Pembukaan container memvalidasi customer + PIC + engine terhadap assignment aktifnya.
$gmf_scopes = [];
if ($is_gmf_eo) {
    $gmf_scopes = get_eo_scopes($conn, (int)$user['id']);
    $eo_allowed = eo_can_use_customer_and_engine($gmf_scopes, $customer_id, $engine_scope, $customer_pic_id);
    if (!$eo_allowed) {
        header("Location: landing.php");
        exit;
    }
}

// Ambil nama maskapai
$company_name = '-';
$q_cust = $conn->prepare("SELECT company_name FROM customers WHERE id = ? LIMIT 1");
if ($q_cust) {
    $q_cust->bind_param("i", $customer_id);
    $q_cust->execute();
    $rc = $q_cust->get_result()->fetch_assoc();
    if ($rc) {
        $company_name = $rc['company_name'];
    }
    $q_cust->close();
}

// Nama PIC pemilik container ini (untuk ditampilkan).
$pic_name = '';
if ($customer_pic_id > 0) {
    $q_picn = $conn->prepare("SELECT pic_name FROM customer_pics WHERE id = ? LIMIT 1");
    if ($q_picn) {
        $q_picn->bind_param("i", $customer_pic_id);
        $q_picn->execute();
        $pic_name = (string)(($q_picn->get_result()->fetch_assoc())['pic_name'] ?? '');
        $q_picn->close();
    }
}

// Skema mengikuti crm_mro_ticketing.sql + migrasi_perbaikan.sql (engine_tat_items.actual_end, FK, CHECK,
// UNIQUE 1 gate Active per engine). Tidak ada lagi deteksi SHOW TABLES/COLUMNS: bila skema belum dimigrasi,
// error SQL akan tampil jelas, bukan fitur yang diam-diam mati.

$today_ymd = date('Y-m-d');

// Validasi tanggal ketat (Y-m-d). Menolak kosong, '0000-00-00', tanggal mustahil, dan tahun < 2000.
$clean_date = function ($raw): ?string {
    $raw = trim((string)$raw);
    if ($raw === '') {
        return null;
    }
    $dt  = DateTime::createFromFormat('!Y-m-d', $raw);
    $err = DateTime::getLastErrors();
    if (!$dt || ($err && ($err['warning_count'] > 0 || $err['error_count'] > 0))) {
        return null;
    }
    if ((int)$dt->format('Y') < 2000) {
        return null;
    }
    return $dt->format('Y-m-d');
};

// Durasi INKLUSIF: hari mulai dihitung hari ke-1. Konsisten dengan Plan End = Plan Start + (hari - 1).
$days_incl = function (?string $start, ?string $end): int {
    if (!$start || !$end) {
        return 0;
    }
    $a = DateTime::createFromFormat('!Y-m-d', $start);
    $b = DateTime::createFromFormat('!Y-m-d', $end);
    if (!$a || !$b || $b < $a) {
        return 0;
    }
    return (int)$a->diff($b)->days + 1;
};

$calc_plan_end = function ($plan_start, $plan_days) use ($clean_date) {
    $ps = $clean_date($plan_start);
    if ($ps === null) {
        return null;
    }
    $days = max(1, (int)$plan_days);
    return date('Y-m-d', strtotime($ps . ' +' . ($days - 1) . ' days'));
};

$write_gate_log = function ($tat_id, $type, $detail, $reason = '') use ($conn, $actor_label) {
    if ($tat_id <= 0) {
        return;
    }
    $ins = $conn->prepare("INSERT INTO engine_gate_logs (tat_item_id, action_type, detail_note, reason_note, actor_name) VALUES (?, ?, ?, ?, ?)");
    if ($ins) {
        $ins->bind_param("issss", $tat_id, $type, $detail, $reason, $actor_label);
        $ins->execute();
        $ins->close();
    }
};

// Actual TAT dihitung dengan mengecualikan semua hari kalender saat engine berstatus On Hold.
// Interval hold memakai [hold_started_on, resumed_on): tanggal mulai Hold tidak dihitung,
// sedangkan tanggal Resume kembali dihitung sebagai hari kerja TAT.
$calc_effective_days = function ($actual_start, $actual_end) use (
    $days_incl,
    $clean_date,
    $today_ymd,
    $conn,
    $customer_id,
    $customer_pic_id,
    $engine_scope
): int {
    $start = $clean_date($actual_start);
    $end = $clean_date($actual_end);
    if ($start === null || $end === null || $end < $start) {
        return 0;
    }

    $total_days = $days_incl($start, $end);
    $gate_end_exclusive = date('Y-m-d', strtotime($end . ' +1 day'));
    $today_end_exclusive = date('Y-m-d', strtotime($today_ymd . ' +1 day'));
    $paused_days = 0;

    $q = $conn->prepare("
        SELECT hold_started_on, resumed_on
        FROM engine_tat_hold_periods
        WHERE customer_id = ?
          AND customer_pic_id = ?
          AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?))
          AND hold_started_on IS NOT NULL
        ORDER BY hold_started_on ASC, id ASC
    ");
    if ($q) {
        $q->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
        if ($q->execute()) {
            $result = $q->get_result();
            $ranges = [];
            while ($hold = $result->fetch_assoc()) {
                $hold_start = $clean_date($hold['hold_started_on'] ?? '');
                $hold_end_exclusive = !empty($hold['resumed_on'])
                    ? $clean_date($hold['resumed_on'])
                    : $today_end_exclusive;

                if ($hold_start === null || $hold_end_exclusive === null) {
                    continue;
                }

                $overlap_start = ($hold_start > $start) ? $hold_start : $start;
                $overlap_end = ($hold_end_exclusive < $gate_end_exclusive)
                    ? $hold_end_exclusive
                    : $gate_end_exclusive;

                if ($overlap_end > $overlap_start) {
                    $ranges[] = [$overlap_start, $overlap_end];
                }
            }
            $q->close();

            // Gabungkan interval yang bersinggungan agar tidak ada hari Hold terpotong ganda.
            usort($ranges, function ($a, $b) {
                return strcmp($a[0], $b[0]);
            });
            $merged = [];
            foreach ($ranges as $range) {
                $last_index = count($merged) - 1;
                if ($last_index >= 0 && $range[0] <= $merged[$last_index][1]) {
                    if ($range[1] > $merged[$last_index][1]) {
                        $merged[$last_index][1] = $range[1];
                    }
                } else {
                    $merged[] = $range;
                }
            }

            foreach ($merged as $range) {
                $a = DateTime::createFromFormat('!Y-m-d', $range[0]);
                $b = DateTime::createFromFormat('!Y-m-d', $range[1]);
                if ($a && $b && $b > $a) {
                    $paused_days += (int)$a->diff($b)->days;
                }
            }
        } else {
            $q->close();
            error_log('Failed to read On Hold TAT periods: ' . $q->error);
        }
    } else {
        error_log('Failed to prepare reading On Hold TAT periods: ' . $conn->error);
    }

    return max(0, $total_days - $paused_days);
};

$calc_running_days = function ($actual_start) use ($calc_effective_days, $today_ymd) {
    return $calc_effective_days($actual_start, $today_ymd);
};

// Status keseluruhan mesin (Open / On Hold / Closed).
$fetch_engine_status = function () use ($conn, $customer_id, $customer_pic_id, $engine_scope): string {
    $q = $conn->prepare("SELECT engine_status FROM engine_projects WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) LIMIT 1");
    if (!$q) {
        return 'Open';
    }
    $q->bind_param("iis", $customer_id, $customer_pic_id, $engine_scope);
    $q->execute();
    $r = $q->get_result()->fetch_assoc();
    $q->close();
    $status = trim((string)($r['engine_status'] ?? 'Open'));
    return in_array($status, ['Open', 'On Hold', 'Closed'], true) ? $status : 'Open';
};

$write_engine_status_log = function (string $old_status, string $new_status, string $reason) use ($conn, $customer_id, $customer_pic_id, $engine_scope, $user, $actor_label): void {
    $log = $conn->prepare("INSERT INTO engine_status_history
        (customer_id, customer_pic_id, engine_scope, previous_status, new_status, reason, changed_by_user_id, changed_by_name)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    if ($log) {
        $uid = (int)($user['id'] ?? 0);
        $log->bind_param("iissssis", $customer_id, $customer_pic_id, $engine_scope, $old_status, $new_status, $reason, $uid, $actor_label);
        $ok_log = $log->execute();
        $log->close();
        if ($ok_log) {
            notify_engine_status($conn, $customer_id, $engine_scope, $old_status, $new_status, $customer_pic_id);
        }
    }
};

// Validasi bahwa Customer PIC yang sedang login memang ditugaskan pada engine ini.
$customer_pic_can_access_engine = function () use ($conn, $user, $customer_id, $customer_pic_id, $engine_scope): bool {
    if (($user['role'] ?? '') !== 'customer' || (int)($user['customer_id'] ?? 0) !== $customer_id || (int)($user['customer_pic_id'] ?? 0) <= 0) {
        return false;
    }
    // Container dipisah per PIC: hanya PIC pemilik container yang boleh bertindak.
    if ((int)$user['customer_pic_id'] !== $customer_pic_id) {
        return false;
    }
    $q = $conn->prepare("SELECT engine_scope FROM customer_pics WHERE id = ? AND customer_id = ? LIMIT 1");
    if (!$q) return false;
    $pic_id = (int)$user['customer_pic_id'];
    $q->bind_param('ii', $pic_id, $customer_id);
    $q->execute();
    $row = $q->get_result()->fetch_assoc();
    $q->close();
    if (!$row) return false;
    foreach (eo_parse_engines((string)($row['engine_scope'] ?? '')) as $assigned_engine) {
        if (strcasecmp(trim($assigned_engine), trim($engine_scope)) === 0) return true;
    }
    return false;
};

// Ambil 1 gate, dibatasi customer + engine yang sedang dibuka (tidak bisa menyentuh gate engine lain).
$load_gate = function (int $gid) use ($conn, $customer_id, $customer_pic_id, $engine_scope): ?array {
    if ($gid <= 0) {
        return null;
    }
    $q = $conn->prepare("SELECT * FROM engine_tat_items WHERE id = ? AND customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) LIMIT 1");
    if (!$q) {
        return null;
    }
    $q->bind_param("iiis", $gid, $customer_id, $customer_pic_id, $engine_scope);
    $q->execute();
    $row = $q->get_result()->fetch_assoc();
    $q->close();
    return $row ?: null;
};

$flash_msg = "";
$flash_err = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $flash_err = "Invalid security token. Please reload the page.";
    } else {
        $form_action = $_POST['form_action'] ?? '';

        // 1. Tambah Rencana Gate di TAT Items
        if ($form_action === 'add_gate_plan' && $can_edit) {
            $gate_name    = trim($_POST['gate_name'] ?? '');
            $plan_start   = $clean_date($_POST['plan_start'] ?? '');
            $plan_days    = max(1, (int)($_POST['plan_days'] ?? 1));
            $actual_raw   = trim($_POST['actual_start'] ?? '');
            $actual_start = $clean_date($actual_raw);

            if ($gate_name === '' || $plan_start === null) {
                $flash_err = "Gate/work name and a valid Plan Start date are required.";
            } elseif ($actual_raw !== '' && $actual_start === null) {
                $flash_err = "Invalid Actual Start format.";
            } elseif ($actual_start !== null && $actual_start > $today_ymd) {
                $flash_err = "Actual Start cannot be in the future. Use Plan Start for future schedules, then start the gate on that day.";
            } elseif ($fetch_engine_status() !== 'Open') {
                $blocked_status = $fetch_engine_status();
                $flash_err = "The engine status is currently {$blocked_status}. New gates cannot be added until the engine status returns to Open.";
            } else {
                $plan_end_date = $calc_plan_end($plan_start, $plan_days);

                $has_active = false;
                if ($actual_start !== null) {
                    $chk_act = $conn->prepare("SELECT id FROM engine_tat_items WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) AND gate_status = 'Active' LIMIT 1");
                    if ($chk_act) {
                        $chk_act->bind_param("iis", $customer_id, $customer_pic_id, $engine_scope);
                        $chk_act->execute();
                        $has_active = ($chk_act->get_result()->num_rows > 0);
                        $chk_act->close();
                    }
                }

                if ($has_active) {
                    $flash_err = "Cannot start a new gate because another gate is still Active on this engine (gate work must not overlap).";
                } else {
                    $g_status = ($actual_start !== null) ? 'Active' : 'Planned';
                    $act_days = ($actual_start !== null) ? $calc_running_days($actual_start) : 0;

                    // Satu INSERT statis: 10 placeholder <-> tipe "iisssissis" (customer_id, customer_pic_id, engine_scope, gate_name,
                    // plan_start, plan_days, plan_end_date, actual_start, actual_days, gate_status).
                    // (Bug lama: actual_start terikat sebagai INTEGER -> "2026-11-20" jadi 2026 -> 0000-00-00.
                    //  Kini juga dicegah di database lewat CHECK chk_tat_actual.)
                    $ins = $conn->prepare("INSERT INTO engine_tat_items
                            (customer_id, customer_pic_id, engine_scope, gate_name, plan_start, plan_days, plan_end_date, actual_start, actual_days, gate_status, is_actual_locked)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)");
                    $new_tid  = 0;
                    $ok_ins   = false;
                    $ins_err  = '';
                    $ins_errno = 0;
                    if ($ins) {
                        $ins->bind_param("iisssissis", $customer_id, $customer_pic_id, $engine_scope, $gate_name, $plan_start, $plan_days, $plan_end_date, $actual_start, $act_days, $g_status);
                        $ok_ins    = $ins->execute();
                        $new_tid   = (int)$ins->insert_id;
                        $ins_err   = $ins->error;
                        $ins_errno = $ins->errno;
                        $ins->close();
                    } else {
                        $ins_err = $conn->error;
                    }

                    if (!$ok_ins) {
                        $flash_err = ($ins_errno === 1062)
                            ? "Cannot start a new gate: there is already an Active gate on this engine (the database rejects duplicate Active gates)."
                            : "Failed to save the gate plan: " . htmlspecialchars((string)$ins_err);
                    } else {
                        $log_txt = "Plan created: {$gate_name} (Start: {$plan_start}, Plan End: {$plan_end_date}, Duration: {$plan_days} days)"
                                 . ($actual_start ? " & started immediately on {$actual_start}." : ".");
                        $write_gate_log($new_tid, 'Plan Created', $log_txt);
                        $flash_msg = "Gate plan added (Estimated finish: <strong>" . htmlspecialchars((string)$plan_end_date) . "</strong>).";
                    }
                }
            }

        // 2. Mulai Gate (Set Actual Start & Active)
        } elseif ($form_action === 'start_gate' && $can_edit) {
            $gid       = (int)($_POST['tat_item_id'] ?? 0);
            $start_new = $clean_date($_POST['actual_start'] ?? '');
            $gate      = $load_gate($gid);

            if (!$gate) {
                $flash_err = "Gate not found on this engine.";
            } elseif ($gate['gate_status'] !== 'Planned') {
                $flash_err = "Only gates with Planned status can be started (this gate: " . htmlspecialchars((string)$gate['gate_status']) . ").";
            } elseif ($start_new === null) {
                $flash_err = "A valid Actual Start date is required.";
            } elseif ($start_new > $today_ymd) {
                $flash_err = "Actual Start cannot be in the future.";
            } elseif ($fetch_engine_status() !== 'Open') {
                $blocked_status = $fetch_engine_status();
                $flash_err = "The engine status is currently {$blocked_status}. New gates cannot be started until the engine status returns to Open.";
            } else {
                $chk_act = $conn->prepare("SELECT id, gate_name FROM engine_tat_items WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) AND gate_status = 'Active' AND id <> ? LIMIT 1");
                $active_other = null;
                if ($chk_act) {
                    $chk_act->bind_param("iisi", $customer_id, $customer_pic_id, $engine_scope, $gid);
                    $chk_act->execute();
                    $active_other = $chk_act->get_result()->fetch_assoc();
                    $chk_act->close();
                }

                if ($active_other) {
                    $flash_err = "Gate <strong>" . htmlspecialchars($active_other['gate_name']) . "</strong> is still Active. Complete/close that gate before starting the next one.";
                } else {
                    $act_days = $calc_running_days($start_new);
                    $up = $conn->prepare("UPDATE engine_tat_items SET actual_start = ?, actual_days = ?, gate_status = 'Active', is_actual_locked = 0 WHERE id = ? AND customer_id = ? AND gate_status = 'Planned'");
                    if ($up) {
                        $up->bind_param("siii", $start_new, $act_days, $gid, $customer_id);
                        $ok_up    = $up->execute();
                        $up_errno = $up->errno;
                        $changed  = ($ok_up && $up->affected_rows > 0);
                        $up->close();
                        if ($changed) {
                            $write_gate_log($gid, 'Gate Started', "Gate activated with Actual Start: {$start_new} (Actual TAT is now running).");
                            $flash_msg = "Gate started. The Work Center Diary for this gate is now active and Actual TAT runs automatically.";
                            $selected_gate_id = $gid;
                        } else {
                            $flash_err = (!$ok_up && $up_errno === 1062)
                                ? "Another gate on this engine is already Active (the database rejects duplicate Active gates). Close that gate first."
                                : "The gate was not changed (it may have been started by another user).";
                        }
                    }
                }
            }

        // 3. Simpan Entri Harian Work Center Diary (Per Gate)
        } elseif ($form_action === 'save_gate_diary' && $can_edit) {
            $gid              = (int)($_POST['tat_item_id'] ?? 0);
            $diary_date       = $clean_date($_POST['diary_date'] ?? '');
            $is_holiday       = isset($_POST['is_holiday']) ? 1 : 0;
            $activity_note    = trim($_POST['activity_note'] ?? '');
            $selected_gate_id = $gid;
            $ginfo            = $load_gate($gid);
            $g_start          = $ginfo ? $clean_date($ginfo['actual_start'] ?? '') : null;

            if (!$ginfo) {
                $flash_err = "Gate not found.";
            } elseif ($ginfo['gate_status'] === 'Closed') {
                $flash_err = "The gate is already Closed, so the Work Center Diary can no longer be added to.";
            } elseif ($ginfo['gate_status'] === 'Planned') {
                $flash_err = "The gate has not started yet (still Planned). Set Actual Start before filling the Work Center Diary.";
            } elseif ($diary_date === null) {
                $flash_err = "A valid activity date is required.";
            } elseif ($diary_date > $today_ymd) {
                $flash_err = "The diary date cannot be in the future.";
            } elseif ($g_start !== null && $diary_date < $g_start) {
                $flash_err = "The diary date cannot be before the gate Actual Start (" . htmlspecialchars($g_start) . ").";
            } else {
                if ($is_holiday === 1) {
                    $activity_note = '';
                }
                $up = $conn->prepare("INSERT INTO work_center_diary (tat_item_id, customer_id, customer_pic_id, engine_scope, diary_date, is_holiday, activity_note, updated_by)
                                      VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                                      ON DUPLICATE KEY UPDATE is_holiday = VALUES(is_holiday), activity_note = VALUES(activity_note), updated_by = VALUES(updated_by)");
                if ($up) {
                    $up->bind_param("iiississ", $gid, $customer_id, $customer_pic_id, $engine_scope, $diary_date, $is_holiday, $activity_note, $actor_label);
                    $ok_d = $up->execute();
                    $up->close();
                    if ($ok_d) {
                        $desc_log = $is_holiday === 1
                            ? "{$diary_date} was marked as Holiday / Empty."
                            : "Daily note for {$diary_date} saved: " . mb_strimwidth($activity_note, 0, 120, '...');
                        $write_gate_log($gid, 'WCD Updated', $desc_log);
                        $flash_msg = "Work Center Diary for <strong>" . htmlspecialchars($diary_date) . "</strong> saved successfully.";
                    } else {
                        $flash_err = "Failed to save the Work Center Diary.";
                    }
                }
            }

        // 4. Tutup / Selesaikan Gate -> Kunci Actual TAT Final (dengan tanggal Actual End)
        } elseif ($form_action === 'close_gate' && $can_edit) {
            $gid              = (int)($_POST['tat_item_id'] ?? 0);
            $selected_gate_id = $gid;
            $gate             = $load_gate($gid);
            $end_raw          = trim($_POST['actual_end'] ?? '');
            $end_date         = ($end_raw === '') ? $today_ymd : $clean_date($end_raw);
            $g_start          = $gate ? $clean_date($gate['actual_start'] ?? '') : null;

            if (!$gate || $gate['gate_status'] !== 'Active') {
                $flash_err = "Gate not found or not in Active status.";
            } elseif ($g_start === null) {
                $flash_err = "This gate's Actual Start is invalid (corrupted legacy data). Fix it via Manual Correction before closing the gate.";
            } elseif ($end_date === null) {
                $flash_err = "Invalid Actual End date format.";
            } elseif ($end_date > $today_ymd) {
                $flash_err = "Actual End cannot be in the future.";
            } elseif ($end_date < $g_start) {
                $flash_err = "Actual End cannot be before Actual Start (" . htmlspecialchars($g_start) . ").";
            } else {
                // TAT final dihitung sampai tanggal selesai sebenarnya (bukan sampai hari tombol ditekan),
                // sehingga gate yang terlambat ditutup tidak membengkakkan Actual TAT.
                $final_days = $calc_effective_days($g_start, $end_date);
                // actual_end = tanggal selesai sebenarnya (DATE); closed_at = kapan tombol ditekan (jejak audit).
                $up = $conn->prepare("UPDATE engine_tat_items SET actual_days = ?, actual_end = ?, gate_status = 'Closed', is_actual_locked = 1, closed_at = NOW() WHERE id = ? AND customer_id = ? AND gate_status = 'Active'");
                if ($up) {
                    $up->bind_param("isii", $final_days, $end_date, $gid, $customer_id);
                    $ok_cl   = $up->execute();
                    $changed = ($ok_cl && $up->affected_rows > 0);
                    $up->close();
                    if ($changed) {
                        $plan_d   = max(1, (int)$gate['plan_days']);
                        $add_close = 0;
                        $q_add = $conn->prepare("SELECT COALESCE(SUM(additional_tat_days), 0) AS s FROM crm_tickets WHERE gate_id = ? AND flow_stage = '4. Customer Approved'");
                        if ($q_add) {
                            $q_add->bind_param('i', $gid);
                            $q_add->execute();
                            $add_close = max(0, (int)($q_add->get_result()->fetch_assoc()['s'] ?? 0));
                            $q_add->close();
                        }
                        $plan_d += $add_close;
                        $plan_lbl = $add_close > 0 ? 'revised plan' : 'plan';
                        $var    = $final_days - $plan_d;
                        $var_tx = $var > 0 ? "+{$var} days late vs {$plan_lbl}" : ($var < 0 ? abs($var) . " days earlier than {$plan_lbl}" : "exactly on {$plan_lbl}");
                        if ($add_close > 0) {
                            $var_tx .= " (" . (int)$gate['plan_days'] . " plan + {$add_close} Add. TAT days)";
                        }
                        $write_gate_log($gid, 'Gate Closed & TAT Locked', "Gate closed with Actual End {$end_date}. Actual TAT locked at {$final_days} days ({$var_tx}).");
                        $flash_msg = "Gate closed and Actual TAT locked at <strong>{$final_days} days</strong> ({$var_tx}).";
                    } else {
                        $flash_err = "The gate was not changed (it may already be closed).";
                    }
                }
            }

        // 5. Koreksi Manual Actual Start / End (Wajib Alasan + Log Audit). Actual TAT SELALU diturunkan dari tanggal.
        } elseif ($form_action === 'correct_actual_tat' && $can_edit) {
            $gid              = (int)($_POST['tat_item_id'] ?? 0);
            $edit_reason      = trim($_POST['edit_reason'] ?? '');
            $new_start        = $clean_date($_POST['new_actual_start'] ?? '');
            $new_end_raw      = trim($_POST['new_actual_end'] ?? '');
            $new_end          = $clean_date($new_end_raw);
            $selected_gate_id = $gid;
            $gate             = $load_gate($gid);

            if (!$gate || !in_array($gate['gate_status'], ['Active', 'Closed'], true)) {
                $flash_err = "Only gates with Active or Closed status can be corrected.";
            } elseif ($edit_reason === '') {
                $flash_err = "A correction reason is required to keep the audit log transparent.";
            } elseif ($new_start === null) {
                $flash_err = "A valid Actual Start date is required.";
            } elseif ($new_start > $today_ymd) {
                $flash_err = "Actual Start cannot be in the future.";
            } else {
                $is_closed_gate = ($gate['gate_status'] === 'Closed');
                $old_start = $clean_date($gate['actual_start'] ?? '');
                $old_end   = $clean_date($gate['actual_end'] ?? '');
                $old_days  = (int)$gate['actual_days'];
                $err_c     = '';

                if ($is_closed_gate) {
                    if ($new_end === null) {
                        $err_c = "A valid Actual End date is required for a Closed gate.";
                    } elseif ($new_end > $today_ymd) {
                        $err_c = "Actual End cannot be in the future.";
                    } elseif ($new_end < $new_start) {
                        $err_c = "Actual End cannot be before Actual Start.";
                    }
                }

                if ($err_c !== '') {
                    $flash_err = $err_c;
                } else {
                    if ($is_closed_gate) {
                        $new_days  = $calc_effective_days($new_start, $new_end);
                        $up = $conn->prepare("UPDATE engine_tat_items SET actual_start = ?, actual_days = ?, actual_end = ? WHERE id = ? AND customer_id = ?");
                        if ($up) {
                            $up->bind_param("sisii", $new_start, $new_days, $new_end, $gid, $customer_id);
                        }
                    } else {
                        $new_days = $calc_effective_days($new_start, $today_ymd);
                        $up = $conn->prepare("UPDATE engine_tat_items SET actual_start = ?, actual_days = ? WHERE id = ? AND customer_id = ?");
                        if ($up) {
                            $up->bind_param("siii", $new_start, $new_days, $gid, $customer_id);
                        }
                    }
                    if ($up) {
                        $ok_c = $up->execute();
                        $up->close();
                        if ($ok_c) {
                            $old_s_tx = $old_start ?: '-';
                            $detail = $is_closed_gate
                                ? "Manual Actual correction: Start ({$old_s_tx} -> {$new_start}), End (" . ($old_end ?: '-') . " -> {$new_end}), Actual TAT ({$old_days} days -> {$new_days} days)."
                                : "Manual Actual Start correction ({$old_s_tx} -> {$new_start}); running Actual TAT recalculated to {$new_days} days.";
                            $write_gate_log($gid, 'Manual Actual Correction', $detail, $edit_reason);
                            $flash_msg = "Correction saved: Actual TAT is now <strong>{$new_days} days</strong> and recorded in the Audit Log.";
                        } else {
                            $flash_err = "Failed to save the correction.";
                        }
                    }
                }
            }

        // 6. Pengajuan pembukaan kembali mesin Closed. Tidak ada perubahan langsung Closed -> Open.
        } elseif ($form_action === 'request_engine_reopen' && $is_gmf_eo) {
            $reason = trim((string)($_POST['reopen_reason'] ?? ''));
            if ($reason === '' || strlen($reason) < 10) {
                $flash_err = 'A reopen reason of at least 10 characters is required.';
            } elseif (!eo_can_use_customer_and_engine($gmf_scopes, $customer_id, $engine_scope, $customer_pic_id)) {
                $flash_err = 'You do not have an assignment for this engine.';
            } else {
                $conn->begin_transaction();
                try {
                    $lock_engine = $conn->prepare("SELECT engine_status FROM engine_projects WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) LIMIT 1 FOR UPDATE");
                    if (!$lock_engine) throw new Exception('Failed to check the engine status.');
                    $lock_engine->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
                    $lock_engine->execute();
                    $engine_row = $lock_engine->get_result()->fetch_assoc();
                    $lock_engine->close();
                    if (!$engine_row || trim((string)$engine_row['engine_status']) !== 'Closed') {
                        throw new Exception('A request can only be created while the engine status is still Closed.');
                    }

                    $pending = $conn->prepare("SELECT id FROM engine_reopen_requests WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) AND overall_status = 'Pending' LIMIT 1 FOR UPDATE");
                    if (!$pending) throw new Exception('Failed to check previous requests.');
                    $pending->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
                    $pending->execute();
                    $has_pending = $pending->get_result()->fetch_assoc();
                    $pending->close();
                    if ($has_pending) throw new Exception('There is still a reopen request awaiting approval.');

                    $insert = $conn->prepare("INSERT INTO engine_reopen_requests
                        (customer_id, customer_pic_id, engine_scope, requested_by_user_id, requested_by_name, request_reason, gmf_approval_status, customer_approval_status, overall_status)
                        VALUES (?, ?, ?, ?, ?, ?, 'Pending', 'Pending', 'Pending')");
                    if (!$insert) throw new Exception('Failed to prepare the reopen request.');
                    $requester_id = (int)$user['id'];
                    $requester_name = $actor_label;
                    $insert->bind_param('iisiss', $customer_id, $customer_pic_id, $engine_scope, $requester_id, $requester_name, $reason);
                    if (!$insert->execute()) throw new Exception('Failed to save the request: ' . $insert->error);
                    $insert->close();
                    $conn->commit();
                    $flash_msg = 'Engine reopen request created successfully. The status remains <strong>Closed</strong> until both GMF and Customer PIC approvals are complete.';
                } catch (Throwable $e) {
                    $conn->rollback();
                    $flash_err = htmlspecialchars($e->getMessage());
                }
            }

        // 7. Persetujuan GMF / Customer PIC atas pengajuan pembukaan kembali.
        } elseif ($form_action === 'review_engine_reopen') {
            $request_id = (int)($_POST['reopen_request_id'] ?? 0);
            $decision = trim((string)($_POST['reopen_decision'] ?? ''));
            $review_note = trim((string)($_POST['reopen_review_note'] ?? ''));
            if ($request_id <= 0 || !in_array($decision, ['Approved', 'Rejected'], true)) {
                $flash_err = 'Invalid approval data.';
            } else {
                $conn->begin_transaction();
                try {
                    $rq = $conn->prepare("SELECT * FROM engine_reopen_requests WHERE id = ? AND customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) LIMIT 1 FOR UPDATE");
                    if (!$rq) throw new Exception('Failed to load the request data.');
                    $rq->bind_param('iiis', $request_id, $customer_id, $customer_pic_id, $engine_scope);
                    $rq->execute();
                    $request = $rq->get_result()->fetch_assoc();
                    $rq->close();
                    if (!$request || $request['overall_status'] !== 'Pending') throw new Exception('Request not found or already processed.');

                    $reviewer_id = (int)$user['id'];
                    $reviewer_name = $actor_label;
                    $side = '';
                    if (in_array($role, ['admin', 'gmf_staff'], true)) {
                        if ($reviewer_id === (int)$request['requested_by_user_id']) throw new Exception('The requester cannot approve their own request on the GMF side.');
                        if ($role === 'gmf_staff' && !eo_can_use_customer_and_engine($gmf_scopes, $customer_id, $engine_scope, $customer_pic_id)) throw new Exception('You do not have an assignment to review this engine.');
                        if ($request['gmf_approval_status'] !== 'Pending') throw new Exception('GMF approval has already been given.');
                        $side = 'gmf';
                    } elseif ($role === 'customer') {
                        if (!$customer_pic_can_access_engine()) throw new Exception('This Customer PIC does not have access to that engine.');
                        if ($request['customer_approval_status'] !== 'Pending') throw new Exception('Customer PIC approval has already been given.');
                        $side = 'customer';
                    } else {
                        throw new Exception('Your role is not allowed to approve this request.');
                    }

                    $gmf_status = (string)$request['gmf_approval_status'];
                    $customer_status = (string)$request['customer_approval_status'];
                    if ($side === 'gmf') $gmf_status = $decision;
                    if ($side === 'customer') $customer_status = $decision;
                    $overall_status = ($gmf_status === 'Rejected' || $customer_status === 'Rejected')
                        ? 'Rejected'
                        : (($gmf_status === 'Approved' && $customer_status === 'Approved') ? 'Approved' : 'Pending');

                    if ($side === 'gmf') {
                        $up_req = $conn->prepare("UPDATE engine_reopen_requests SET gmf_approval_status = ?, gmf_approved_by_user_id = ?, gmf_approved_by_name = ?, gmf_approval_note = ?, gmf_approved_at = NOW(), overall_status = ? WHERE id = ? AND overall_status = 'Pending'");
                    } else {
                        $up_req = $conn->prepare("UPDATE engine_reopen_requests SET customer_approval_status = ?, customer_approved_by_user_id = ?, customer_approved_by_name = ?, customer_approval_note = ?, customer_approved_at = NOW(), overall_status = ? WHERE id = ? AND overall_status = 'Pending'");
                    }
                    if (!$up_req) throw new Exception('Failed to prepare saving the approval.');
                    $up_req->bind_param('sisssi', $decision, $reviewer_id, $reviewer_name, $review_note, $overall_status, $request_id);
                    if (!$up_req->execute() || $up_req->affected_rows !== 1) throw new Exception('Failed to save the approval. Reload the page and try again.');
                    $up_req->close();

                    if ($overall_status === 'Approved') {
                        $lock_engine = $conn->prepare("SELECT engine_status FROM engine_projects WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) LIMIT 1 FOR UPDATE");
                        if (!$lock_engine) throw new Exception('Failed to check the engine status.');
                        $lock_engine->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
                        $lock_engine->execute();
                        $engine_row = $lock_engine->get_result()->fetch_assoc();
                        $lock_engine->close();
                        if (!$engine_row || trim((string)$engine_row['engine_status']) !== 'Closed') throw new Exception('The engine status has changed. The reopen was cancelled.');

                        $open_engine = $conn->prepare("UPDATE engine_projects SET engine_status = 'Open' WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) AND engine_status = 'Closed'");
                        if (!$open_engine) throw new Exception('Failed to prepare reopening the engine.');
                        $open_engine->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
                        if (!$open_engine->execute() || $open_engine->affected_rows !== 1) throw new Exception('Failed to reopen the engine.');
                        $open_engine->close();
                        $write_engine_status_log('Closed', 'Open', 'Reopen approved by GMF and Customer PIC. Request #' . $request_id . '. Reason: ' . $request['request_reason']);
                    }

                    $conn->commit();
                    if ($overall_status === 'Approved') {
                        $flash_msg = 'Request approved by GMF and Customer PIC. The engine status is now <strong>Open</strong>.';
                    } elseif ($overall_status === 'Rejected') {
                        $flash_msg = 'Request rejected. The engine status remains <strong>Closed</strong>.';
                    } else {
                        $flash_msg = 'Approval saved. The request is still awaiting the other party\'s approval; the engine status remains <strong>Closed</strong>.';
                    }
                } catch (Throwable $e) {
                    $conn->rollback();
                    $flash_err = htmlspecialchars($e->getMessage());
                }
            }

        // 8. Update Status Mesin. Perubahan Open <-> On Hold sekaligus membuka/menutup
        // periode jeda TAT. Status Closed tetap mengikuti validasi gate dan ticket di bawah.
        } elseif ($form_action === 'toggle_engine_status' && $can_edit) {
            $requested_status = trim((string)($_POST['engine_status'] ?? ''));
            $new_status = in_array($requested_status, ['Open', 'On Hold', 'Closed'], true) ? $requested_status : '';
            $reason = trim((string)($_POST['engine_status_reason'] ?? ''));
            $old_status = $fetch_engine_status();
            $block_msg = '';

            if ($new_status === '') {
                $block_msg = 'Invalid engine status selection.';
            } elseif ($old_status === 'Closed' && $new_status !== 'Closed') {
                $block_msg = 'A Closed engine is locked. To change it to Open, a reopen request approved by both GMF and the Customer PIC is required.';
            } elseif ($new_status !== $old_status && $reason === '') {
                $block_msg = 'A reason for the status change is required.';
            }

            if ($block_msg === '' && $new_status === 'Closed') {
                $open_gates = 0;
                $qg = $conn->prepare("SELECT COUNT(*) AS n FROM engine_tat_items WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) AND gate_status <> 'Closed'");
                if ($qg) {
                    $qg->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
                    $qg->execute();
                    $open_gates = (int)($qg->get_result()->fetch_assoc()['n'] ?? 0);
                    $qg->close();
                }
                $open_tk = 0;
                $qt2 = $conn->prepare("SELECT COUNT(*) AS n FROM crm_tickets t LEFT JOIN customer_pics cp ON t.customer_pic_id = cp.id WHERE t.customer_id = ? AND t.customer_pic_id = ? AND LOWER(TRIM(COALESCE(NULLIF(t.engine_scope, ''), cp.engine_scope, 'General / Unassigned Engine'))) = LOWER(TRIM(?)) AND t.flow_stage <> '4. Customer Approved'");
                if ($qt2) {
                    $qt2->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
                    $qt2->execute();
                    $open_tk = (int)($qt2->get_result()->fetch_assoc()['n'] ?? 0);
                    $qt2->close();
                }
                if ($open_gates > 0 || $open_tk > 0) {
                    $block_msg = "The engine cannot be Closed yet: <strong>{$open_gates}</strong> gate(s) are not Closed and <strong>{$open_tk}</strong> ticket(s) are not Approved.";
                }
            }

            if ($block_msg !== '') {
                $flash_err = $block_msg;
            } elseif ($new_status !== $old_status) {
                $conn->begin_transaction();
                try {
                    // Buat baris status bila engine_projects belum memiliki record, lalu kunci barisnya.
                    $ensure = $conn->prepare("
                        INSERT INTO engine_projects (customer_id, customer_pic_id, engine_scope, engine_status)
                        VALUES (?, ?, ?, 'Open')
                        ON DUPLICATE KEY UPDATE engine_status = engine_projects.engine_status
                    ");
                    if (!$ensure) {
                        throw new Exception('Failed to prepare the engine status: ' . $conn->error);
                    }
                    $ensure->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
                    if (!$ensure->execute()) {
                        throw new Exception('Failed to ensure the engine record: ' . $ensure->error);
                    }
                    $ensure->close();

                    $lock = $conn->prepare("
                        SELECT engine_status
                        FROM engine_projects
                        WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?))
                        LIMIT 1 FOR UPDATE
                    ");
                    if (!$lock) {
                        throw new Exception('Failed to lock the engine status: ' . $conn->error);
                    }
                    $lock->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
                    if (!$lock->execute()) {
                        throw new Exception('Failed to read the engine status: ' . $lock->error);
                    }
                    $locked_row = $lock->get_result()->fetch_assoc();
                    $lock->close();
                    $locked_status = trim((string)($locked_row['engine_status'] ?? 'Open'));

                    if ($locked_status !== $old_status) {
                        throw new Exception('The engine status was changed by another user. Reload the page before trying again.');
                    }
                    if ($locked_status === 'Closed' && $new_status !== 'Closed') {
                        throw new Exception('A Closed engine can only be reopened through GMF and Customer PIC approval.');
                    }

                    $up_ep = $conn->prepare("
                        UPDATE engine_projects
                        SET engine_status = ?
                        WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?))
                    ");
                    if (!$up_ep) {
                        throw new Exception('Failed to prepare the status update: ' . $conn->error);
                    }
                    $up_ep->bind_param('siis', $new_status, $customer_id, $customer_pic_id, $engine_scope);
                    if (!$up_ep->execute()) {
                        throw new Exception('Failed to update the engine status: ' . $up_ep->error);
                    }
                    $up_ep->close();

                    if ($old_status === 'Open' && $new_status === 'On Hold') {
                        $open_hold = $conn->prepare("
                            SELECT id
                            FROM engine_tat_hold_periods
                            WHERE customer_id = ?
                              AND customer_pic_id = ?
                              AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?))
                              AND resumed_on IS NULL
                            ORDER BY id DESC
                            LIMIT 1 FOR UPDATE
                        ");
                        if (!$open_hold) {
                            throw new Exception('Failed to check the Hold period: ' . $conn->error);
                        }
                        $open_hold->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
                        $open_hold->execute();
                        $existing_hold = $open_hold->get_result()->fetch_assoc();
                        $open_hold->close();

                        if (!$existing_hold) {
                            $hold = $conn->prepare("
                                INSERT INTO engine_tat_hold_periods
                                    (customer_id, customer_pic_id, engine_scope, hold_started_on, hold_reason, held_by_user_id, held_by_name)
                                VALUES (?, ?, ?, CURDATE(), ?, ?, ?)
                            ");
                            if (!$hold) {
                                throw new Exception('Failed to prepare recording the Hold: ' . $conn->error);
                            }
                            $uid = (int)($user['id'] ?? 0);
                            $hold->bind_param('iissis', $customer_id, $customer_pic_id, $engine_scope, $reason, $uid, $actor_label);
                            if (!$hold->execute()) {
                                throw new Exception('Failed to record the Hold period: ' . $hold->error);
                            }
                            $hold->close();
                        }
                    } elseif ($old_status === 'On Hold' && in_array($new_status, ['Open', 'Closed'], true)) {
                        $open_hold = $conn->prepare("
                            SELECT id
                            FROM engine_tat_hold_periods
                            WHERE customer_id = ?
                              AND customer_pic_id = ?
                              AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?))
                              AND resumed_on IS NULL
                            ORDER BY id DESC
                            LIMIT 1 FOR UPDATE
                        ");
                        if (!$open_hold) {
                            throw new Exception('Failed to read the Hold period: ' . $conn->error);
                        }
                        $open_hold->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
                        $open_hold->execute();
                        $hold_row = $open_hold->get_result()->fetch_assoc();
                        $open_hold->close();

                        if (!$hold_row) {
                            // Fallback untuk data On Hold lama yang belum memiliki catatan periode.
                            // Migrasi akan membuat catatan awal untuk semua engine yang sedang On Hold.
                            $hold = $conn->prepare("
                                INSERT INTO engine_tat_hold_periods
                                    (customer_id, customer_pic_id, engine_scope, hold_started_on, hold_reason, held_by_user_id, held_by_name)
                                VALUES (?, ?, ?, CURDATE(), 'Earlier Hold period was not recorded', ?, ?)
                            ");
                            if (!$hold) {
                                throw new Exception('Failed to create the earlier Hold record: ' . $conn->error);
                            }
                            $uid = (int)($user['id'] ?? 0);
                            $hold->bind_param('iisis', $customer_id, $customer_pic_id, $engine_scope, $uid, $actor_label);
                            if (!$hold->execute()) {
                                throw new Exception('Failed to create the earlier Hold record: ' . $hold->error);
                            }
                            $hold_id = (int)$hold->insert_id;
                            $hold->close();
                        } else {
                            $hold_id = (int)$hold_row['id'];
                        }

                        $resume = $conn->prepare("
                            UPDATE engine_tat_hold_periods
                            SET resumed_on = CURDATE(),
                                resume_reason = ?,
                                resumed_by_user_id = ?,
                                resumed_by_name = ?,
                                updated_at = CURRENT_TIMESTAMP
                            WHERE id = ? AND resumed_on IS NULL
                        ");
                        if (!$resume) {
                            throw new Exception('Failed to prepare Resume TAT: ' . $conn->error);
                        }
                        $uid = (int)($user['id'] ?? 0);
                        $resume->bind_param('sisi', $reason, $uid, $actor_label, $hold_id);
                        if (!$resume->execute()) {
                            throw new Exception('Failed to save Resume TAT: ' . $resume->error);
                        }
                        $resume->close();
                    }

                    $conn->commit();
                    $write_engine_status_log($old_status, $new_status, $reason);
                    $flash_msg = 'Engine status updated to <strong>' . htmlspecialchars($new_status) . '</strong>.';
                    if ($new_status === 'On Hold') {
                        $flash_msg .= ' Actual TAT calculation for all active gates is now paused.';
                    } elseif ($old_status === 'On Hold' && $new_status === 'Open') {
                        $flash_msg .= ' Actual TAT calculation resumes from the previous accumulation; days during Hold are not counted.';
                    }
                } catch (Throwable $e) {
                    $conn->rollback();
                    $flash_err = htmlspecialchars($e->getMessage());
                }
            } else {
                $flash_msg = 'The engine status was not changed.';
            }
        }
    }
}

// Ambil seluruh Gate TAT pada engine scope ini
$tat_gates = [];
$qt = $conn->prepare("SELECT * FROM engine_tat_items WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) ORDER BY sort_order ASC, plan_start ASC, id ASC");
if ($qt) {
    $qt->bind_param("iis", $customer_id, $customer_pic_id, $engine_scope);
    $qt->execute();
    $rt = $qt->get_result();
    while ($gr = $rt->fetch_assoc()) {
        $g_status   = (string)($gr['gate_status'] ?? 'Planned');
        $raw_start  = $gr['actual_start'] ?? null;
        $clean_st   = $clean_date($raw_start);
        // Tanggal rusak (mis. '0000-00-00' akibat bug lama) ditandai, bukan dihitung (dulu -> ratusan ribu hari).
        $gr['actual_start_invalid'] = (!empty($raw_start) && $clean_st === null);
        $gr['actual_start']         = $clean_st;
        $gr['actual_end']           = ($g_status === 'Closed') ? $clean_date($gr['actual_end'] ?? '') : null;

        if ($g_status === 'Active') {
            $gr['actual_days'] = ($clean_st !== null) ? $calc_effective_days($clean_st, $today_ymd) : 0;
        } elseif ($g_status === 'Closed' && $clean_st !== null && $gr['actual_end'] !== null) {
            $gr['actual_days'] = $calc_effective_days($clean_st, $gr['actual_end']);
        }

        if (empty($gr['plan_end_date']) && !empty($gr['plan_start'])) {
            $gr['plan_end_date'] = $calc_plan_end($gr['plan_start'], $gr['plan_days'] ?? 1);
        }
        $tat_gates[] = $gr;
    }
    $qt->close();
}

// Engine Overview: otomatis fokus ke Gate Active ketika halaman pertama dibuka.
// Pengguna tidak perlu memilih Gate secara manual untuk mulai mengisi Work Daily.
if ($selected_gate_id <= 0 && !array_key_exists('gate_id', $_GET) && $active_tab === 'work_center_diary') {
    foreach ($tat_gates as $overview_gate) {
        if (($overview_gate['gate_status'] ?? '') === 'Active') {
            $selected_gate_id = (int)$overview_gate['id'];
            break;
        }
    }
}

$wcd_by_gate = [];
$qd = $conn->prepare("SELECT * FROM work_center_diary WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) ORDER BY diary_date DESC");
if ($qd) {
    $qd->bind_param("iis", $customer_id, $customer_pic_id, $engine_scope);
    $qd->execute();
    $rd = $qd->get_result();
    while ($dr = $rd->fetch_assoc()) {
        $wcd_by_gate[(int)$dr['tat_item_id']][] = $dr;
    }
    $qd->close();
}

$glogs_by_gate = [];
if (!empty($tat_gates)) {
    $gate_ids = array_map(fn($g) => (int)$g['id'], $tat_gates);
    $id_list  = implode(',', $gate_ids);
    $ql = $conn->query("SELECT * FROM engine_gate_logs WHERE tat_item_id IN ({$id_list}) ORDER BY id DESC");
    if ($ql) {
        while ($lr = $ql->fetch_assoc()) {
            $glogs_by_gate[(int)$lr['tat_item_id']][] = $lr;
        }
    }
}

$t_sql = "SELECT t.*, cp.pic_name, COALESCE(NULLIF(t.engine_scope, ''), cp.engine_scope) AS engine_scope, u.name AS eo_name
          FROM crm_tickets t
          LEFT JOIN customer_pics cp ON t.customer_pic_id = cp.id
          LEFT JOIN users u ON t.created_by_user_id = u.id
          WHERE t.customer_id = ?
            AND t.customer_pic_id = ?
            AND LOWER(TRIM(COALESCE(NULLIF(t.engine_scope, ''), cp.engine_scope, 'General / Unassigned Engine'))) = LOWER(TRIM(?))";
$t_params = [$customer_id, $customer_pic_id, $engine_scope];
$t_types  = "iis";

if ($is_customer) {
    // Customer hanya melihat tiket yang sudah dikirim ke mereka (stage 3/4), atau yang sedang direvisi EO
    // setelah mereka beri catatan. Draft/Internal Review murni (termasuk estimasi biaya) tidak ikut terlihat.
    $t_sql .= " AND (t.flow_stage IN ('3. Sent to Customer', '4. Customer Approved')
                     OR (t.flow_stage = '2. GMF Internal Review' AND t.customer_approval_note IS NOT NULL AND t.customer_approval_note <> ''))";
}
$t_sql .= " ORDER BY t.id DESC";

$tickets = [];
$stmt_t = $conn->prepare($t_sql);
if ($stmt_t) {
    $stmt_t->bind_param($t_types, ...$t_params);
    $stmt_t->execute();
    $res_t = $stmt_t->get_result();
    while ($row = $res_t->fetch_assoc()) {
        if (
            $is_gmf_eo &&
            !eo_can_use_pic(
                $gmf_scopes,
                (int)$row['customer_id'],
                (int)$row['customer_pic_id'],
                (string)($row['engine_scope'] ?? ''),
                (string)($row['category'] ?? '')
            )
        ) {
            continue;
        }
        $tickets[] = $row;
    }
    $stmt_t->close();
}

$logs_by_ticket = [];
if (!empty($tickets)) {
    $tk_id_list = implode(',', array_map(fn($t) => (int)$t['id'], $tickets));
    $logs_q = $conn->query("SELECT ticket_id, stage_changed_to, action_note, updated_by, created_at FROM ticket_logs WHERE ticket_id IN ({$tk_id_list}) ORDER BY id DESC");
    if ($logs_q) {
        while ($lg = $logs_q->fetch_assoc()) {
            $logs_by_ticket[(int)$lg['ticket_id']][] = $lg;
        }
    }
}

$engine_status = $fetch_engine_status();

$engine_reopen_request = null;
$req_q = $conn->prepare("SELECT * FROM engine_reopen_requests WHERE customer_id = ? AND customer_pic_id = ? AND LOWER(TRIM(engine_scope)) = LOWER(TRIM(?)) ORDER BY id DESC LIMIT 1");
if ($req_q) {
    $req_q->bind_param('iis', $customer_id, $customer_pic_id, $engine_scope);
    $req_q->execute();
    $engine_reopen_request = $req_q->get_result()->fetch_assoc() ?: null;
    $req_q->close();
}
$customer_pic_engine_access = $customer_pic_can_access_engine();
$customer_action_count = 0;
foreach ($tickets as $tk) {
    if (($tk['flow_stage'] ?? '') === '3. Sent to Customer') {
        $customer_action_count++;
    }
}

$base_ws_url = "mro_workspace.php?engine=" . urlencode($engine_scope) . "&customer_id=" . $customer_id . "&pic_id=" . $customer_pic_id;
$return_to   = $base_ws_url . "&tab=" . urlencode($active_tab);   // dipakai Actions/* untuk kembali ke tab yang sama

// Ringkasan TAT mesin: plan gate + tambahan TAT dari tiket yang SUDAH di-approve customer.
$sum_plan = 0; $sum_actual = 0; $sum_closed = 0;
foreach ($tat_gates as $g_) {
    $sum_plan   += max(1, (int)$g_['plan_days']);
    $sum_actual += max(0, (int)$g_['actual_days']);
    if (($g_['gate_status'] ?? '') === 'Closed') { $sum_closed++; }
}
$sum_add_tat = 0;
$approved_add_tat_by_gate = [];
$tickets_by_gate = [];
$unlinked_tickets = [];

foreach ($tickets as $tk_) {
    $ticket_gate_id = (int)($tk_['gate_id'] ?? 0);

    if ($ticket_gate_id > 0) {
        $tickets_by_gate[$ticket_gate_id][] = $tk_;
    } else {
        $unlinked_tickets[] = $tk_;
    }

    // Hanya Ticket yang sudah mencapai tahap Customer Approved dihitung.
    // Nilai revisi menggantikan nilai sebelumnya karena yang dijumlahkan
    // adalah nilai terakhir pada satu baris Ticket, bukan riwayat revisinya.
    if (($tk_['flow_stage'] ?? '') === '4. Customer Approved') {
        $approved_days = max(0, (int)($tk_['additional_tat_days'] ?? 0));
        $sum_add_tat += $approved_days;

        if ($ticket_gate_id > 0) {
            $approved_add_tat_by_gate[$ticket_gate_id] =
                ($approved_add_tat_by_gate[$ticket_gate_id] ?? 0) + $approved_days;
        }
    }
}
$sum_revised_plan = $sum_plan + $sum_add_tat;

require_once "Partials/header.php";
?>

<style>
    .ws-shell { display: grid; grid-template-columns: 245px 1fr; gap: 18px; align-items: start; }
    .ws-sidebar {
        background: #ffffff; border-radius: 10px; padding: 16px 12px;
        box-shadow: 0 2px 8px rgba(0,0,0,0.07); border: 1px solid #e2e8f0;
    }
    .ws-brand { background: #0f172a; color: #f8fafc; border-radius: 8px; padding: 12px; margin-bottom: 14px; }
    .ws-brand-title { font-size: 12px; font-weight: 700; letter-spacing: 0.5px; color: #38bdf8; }
    .ws-brand-sub { font-size: 16px; font-weight: 700; margin-top: 2px; }
    .ws-nav-group { font-size: 11px; font-weight: 700; color: #94a3b8; letter-spacing: 0.8px; text-transform: uppercase; padding: 10px 10px 4px 10px; }
    .ws-nav-link {
        display: flex; justify-content: space-between; align-items: center; text-decoration: none;
        color: #334155; font-size: 13px; font-weight: 500; padding: 8px 10px; border-radius: 6px; margin-bottom: 2px;
    }
    .ws-nav-link:hover { background: #f1f5f9; color: #0f172a; }
    .ws-nav-link.active { background: #e0f2fe; color: #0369a1; font-weight: 700; }
    .ws-pill { font-size: 11px; background: #f1f5f9; border: 1px solid #cbd5e1; color: #334155; border-radius: 6px; padding: 1px 6px; font-weight: 700; }
    .tat-row { display: grid; grid-template-columns: 270px 1fr; gap: 14px; align-items: center; padding: 12px 0; border-bottom: 1px solid #f1f5f9; }
    .tat-track { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 8px 10px; min-width: 0; overflow-x: auto; }
    .tat-track-inner { min-width: 520px; }
    .bar-note { margin: -2px 0 6px 73px; font-size: 11px; color: #64748b; line-height: 1.4; white-space: normal; }
    .bar-line { display: flex; align-items: center; gap: 8px; margin: 4px 0; font-size: 12px; white-space: nowrap; }
    .bar-orange { height: 12px; background: #f97316; border-radius: 4px; display: inline-block; }
    .bar-blue   { height: 12px; background: #0284c7; border-radius: 4px; display: inline-block; }
    .bar-purple { height: 12px; background: #7c3aed; border-radius: 4px; display: inline-block; flex: none; }
    .bar-spacer { display: inline-block; height: 12px; flex: none; }
    .gate-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 14px; margin-top: 12px; }
    .gate-box-link { text-decoration: none; color: inherit; display: block; }
    .gate-box {
        border: 1px solid #cbd5e1; border-radius: 8px; padding: 14px; background: #fff;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }
    .gate-box:hover, .gate-box.selected {
        border-color: #0284c7; box-shadow: 0 4px 12px rgba(2,132,199,0.12); background: #f0f9ff;
    }
    .ticket-bar {
        border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px 14px; margin-bottom: 10px;
        background: #ffffff; cursor: pointer;
    }
    .ticket-bar:hover { border-color: #0284c7; }
    .ticket-detail-drawer { display: none; margin-top: 10px; padding-top: 12px; border-top: 1px dashed #cbd5e1; cursor: default; }
    @media (max-width: 960px) {
        .ws-shell, .tat-row, .gate-grid { grid-template-columns: 1fr; }
    }
</style>

<?php if ($flash_msg): ?>
    <div class="card" style="background:#dcfce7; color:#166534; padding:12px;"><?= $flash_msg ?></div>
<?php endif; ?>
<?php if ($flash_err): ?>
    <div class="card" style="background:#fee2e2; color:#991b1b; padding:12px;"><?= $flash_err ?></div>
<?php endif; ?>

<div class="ws-shell">
    <aside class="ws-sidebar">
        <div class="ws-brand">
            <div class="ws-brand-title">MRO WORKSPACE </div>
            <div class="ws-brand-sub"><?= htmlspecialchars($engine_scope) ?></div>
            <div style="font-size:12px; color:#cbd5e1; margin-top:2px;"><?= htmlspecialchars($company_name) ?><?= $pic_name !== '' ? ' · PIC: ' . htmlspecialchars($pic_name) : '' ?></div>
            <div style="margin-top:8px;">
                <span class="badge" style="background:<?= $engine_status === 'Closed' ? '#475569' : ($engine_status === 'On Hold' ? '#d97706' : '#16a34a') ?>; color:#fff;">
                    Engine: <?= htmlspecialchars($engine_status) ?>
                </span>
            </div>
        </div>

        <a href="landing.php" class="ws-nav-link" style="color:#0284c7; font-weight:600;">&larr; Back to Container</a>

        <div class="ws-nav-group">STATUS</div>
        <a href="<?= $base_ws_url ?>&tab=tat_items" class="ws-nav-link <?= $active_tab === 'tat_items' ? 'active' : '' ?>">
            <span>TAT Items</span>
            <span class="ws-pill"><?= count($tat_gates) ?></span>
        </a>
        <a href="<?= $base_ws_url ?>&tab=work_center_diary" class="ws-nav-link <?= $active_tab === 'work_center_diary' ? 'active' : '' ?>">
            <span>Engine Overview</span>
        </a>
        <a href="<?= $base_ws_url ?>&tab=project_management" class="ws-nav-link <?= $active_tab === 'project_management' ? 'active' : '' ?>">
            <span>Project Management</span>
        </a>
        <a href="<?= $base_ws_url ?>&tab=llp_replacement" class="ws-nav-link <?= $active_tab === 'llp_replacement' ? 'active' : '' ?>">
            <span>LLP Replacement</span>
        </a>
        <a href="<?= $base_ws_url ?>&tab=workscope" class="ws-nav-link <?= $active_tab === 'workscope' ? 'active' : '' ?>">
            <span>Workscope</span>
        </a>

        <div class="ws-nav-group">ACTIONS</div>
        <a href="<?= $base_ws_url ?>&tab=action_customer" class="ws-nav-link <?= $active_tab === 'action_customer' ? 'active' : '' ?>">
            <span>Customer</span>
            <?php if ($customer_action_count > 0): ?>
                <span class="ws-pill"><?= $customer_action_count ?></span>
            <?php endif; ?>
        </a>
        <a href="<?= $base_ws_url ?>&tab=action_internal" class="ws-nav-link <?= $active_tab === 'action_internal' ? 'active' : '' ?>">
            <span>Internal</span>
            <span class="ws-pill"><?= count($tickets) ?></span>
        </a>
    </aside>

    <main>
        <?php if ($active_tab === 'tat_items'): ?>
            <?php
            $max_days = 1;
            foreach ($tat_gates as $g) {
                $max_days = max($max_days, (int)$g['plan_days'], (int)$g['actual_days']);
            }
            foreach ($tickets_by_gate as $tg_list_) {
                foreach ($tg_list_ as $tg_row_) {
                    if (($tg_row_['flow_stage'] ?? '') === '4. Customer Approved') {
                        $max_days = max($max_days, (int)($tg_row_['additional_tat_days'] ?? 0));
                    }
                }
            }
            ?>
            <div class="card">
                <h2 style="margin:0 0 4px 0;">STATUS — TAT Items (Synced with Gate &amp; WCD)</h2>
                <small style="color:#64748b;">
                    <strong style="color:#f97316;">Orange Bar = Planning TAT</strong> | <strong style="color:#0284c7;">Blue Bar = Actual TAT</strong> | <strong style="color:#7c3aed;">Purple Bar = Additional TAT</strong> (starts on the date the Ticket is approved by the Customer).
                    Actual TAT runs while the gate is <em>Active</em>, pauses while the Engine is <em>On Hold</em>, and is locked when the gate is closed.
                </small>
                <?php if ($engine_status === 'On Hold'): ?>
                    <div style="margin-top:10px;padding:10px 12px;border:1px solid #fcd34d;background:#fffbeb;color:#92400e;border-radius:7px;font-size:12px;">
                        <strong>The engine is currently On Hold.</strong> Actual TAT calculation for all gates on this engine is paused. TAT will resume when the engine status returns to Open.
                    </div>
                <?php endif; ?>

                <div class="kpi-grid" style="margin-top:14px;">
                    <div class="kpi-box">
                        <div class="kpi-label">Total Plan TAT (<?= count($tat_gates) ?> gates)</div>
                        <div class="kpi-value"><?= $sum_plan ?> days</div>
                    </div>
                    <div class="kpi-box">
                        <div class="kpi-label">Approved Additional TAT (tickets)</div>
                        <div class="kpi-value">+<?= $sum_add_tat ?> days</div>
                    </div>
                    <div class="kpi-box">
                        <div class="kpi-label">Revised Plan (Plan + Approved)</div>
                        <div class="kpi-value"><?= $sum_revised_plan ?> days</div>
                    </div>
                    <div class="kpi-box">
                        <div class="kpi-label">Actual TAT (<?= $sum_closed ?>/<?= count($tat_gates) ?> gates Closed)</div>
                        <?php $rev_var = $sum_actual - $sum_revised_plan; ?>
                        <div class="kpi-value">
                            <?= $sum_actual ?> days
                            <?php if ($sum_revised_plan > 0 && $sum_actual > 0): ?>
                                <small style="font-size:12px; color:<?= $rev_var > 0 ? '#dc2626' : '#16a34a' ?>;">
                                    (<?= $rev_var > 0 ? '+' : '' ?><?= $rev_var ?> vs revised plan)
                                </small>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if (empty($tat_gates)): ?>
                    <p style="margin-top:14px; color:#64748b;">No gate planning exists for this engine scope yet.</p>
                <?php else: ?>
                    <?php foreach ($tat_gates as $g): ?>
                        <?php
                        $gid      = (int)$g['id'];
                        $gstatus  = (string)($g['gate_status'] ?? 'Planned');
                        $p_days   = max(1, (int)$g['plan_days']);
                        $a_days   = max(0, (int)$g['actual_days']);
                        $p_pct    = min(100, round(($p_days / $max_days) * 85));
                        $a_pct    = min(100, round(($a_days / $max_days) * 85));
                        $variance = $a_days - $p_days;
                        $p_start  = (string)($g['plan_start'] ?? '');
                        $p_end    = (string)($g['plan_end_date'] ?? ($p_start ? $calc_plan_end($p_start, $p_days) : '-'));
                        $a_end    = $g['actual_end'] ?? null;
                        $late_start    = ($gstatus === 'Planned' && $p_start !== '' && $p_start < $today_ymd) ? max(0, $days_incl($p_start, $today_ymd) - 1) : 0;
                        $over_plan_end = ($gstatus === 'Active' && $p_end !== '' && $p_end < $today_ymd) ? max(0, $days_incl($p_end, $today_ymd) - 1) : 0;

                        // Revised plan = Plan TAT + Additional TAT yang sudah disetujui Customer pada gate ini.
                        // Keterangan terlambat/lebih cepat dihitung terhadap revised plan, bukan hanya plan awal.
                        $add_days_gate = (int)($approved_add_tat_by_gate[$gid] ?? 0);
                        $revised_days  = $p_days + $add_days_gate;
                        $revised_end   = ($p_start !== '' && $add_days_gate > 0) ? (string)$calc_plan_end($p_start, $revised_days) : $p_end;
                        $variance_rev  = $a_days - $revised_days;
                        $over_rev_end  = ($gstatus === 'Active' && $revised_end !== '' && $revised_end < $today_ymd) ? max(0, $days_incl($revised_end, $today_ymd) - 1) : 0;
                        ?>
                        <?php
                        $gate_tickets = $tickets_by_gate[$gid] ?? [];
                        $gate_approved_add_tat = (int)($approved_add_tat_by_gate[$gid] ?? 0);

                        // Bar Additional TAT: satu bar per Ticket yang sudah Customer Approved dan punya +TAT.
                        // Bar dimulai dari tanggal Customer menyetujui Ticket (approved_at).
                        $gate_add_bars = [];
                        foreach ($gate_tickets as $gt_) {
                            if (($gt_['flow_stage'] ?? '') !== '4. Customer Approved') {
                                continue;
                            }
                            $ad_days = max(0, (int)($gt_['additional_tat_days'] ?? 0));
                            if ($ad_days <= 0) {
                                continue;
                            }
                            $ad_start = !empty($gt_['approved_at']) ? substr((string)$gt_['approved_at'], 0, 10) : '';
                            $ad_end   = $ad_start !== '' ? $calc_plan_end($ad_start, $ad_days) : null;
                            $ad_w     = min(100, max(4, (int)round(($ad_days / $max_days) * 85)));
                            $ad_off   = 0;
                            if ($ad_start !== '' && $p_start !== '') {
                                $ad_off = max(0, $days_incl($p_start, $ad_start) - 1);
                            }
                            $ad_off_pct = min(100 - $ad_w, (int)round(($ad_off / $max_days) * 85));
                            $gate_add_bars[] = [
                                'ticket' => (string)($gt_['ticket_number'] ?? ('Ticket #' . (int)$gt_['id'])),
                                'days'   => $ad_days,
                                'start'  => $ad_start,
                                'end'    => $ad_end,
                                'w'      => $ad_w,
                                'off'    => max(0, $ad_off_pct),
                            ];
                        }
                        ?>
                        <div class="tat-row">
                            <div>
                                <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                    <strong style="font-size:14px; color:#0f172a;"><?= htmlspecialchars($g['gate_name']) ?></strong>
                                    <span class="badge" style="background:<?= $gstatus === 'Closed' ? '#e2e8f0' : ($gstatus === 'Active' ? '#dcfce7' : '#fef3c7') ?>; color:#0f172a;">
                                        <?= htmlspecialchars($gstatus) ?>
                                    </span>
                                </div>
                                <small style="color:#64748b; display:block; margin-top:4px;">
                                    Plan: <strong><?= htmlspecialchars($p_start) ?></strong> to <strong><?= htmlspecialchars($p_end) ?></strong><br>
                                    Actual Start:
                                    <?php if (!empty($g['actual_start_invalid'])): ?>
                                        <strong style="color:#b91c1c;">INVALID &mdash; needs correction</strong>
                                    <?php else: ?>
                                        <strong><?= htmlspecialchars($g['actual_start'] ?: 'Not started') ?></strong>
                                    <?php endif; ?>
                                    <?php if ($a_end): ?> &nbsp;|&nbsp; Actual End: <strong><?= htmlspecialchars($a_end) ?></strong><?php endif; ?>
                                    <?php if ($late_start > 0): ?><br><span style="color:#b45309; font-weight:600;">Started <?= $late_start ?> days late vs Plan Start</span><?php endif; ?>
                                </small>

                                <div style="margin-top:8px; padding:8px 10px; border:1px solid #dbeafe; background:#eff6ff; border-radius:7px; font-size:12px;">
                                    <strong>Tickets on this Gate:</strong> <?= count($gate_tickets) ?>
                                    <span style="margin-left:10px;"><strong>Approved Additional TAT:</strong> +<?= $gate_approved_add_tat ?> days</span>
                                    <?php if (!empty($gate_tickets)): ?>
                                        <ul style="margin:6px 0 0 17px; padding:0;">
                                            <?php foreach ($gate_tickets as $gate_ticket): ?>
                                                <li style="margin:3px 0;">
                                                    <strong><?= htmlspecialchars($gate_ticket['ticket_number'] ?? ('Ticket #' . (int)$gate_ticket['id'])) ?></strong>
                                                    — <?= htmlspecialchars($gate_ticket['subject'] ?? '-') ?>
                                                    <span style="color:#475569;">(<?= htmlspecialchars($gate_ticket['flow_stage'] ?? '-') ?>; +<?= (int)($gate_ticket['additional_tat_days'] ?? 0) ?> days)</span>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    <?php else: ?>
                                        <div style="margin-top:4px; color:#64748b;">No Ticket is linked to this Gate yet.</div>
                                    <?php endif; ?>
                                </div>

                                <div style="margin-top:8px; display:flex; gap:6px; flex-wrap:wrap;">
                                    <a href="<?= $base_ws_url ?>&tab=work_center_diary&gate_id=<?= $gid ?>" class="btn btn-primary" style="font-size:11px; padding:4px 8px;">
                                        Open WCD &amp; Logs &rarr;
                                    </a>
                                </div>

                                <?php if ($can_edit && $gstatus === 'Planned'): ?>
                                    <form method="POST" style="margin-top:8px; display:flex; gap:4px; align-items:center;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="form_action" value="start_gate">
                                        <input type="hidden" name="tat_item_id" value="<?= $gid ?>">
                                        <input type="date" name="actual_start" value="<?= $today_ymd ?>" max="<?= $today_ymd ?>" required style="font-size:11px; padding:4px; margin:0; width:auto;">
                                        <button type="submit" class="btn btn-approve" style="font-size:11px; padding:4px 8px;">Start Gate</button>
                                    </form>
                                <?php endif; ?>
                            </div>

                            <div class="tat-track">
                              <div class="tat-track-inner">
                                <div class="bar-line">
                                    <span style="width:65px; color:#c2410c; font-weight:600;">Planned:</span>
                                    <span class="bar-orange" style="width:<?= max(4, $p_pct) ?>%;"></span>
                                    <strong><?= $p_days ?> days</strong>
                                    <small style="color:#64748b;">(End: <?= htmlspecialchars($p_end) ?>)</small>
                                </div>
                                <?php foreach ($gate_add_bars as $ab): ?>
                                    <div class="bar-line">
                                        <span style="width:65px; color:#7c3aed; font-weight:600;">Add. TAT:</span>
                                        <?php if ($ab['off'] > 0): ?><span class="bar-spacer" style="width:<?= (int)$ab['off'] ?>%;"></span><?php endif; ?>
                                        <span class="bar-purple" style="width:<?= (int)$ab['w'] ?>%;"></span>
                                        <strong>+<?= (int)$ab['days'] ?> days</strong>
                                    </div>
                                    <div class="bar-note">
                                        <?= htmlspecialchars($ab['ticket']) ?>
                                        <?php if ($ab['start'] !== ''): ?>
                                            &middot; Start: <?= htmlspecialchars($ab['start']) ?> &middot; End: <?= htmlspecialchars((string)$ab['end']) ?>
                                        <?php else: ?>
                                            &middot; Customer Approved date not recorded
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                                <div class="bar-line">
                                    <span style="width:65px; color:#0369a1; font-weight:600;">Actual:</span>
                                    <?php if ($a_days > 0): ?>
                                        <span class="bar-blue" style="width:<?= max(4, $a_pct) ?>%;"></span>
                                        <strong><?= $a_days ?> days</strong>
                                        <?php if ($gstatus === 'Active'): ?>
                                            <small style="color:#0284c7;">(Running)</small>
                                        <?php elseif ($gstatus === 'Closed'): ?>
                                            <small style="color:#166534;">(Locked)</small>
                                        <?php endif; ?>
                                        <?php if ($add_days_gate > 0): ?>
                                            <?php if ($over_rev_end > 0): ?>
                                                <small style="color:#dc2626; font-weight:600;">(<?= $over_rev_end ?> days past Revised Plan End)</small>
                                            <?php endif; ?>
                                            <?php if ($gstatus === 'Closed' && $variance_rev < 0): ?>
                                                <small style="color:#16a34a; font-weight:600;">(<?= abs($variance_rev) ?> days ahead of revised plan)</small>
                                            <?php endif; ?>
                                            <?php if ($variance_rev > 0): ?>
                                                <small style="color:#dc2626; font-weight:600;">(+<?= $variance_rev ?> days vs revised plan)</small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <?php if ($over_plan_end > 0): ?>
                                                <small style="color:#dc2626; font-weight:600;">(<?= $over_plan_end ?> days past Plan End)</small>
                                            <?php endif; ?>
                                            <?php if ($gstatus === 'Closed' && $variance < 0): ?>
                                                <small style="color:#16a34a; font-weight:600;">(<?= abs($variance) ?> days ahead of plan)</small>
                                            <?php endif; ?>
                                            <?php if ($variance > 0): ?>
                                                <small style="color:#dc2626; font-weight:600;">(+<?= $variance ?> days vs plan)</small>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <?php if (!empty($g['actual_start_invalid'])): ?>
                                            <small style="color:#b91c1c;">Actual Start is corrupted &mdash; open WCD &amp; Logs &rarr; Manual Correction</small>
                                        <?php else: ?>
                                            <small style="color:#94a3b8;">Waiting for the gate to start</small>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                                <?php if ($add_days_gate > 0): ?>
                                    <div class="bar-note">
                                        <strong>Revised plan:</strong>
                                        <?= $p_days ?> plan days + <?= $add_days_gate ?> Add. TAT days =
                                        <strong><?= $revised_days ?> days</strong> (End: <?= htmlspecialchars($revised_end) ?>)
                                        <?php if ($a_days > 0): ?>
                                            &middot; Actual <?= $a_days ?> days:
                                            <?php if ($variance_rev > 0): ?>
                                                <span style="color:#dc2626; font-weight:600;"><?= $variance_rev ?> days over the revised plan</span>
                                            <?php elseif ($variance_rev < 0): ?>
                                                <span style="color:#16a34a; font-weight:600;">
                                                    <?= abs($variance_rev) ?> days <?= $gstatus === 'Closed' ? 'ahead of' : 'left within' ?> the revised plan
                                                </span>
                                            <?php else: ?>
                                                <span style="color:#16a34a; font-weight:600;">exactly on the revised plan</span>
                                            <?php endif; ?>
                                            <?php if ($variance > 0): ?>
                                                <span style="color:#64748b;">(plan only: +<?= $variance ?> days)</span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                              </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <?php if ($can_edit): ?>
                    <form method="POST" style="margin-top:16px; background:#f8fafc; padding:12px; border-radius:8px; border:1px solid #e2e8f0;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="form_action" value="add_gate_plan">
                        <strong style="font-size:13px; display:block; margin-bottom:8px;">+ Add Gate Planning (TAT Item)</strong>
                        <div class="grid" style="grid-template-columns: 2fr 1fr 1fr 1fr 1fr; gap:8px;">
                            <div>
                                <label style="font-size:11px;">Gate / Work Name</label>
                                <input type="text" name="gate_name" required placeholder="e.g. Gate 1 — Disassembly">
                            </div>
                            <div>
                                <label style="font-size:11px;">Plan Start</label>
                                <input type="date" id="plan_start_input" name="plan_start" required onchange="updatePlanEndPreview()">
                            </div>
                            <div>
                                <label style="font-size:11px;">Plan TAT (Days)</label>
                                <input type="number" id="plan_days_input" name="plan_days" min="1" value="5" required oninput="updatePlanEndPreview()">
                            </div>
                            <div>
                                <label style="font-size:11px;">Est. Plan End</label>
                                <input type="text" id="plan_end_preview" readonly value="-" style="background:#e2e8f0; font-weight:600;">
                            </div>
                            <div>
                                <label style="font-size:11px;">Actual Start (Optional)</label>
                                <input type="date" name="actual_start" max="<?= $today_ymd ?>">
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary" style="margin-top:8px; font-size:12px;">Save Gate Planning</button>
                    </form>
                <?php endif; ?>
            </div>

        <?php elseif ($active_tab === 'work_center_diary'): ?>
            <?php
            $overview_total = count($tat_gates);
            $overview_closed = 0;
            $overview_active = 0;
            $overview_planned = 0;
            $overview_active_name = 'No active Gate';
            $overview_next_name = 'No next Gate';
            foreach ($tat_gates as $og) {
                $os = (string)($og['gate_status'] ?? 'Planned');
                if ($os === 'Closed') {
                    $overview_closed++;
                } elseif ($os === 'Active') {
                    $overview_active++;
                    $overview_active_name = (string)$og['gate_name'];
                } else {
                    $overview_planned++;
                    if ($overview_next_name === 'No next Gate') {
                        $overview_next_name = (string)$og['gate_name'];
                    }
                }
            }
            $overview_progress = $overview_total > 0
                ? (int)round(($overview_closed / $overview_total) * 100)
                : 0;
            $active_gate_label = $overview_active_name;
            $engine_status_label = $engine_status ?: 'Open';
            $status_color = ($engine_status_label === 'Closed') ? '#991b1b' : (($engine_status_label === 'On Hold') ? '#92400e' : '#166534');
            ?>
            <style>
                .eo-overview-wrap { display:flex; flex-direction:column; gap:14px; }
                .eo-summary-strip { background:#e5e7eb; border:1px solid #cbd5e1; border-radius:8px; padding:12px 14px; color:#1f2937; line-height:1.65; font-size:13px; }
                .eo-summary-strip strong { color:#111827; }
                .eo-summary-line { display:flex; flex-wrap:wrap; gap:4px 16px; }
                .eo-progress-head { display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; margin:2px 0 0; }
                .eo-progress-title { font-size:15px; font-weight:800; letter-spacing:.02em; color:#1f2937; }
                .eo-progress-count { font-size:12px; color:#64748b; }
                .eo-gate-grid { display:grid; grid-template-columns:repeat(5,minmax(0,1fr)); gap:10px; }
                .eo-gate-link { display:block; color:inherit; text-decoration:none; min-width:0; }
                .eo-gate-card { height:100%; min-height:118px; box-sizing:border-box; border:1px solid #9ca3af; border-radius:9px; background:#f8fafc; padding:10px 9px; text-align:center; display:flex; flex-direction:column; align-items:center; justify-content:flex-start; transition:border-color .15s, box-shadow .15s, transform .15s; }
                .eo-gate-link:hover .eo-gate-card { border-color:#2563eb; box-shadow:0 3px 10px rgba(15,23,42,.10); transform:translateY(-1px); }
                .eo-gate-card.is-selected { border:2px solid #2563eb; background:#eff6ff; padding:9px 8px; }
                .eo-gate-name { font-size:14px; line-height:1.3; font-weight:800; color:#111827; margin-bottom:7px; overflow-wrap:anywhere; }
                .eo-gate-status { display:inline-block; border-radius:5px; padding:3px 8px; font-size:11px; line-height:1.2; font-weight:800; margin-bottom:7px; }
                .eo-gate-status.status-closed { background:#bbf7d0; color:#14532d; }
                .eo-gate-status.status-active { background:#fed7aa; color:#9a3412; }
                .eo-gate-status.status-planned { background:#bfdbfe; color:#1e3a8a; }
                .eo-gate-meta { font-size:11px; color:#334155; line-height:1.45; overflow-wrap:anywhere; }
                .eo-gate-action { font-size:10px; color:#1d4ed8; font-weight:700; margin-top:auto; padding-top:7px; }
                .eo-progress-bar { height:8px; background:#cbd5e1; border-radius:99px; overflow:hidden; margin-top:7px; }
                .eo-progress-bar > span { display:block; height:100%; background:#2563eb; border-radius:99px; }
                @media(max-width:1100px) { .eo-gate-grid { grid-template-columns:repeat(3,minmax(0,1fr)); } }
                @media(max-width:700px) { .eo-gate-grid { grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px; } .eo-gate-card { min-height:125px; } }
                @media(max-width:420px) { .eo-gate-grid { grid-template-columns:1fr; } }
            </style>

            <div class="card eo-overview-wrap">
                <div>
                    <h2 style="margin:0 0 3px;">ENGINE OVERVIEW</h2>
                    <small style="color:#64748b;">Each container represents one Gate in this Engine Scope. Click a Gate to see its details; Work Daily can only be entered on a Gate that is Active.</small>
                </div>

                <div class="eo-summary-strip">
                    <div class="eo-summary-line">
                        <span><strong>Customer:</strong> <?= htmlspecialchars($company_name) ?></span>
                        <?php if ($pic_name !== ''): ?><span><strong>PIC:</strong> <?= htmlspecialchars($pic_name) ?></span><?php endif; ?>
                        <span><strong>Engine Scope:</strong> <?= htmlspecialchars($engine_scope) ?></span>
                        <span><strong>Engine Status:</strong> <strong style="color:<?= $status_color ?>;"><?= htmlspecialchars($engine_status_label) ?></strong></span>
                    </div>
                    <div class="eo-summary-line">
                        <span><strong>Active Gate:</strong> <?= htmlspecialchars($active_gate_label) ?></span>
                        <span><strong>Gates Completed:</strong> <?= $overview_closed ?>/<?= $overview_total ?></span>
                        <span><strong>Planned Gates:</strong> <?= $overview_planned ?></span>
                        <span><strong>Progress:</strong> <?= $overview_progress ?>%</span>
                    </div>
                    <div class="eo-progress-bar"><span style="width:<?= $overview_progress ?>%;"></span></div>
                </div>

                <div class="eo-progress-head">
                    <div class="eo-progress-title">ENGINE PROGRESS (<?= $overview_total ?> GATES)</div>
                    <div class="eo-progress-count">Completed <?= $overview_closed ?> · In Progress <?= $overview_active ?> · Waiting <?= $overview_planned ?></div>
                </div>

                <?php if (empty($tat_gates)): ?>
                    <div style="padding:18px; border:1px dashed #cbd5e1; border-radius:8px; color:#64748b; background:#f8fafc;">
                        There are no Gates for this Engine Scope yet. Create the stages first via the <strong>TAT Items</strong> menu.
                    </div>
                <?php else: ?>
                    <div class="eo-gate-grid">
                        <?php foreach ($tat_gates as $gate_index => $g): ?>
                            <?php
                            $gid = (int)$g['id'];
                            $gstatus = (string)($g['gate_status'] ?? 'Planned');
                            $entries = $wcd_by_gate[$gid] ?? [];
                            $is_sel = ($selected_gate_id === $gid);
                            // Klik pada Gate yang sedang terbuka akan mengirim gate_id=0 agar detail bisa ditutup.
                            $g_url = $base_ws_url . '&tab=work_center_diary&gate_id=' . ($is_sel ? 0 : $gid);
                            $status_class = $gstatus === 'Closed' ? 'status-closed' : ($gstatus === 'Active' ? 'status-active' : 'status-planned');
                            $status_label = $gstatus === 'Closed' ? 'DONE' : ($gstatus === 'Active' ? 'IN PROGRESS' : 'PENDING');
                            $date_line = $gstatus === 'Planned'
                                ? ('Target: ' . ($g['plan_end_date'] ?? '-'))
                                : (($g['actual_start'] ?? null) ? date('d M Y', strtotime($g['actual_start'])) . ' - ' . (($gstatus === 'Closed' && !empty($g['actual_end'])) ? date('d M Y', strtotime($g['actual_end'])) : 'In Progress') : 'Actual Start belum diisi');
                            ?>
                            <a href="<?= htmlspecialchars($g_url) ?>" class="eo-gate-link" aria-label="<?= $is_sel ? 'Close details' : 'Open details' ?> <?= htmlspecialchars($g['gate_name']) ?>">
                                <div class="eo-gate-card <?= $is_sel ? 'is-selected' : '' ?>">
                                    <div class="eo-gate-name"><?= htmlspecialchars($g['gate_name']) ?></div>
                                    <span class="eo-gate-status <?= $status_class ?>"><?= $status_label ?></span>
                                    <div class="eo-gate-meta"><?= htmlspecialchars($date_line) ?></div>
                                    <div class="eo-gate-meta">Plan: <?= (int)$g['plan_days'] ?> days · Actual: <?= (int)$g['actual_days'] ?> days</div>
                                    <div class="eo-gate-meta">Work Daily: <?= count($entries) ?> notes</div>
                                    <div class="eo-gate-action">
                                        <?= $gstatus === 'Active' ? 'Click to enter Work Daily →' : ($gstatus === 'Closed' ? 'Click to view history →' : 'Click to view plan →') ?>
                                    </div>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php
            $selected_gate = null;
            foreach ($tat_gates as $g) {
                if ((int)$g['id'] === $selected_gate_id) {
                    $selected_gate = $g;
                    break;
                }
            }
            ?>

            <?php if ($selected_gate): ?>
                <?php
                $sg_id      = (int)$selected_gate['id'];
                $sg_status  = (string)($selected_gate['gate_status'] ?? 'Planned');
                $sg_entries = $wcd_by_gate[$sg_id] ?? [];
                $sg_logs    = $glogs_by_gate[$sg_id] ?? [];
                ?>
                <div class="card" style="border-top:4px solid #0284c7;">
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                        <div>
                            <h3 style="margin:0;">Stage Details &amp; Work Daily — <?= htmlspecialchars($selected_gate['gate_name']) ?></h3>
                            <small style="color:#64748b;">
                                Gate Status: <strong><?= htmlspecialchars($sg_status) ?></strong> |
                                Plan: <strong><?= (int)$selected_gate['plan_days'] ?> days</strong> (<?= htmlspecialchars((string)$selected_gate['plan_start']) ?> to <?= htmlspecialchars((string)($selected_gate['plan_end_date'] ?? '-')) ?>) |
                                Actual: <strong><?= (int)$selected_gate['actual_days'] ?> days</strong> (Start: <?= htmlspecialchars($selected_gate['actual_start'] ?: '-') ?>)
                            </small>
                        </div>

                        <?php if ($can_edit && $sg_status === 'Active'): ?>
                            <form method="POST" onsubmit="return confirm('Close this gate and lock the final Actual TAT duration?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="form_action" value="close_gate">
                                <input type="hidden" name="tat_item_id" value="<?= $sg_id ?>">
                                <label style="font-size:11px; display:inline-block; margin-right:6px;">Actual End (actual completion date)</label>
                                <input type="date" name="actual_end" value="<?= $today_ymd ?>" max="<?= $today_ymd ?>"
                                       <?php if (!empty($selected_gate['actual_start'])): ?>min="<?= htmlspecialchars($selected_gate['actual_start']) ?>"<?php endif; ?>
                                       required style="width:auto; margin:0 8px 0 0; font-size:12px;">
                                <button type="submit" class="btn btn-approve" style="font-size:12px;">&#10003; Close / Complete Gate (Lock Actual TAT)</button>
                            </form>
                        <?php endif; ?>
                    </div>

                    <?php if ($can_edit && $sg_status === 'Planned'): ?>
                        <div style="background:#fef3c7; padding:12px; border-radius:8px; margin-bottom:14px;">
                            <strong style="font-size:13px;">This gate has not started yet.</strong> Enter the <em>Actual Start</em> date to activate the gate and start filling the Work Center Diary:
                            <form method="POST" style="margin-top:8px; display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="form_action" value="start_gate">
                                <input type="hidden" name="tat_item_id" value="<?= $sg_id ?>">
                                <input type="date" name="actual_start" value="<?= $today_ymd ?>" max="<?= $today_ymd ?>" required style="width:auto; margin:0;">
                                <button type="submit" class="btn btn-primary" style="font-size:12px;">Start Gate Now</button>
                            </form>
                        </div>
                    <?php elseif ($can_edit && $sg_status === 'Active'): ?>
                        <div style="display:flex; justify-content:flex-end; margin-bottom:10px;">
                            <a href="part_issues.php?customer_id=<?= (int)$customer_id ?>&pic_id=<?= (int)$customer_pic_id ?>&engine=<?= urlencode($engine_scope) ?>&gate_id=<?= $sg_id ?>" class="btn btn-primary" style="font-size:12px; text-decoration:none;">+ Record / Track Part Findings</a>
                        </div>
                        <form method="POST" style="background:#f8fafc; padding:12px; border-radius:8px; border:1px solid #e2e8f0; margin-bottom:14px;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="form_action" value="save_gate_diary">
                            <input type="hidden" name="tat_item_id" value="<?= $sg_id ?>">
                            <strong style="font-size:13px; display:block; margin-bottom:8px;">Enter Work Daily — Today's Work Activity</strong>
                            <div class="grid" style="grid-template-columns: 160px 1fr 150px; gap:10px; align-items:end;">
                                <div>
                                    <label style="font-size:12px;">Date</label>
                                    <input type="date" name="diary_date" value="<?= $today_ymd ?>" max="<?= $today_ymd ?>" required>
                                </div>
                                <div>
                                    <label style="font-size:12px;">Today's Activity Description</label>
                                    <input type="text" name="activity_note" placeholder="Description of the work done on that date...">
                                </div>
                                <div>
                                    <label style="font-size:12px; display:flex; align-items:center; gap:6px; margin-bottom:8px;">
                                        <input type="checkbox" name="is_holiday" value="1" style="width:auto; margin:0;"> Holiday / Empty
                                    </label>
                                    <button type="submit" class="btn btn-primary" style="width:100%; font-size:12px;">Save Note</button>
                                </div>
                            </div>
                        </form>
                    <?php endif; ?>

                    <h4 style="margin:10px 0 6px 0;">Work Daily History for This Stage</h4>
                    <table>
                        <thead>
                            <tr>
                                <th style="width:140px;">Date</th>
                                <th style="width:110px;">Day</th>
                                <th>Work Description</th>
                                <th style="width:180px;">Entered By</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($sg_entries)): ?>
                                <tr><td colspan="4">No Work Center Diary entries exist for this gate yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($sg_entries as $ent): ?>
                                    <?php
                                    $is_hol = ((int)$ent['is_holiday'] === 1);
                                    $d_name = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'][(int)date('w', strtotime($ent['diary_date']))];
                                    ?>
                                    <tr style="<?= $is_hol ? 'background:#f8fafc; color:#94a3b8;' : '' ?>">
                                        <td><strong><?= htmlspecialchars($ent['diary_date']) ?></strong></td>
                                        <td><?= htmlspecialchars($d_name) ?></td>
                                        <td>
                                            <?php if ($is_hol): ?>
                                                <em>— Holiday / Empty —</em>
                                            <?php else: ?>
                                                <?= nl2br(htmlspecialchars($ent['activity_note'] ?? '')) ?>
                                            <?php endif; ?>
                                        </td>
                                        <td><small><?= htmlspecialchars($ent['updated_by'] ?? '-') ?></small></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>

                    <?php if ($can_edit && $sg_status !== 'Planned'): ?>
                        <details style="margin-top:16px; background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:10px 12px;">
                            <summary style="cursor:pointer; font-size:13px; font-weight:600; color:#92400e;">
                                Manual Correction of Actual Start / Actual TAT (Reason Required &amp; Recorded in the Audit Log)
                            </summary>
                            <form method="POST" style="margin-top:10px;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="form_action" value="correct_actual_tat">
                                <input type="hidden" name="tat_item_id" value="<?= $sg_id ?>">
                                <?php $sg_closed = ($sg_status === 'Closed'); ?>
                                <div class="grid" style="grid-template-columns: 160px 160px 1fr; gap:10px;">
                                    <div>
                                        <label style="font-size:11px;">Actual Start</label>
                                        <input type="date" name="new_actual_start" value="<?= htmlspecialchars($selected_gate['actual_start'] ?? '') ?>" max="<?= $today_ymd ?>" required>
                                    </div>
                                    <div>
                                        <label style="font-size:11px;">Actual End <?= $sg_closed ? '' : '(gate still running)' ?></label>
                                        <input type="date" name="new_actual_end" value="<?= htmlspecialchars($selected_gate['actual_end'] ?? '') ?>" max="<?= $today_ymd ?>"
                                               <?= $sg_closed ? 'required' : 'disabled' ?>>
                                    </div>
                                    <div>
                                        <label style="font-size:11px;">Correction Reason (Required)</label>
                                        <input type="text" name="edit_reason" required placeholder="Explain the reason for the manual adjustment...">
                                    </div>
                                </div>
                                <small style="display:block; margin-top:6px; color:#92400e;">Actual TAT is calculated automatically from the dates above (start day = day 1), so arbitrary numbers can no longer be entered.</small>
                                <button type="submit" class="btn btn-primary" style="margin-top:8px; font-size:12px;">Save Correction &amp; Log</button>
                            </form>
                        </details>
                    <?php endif; ?>

                    <h4 style="margin:18px 0 6px 0;">Gate Logs / Audit Trail (<?= count($sg_logs) ?>)</h4>
                    <?php if (empty($sg_logs)): ?>
                        <p style="font-size:13px; color:#64748b; margin:0;">No logs have been recorded for this gate yet.</p>
                    <?php else: ?>
                        <ul style="padding-left:18px; margin:0; font-size:13px;">
                            <?php foreach ($sg_logs as $gl): ?>
                                <li style="margin-bottom:8px;">
                                    <strong>[<?= htmlspecialchars($gl['action_type']) ?>]</strong>
                                    <?= htmlspecialchars($gl['detail_note']) ?>
                                    <?php if (!empty($gl['reason_note'])): ?>
                                        <br><span style="color:#b45309;"><strong>Reason:</strong> <?= htmlspecialchars($gl['reason_note']) ?></span>
                                    <?php endif; ?>
                                    <br><small style="color:#64748b;"><?= htmlspecialchars($gl['actor_name']) ?> &bull; <?= htmlspecialchars($gl['created_at']) ?></small>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

        <?php elseif ($active_tab === 'project_management'): ?>
            <?php
            $total_cost = 0.0;
            $total_tat  = 0;
            $approved_c = 0;
            foreach ($tickets as $tk) {
                $total_cost += (float)($tk['estimated_cost'] ?? 0);
                if (($tk['flow_stage'] ?? '') === '4. Customer Approved') {
                    $total_tat += max(0, (int)($tk['additional_tat_days'] ?? 0));
                    $approved_c++;
                }
            }
            ?>
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                    <div>
                        <h2 style="margin:0 0 4px 0;">STATUS — Project Management</h2>
                        <small style="color:#64748b;">MRO project control summary for engine <strong><?= htmlspecialchars($engine_scope) ?></strong>.</small>
                    </div>
                    <?php if ($can_edit && $engine_status !== 'Closed'): ?>
                        <form method="POST" style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="form_action" value="toggle_engine_status">
                            <select name="engine_status" style="width:auto; margin:0; font-size:12px;" required>
                                <option value="Open" <?= $engine_status === 'Open' ? 'selected' : '' ?>>Engine Status: Open</option>
                                <option value="On Hold" <?= $engine_status === 'On Hold' ? 'selected' : '' ?>>Engine Status: On Hold</option>
                                <option value="Closed">Engine Status: Closed</option>
                            </select>
                            <input type="text" name="engine_status_reason" required maxlength="500" placeholder="Reason for the status change" style="width:210px; margin:0; font-size:12px;">
                            <button type="submit" class="btn btn-primary" style="font-size:12px;">Update Engine Status</button>
                        </form>
                    <?php elseif ($engine_status === 'Closed'): ?>
                        <span class="badge" style="background:#e2e8f0;color:#334155;padding:9px 12px;">Closed status is locked</span>
                    <?php endif; ?>
                </div>

                <?php if ($engine_status === 'Closed'): ?>
                    <div style="margin-top:14px; padding:14px; border:1px solid #cbd5e1; border-radius:9px; background:#f8fafc;">
                        <h3 style="margin:0 0 8px; font-size:15px;">Engine Reopen Request</h3>
                        <p style="font-size:12px;color:#475569;margin:0 0 12px;">A Closed engine cannot be reopened directly. It can only change to Open after GMF and Customer PIC approval.</p>
                        <?php if ($engine_reopen_request && $engine_reopen_request['overall_status'] === 'Pending'): ?>
                            <div style="padding:10px;background:#fff;border:1px solid #e2e8f0;border-radius:7px;margin-bottom:10px;font-size:12px;">
                                <strong>Request #<?= (int)$engine_reopen_request['id'] ?> is in progress</strong><br>
                                Reason: <?= nl2br(htmlspecialchars($engine_reopen_request['request_reason'])) ?><br>
                                Requested by: <?= htmlspecialchars($engine_reopen_request['requested_by_name']) ?><br>
                                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;">
                                    <span class="badge">GMF: <?= htmlspecialchars($engine_reopen_request['gmf_approval_status']) ?></span>
                                    <span class="badge">Customer PIC: <?= htmlspecialchars($engine_reopen_request['customer_approval_status']) ?></span>
                                </div>
                            </div>
                            <?php if (in_array($role, ['admin', 'gmf_staff'], true) && (int)$user['id'] !== (int)$engine_reopen_request['requested_by_user_id'] && $engine_reopen_request['gmf_approval_status'] === 'Pending' && ($is_admin || eo_can_use_customer_and_engine($gmf_scopes, $customer_id, $engine_scope))): ?>
                                <form method="POST" style="display:flex;gap:7px;align-items:center;flex-wrap:wrap;margin-bottom:8px;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="form_action" value="review_engine_reopen">
                                    <input type="hidden" name="reopen_request_id" value="<?= (int)$engine_reopen_request['id'] ?>">
                                    <input type="text" name="reopen_review_note" maxlength="500" placeholder="GMF review note (optional)" style="min-width:230px;flex:1;margin:0;">
                                    <button class="btn btn-primary" name="reopen_decision" value="Approved" type="submit">Approve (GMF)</button>
                                    <button class="btn" name="reopen_decision" value="Rejected" type="submit" style="background:#fee2e2;color:#991b1b;">Reject (GMF)</button>
                                </form>
                            <?php endif; ?>
                            <?php if ($is_customer && $customer_pic_engine_access && $engine_reopen_request['customer_approval_status'] === 'Pending'): ?>
                                <form method="POST" style="display:flex;gap:7px;align-items:center;flex-wrap:wrap;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="form_action" value="review_engine_reopen">
                                    <input type="hidden" name="reopen_request_id" value="<?= (int)$engine_reopen_request['id'] ?>">
                                    <input type="text" name="reopen_review_note" maxlength="500" placeholder="Customer PIC note (optional)" style="min-width:230px;flex:1;margin:0;">
                                    <button class="btn btn-primary" name="reopen_decision" value="Approved" type="submit">Approve (Customer)</button>
                                    <button class="btn" name="reopen_decision" value="Rejected" type="submit" style="background:#fee2e2;color:#991b1b;">Reject (Customer)</button>
                                </form>
                            <?php endif; ?>
                            <small style="color:#92400e;">The engine status remains Closed until both approvals are given.</small>
                        <?php else: ?>
                            <?php if ($engine_reopen_request && $engine_reopen_request['overall_status'] === 'Rejected'): ?>
                                <div style="font-size:12px;color:#991b1b;margin-bottom:9px;">The last request was rejected. The engine remains Closed. The EO may submit a new request with a new reason.</div>
                            <?php endif; ?>
                            <?php if ($is_gmf_eo): ?>
                                <form method="POST" style="display:flex;gap:8px;align-items:flex-start;flex-wrap:wrap;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="form_action" value="request_engine_reopen">
                                    <textarea name="reopen_reason" required minlength="10" maxlength="1000" rows="2" placeholder="Explain why the engine needs to be reopened (minimum 10 characters)" style="flex:1;min-width:260px;margin:0;"></textarea>
                                    <button type="submit" class="btn btn-primary">Request Engine Reopen</button>
                                </form>
                            <?php else: ?>
                                <small style="color:#64748b;">Waiting for the EO to request the engine reopen.</small>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div class="kpi-grid" style="margin-top:14px;">
                    <div class="kpi-box">
                        <div class="kpi-label">Engine Work Status</div>
                        <div class="kpi-value"><?= htmlspecialchars($engine_status) ?></div>
                    </div>
                    <div class="kpi-box">
                        <div class="kpi-label">Total Tickets / Items</div>
                        <div class="kpi-value"><?= count($tickets) ?> <small style="font-size:12px; font-weight:normal;">(<?= $approved_c ?> Approved)</small></div>
                    </div>
                    <div class="kpi-box">
                        <div class="kpi-label">Accumulated Additional TAT</div>
                        <div class="kpi-value">+<?= $total_tat ?> days</div>
                    </div>
                    <div class="kpi-box">
                        <div class="kpi-label">Accumulated Estimated Cost</div>
                        <div class="kpi-value">$<?= number_format($total_cost, 2) ?></div>
                    </div>
                </div>
            </div>

        <?php elseif ($active_tab === 'llp_replacement'): ?>
            <div class="card">
                <h2 style="margin:0 0 4px 0;">STATUS — LLP Replacement</h2>
                <small style="color:#64748b;">List of replacement components / parts on engine <strong><?= htmlspecialchars($engine_scope) ?></strong>.</small>
                <table style="margin-top:14px;">
                    <thead>
                        <tr>
                            <th>Ticket No.</th>
                            <th>Part Number (PN)</th>
                            <th>Serial Number (SN)</th>
                            <th>On / Off</th>
                            <th>Condition</th>
                            <th>Contract</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $has_llp = false; ?>
                        <?php foreach ($tickets as $tk): ?>
                            <?php if (($tk['category'] ?? '') === 'PO Procurement' || !empty($tk['part_on_off'])): ?>
                                <?php $has_llp = true; ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($tk['ticket_number']) ?></strong></td>
                                    <td><?= htmlspecialchars($tk['part_number'] ?: '-') ?></td>
                                    <td><?= htmlspecialchars($tk['serial_number'] ?: '-') ?></td>
                                    <td><?= htmlspecialchars($tk['part_on_off'] ?: '-') ?></td>
                                    <td><?= htmlspecialchars($tk['part_condition'] ?: '-') ?></td>
                                    <td><?= htmlspecialchars($tk['contract_status'] ?: '-') ?></td>
                                    <td><span class="badge"><?= htmlspecialchars($tk['flow_stage']) ?></span></td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <?php if (!$has_llp): ?>
                            <tr><td colspan="7">No part / LLP replacement data exists for this engine scope yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

        <?php elseif ($active_tab === 'workscope'): ?>
            <div class="card">
                <h2 style="margin:0 0 4px 0;">STATUS — Workscope</h2>
                <small style="color:#64748b;">List of work scope, subcon repair, and execution findings on engine <strong><?= htmlspecialchars($engine_scope) ?></strong>.</small>
                <table style="margin-top:14px;">
                    <thead>
                        <tr>
                            <th>Ticket No.</th>
                            <th>Category</th>
                            <th>Subject &amp; Workscope Description</th>
                            <th>Vendor / Scenario</th>
                            <th>Est. Cost &amp; TAT</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($tickets)): ?>
                            <tr><td colspan="6">No workscope items exist for this engine scope yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($tickets as $tk): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($tk['ticket_number']) ?></strong></td>
                                    <td><span class="badge"><?= htmlspecialchars($tk['category']) ?></span></td>
                                    <td>
                                        <strong><?= htmlspecialchars($tk['subject']) ?></strong><br>
                                        <small><?= nl2br(htmlspecialchars($tk['description'])) ?></small>
                                    </td>
                                    <td><?= htmlspecialchars($tk['vendor_name'] ?: ($tk['change_scenario'] ?: '-')) ?></td>
                                    <td>$<?= number_format((float)$tk['estimated_cost'], 2) ?><br><small>+<?= (int)$tk['additional_tat_days'] ?> days</small></td>
                                    <td><span class="badge"><?= htmlspecialchars($tk['flow_stage']) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

        <?php elseif ($active_tab === 'action_customer'): ?>
            <div class="card">
                <h2 style="margin:0 0 4px 0;">ACTIONS — Customer</h2>
                <small style="color:#64748b;">Click a ticket row below to open its full details, discussion, and activity log.</small>
                <?php if ($is_gmf_eo): ?>
                    <div style="margin:14px 0 8px 0; font-weight:600; color:#0f172a;">Create New Ticket (Customer Flow)</div>
                <?php endif; ?>
                <?php if ($is_gmf_eo): ?>
                    <div class="grid" style="grid-template-columns: repeat(3, 1fr); gap:14px; margin-bottom:18px;">
                        <div class="card" style="margin:0; border-top:4px solid #0284c7;">
                            <h3 style="margin-top:0;">1. PO Procurement</h3>
                            <p style="font-size:13px; color:#475569;">Part On/Off, part condition (New/OHC), NTE/NPPA contract, and supporting documents.</p>
                            <a href="ticket_form.php?category=<?= urlencode('PO Procurement') ?>" class="btn btn-primary" style="font-size:12px;">+ Submit PO Procurement</a>
                        </div>
                        <div class="card" style="margin:0; border-top:4px solid #06b6d4;">
                            <h3 style="margin-top:0;">2. Subcon Repair</h3>
                            <p style="font-size:13px; color:#475569;">PN identification, subcon cost breakdown, vendor selection, and contract review.</p>
                            <a href="ticket_form.php?category=<?= urlencode('SubCon') ?>" class="btn btn-primary" style="font-size:12px;">+ Submit Subcon Repair</a>
                        </div>
                        <div class="card" style="margin:0; border-top:4px solid #10b981;">
                            <h3 style="margin-top:0;">3. Execution &amp; Finding</h3>
                            <p style="font-size:13px; color:#475569;">Execution finding evaluation, WS/TAT/cost scenario changes, and approval.</p>
                            <a href="ticket_form.php?category=<?= urlencode('Execution & Finding') ?>" class="btn btn-primary" style="font-size:12px;">+ Submit Execution &amp; Finding</a>
                        </div>
                    </div>
                <?php endif; ?>
                <div style="margin-top:14px;">
                    <?php if (empty($tickets)): ?>
                        <p style="color:#64748b;">No tickets exist for this engine scope yet.</p>
                    <?php else: ?>
                        <?php foreach ($tickets as $tk): ?>
                            <?php
                            $tid   = (int)$tk['id'];
                            $tlogs = $logs_by_ticket[$tid] ?? [];
                            $st    = (string)($tk['flow_stage'] ?? '');
                            $st_badge = 'background:#dbeafe; color:#1e40af;';
                            if ($st === '4. Customer Approved') {
                                $st_badge = 'background:#dcfce7; color:#166534;';
                            } elseif (!empty($tk['customer_approval_note']) && $st === '2. GMF Internal Review') {
                                $st_badge = 'background:#fee2e2; color:#991b1b;';
                            }
                            ?>
                            <div class="ticket-bar" onclick="toggleTicketDrawer('cust-drawer-<?= $tid ?>')">
                                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                                    <div>
                                        <strong><?= htmlspecialchars($tk['ticket_number']) ?></strong> &mdash;
                                        <span><?= htmlspecialchars($tk['subject']) ?></span>
                                        <span class="badge" style="margin-left:6px;"><?= htmlspecialchars($tk['category']) ?></span>
                                    </div>
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <span style="font-size:12px; color:#475569;">$<?= number_format((float)$tk['estimated_cost'], 2) ?> | +<?= (int)$tk['additional_tat_days'] ?> days</span>
                                        <span class="badge" style="<?= $st_badge ?>"><?= htmlspecialchars($st) ?></span>
                                    </div>
                                </div>

                                <div id="cust-drawer-<?= $tid ?>" class="ticket-detail-drawer" onclick="event.stopPropagation();">
                                    <div style="font-size:13px; margin-bottom:10px;">
                                        <strong>Technical Details &amp; Description:</strong><br>
                                        <small>PN: <?= htmlspecialchars($tk['part_number'] ?: '-') ?> | SN: <?= htmlspecialchars($tk['serial_number'] ?: '-') ?> | PIC: <?= htmlspecialchars($tk['pic_name'] ?: '-') ?></small>
                                        <p style="margin:6px 0; color:#1e293b;"><?= nl2br(htmlspecialchars($tk['description'])) ?></p>
                                        <?php if (!empty($tk['attachment_file'])): ?>
                                            <a href="download.php?f=<?= rawurlencode($tk['attachment_file']) ?>" target="_blank" class="btn btn-primary" style="font-size:11px;">View Attachment</a>
                                        <?php endif; ?>
                                    </div>

                                    <div style="background:#f8fafc; padding:10px; border-radius:6px; border:1px solid #e2e8f0; margin-bottom:10px; font-size:12px;">
                                        <strong>Discussion:</strong>
                                        <div style="margin-top:6px;">
                                            <span style="color:#92400e;"><strong>Customer:</strong> <?= htmlspecialchars($tk['customer_approval_note'] ?: '-') ?></span><br>
                                            <span style="color:#1e40af;"><strong>EO:</strong> <?= htmlspecialchars($tk['eo_reply_note'] ?: '-') ?></span>
                                        </div>

                                        <?php if ($is_customer && $st !== '4. Customer Approved'): ?>
                                            <div style="margin-top:10px; display:flex; gap:6px; flex-wrap:wrap;">
                                                <?php if ($st === '3. Sent to Customer'): ?>
                                                    <form method="POST" action="Actions/update_stage.php" style="margin:0;" onsubmit="return confirm('Approve this ticket?');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="id" value="<?= $tid ?>">
                                                        <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to) ?>">
                                                        <button type="submit" name="action" value="approve" class="btn btn-approve" style="font-size:12px;">Approve</button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                            <form method="POST" action="Actions/update_stage.php" style="margin-top:8px;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= $tid ?>">
                                                <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to) ?>">
                                                <textarea name="customer_comment" rows="2" required placeholder="Write a discussion reply or the reason for rejecting..." style="font-size:12px; margin-bottom:6px;"></textarea>
                                                <div style="display:flex; gap:6px;">
                                                    <button type="submit" name="action" value="reply_revision" class="btn btn-primary" style="font-size:12px;">Send Reply</button>
                                                    <?php if ($st === '3. Sent to Customer'): ?>
                                                        <button type="submit" name="action" value="reject" class="btn btn-logout" style="font-size:12px;">Reject</button>
                                                    <?php endif; ?>
                                                </div>
                                            </form>
                                        <?php endif; ?>
                                    </div>

                                    <div style="font-size:12px; color:#475569;">
                                        <strong>Activity Log (<?= count($tlogs) ?>):</strong>
                                        <?php if (empty($tlogs)): ?>
                                            <div><small>No logs yet.</small></div>
                                        <?php else: ?>
                                            <ul style="padding-left:16px; margin:4px 0 0 0;">
                                                <?php foreach ($tlogs as $lg): ?>
                                                    <li><strong><?= htmlspecialchars($lg['stage_changed_to']) ?></strong> — <?= htmlspecialchars($lg['action_note']) ?> <small>(<?= htmlspecialchars($lg['updated_by']) ?>, <?= htmlspecialchars($lg['created_at']) ?>)</small></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

        <?php elseif ($active_tab === 'action_internal'): ?>
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h2 style="margin:0 0 4px 0;">ACTIONS — Internal (GMF EO)</h2>
                        <small style="color:#64748b;">Internal ticket management for engine <strong><?= htmlspecialchars($engine_scope) ?></strong>.</small>
                    </div>
                    <a href="index.php?customer_id=<?= $customer_id ?>" class="btn btn-primary">Open Full Ticket Summary &rarr;</a>
                </div>


                <table>
                    <thead>
                        <tr>
                            <th>Ticket No.</th>
                            <th>Category</th>
                            <th>Subject</th>
                            <th>Cost &amp; TAT</th>
                            <th>Status</th>
                            <th>Quick Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($tickets)): ?>
                            <tr><td colspan="6">No internal tickets exist for this engine scope yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($tickets as $tk): ?>
                                <?php $tid = (int)$tk['id']; ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($tk['ticket_number']) ?></strong></td>
                                    <td><span class="badge"><?= htmlspecialchars($tk['category']) ?></span></td>
                                    <td>
                                        <?= htmlspecialchars($tk['subject']) ?>
                                        <?php if (!empty($tk['customer_approval_note']) && ($tk['flow_stage'] ?? '') !== '4. Customer Approved'): ?>
                                            <div style="margin-top:4px; font-size:12px; color:#92400e; background:#fffbeb; border:1px solid #fde68a; border-radius:6px; padding:4px 6px;">
                                                <strong>Customer Note:</strong> <?= nl2br(htmlspecialchars($tk['customer_approval_note'])) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>$<?= number_format((float)$tk['estimated_cost'], 2) ?> (+<?= (int)$tk['additional_tat_days'] ?> days)</td>
                                    <td><span class="badge"><?= htmlspecialchars($tk['flow_stage']) ?></span></td>
                                    <td>
                                        <?php
                                        $can_revise_tk = $is_gmf_eo && in_array($tk['flow_stage'], ['1. Ticketing (Draft/Open)', '2. GMF Internal Review', '3. Sent to Customer'], true);
                                        $can_send_tk   = $is_gmf_eo && in_array($tk['flow_stage'], ['1. Ticketing (Draft/Open)', '2. GMF Internal Review'], true);
                                        ?>
                                        <?php if ($can_send_tk): ?>
                                            <form method="POST" action="Actions/update_stage.php" style="margin:0 0 6px 0;" onsubmit="return confirm('Send this ticket to the Customer for approval?');">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= $tid ?>">
                                                <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to) ?>">
                                                <button type="submit" name="action" value="send_customer" class="btn btn-send" style="font-size:11px;">Send to Customer</button>
                                            </form>
                                        <?php else: ?>
                                            <a class="btn btn-primary" style="font-size:11px;" href="<?= $base_ws_url ?>&tab=action_customer">View Details</a>
                                        <?php endif; ?>

                                        <?php if ($can_revise_tk): ?>
                                            <details style="margin-top:6px;">
                                                <summary style="cursor:pointer; font-size:12px; color:#0369a1; font-weight:600;">Revise / Reply to Customer</summary>
                                                <form method="POST" action="Actions/revise_ticket.php" enctype="multipart/form-data" style="margin-top:8px; min-width:260px;">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="revise_ticket" value="1">
                                                    <input type="hidden" name="id" value="<?= $tid ?>">
                                                    <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to) ?>">
                                                    <label style="font-size:11px;">Subject</label>
                                                    <input type="text" name="subject" value="<?= htmlspecialchars($tk['subject']) ?>" required style="margin-bottom:6px;">
                                                    <label style="font-size:11px;">Description</label>
                                                    <textarea name="description" rows="3" required style="margin-bottom:6px;"><?= htmlspecialchars($tk['description']) ?></textarea>
                                                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:6px; margin-bottom:6px;">
                                                        <div><label style="font-size:11px;">PN</label><input type="text" name="part_number" value="<?= htmlspecialchars($tk['part_number'] ?? '') ?>"></div>
                                                        <div><label style="font-size:11px;">SN</label><input type="text" name="serial_number" value="<?= htmlspecialchars($tk['serial_number'] ?? '') ?>"></div>
                                                        <div><label style="font-size:11px;">Est. Cost ($)</label><input type="number" step="0.01" min="0" name="estimated_cost" value="<?= htmlspecialchars((string)($tk['estimated_cost'] ?? 0)) ?>"></div>
                                                        <div><label style="font-size:11px;">+TAT (days)</label><input type="number" min="0" name="additional_tat_days" value="<?= (int)($tk['additional_tat_days'] ?? 0) ?>"></div>
                                                    </div>
                                                    <label style="font-size:11px;">EO Reply to Customer</label>
                                                    <textarea name="eo_reply_note" rows="2" placeholder="Describe the changes made..." style="margin-bottom:6px;"><?= htmlspecialchars($tk['eo_reply_note'] ?? '') ?></textarea>
                                                    <label style="font-size:11px;">New attachment (optional: PDF/JPG/PNG/WEBP, max <?= htmlspecialchars(storage_max_label()) ?>)</label>
                                                    <input type="file" name="attachment_file" style="margin-bottom:6px;">
                                                    <button type="submit" class="btn btn-primary" style="font-size:11px;">Save Revision</button>
                                                </form>
                                            </details>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </main>
</div>

<script>
function toggleTicketDrawer(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.style.display = (el.style.display === 'none' || el.style.display === '') ? 'block' : 'none';
}

function updatePlanEndPreview() {
    const startEl = document.getElementById('plan_start_input');
    const daysEl  = document.getElementById('plan_days_input');
    const outEl   = document.getElementById('plan_end_preview');
    if (!startEl || !daysEl || !outEl) return;

    if (!startEl.value) {
        outEl.value = '-';
        return;
    }
    const days  = Math.max(1, parseInt(daysEl.value || '1', 10));
    const parts = startEl.value.split('-');
    if (parts.length !== 3) return;

    const dt = new Date(Date.UTC(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10)));
    dt.setUTCDate(dt.getUTCDate() + (days - 1));
    outEl.value = dt.toISOString().slice(0, 10);
}

document.addEventListener('DOMContentLoaded', updatePlanEndPreview);
</script>

<?php require_once "Partials/footer.php"; ?>
