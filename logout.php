<?php
require_once __DIR__ . '/Config/session.php';
app_session_start();
session_destroy();
header("Location: login.php");
exit;