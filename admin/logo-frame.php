<?php
/**
 * Logo Sekolah Proxy — stream logo tenant aktif dari disk via PHP.
 *
 * Di host ini (cPanel/CloudLinux, PHP-FPM jalan sebagai user `nobody`,
 * CageFS), serve statis file di assets/uploads/ (atau file ber-owner `nobody`)
 * menghasilkan 404/403 dari Apache. Endpoint ini membaca file sebagai user
 * PHP (pemilik file) lalu mengirim byte-nya — pola yang sama dengan
 * webcam-frame.php yang terbukti jalan di host ini.
 *
 * Keamanan: scoped ke tenant aktif (via Tenant::get / subdomain), tanpa
 * parameter path dari user (logo di-resolve dari DB / file fisik tenant),
 * plus realpath anti-traversal. Auth admin/guru.
 */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Tenant.php';
require_once __DIR__ . '/../core/Auth.php';

Auth::requireTenantAdmin();
Auth::checkTimeout();

$school   = Tenant::get();
$tenantId = (int)($school['id'] ?? 0);
if ($tenantId <= 0) {
    http_response_code(404);
    exit;
}

$dir = __DIR__ . '/../assets/uploads/logos';

// 1) Prioritas: logo_url di DB; 2) fallback: file fisik terbaru milik tenant ini.
$rel = (string) Database::fetchColumn("SELECT logo_url FROM tenants WHERE id = ?", [$tenantId]);
$base = __DIR__ . '/../';
if ($rel === '' || !is_file($base . $rel)) {
    $cands = glob($dir . '/logo_t' . $tenantId . '_*') ?: [];
    $rel   = $cands !== [] ? ('assets/uploads/logos/' . basename(max($cands))) : '';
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
