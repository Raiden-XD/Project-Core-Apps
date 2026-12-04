<?php
/**
 * Memindahkan file dari folder uploads/ lama ke tabel `uploaded_files` (jalankan sekali dari CLI).
 *
 *   DATABASE_URL="mysql://user:pass@host:3306/db" DB_SSL=1 php scripts/import_uploads.php [folder]
 *
 * Aman dijalankan ulang: file yang sudah ada dilewati. Folder default: uploads/
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Hanya untuk CLI.\n");
}

define('STORAGE_ALLOW_CLI', true);
require_once __DIR__ . '/../Config/db_connect.php';
require_once __DIR__ . '/../Config/storage.php';

$dir = rtrim($argv[1] ?? (__DIR__ . '/../uploads'), '/\\');
if (!is_dir($dir)) {
    fwrite(STDERR, "Folder tidak ditemukan: $dir\n");
    exit(1);
}

$conn = app_db_connect();
$ok = $skip = $fail = 0;

foreach (scandir($dir) as $name) {
    $path = $dir . DIRECTORY_SEPARATOR . $name;
    if (!is_file($path) || $name[0] === '.' || !preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
        continue;
    }
    if (storage_fetch($conn, $name)) {
        echo "SKIP  $name (sudah ada)\n";
        $skip++;
        continue;
    }
    if (filesize($path) > 15 * 1024 * 1024) {
        echo "GAGAL $name (lebih dari 15 MB)\n";
        $fail++;
        continue;
    }
    // Impor memakai batas besar: ini data lama, bukan upload baru lewat Vercel.
    putenv('UPLOAD_MAX_MB=15');
    if (storage_save_upload($conn, $path, $name, null)) {
        echo "OK    $name\n";
        $ok++;
    } else {
        echo "GAGAL $name\n";
        $fail++;
    }
}

echo "\nSelesai: $ok diimpor, $skip dilewati, $fail gagal.\n";
exit($fail > 0 ? 1 : 0);
