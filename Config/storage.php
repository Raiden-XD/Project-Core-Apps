<?php
/**
 * Penyimpanan lampiran di database (tabel `uploaded_files`).
 *
 * Disk container Vercel tidak permanen dan tidak dibagi antar instance, jadi file upload tidak
 * boleh ditulis ke folder uploads/. Kolom crm_tickets.attachment_file / evidence_doc /
 * technical_attach_doc tetap berisi nama file seperti sebelumnya; isinya diambil lewat download.php
 * (yang sekaligus memeriksa hak akses, berbeda dengan folder uploads/ lama yang bisa dibuka siapa saja).
 *
 * UPLOAD_MAX_MB  batas ukuran per file (default 4). Platform Vercel membatasi badan request 4,5 MB;
 *                form tiket maupun revisi hanya membawa satu file per request.
 */

function storage_max_bytes(): int
{
    $mb = (float)(getenv('UPLOAD_MAX_MB') ?: 4);
    if ($mb <= 0) $mb = 4;
    return (int)($mb * 1024 * 1024);
}

function storage_max_label(): string
{
    $mb = storage_max_bytes() / 1048576;
    return rtrim(rtrim(number_format($mb, 1, ',', ''), '0'), ',') . ' MB';
}

function storage_mime_for(string $filename): string
{
    $map = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    return $map[$ext] ?? 'application/octet-stream';
}

/**
 * Simpan file hasil upload (path sementara PHP) ke database dengan nama $filename.
 */
function storage_save_upload(mysqli $conn, string $tmp_path, string $filename, ?int $user_id = null): bool
{
    if (!is_uploaded_file($tmp_path) && !(defined('STORAGE_ALLOW_CLI') && is_file($tmp_path))) {
        return false;
    }

    $size = (int)filesize($tmp_path);
    if ($size <= 0 || $size > storage_max_bytes()) {
        return false;
    }

    $fh = fopen($tmp_path, 'rb');
    if (!$fh) {
        return false;
    }

    $mime = storage_mime_for($filename);
    $stmt = $conn->prepare(
        'INSERT INTO uploaded_files (filename, mime_type, size_bytes, uploaded_by, content) VALUES (?, ?, ?, ?, ?)'
    );
    if (!$stmt) {
        error_log('storage_save_upload prepare gagal: ' . $conn->error . ' (sudah menjalankan database/vercel_tables.sql?)');
        fclose($fh);
        return false;
    }

    $null = null;
    $stmt->bind_param('ssiib', $filename, $mime, $size, $user_id, $null);
    // Kirim isi file per potongan agar tidak terkena batas max_allowed_packet server.
    while (!feof($fh)) {
        $chunk = fread($fh, 262144);
        if ($chunk === false) break;
        if ($chunk !== '') $stmt->send_long_data(4, $chunk);
    }
    fclose($fh);

    $ok = $stmt->execute();
    if (!$ok) {
        error_log('storage_save_upload gagal: ' . $stmt->error);
    }
    $stmt->close();
    return $ok;
}

function storage_fetch(mysqli $conn, string $filename): ?array
{
    $stmt = $conn->prepare('SELECT filename, mime_type, size_bytes, content FROM uploaded_files WHERE filename = ? LIMIT 1');
    if (!$stmt) return null;
    $stmt->bind_param('s', $filename);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return $row ?: null;
}
