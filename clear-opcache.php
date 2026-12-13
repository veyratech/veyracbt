<?php
/**
 * Clear OPcache untuk CBT Online
 * Akses halaman ini sekali setelah deploy file baru di hosting.
 * Hanya bisa dijalankan oleh sesi Superadmin yang sedang login.
 * Alternatif tanpa web (misal server stuck): cPanel → Terminal →
 *   php -r "if (function_exists('opcache_reset')) { opcache_reset(); echo 'OPcache cleared'; }"
 */
require_once __DIR__ . '/core/session-init.php';
require_once __DIR__ . '/core/Auth.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!Auth::check() || Auth::role() !== 'superadmin') {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    exit('<h2>Akses ditolak</h2><p>Halaman ini hanya dapat diakses oleh Superadmin yang sudah login.</p>');
}

if (!function_exists('opcache_reset')) {
    die('OPcache tidak aktif di server ini. Tidak perlu menjalankan skrip ini.');
}

$before = opcache_get_status();
$result = opcache_reset();

// Coba reset opcode per-file juga
foreach (($before['scripts'] ?? []) as $file => $info) {
    @opcache_invalidate($file, true);
}

echo "<h2>OPcache Cleared ✓</h2>";
echo "<p>Status: " . ($result ? "Berhasil di-clear" : "Gagal") . "</p>";
echo "<p>Jumlah file yang di-cache sebelumnya: " . count($before['scripts'] ?? []) . "</p>";
echo "<p><a href='admin/'>← Kembali ke Admin</a></p>";
echo "<style>body{font-family:sans-serif;padding:40px;}a{color:#0b63e5;}</style>";