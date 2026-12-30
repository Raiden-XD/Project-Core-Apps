<?php
// Daftar tiket lama digabung ke Ticketing Hub; tautan lama tetap berfungsi.
header('Location: ticketing_portal.php' . (empty($_GET) ? '' : '?' . http_build_query($_GET)));
exit;
