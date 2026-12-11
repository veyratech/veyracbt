<?php
/**
 * Ikon PWA per sekolah (maskable-safe, 192/512) — white-label.
 * Render via GD: background WARNA BRAND SEKOLAH + logo sekolah di tengah
 * (safe zone 60%, sesuai spesifikasi maskable Chrome). Fallback: ikon
 * platform Veyra pada background indigo.
 *
 * URL: /pwa/icon.php?t=<tenant>&s=192|512 — direferensikan dari manifest.php.
 * Hasil di-cache ke file (pwa/cache/) — GD hanya jalan saat konten berubah
 * (nama/logo/warna/mtime logo), pola sama dengan splash.php.
 */
header('Content-Type: image/png');
header('Cache-Control: public, max-age=3600');

require_once __DIR__ . '/../core/session-init.php';
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Tenant.php';

// ── Resolusi tenant: ?t=<id> (scope cache per tenant) → sesi aktif → tenant pertama
$tenantId = isset($_GET['t']) ? (int)$_GET['t'] : 0;
if ($tenantId <= 0) {
    try {
        $t = Tenant::get();
        $tenantId = (int)($t['id'] ?? 0);
    } catch (Throwable $e) {
        $tenantId = 0;
    }
}
$size = in_array((int)($_GET['s'] ?? 512), [192, 512]) ? (int)$_GET['s'] : 512;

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

// ── Key cache: berubah hanya saat konten visual berubah ──
$logoLocalSig = '';
if ($logoUrl !== '' && !preg_match('#^https?://#i', $logoUrl)) {
    $absLocal = __DIR__ . '/../' . ltrim(str_replace('\\', '/', $logoUrl), '/');
    if (is_file($absLocal)) {
        $logoLocalSig = (string)@filemtime($absLocal);
    }
}
$cacheKey = md5($tenantId . '|' . $size . '|' . $logoUrl . '|' . $themeColor . '|' . $logoLocalSig);
$cacheDir = __DIR__ . '/cache';
$cacheFile = $cacheDir . '/icon_' . $cacheKey . '.png';

if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0750, true);
    $ht = $cacheDir . '/.htaccess';
    if (is_dir($cacheDir) && !file_exists($ht)) {
        @file_put_contents($ht, "Options -Indexes\nRequire all denied\n");
    }
}

if (is_file($cacheFile)) {
    readfile($cacheFile);
    exit;
}

$lockFile = $cacheDir . '/.icon.lock';
if (($lock = @fopen($lockFile, 'c')) !== false) {
    flock($lock, LOCK_EX);
    if (!is_file($cacheFile)) {
        $ok = _icon_render($cacheFile, $size, $schoolName, $logoUrl, $themeColor);
        if ($ok) {
            // Housekeeping: hapus cache ikon yang umurnya > 7 hari
            foreach (glob($cacheDir . '/icon_*.png') ?: [] as $old) {
                if (is_file($old) && (int)@filemtime($old) < time() - 7 * 86400) {
                    @unlink($old);
                }
            }
        }
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

if (is_file($cacheFile)) {
    readfile($cacheFile);
    exit;
}

// Fallback: cache tak terbentuk — coba render langsung ke stdout
if (_icon_render('', $size, $schoolName, $logoUrl, $themeColor)) {
    exit;
}
http_response_code(404);
exit;

/**
 * Render ikon maskable: background warna brand + logo sekolah (safe zone 60%).
 * @return bool true jika gambar berhasil dihasilkan
 */
function _icon_render(string $targetFile, int $size, string $schoolName, string $logoUrl, string $themeColor): bool {
    if (!function_exists('imagecreatetruecolor')) {
        return false;
    }

    // Background: warna brand sekolah, default indigo platform (#4F46E5)
    $bgHex = $themeColor !== '' ? $themeColor : '#4f46e5';
    if (!preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $bgHex, $m)) {
        $bgHex = '#4f46e5';
    }
    $bgR = (int)hexdec($m[1]);
    $bgG = (int)hexdec($m[2]);
    $bgB = (int)hexdec($m[3]);

    $img = imagecreatetruecolor($size, $size);
    $bg = imagecolorallocate($img, $bgR, $bgG, $bgB);
    imagefill($img, 0, 0, $bg);

    // Isi: logo sekolah (jika ada) pada kotak 60% tengah (aman untuk maskable),
    // fallback ikon platform Veyra (icon-512) pada 70% tengah.
    $maxBox = (int)($size * 0.60);
    $src = null;
    if ($logoUrl !== '') {
        $abs = preg_match('#^https?://#i', $logoUrl)
            ? $logoUrl
            : __DIR__ . '/../' . ltrim(str_replace('\\', '/', $logoUrl), '/');
        try {
            if (preg_match('#^https?://#i', $abs)) {
                $bin = @file_get_contents($abs);
                if ($bin !== false) { $src = @imagecreatefromstring($bin); }
            } elseif (is_file($abs)) {
                $src = @imagecreatefromstring((string)file_get_contents($abs));
            }
        } catch (Throwable $e) {
            $src = null;
        }
    }
    $fallback = false;
    if (!$src && is_file(__DIR__ . '/icon-512.png')) {
        $src = @imagecreatefrompng(__DIR__ . '/icon-512.png');
        $fallback = true; // ikon platform: sedikit lebih besar & tetap maskable-safe
    }

    if ($src) {
        $lw = imagesx($src);
        $lh = imagesy($src);
        $box = $fallback ? (int)($size * 0.70) : $maxBox;
        $scale = min($box / $lw, $box / $lh, 1.0);
        $tw = (int)($lw * $scale);
        $th = (int)($lh * $scale);
        $tmp = imagecreatetruecolor($tw, $th);
        // Logo PNG transparan: tempel langsung (jangan flatten putih — latar sudah brand)
        imagecopyresampled($tmp, $src, 0, 0, 0, 0, $tw, $th, $lw, $lh);
        imagecopymerge($img, $tmp, (int)(($size - $tw) / 2), (int)(($size - $th) / 2), 0, 0, $tw, $th, 100);
        imagedestroy($tmp);
        imagedestroy($src);
    }

    if ($targetFile === '') {
        $ok = @imagepng($img, null, 6);
        imagedestroy($img);
        return $ok !== false;
    }
    $tmpFile = $targetFile . '.' . getmypid() . '.tmp';
    $ok = @imagepng($img, $tmpFile, 6);
    imagedestroy($img);
    if ($ok !== false && @rename($tmpFile, $targetFile)) {
        return true;
    }
    @unlink($tmpFile);
    return false;
}
