<?php
/**
 * Session yang aman untuk hosting stateless (Vercel / Docker multi-instance).
 *
 * Session PHP bawaan disimpan di file lokal container: hilang saat container diganti dan tidak
 * dibagi antar instance, sehingga pengguna "terlempar" ke halaman login secara acak.
 * Dengan SESSION_DRIVER=db, session disimpan di tabel `app_sessions` pada database yang sama.
 *
 * SESSION_DRIVER   db | file  (default: file = perilaku lama / XAMPP)
 * SESSION_LIFETIME detik tidak aktif sebelum session kedaluwarsa (default 28800 = 8 jam)
 */

require_once __DIR__ . '/db_connect.php';

if (!class_exists('DbSessionHandler', false)) {

    final class DbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
    {
        private int $ttl;

        public function __construct(int $ttl)
        {
            $this->ttl = $ttl;
        }

        public function open(string $path, string $name): bool
        {
            return true;
        }

        public function close(): bool
        {
            return true;
        }

        public function read(string $id): string|false
        {
            $db = app_db_connect();
            $now = time();
            $stmt = $db->prepare('SELECT data FROM app_sessions WHERE id = ? AND expires_at > ?');
            if (!$stmt) {
                error_log('Session read gagal: ' . $db->error . ' (sudah menjalankan database/vercel_tables.sql?)');
                return '';
            }
            $stmt->bind_param('si', $id, $now);
            $stmt->execute();
            $stmt->bind_result($data);
            $found = $stmt->fetch();
            $stmt->close();
            return $found ? (string)$data : '';
        }

        public function write(string $id, string $data): bool
        {
            // Session kosong (pengunjung anonim / bot / health check) tidak perlu disimpan.
            if ($data === '') {
                return true;
            }

            $db = app_db_connect();
            $exp = time() + $this->ttl;
            $stmt = $db->prepare('REPLACE INTO app_sessions (id, data, expires_at) VALUES (?, ?, ?)');
            if (!$stmt) {
                error_log('Session write gagal: ' . $db->error);
                return false;
            }
            $stmt->bind_param('ssi', $id, $data, $exp);
            $ok = $stmt->execute();
            if (!$ok) error_log('Session write gagal: ' . $stmt->error);
            $stmt->close();
            return $ok;
        }

        public function destroy(string $id): bool
        {
            $db = app_db_connect();
            $stmt = $db->prepare('DELETE FROM app_sessions WHERE id = ?');
            if (!$stmt) return false;
            $stmt->bind_param('s', $id);
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        }

        public function gc(int $max_lifetime): int|false
        {
            $db = app_db_connect();
            $now = time();
            $stmt = $db->prepare('DELETE FROM app_sessions WHERE expires_at < ?');
            if (!$stmt) return false;
            $stmt->bind_param('i', $now);
            $stmt->execute();
            $n = $stmt->affected_rows;
            $stmt->close();
            return $n;
        }

        // Dipakai session.use_strict_mode: ID yang tidak dikenal ditolak (mencegah session fixation).
        public function validateId(string $id): bool
        {
            $db = app_db_connect();
            $now = time();
            $stmt = $db->prepare('SELECT 1 FROM app_sessions WHERE id = ? AND expires_at > ?');
            if (!$stmt) return false;
            $stmt->bind_param('si', $id, $now);
            $stmt->execute();
            $stmt->store_result();
            $ok = $stmt->num_rows > 0;
            $stmt->close();
            return $ok;
        }

        // Dipanggil saat data session tidak berubah (lazy_write): cukup perpanjang masa berlaku.
        public function updateTimestamp(string $id, string $data): bool
        {
            $db = app_db_connect();
            $exp = time() + $this->ttl;
            $stmt = $db->prepare('UPDATE app_sessions SET expires_at = ? WHERE id = ?');
            if (!$stmt) return false;
            $stmt->bind_param('is', $exp, $id);
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        }
    }
}

function app_session_start(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }

    $ttl = (int)(getenv('SESSION_LIFETIME') ?: 28800);
    if ($ttl < 60) $ttl = 28800;

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)$ttl);

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if (strtolower((string)getenv('SESSION_DRIVER')) === 'db') {
        session_set_save_handler(new DbSessionHandler($ttl), true);
    }

    session_start();
}
