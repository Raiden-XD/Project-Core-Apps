<?php

require_once "Config/db.php";

require_once __DIR__ . '/Config/session.php';
app_session_start();

$error = '';

/*
|--------------------------------------------------------------------------
| Jika pengguna sudah login, arahkan ke landing page.
|--------------------------------------------------------------------------
*/
if (!empty($_SESSION['user_id'])) {
    header("Location: landing.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| Proses login
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {

        $error = "Email and password are required.";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $error = "Invalid email format.";

    } else {

        /*
        |--------------------------------------------------------------------------
        | Ambil akun dan mapping Customer PIC.
        |--------------------------------------------------------------------------
        | Kolom users.customer_pic_id harus sudah ditambahkan melalui migrasi DB.
        |--------------------------------------------------------------------------
        */
        $sql = "
            SELECT
                u.id,
                u.name,
                u.email,
                u.password,
                u.role,
                u.customer_id,
                u.engine_scope,
                u.customer_pic_id,

                cp.id AS mapped_pic_id,
                cp.pic_name,
                cp.pic_email,
                cp.engine_scope AS pic_engine_scope,
                cp.is_active AS pic_is_active

            FROM (
                SELECT
                    u0.id,
                    u0.name,
                    u0.email,
                    u0.password,
                    u0.role,
                    u0.customer_id,
                    u0.engine_scope,
                    u0.customer_pic_id,
                    COALESCE(
                        u0.customer_pic_id,
                        (
                            SELECT cp2.id
                            FROM customer_pics cp2
                            WHERE cp2.customer_id = u0.customer_id
                              AND (
                                  (
                                      cp2.pic_email IS NOT NULL
                                      AND TRIM(cp2.pic_email) <> ''
                                      AND LOWER(TRIM(cp2.pic_email)) = LOWER(TRIM(u0.email))
                                  )
                                  OR LOWER(TRIM(cp2.pic_name)) = LOWER(TRIM(u0.name))
                              )
                            ORDER BY
                                CASE
                                    WHEN cp2.pic_email IS NOT NULL
                                     AND TRIM(cp2.pic_email) <> ''
                                     AND LOWER(TRIM(cp2.pic_email)) = LOWER(TRIM(u0.email))
                                    THEN 0
                                    ELSE 1
                                END,
                                cp2.id ASC
                            LIMIT 1
                        )
                    ) AS resolved_pic_id
                FROM users u0
                WHERE LOWER(TRIM(u0.email)) = LOWER(TRIM(?))
                LIMIT 1
            ) u

            LEFT JOIN customer_pics cp
                ON cp.id = u.resolved_pic_id
                AND cp.customer_id = u.customer_id
        ";

        $stmt = $conn->prepare($sql);

        if (!$stmt) {

            error_log("Login prepare error: " . $conn->error);
            $error = "A system error occurred. Please try again.";

        } else {

            $stmt->bind_param("s", $email);

            if (!$stmt->execute()) {

                error_log("Login execute error: " . $stmt->error);
                $error = "A system error occurred. Please try again.";

            } else {

                $result = $stmt->get_result();
                $user = $result ? $result->fetch_assoc() : null;

                if (
                    !$user ||
                    !password_verify($password, $user['password'])
                ) {

                    $error = "Incorrect email or password.";

                } else {

                    $role = strtolower(trim($user['role'] ?? ''));

                    /*
                    |--------------------------------------------------------------------------
                    | Validasi role
                    |--------------------------------------------------------------------------
                    */
                    $allowed_roles = [
                        'admin',
                        'gmf_staff',
                        'customer'
                    ];

                    if (!in_array($role, $allowed_roles, true)) {

                        $error = "Unrecognized account role.";

                    } else {

                        /*
                        |--------------------------------------------------------------------------
                        | Validasi khusus Customer PIC
                        |--------------------------------------------------------------------------
                        */
                        if ($role === 'customer') {

                            // customer_pic_id boleh masih kosong: akun yang dibuat lewat Manage Customers belum
                            // tersambung ke PIC, dan penyambungannya dilakukan otomatis di bawah (mapped_pic_id).
                            if (
                                empty($user['customer_id']) ||
                                empty($user['mapped_pic_id'])
                            ) {

                                $error = "This Customer account is not linked to a Customer PIC. Please contact the GMF Admin.";

                            } elseif ((int)$user['pic_is_active'] !== 1) {

                                $error = "This Customer PIC is inactive. Please contact the GMF Admin.";

                            } elseif (
                                empty($user['pic_engine_scope'])
                            ) {

                                $error = "The engine scope of this Customer PIC has not been set. Please contact the GMF Admin.";

                            } else {

                                /*
                                |--------------------------------------------------------------------------
                                | Login berhasil untuk Customer PIC.
                                |--------------------------------------------------------------------------
                                */
                                $customer_pic_id = (int)$user['mapped_pic_id'];
                                $engine_scope = trim($user['pic_engine_scope']);

                                // Simpan mapping otomatis agar akun tidak perlu dicocokkan ulang.
                                if (empty($user['customer_pic_id'])) {
                                    $map_stmt = $conn->prepare("
                                        UPDATE users
                                        SET customer_pic_id = ?
                                        WHERE id = ?
                                          AND customer_id = ?
                                          AND customer_pic_id IS NULL
                                    ");

                                    if ($map_stmt) {
                                        $account_id = (int)$user['id'];
                                        $mapped_customer_id = (int)$user['customer_id'];
                                        $map_stmt->bind_param(
                                            "iii",
                                            $customer_pic_id,
                                            $account_id,
                                            $mapped_customer_id
                                        );

                                        if (!$map_stmt->execute()) {
                                            error_log("Failed to save Customer PIC mapping: " . $map_stmt->error);
                                        }

                                        $map_stmt->close();
                                    } else {
                                        error_log("Customer PIC mapping prepare failed: " . $conn->error);
                                    }
                                }

                            }

                        } else {

                            /*
                            |--------------------------------------------------------------------------
                            | Admin dan GMF Staff.
                            |--------------------------------------------------------------------------
                            */
                            $customer_pic_id = null;
                            $engine_scope = trim($user['engine_scope'] ?? '');

                        }

                        /*
                        |--------------------------------------------------------------------------
                        | Buat session jika seluruh validasi berhasil.
                        |--------------------------------------------------------------------------
                        */
                        if ($error === '') {

                            session_regenerate_id(true);

                            // Bersihkan session lama.
                            unset(
                                $_SESSION['user_id'],
                                $_SESSION['user_name'],
                                $_SESSION['user_email'],
                                $_SESSION['user_role'],
                                $_SESSION['customer_id'],
                                $_SESSION['customer_pic_id'],
                                $_SESSION['engine_scope'],
                                $_SESSION['user_is_active']
                            );

                            // Session utama.
                            $_SESSION['user_id'] = (int)$user['id'];
                            $_SESSION['user_name'] = $user['name'];
                            $_SESSION['user_email'] = $user['email'];
                            $_SESSION['user_role'] = $role;

                            // Session customer.
                            $_SESSION['customer_id'] = !empty($user['customer_id'])
                                ? (int)$user['customer_id']
                                : null;

                            // Session Customer PIC.
                            $_SESSION['customer_pic_id'] = $customer_pic_id;

                            // Engine scope.
                            $_SESSION['engine_scope'] = $engine_scope;

                            $_SESSION['user_is_active'] = 1;

                            header("Location: landing.php");
                            exit;
                        }
                    }
                }
            }

            $stmt->close();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Login - CRM MRO</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            margin: 0;
            padding: 20px;
        }

        .login-box {
            background: #fff;
            padding: 28px;
            border-radius: 10px;
            width: 100%;
            max-width: 380px;
            box-shadow: 0 2px 12px rgba(0, 0, 0, 0.10);
        }

        .login-box h2 {
            margin-top: 0;
            margin-bottom: 22px;
            color: #1f2937;
        }

        label {
            display: block;
            font-size: 13px;
            font-weight: bold;
            margin-bottom: 6px;
            color: #374151;
        }

        input {
            width: 100%;
            padding: 11px;
            margin-bottom: 16px;
            border: 1px solid #d1d5db;
            border-radius: 5px;
            font-size: 14px;
        }

        input:focus {
            outline: none;
            border-color: #2563eb;
        }

        button {
            width: 100%;
            padding: 11px;
            background: #1d4ed8;
            color: #fff;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-weight: bold;
            font-size: 14px;
        }

        button:hover {
            background: #1e40af;
        }

        .error {
            color: #b91c1c;
            font-size: 13px;
            margin-bottom: 16px;
            background: #fef2f2;
            padding: 10px;
            border-radius: 5px;
            border: 1px solid #fecaca;
        }

        .hint {
            font-size: 12px;
            color: #555;
            background: #f9fafb;
            padding: 12px;
            border-radius: 5px;
            margin-top: 18px;
            line-height: 1.7;
        }

        .hint strong {
            color: #374151;
        }
    </style>
</head>

<body>

    <div class="login-box">

        <h2>Login CRM MRO</h2>

        <?php if ($error !== ''): ?>
            <div class="error">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="">

            <label for="email">Email</label>

            <input
                type="email"
                id="email"
                name="email"
                required
                autocomplete="username"
                placeholder="e.g. staff@gmf.local"
                value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
            >

            <label for="password">Password</label>

            <input
                type="password"
                id="password"
                name="password"
                required
                autocomplete="current-password"
                placeholder="Enter your password"
            >

            <button type="submit">
                Sign In
            </button>

        </form>

        <div class="hint">
            <strong>Demo Accounts:</strong><br>
            Admin: <code>admin@gmf.local</code><br>
            GMF / EO: <code>staff@gmf.local</code><br>
            Customer PIC: use a Customer account that is linked to a PIC record.
            <br><br>
            Passwords follow those registered in the database.
        </div>

    </div>

</body>
</html>
