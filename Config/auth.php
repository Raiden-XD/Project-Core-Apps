<?php

require_once __DIR__ . '/session.php';
app_session_start();


function require_login(): void
{
    if (empty($_SESSION['user_id'])) {
        header("Location: login.php");
        exit;
    }
}


function current_user(): array
{
    return [
        'id'              => isset($_SESSION['user_id'])
            ? (int)$_SESSION['user_id']
            : null,

        'name'            => $_SESSION['user_name'] ?? 'Guest',

        'email'           => $_SESSION['user_email'] ?? '',

        'role'            => $_SESSION['user_role'] ?? '',

        'customer_id'     => isset($_SESSION['customer_id'])
            ? (int)$_SESSION['customer_id']
            : null,

        'customer_pic_id' => isset($_SESSION['customer_pic_id'])
            ? (int)$_SESSION['customer_pic_id']
            : null,

        'engine_scope'    => $_SESSION['engine_scope'] ?? '',

        'is_active'       => isset($_SESSION['user_is_active'])
            ? (int)$_SESSION['user_is_active']
            : 1
    ];
}

function has_role(string $role): bool
{
    $user = current_user();

    return strtolower(trim($user['role'])) === strtolower(trim($role));
}


function is_gmf_staff(): bool
{
    return has_role('gmf_staff');
}


function is_customer(): bool
{
    return has_role('customer');
}


function is_admin(): bool
{
    return has_role('admin');
}


function require_customer_pic(): void
{
    require_login();

    $user = current_user();

    if (
        $user['role'] !== 'customer' ||
        empty($user['customer_id']) ||
        empty($user['customer_pic_id'])
    ) {
        http_response_code(403);
        exit('Akun Customer PIC belum terhubung dengan identitas PIC yang valid.');
    }
}

function customer_can_access_ticket(array $ticket): bool
{
    $user = current_user();

    if ($user['role'] !== 'customer') {
        return false;
    }

    if (
        empty($user['customer_id']) ||
        empty($user['customer_pic_id'])
    ) {
        return false;
    }

    return
        isset($ticket['customer_id'], $ticket['customer_pic_id']) &&
        (int)$ticket['customer_id'] === (int)$user['customer_id'] &&
        (int)$ticket['customer_pic_id'] === (int)$user['customer_pic_id'];
}


function clear_user_session(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();
}
