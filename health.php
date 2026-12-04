<?php
// Cek hosting: TIDAK memakai database. Buka /health.php setelah deploy.
header('Content-Type: application/json');
echo json_encode(['status' => 'ok', 'php' => PHP_VERSION, 'time' => date('c')]);
