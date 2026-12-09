<?php
/**
 * Public proxy Logo Sekolah (tanpa auth).
 *
 * Di host cPanel/CloudLinux (PHP-FPM user `nobody` + CageFS), Apache tidak
 * bisa menyajikan file di assets/uploads/ secara statis (404/403) — pola
 * yang sama dengan admin/logo-frame.php & admin/webcam-frame.php.
 *
 * Dipakai oleh halaman SISWA (student/header.php, student/footer.php) yang
 * tidak bisa memakai admin/logo-frame.php (butuh auth admin/guru).
 *
 * Konten yang bisa di-stream: HANYA file logo sekolah (aset publik —
 * tampil juga di halaman login). Resolusi:
 *   1) logo_url tenant aktif di DB (fallback: tenant terkecil/first)
 *   2) file fisik terbaru di assets/uploads/logos/logo_t{tenant}_*
 * Plus realpath + whitelist anti directory-traversal.
 */
require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Tenant.php';

// ── Tentukan tenant: ?t=<id> (scope cache per tenant) → sesi aktif → tenant pertama
// Param ?t dipakai oleh link PWA/header agar cache browser (max-age 1 jam)
// tidak menyilangkan logo antar sekolah: /logo.php?t=2 ≠ /logo.php?t=5.
$tenantId = 0;
if (isset($_GET['t'])) {
    $req = (int)$_GET['t'];
    if ($req > 0) {
        try {
            $ok = Database::fetchColumn("SELECT COUNT(*) FROM tenants WHERE id = ? AND is_active = 1", [$req]);
            if ((int)$ok > 0) {
                $tenantId = $req;
            }
        } catch (Throwable $e) {
            $tenantId = 0;
        }
    }
}
if ($tenantId <= 0) {
    try {
        $t = Tenant::get();
        $tenantId = (int)($t['id'] ?? 0);
    } catch (Throwable $e) {
        $tenantId = 0;
    }
}
if ($tenantId <= 0) {
    $first = Database::fetchColumn("SELECT MIN(id) FROM tenants");
    $tenantId = (int)($first ?? 1);
}

$dir = __DIR__ . '/assets/uploads/logos';

// 1) Prioritas: logo_url di DB; 2) fallback: file fisik terbaru milik tenant ini.
$rel = (string) Database::fetchColumn("SELECT logo_url FROM tenants WHERE id = ?", [$tenantId]);
$base = __DIR__ . '/';
if ($rel !== '' && !preg_match('#^https?://#i', $rel) && strpos($rel, '..') === false) {
    $rel = ltrim(str_replace('\\', '/', $rel), '/');
} else {
    $rel = '';
}
if ($rel === '' || !is_file($base . $rel)) {
    $cands = glob($dir . '/logo_t' . $tenantId . '_*') ?: [];
    $rel   = $cands !== [] ? ('assets/uploads/logos/' . basename(max($cands))) : '';
}

// URL absolut (http/https) dari DB → forward langsung, jangan stream.
if (preg_match('#^https?://#i', (string)Database::fetchColumn("SELECT logo_url FROM tenants WHERE id = ?", [$tenantId]))) {
    $absRel = (string)Database::fetchColumn("SELECT logo_url FROM tenants WHERE id = ?", [$tenantId]);
    // Biarkan browser mengambil langsung; proxy tidak stream URL eksternal.
    header('Location: ' . $absRel);
    header('Cache-Control: max-age=3600');
    exit;
}

if ($rel === '' || strpos($rel, 'assets/uploads/logos/') !== 0 || strpos($rel, '..') !== false) {
    http_response_code(404);
    exit;
}

$abs  = realpath($base . $rel);
$root = realpath($dir);
if ($abs === false || $root === false || strpos($abs, $root) !== 0 || !is_file($abs)) {
    http_response_code(404);
    exit;
}

$ext  = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
$mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][$ext] ?? 'image/png';
header('Content-Type: ' . $mime);
header('Cache-Control: max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($abs);
