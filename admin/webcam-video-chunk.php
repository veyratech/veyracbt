<?php
/**
 * Proxy chunk rekaman video webcam (Putar Ulang — tab Video).
 * Chunk disimpan di assets/uploads/webcam-video/sess_<id>/chunk_NNNN.(webm|mp4)
 * oleh student/api-save.php (action upload_webcam_video).
 *
 * Apache di host live tidak serve assets/uploads/ secara statis,
 * jadi chunk di-stream via PHP (pola webcam-replay-frame.php).
 * Mendukung HTTP Range (206) agar <video> bisa seek.
 *
 * Keamanan: auth admin/guru tenant (via _bootstrap) + session harus milik
 * tenant aktif + nomor chunk di-whitelist (chunk_NNNN) + realpath
 * anti-traversal.
 */
require_once __DIR__ . '/_bootstrap.php';

$sessionId = (int)($_GET['session_id'] ?? 0);
$n         = (int)($_GET['n'] ?? 0);

if ($sessionId <= 0 || $n <= 0 || $n > 5000) {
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

$dir  = __DIR__ . '/../assets/uploads/webcam-video/sess_' . $sessionId;
$base = 'chunk_' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);

// Ekstensi bisa .webm (Chrome/Edge/Firefox) atau .mp4 (Safari)
$file = null;
foreach (['webm', 'mp4'] as $ext) {
    $candidate = $dir . '/' . $base . '.' . $ext;
    if (is_file($candidate)) {
        $file = $candidate;
        break;
    }
}
if ($file === null) {
    http_response_code(404);
    exit;
}

// Realpath anti-traversal (pola webcam-replay-frame.php)
$abs  = realpath($file);
$root = realpath($dir);
if ($abs === false || $root === false || strpos($abs, $root) !== 0 || !is_file($abs)) {
    http_response_code(404);
    exit;
}

$mime = (substr($abs, -4) === '.mp4') ? 'video/mp4' : 'video/webm';
$size = filesize($abs);

// ── HTTP Range: <video> butuh 206 Partial Content untuk seek ──
$start = 0;
$end   = $size - 1;
$code  = 200;
$range = (string)($_SERVER['HTTP_RANGE'] ?? '');
if ($range !== '') {
    if (preg_match('/bytes=(\d+)-(\d*)/', $range, $m)) {
        $start = (int)$m[1];
        if ($m[2] !== '') $end = (int)$m[2];
        if ($start >= $size) {
            header("Content-Range: bytes */$size");
            http_response_code(416);
            exit;
        }
        $end = min($end, $size - 1);
        $code = 206;
    }
}
$length = $end - $start + 1;

if (!headers_sent()) {
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $length);
    header('Accept-Ranges: bytes');
    header('Cache-Control: no-store, no-cache');
    if ($code === 206) {
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    http_response_code($code);
}

$fp = @fopen($abs, 'rb');
if ($fp === false) {
    exit;
}
fseek($fp, $start);
$remaining = $length;
while ($remaining > 0 && !feof($fp)) {
    $piece = fread($fp, min(8192, $remaining));
    if ($piece === false || $piece === '') break;
    echo $piece;
    $remaining -= strlen($piece);
    @ob_flush();
    flush();
}
fclose($fp);
