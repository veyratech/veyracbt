<?php
/**
 * Proxy frame webcam rekaman (Putar Ulang).
 * Apache di host live tidak bisa serve assets/uploads/ secara statis,
 * jadi frame historis di-stream via PHP (pola webcam-frame.php).
 *
 * Keamanan: auth admin/guru tenant + session harus milik tenant aktif +
 * basename di-whitelist (frame_YYYYmmdd_HHMMSS.jpg) + realpath anti-traversal.
 */
require_once __DIR__ . '/_bootstrap.php';

$sessionId = (int)($_GET['session_id'] ?? 0);
$fname     = (string)($_GET['f'] ?? '');

if ($sessionId <= 0) {
    http_response_code(400);
    exit;
}

$sess = Database::fetch(
    "SELECT id FROM exam_sessions WHERE id = ? AND tenant_id = ?",
    [$sessionId, $tenantId]
);
if (!$sess) {
    http_response_code(404);
    exit;
}

if (!preg_match('/^frame_\d{8}_\d{6}\.jpg$/', $fname)) {
    http_response_code(400);
    exit;
}

$dir = __DIR__ . '/../assets/uploads/webcam/sess_' . $sessionId;
$abs = realpath($dir . '/' . $fname);
$root = realpath($dir);
if ($abs === false || $root === false || strpos($abs, $root) !== 0 || !is_file($abs)) {
    http_response_code(404);
    exit;
}

header('Content-Type: image/jpeg');
header('Cache-Control: max-age=86400'); // frame historis = statis
header('X-Content-Type-Options: nosniff');
readfile($abs);
