<?php
/**
 * Gambar Splash Screen dinamis per sekolah (untuk manifest PWA).
 * Render via GD: background lembut + logo sekolah (fallback: logo Veyra) + nama sekolah.
 * URL: /pwa/splash.php — direferensikan dari manifest.php sebagai splash_screen.image.
 */
header('Content-Type: image/png');
header('Cache-Control: max-age=300');

if (!function_exists('imagecreatetruecolor')) {
    http_response_code(404);
    exit;
}

// Nama sekolah (pola sama dengan manifest.php)
$schoolName = 'CBT Online';
try {
    $cfg = require __DIR__ . '/../config/database.php';
    $dsn = "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['database']}";
    $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $schoolName = $pdo->query("SELECT name FROM tenants LIMIT 1")->fetchColumn() ?: 'CBT Online';
} catch (\Throwable $e) {
    // tanpa DB → tetap render
}

$W = 1080;
$H = 1920;
$img = imagecreatetruecolor($W, $H);
$bg    = imagecolorallocate($img, 246, 247, 251);
$ink   = imagecolorallocate($img, 17, 24, 39);
$muted = imagecolorallocate($img, 107, 114, 128);
$acc   = imagecolorallocate($img, 79, 70, 229);
imagefill($img, 0, 0, $bg);

// Garis aksen halus di atas (indigo → cyan)
for ($x = 0; $x < $W; $x += 2) {
    $t = $x / $W;
    $col = imagecolorallocate($img,
        (int)(79 + ($t * (34 - 79))),
        (int)(70 + ($t * (211 - 70))),
        (int)(229 + ($t * (238 - 229)))
    );
    imageline($img, $x, 0, $x, 14, $col);
}

// Logo sekolah (jika ada), fallback logo Veyra (pwa/icon-512.png)
$src = null;
try {
    $cfg2 = require __DIR__ . '/../config/database.php';
    $dsn2 = "mysql:host={$cfg2['host']};port={$cfg2['port']};dbname={$cfg2['database']}";
    $pdo2 = new PDO($dsn2, $cfg2['username'], $cfg2['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $logoUrl = trim((string)$pdo2->query("SELECT logo_url FROM tenants LIMIT 1")->fetchColumn());
    if ($logoUrl !== '') {
        $abs = __DIR__ . '/../' . $logoUrl;
        if (is_file($abs)) {
            $src = @imagecreatefromstring((string)file_get_contents($abs));
        }
    }
} catch (\Throwable $e) {
    $src = null;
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
// Aksen indigo di bawah
imagefilledrectangle($img, (int)(($W - 120) / 2), $nameY + 110, (int)(($W + 120) / 2), $nameY + 116, $acc);

imagepng($img, null, 6);
