<?php
// Zona waktu aplikasi & MySQL harus sama agar "hari ini" / Actual TAT tidak meleset 1 hari (WIB = UTC+7).
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/db_connect.php';

// Konfigurasi koneksi ada di Config/db_connect.php (dibaca dari environment variable).
$conn = app_db_connect();
