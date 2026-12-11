<?php
/**
 * PWA Manifest — CBT Online Student Portal (white-label per sekolah)
 * Menyediakan data instalasi aplikasi untuk Android / iOS / desktop.
 * Path auto-deteksi: lokal (XAMPP /cbtonline/) vs live (root domain).
 *
 * Resolusi tenant (agar tiap subdomain terasa "milik sekolahnya"):
 *   1) ?id=<tenant_id> — scope cache gambar splash/logo per tenant
 *   2) tenant sesi aktif (cookie PHPSESSID — sama dengan halaman siswa)
 *   3) deteksi subdomain dari HTTP_HOST (di-ambil alih Tenant::init)
 *   4) fallback: tenant pertama yang aktif
 */
header('Content-Type: application/manifest+json');
header('Cache-Control: no-store, max-age=0');

// Session init harus SAMA dengan halaman aplikasi (save path .sessions/),
// supaya cookie sesi siswa terbaca dan tenant-nya teresolusi.
require_once __DIR__ . '/../core/session-init.php';
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Tenant.php';

// Base path: live = '/', lokal XAMPP = '/cbtonline'
$scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
$base = (strpos($scriptName, '/cbtonline/') !== false) ? '/cbtonline' : '';

// ── Resolusi tenant ──
$tenantId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($tenantId <= 0) {
    try {
        $t = Tenant::get();
        $tenantId = (int)($t['id'] ?? 0);
    } catch (Throwable $e) {
        $tenantId = 0;
    }
}

$row = null;
try {
    if ($tenantId > 0) {
        $row = Database::fetch(
            "SELECT id, name, logo_url, theme_color FROM tenants WHERE id = ? AND is_active = 1",
            [$tenantId]
        );
    }
    if (!$row) {
        $row = Database::fetch(
            "SELECT id, name, logo_url, theme_color FROM tenants WHERE is_active = 1 ORDER BY id LIMIT 1"
        );
    }
} catch (Throwable $e) {
    $row = null; // tanpa DB → manifest tetap valid dengan nilai default
}

$schoolName = 'CBT Online';
$logoUrl = '';
$themeColor = '#4F46E5';
if ($row) {
    $schoolName = (string)($row['name'] ?: 'CBT Online');
    $logoUrl = trim((string)($row['logo_url'] ?? ''));
    $themeColor = strtolower(trim((string)($row['theme_color'] ?? '')));
    if (!preg_match('/^#[0-9a-f]{6}$/', $themeColor)) {
        $themeColor = '#4F46E5'; // default platform
    }
    $tenantId = (int)$row['id'];
}

$shortName = mb_substr($schoolName, 0, 12);

$platform = @include __DIR__ . '/../config/platform.php';
$appDesc  = ($platform && isset($platform['app_tagline'])) ? $platform['app_tagline'] : "Portal Ujian Siswa {$shortName}";

$icons = [];
// Ikon maskable per sekolah (GD: background warna brand + logo sekolah).
// &s=<ukuran> + ?t=<tenant> meng-scope cache per sekolah per ukuran.
if ($tenantId > 0) {
    $iconBase = $base . '/pwa/icon.php?t=' . $tenantId;
    $icons[] = ['src' => $iconBase . '&s=192', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable'];
    $icons[] = ['src' => $iconBase . '&s=512', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'];
}
// Logo sekolah mentah (jika ter-upload) — varian any-size
if ($logoUrl !== '' && $tenantId > 0) {
    $icons[] = ['src' => $base . '/logo.php?t=' . $tenantId, 'sizes' => 'any', 'type' => 'image/png', 'purpose' => 'any'];
}
// Fallback ikon platform statis (jika GD tak tersedia di host / tenant belum teresolusi)
$icons[] = ['src' => $base . '/pwa/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable'];
$icons[] = ['src' => $base . '/pwa/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'];

echo json_encode([
    'id'               => $base . '/student/dashboard.php',
    'name'             => $schoolName . ' — CBT Online',
    'short_name'       => $shortName,
    'description'      => $appDesc,
    'start_url'        => $base . '/student/dashboard.php',
    'display'          => 'standalone',
    'background_color' => '#F6F7FB',
    'theme_color'      => $themeColor,
    'orientation'      => 'portrait-primary',
    'scope'            => $base . '/student/',
    'lang'             => 'id',
    'categories'       => ['education', 'productivity'],
    'icons'            => $icons,
    // Splash saat aplikasi dibuka (Chrome Android 110+).
    // ?id=<tenant> agar cache gambar splash tidak lintas sekolah.
    'splash_screen'    => [
        'image'            => $base . '/pwa/splash.php?id=' . $tenantId,
        'image_width'      => 1080,
        'image_height'     => 1920,
        'background_color' => '#F6F7FB',
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
