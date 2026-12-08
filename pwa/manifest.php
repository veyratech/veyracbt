<?php
/**
 * PWA Manifest — CBT Online Student Portal
 * Menyediakan data instalasi aplikasi untuk Android / iOS / desktop.
 * Path auto-deteksi: lokal (XAMPP /cbtonline/) vs live (root domain).
 */
header('Content-Type: application/manifest+json');
header('Cache-Control: no-store, max-age=0');

// Base path: live = '/', lokal XAMPP = '/cbtonline'
$scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
$base = (strpos($scriptName, '/cbtonline/') !== false) ? '/cbtonline' : '';

// Ambil nama sekolah + kode tenant dari config (fallback aman)
$schoolName = 'CBT Online';
try {
    $config = require __DIR__ . '/../config/database.php';
    $dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}";
    $pdo = new PDO($dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $schoolName = $pdo->query("SELECT name FROM tenants LIMIT 1")->fetchColumn() ?: 'CBT Online';
} catch (\Throwable $e) {
    // tanpa DB → tetap valid
}

$shortName = mb_substr($schoolName, 0, 12);

$platform = @include __DIR__ . '/../config/platform.php';
$appDesc  = ($platform && isset($platform['app_tagline'])) ? $platform['app_tagline'] : "Portal Ujian Siswa {$shortName}";

$icons = [
    [
        'src'   => $base . '/pwa/icon-192.png',
        'sizes' => '192x192',
        'type'  => 'image/png',
        'purpose' => 'any maskable',
    ],
    [
        'src'   => $base . '/pwa/icon-512.png',
        'sizes' => '512x512',
        'type'  => 'image/png',
        'purpose' => 'any maskable',
    ],
];
// Ikon sekolah (jika ter-upload) — logo.php = proxy publik tanpa auth
try {
    $configDb = require __DIR__ . '/../config/database.php';
    $pdo2 = new PDO(
        "mysql:host={$configDb['host']};port={$configDb['port']};dbname={$configDb['database']}",
        $configDb['username'], $configDb['password']
    );
    $logoUrl = trim((string)$pdo2->query("SELECT logo_url FROM tenants LIMIT 1")->fetchColumn());
    if ($logoUrl !== '') {
        array_unshift($icons, [
            'src' => $base . '/logo.php',
            'sizes' => 'any',
            'type' => 'image/png',
            'purpose' => 'any',
        ]);
    }
} catch (\Throwable $e) {
    // tanpa ikon sekolah → tetap pakai ikon default
}

echo json_encode([
    'id'               => $base . '/student/dashboard.php',
    'name'             => $schoolName . ' — CBT Online',
    'short_name'       => $shortName,
    'description'      => $appDesc,
    'start_url'        => $base . '/student/dashboard.php',
    'display'          => 'standalone',
    'background_color' => '#F6F7FB',
    'theme_color'      => '#4F46E5',
    'orientation'      => 'portrait-primary',
    'scope'            => $base . '/student/',
    'lang'             => 'id',
    'categories'       => ['education', 'productivity'],
    'icons'            => $icons,
    // Splash saat aplikasi dibuka (Chrome Android 110+)
    'splash_screen'    => [
        'image'            => $base . '/pwa/splash.php',
        'image_width'      => 1080,
        'image_height'     => 1920,
        'background_color' => '#F6F7FB',
    ],
], JSON_UNESCAPED_UNICODE), "\n";
