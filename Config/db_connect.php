<?php
/**
 * Koneksi database berbasis environment variable.
 *
 * Urutan sumber konfigurasi:
 *   1. DATABASE_URL  (mysql://user:pass@host:port/nama_db)
 *   2. DB_HOST / DB_PORT / DB_USER / DB_PASS / DB_NAME
 *   3. Nilai lama untuk XAMPP lokal (127.0.0.1:3307, root, tanpa password)
 *
 * SSL (umumnya wajib di database cloud):
 *   DB_SSL=1            aktifkan TLS
 *   DB_SSL_CA=/path/ca  sertifikat CA (opsional; default memakai CA bundle sistem)
 *   DB_SSL_VERIFY=0     matikan verifikasi sertifikat server (TLS tetap aktif, tetapi tidak aman dari MITM)
 */

function app_db_config(): array
{
    $cfg = [
        'host' => '127.0.0.1',
        'port' => 3307,
        'user' => 'root',
        'pass' => '',
        'name' => 'crm_mro_ticketing',
    ];

    $url = getenv('DATABASE_URL');
    if ($url !== false && $url !== '') {
        $p = parse_url($url);
        if (is_array($p) && !empty($p['host'])) {
            $cfg['host'] = $p['host'];
            if (!empty($p['port'])) $cfg['port'] = (int)$p['port'];
            if (isset($p['user']))  $cfg['user'] = urldecode($p['user']);
            if (isset($p['pass']))  $cfg['pass'] = urldecode($p['pass']);
            if (!empty($p['path'])) $cfg['name'] = ltrim(urldecode($p['path']), '/');
        }
    }

    $map = ['DB_HOST' => 'host', 'DB_PORT' => 'port', 'DB_USER' => 'user', 'DB_PASS' => 'pass', 'DB_NAME' => 'name'];
    foreach ($map as $env => $key) {
        $v = getenv($env);
        if ($v !== false && $v !== '') {
            $cfg[$key] = ($key === 'port') ? (int)$v : $v;
        }
    }

    $cfg['ssl'] = filter_var((string)getenv('DB_SSL'), FILTER_VALIDATE_BOOLEAN);
    $cfg['ssl_ca'] = (string)getenv('DB_SSL_CA');
    $cfg['ssl_verify'] = ((string)getenv('DB_SSL_VERIFY')) !== '0';

    return $cfg;
}

/**
 * Satu koneksi per request (dipakai bersama oleh halaman dan session handler).
 */
function app_db_connect(): mysqli
{
    static $conn = null;
    if ($conn instanceof mysqli) {
        return $conn;
    }

    // Perilaku mysqli harus sama di semua versi PHP: PHP >= 8.1 melempar exception secara default.
    // Seluruh kode aplikasi memeriksa nilai kembalian execute()/prepare(), jadi matikan mode exception.
    mysqli_report(MYSQLI_REPORT_OFF);

    $cfg = app_db_config();
    $c = mysqli_init();
    $c->options(MYSQLI_OPT_CONNECT_TIMEOUT, 10);

    $flags = 0;
    if ($cfg['ssl']) {
        $ca = $cfg['ssl_ca'];
        if ($ca === '') {
            foreach (['/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt'] as $cand) {
                if (is_file($cand)) { $ca = $cand; break; }
            }
        }
        $c->ssl_set(null, null, $ca !== '' ? $ca : null, null, null);
        $flags = MYSQLI_CLIENT_SSL;
        if (!$cfg['ssl_verify']) {
            $flags |= MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
        }
    }

    if (!@$c->real_connect($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name'], (int)$cfg['port'], null, $flags)) {
        error_log('Koneksi database gagal (' . $cfg['host'] . ':' . $cfg['port'] . '): ' . $c->connect_error);
        http_response_code(503);
        die('Koneksi database gagal. Silakan coba beberapa saat lagi.');
    }

    $c->set_charset('utf8mb4');
    // Zona waktu + STRICT: tanggal tidak valid (mis. '0000-00-00') ditolak database, tidak lagi disimpan diam-diam.
    $c->query("SET time_zone = '+07:00', sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

    $conn = $c;
    return $conn;
}
