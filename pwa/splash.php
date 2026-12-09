<?php
/**
 * Gambar Splash Screen dinamis per sekolah (untuk manifest PWA).
 * Render via GD: background lembut + logo sekolah (fallback: logo Veyra)
 * + nama sekolah + aksen WARNA BRAND SEKOLAH (tenants.theme_color).
 * URL: /pwa/splash.php?id=<tenant> — direferensikan dari manifest.php
 * sebagai splash_screen.image (?id meng-scope cache per tenant).
 *
 * Resolusi tenant: ?id → tenant sesi aktif → subdomain → tenant pertama.
 */
header('Content-Type: image/png');
header('Cache-Control: public, max-age=300');

if (!function_exists('imagecreatetruecolor')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../core/session-init.php';
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Tenant.php';

// ── Resolusi tenant (pola sama dengan manifest.php) ──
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
    $row = null;
}

$schoolName = 'CBT Online';
$logoUrl = '';
$themeColor = '';
if ($row) {
    $schoolName = (string)($row['name'] ?: 'CBT Online');
    $logoUrl = trim((string)($row['logo_url'] ?? ''));
    $themeColor = strtolower(trim((string)($row['theme_color'] ?? '')));
    if (!preg_match('/^#[0-9a-f]{6}$/', $themeColor)) {
        $themeColor = '';
    }
}

// ── Palet: warna brand sekolah, atau default indigo platform ──
function _rgb(string $hex): ?array {
    return preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m)
        ? [(int)hexdec($m[1]), (int)hexdec($m[2]), (int)hexdec($m[3])]
        : null;
}
// Aksen garis atas: gradient 2 warna. Default platform = indigo → cyan
// (sebagaimana desain asli); dengan brand sekolah = brand → brand gelap.
$acc1 = $themeColor !== '' ? _rgb($themeColor) : [79, 70, 229];
$acc2 = $themeColor !== ''
    ? [(int)round($acc1[0] * 0.7), (int)round($acc1[1] * 0.7), (int)round($acc1[2] * 0.7)]
    : [34, 211, 238];
$acc1 = $acc1 ?: [79, 70, 229];
$acc2 = $acc2 ?: [34, 211, 238];

$W = 1080;
$H = 1920;
$img = imagecreatetruecolor($W, $H);
$bg    = imagecolorallocate($img, 246, 247, 251);
$ink   = imagecolorallocate($img, 17, 24, 39);
$muted = imagecolorallocate($img, 107, 114, 128);
$acc   = imagecolorallocate($img, $acc1[0], $acc1[1], $acc1[2]);
imagefill($img, 0, 0, $bg);

// Garis aksen halus di atas (brand → brand gelap; default: indigo → cyan)
for ($x = 0; $x < $W; $x += 2) {
    $t = $x / $W;
    $col = imagecolorallocate($img,
        (int)round($acc1[0] + ($t * ($acc2[0] - $acc1[0]))),
        (int)round($acc1[1] + ($t * ($acc2[1] - $acc1[1]))),
        (int)round($acc1[2] + ($t * ($acc2[2] - $acc1[2])))
    );
    imageline($img, $x, 0, $x, 14, $col);
}

// Logo sekolah (jika ada, milik tenant teresolusi), fallback logo Veyra (pwa/icon-512.png)
$src = null;
if ($logoUrl !== '') {
    $abs = str_starts_with($logoUrl, 'http://') || str_starts_with($logoUrl, 'https://')
        ? $logoUrl
        : __DIR__ . '/../' . ltrim(str_replace('\\', '/', $logoUrl), '/');
    try {
        if (str_starts_with($abs, 'http://') || str_starts_with($abs, 'https://')) {
            $bin = @file_get_contents($abs);
            if ($bin !== false) { $src = @imagecreatefromstring($bin); }
        } elseif (is_file($abs)) {
            $src = @imagecreatefromstring((string)file_get_contents($abs));
        }
    } catch (Throwable $e) {
        $src = null;
    }
}
if (!$src && is_file(__DIR__ . '/icon-512.png')) {
    $src = @imagecreatefrompng(__DIR__ . '/icon-512.png');
}

if ($src) {
    $lw = imagesx($src);
    $lh = imagesy($src);
    $maxSide = 360;
    $scale = min($maxSide / $lw, $maxSide / $lh, 1.0);
    $tw = (int)($lw * $scale);
    $th = (int)($lh * $scale);
    $tmp = imagecreatetruecolor($tw, $th);
    imagecopyresampled($tmp, $src, 0, 0, 0, 0, $tw, $th, $lw, $lh);
    imagecopymerge($img, $tmp, (int)(($W - $tw) / 2), 700, 0, 0, $tw, $th, 96);
    imagedestroy($tmp);
    imagedestroy($src);
    $nameY = 700 + $th + 90;
} else {
    $nameY = 850;
}

// Nama sekolah (font bawaan GD — bold besar)
$name = strtoupper($schoolName);
$font = 8;
$tw2 = imagefontwidth($font) * strlen($name);
imagestring($img, $font, (int)(($W - $tw2) / 2), $nameY, $name, $ink);
// Tagline
$tag = 'Portal Ujian CBT';
$font2 = 5;
$tw3 = imagefontwidth($font2) * strlen($tag);
imagestring($img, $font2, (int)(($W - $tw3) / 2), $nameY + 60, $tag, $muted);
// Aksen bawah (warna brand sekolah)
imagefilledrectangle($img, (int)(($W - 120) / 2), $nameY + 110, (int)(($W + 120) / 2), $nameY + 116, $acc);

imagepng($img, null, 6);
