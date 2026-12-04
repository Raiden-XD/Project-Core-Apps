<?php
require_once "../Config/db.php";
require_once "../Config/auth.php";
require_once "../Config/security.php";
require_once "../Config/eo_scope.php";
require_login();

$user  = current_user();
$actor = $user['name'] . " (" . $user['role'] . ")";

/**
 * Kembali ke halaman asal (hanya mro_workspace.php yang diizinkan), default ke index.php.
 */
function back_to_origin(): void
{
    $to = (string)($_POST['return_to'] ?? '');
    if ($to !== '' && preg_match('/^mro_workspace\.php\?[A-Za-z0-9_%&=.+\-]*$/', $to)) {
        header("Location: ../" . $to);
    } else {
        header("Location: ../index.php");
    }
    exit;
}

// Perubahan status HANYA lewat POST + CSRF (sebelumnya approve/kirim bisa dipicu lewat link GET).
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: ../index.php");
    exit;
}
if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit("Token keamanan tidak valid. Silakan kembali dan muat ulang halaman.");
}

$id     = (int)($_POST['id'] ?? 0);
$action = (string)($_POST['action'] ?? '');
$note   = trim((string)($_POST['customer_comment'] ?? ''));
$eo_note = trim((string)($_POST['eo_reply_note'] ?? ''));

if ($id <= 0) {
    back_to_origin();
}

$add_log = function (int $ticket_id, string $stage, string $log_note) use ($conn, $actor): void {
    $log = $conn->prepare("INSERT INTO ticket_logs (ticket_id, stage_changed_to, action_note, updated_by) VALUES (?, ?, ?, ?)");
    if ($log) {
        $log->bind_param("isss", $ticket_id, $stage, $log_note, $actor);
        $log->execute();
        $log->close();
    }
};

$STAGE_DRAFT    = '1. Ticketing (Draft/Open)';
$STAGE_REVIEW   = '2. GMF Internal Review';
$STAGE_SENT     = '3. Sent to Customer';
$STAGE_APPROVED = '4. Customer Approved';

// ===== BALASAN EO UNTUK CUSTOMER: Action Customer -> Diskusi =====
if ($action === 'eo_reply' && ($user['role'] ?? '') === 'gmf_staff') {
    if ($eo_note !== '') {
        $uid = (int)$user['id'];

        $check = $conn->prepare("SELECT
                t.customer_id,
                t.customer_pic_id,
                t.category,
                t.flow_stage,
                COALESCE(NULLIF(t.engine_scope, ''), cp.engine_scope) AS engine_scope
            FROM crm_tickets t
            LEFT JOIN customer_pics cp ON cp.id = t.customer_pic_id
            WHERE t.id = ?
            LIMIT 1");

        if ($check) {
            $check->bind_param('i', $id);
            $check->execute();
            $ticket = $check->get_result()->fetch_assoc();
            $check->close();

            if ($ticket) {
                $stage = (string)$ticket['flow_stage'];
                $allowed_stages = [$STAGE_DRAFT, $STAGE_REVIEW, $STAGE_SENT];
                $scopes = get_eo_scopes($conn, $uid);

                $can_discuss = in_array($stage, $allowed_stages, true)
                    && eo_can_use_pic(
                        $scopes,
                        (int)$ticket['customer_id'],
                        (int)$ticket['customer_pic_id'],
                        (string)$ticket['engine_scope'],
                        (string)$ticket['category']
                    );

                if ($can_discuss) {
                    $upd = $conn->prepare("UPDATE crm_tickets
                        SET eo_reply_note = ?,
                            has_new_eo_reply = 1,
                            has_new_customer_reply = 0
                        WHERE id = ? AND flow_stage = ?");

                    if ($upd) {
                        $upd->bind_param('sis', $eo_note, $id, $stage);
                        if ($upd->execute() && $upd->affected_rows > 0) {
                            $add_log($id, $stage, '[BALASAN EO UNTUK CUSTOMER] ' . $eo_note);
                        }
                        $upd->close();
                    }
                }
            }
        }
    }
    back_to_origin();
}

// ===== Aksi CUSTOMER =====
if ($user['role'] === 'customer' && !empty($user['customer_id'])) {
    $cid = (int)$user['customer_id'];

    $q = $conn->prepare("SELECT flow_stage, customer_approval_note FROM crm_tickets WHERE id = ? AND customer_id = ? LIMIT 1");
    $q->bind_param("ii", $id, $cid);
    $q->execute();
    $tk = $q->get_result()->fetch_assoc();
    $q->close();

    if ($tk) {
        $stage = (string)$tk['flow_stage'];
        // Customer hanya boleh bertindak pada tiket yang memang sudah dikirim ke mereka
        // (stage 3) atau sedang direvisi EO setelah mereka beri catatan (stage 2 + ada catatan).
        $visible = ($stage === $STAGE_SENT)
            || ($stage === $STAGE_REVIEW && trim((string)($tk['customer_approval_note'] ?? '')) !== '');

        if ($visible && $action === 'approve' && $stage === $STAGE_SENT) {
            $stmt = $conn->prepare("UPDATE crm_tickets
                                    SET flow_stage = ?, approved_at = NOW(),
                                        has_new_customer_reply = 0, has_new_eo_reply = 0,
                                        customer_approval_note = COALESCE(NULLIF(customer_approval_note, ''), 'Approved by Customer PIC')
                                    WHERE id = ? AND customer_id = ? AND flow_stage = ?");
            $stmt->bind_param("siis", $STAGE_APPROVED, $id, $cid, $STAGE_SENT);
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                $add_log($id, $STAGE_APPROVED, "Disetujui langsung oleh Customer");
            }
            $stmt->close();

        } elseif ($visible && $action === 'reject' && $stage === $STAGE_SENT) {
            if ($note === '') {
                $note = "Ditolak / diminta revisi oleh Customer tanpa catatan tambahan";
            }
            $stmt = $conn->prepare("UPDATE crm_tickets
                                    SET flow_stage = ?, customer_approval_note = ?,
                                        has_new_customer_reply = 1, has_new_eo_reply = 0
                                    WHERE id = ? AND customer_id = ? AND flow_stage = ?");
            $stmt->bind_param("ssiis", $STAGE_REVIEW, $note, $id, $cid, $STAGE_SENT);
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                $add_log($id, $STAGE_REVIEW, "[REJECT / REVISI] " . $note);
            }
            $stmt->close();

        } elseif ($visible && $action === 'reply_revision' && $note !== '') {
            // Balasan diskusi: tahap tiket TIDAK berubah, jadi log memakai tahap saat ini (bukan tahap palsu).
            $stmt = $conn->prepare("UPDATE crm_tickets
                                    SET customer_approval_note = ?, has_new_customer_reply = 1, has_new_eo_reply = 0
                                    WHERE id = ? AND customer_id = ? AND flow_stage = ?");
            $stmt->bind_param("siis", $note, $id, $cid, $stage);
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                $add_log($id, $stage, "[BALASAN CUSTOMER] " . $note);
            }
            $stmt->close();
        }
    }
    back_to_origin();
}

// ===== Aksi EO (GMF staff) =====
if ($action === 'send_customer' && $user['role'] === 'gmf_staff') {
    $uid       = (int)$user['id'];
    $from_draft = '1. Ticketing (Draft/Open)';
    $stmt = $conn->prepare("UPDATE crm_tickets
                            SET flow_stage = ?, has_new_eo_reply = 1, has_new_customer_reply = 0
                            WHERE id = ? AND created_by_user_id = ? AND flow_stage IN (?, ?)");
    $stmt->bind_param("siiss", $STAGE_SENT, $id, $uid, $from_draft, $STAGE_REVIEW);
    if ($stmt->execute() && $stmt->affected_rows > 0) {
        $add_log($id, $STAGE_SENT, "Tiket dikirim ke Customer untuk approval");
    }
    $stmt->close();
}

back_to_origin();
