<?php
/**
 * Verifikasi Deploy — jalankan DI SERVER LIVE (cPanel → Terminal / SSH).
 *
 *   php ~/public_html/cbt/bin/verify-deploy.php
 *
 * Melaporkan:
 *   - commit yang ter-deploy & apakah sudah = main GitHub
 *   - keberadaan tiap fitur (M1 white-label, M2 landing+demo, SW v4,
 *     ikon per sekolah, stagger, panel storage, marker CF-IP)
 *   - status kolom DB (theme_color, stagger_minutes, record_video)
 *   - tenant DEMO & kredensial demo
 *   - marker pembersih video (cron sudah pernah jalan?)
 *
 * CLI-only, read-only (tidak mengubah apa pun).
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Jalankan via CLI: php bin/verify-deploy.php');
}

$root = dirname(__DIR__);
$line = function (string $label, string $value, bool $ok = null) {
    $mark = $ok === null ? ' · ' : ($ok ? ' [OK]  ' : ' [!!]  ');
    echo str_pad($mark . $label, 46) . $value . "\n";
};

echo "════════ VERIFIKASI DEPLOY Veyra CBT ════════\n";
echo "Waktu  : " . date('Y-m-d H:i:s') . "\n";
echo "Root   : $root\n\n";

// ── 1. Git commit ter-deploy ──
$canShell = function_exists('shell_exec')
    && !in_array('shell_exec', array_map('strtolower', explode(',', (string)ini_get('disable_functions'))), true);

function sh(string $cmd): string {
    // /dev/null tak ada di Windows cmd — pakai NUL
    if (PHP_OS_FAMILY === 'Windows') {
        $cmd = str_replace('2>/dev/null', '2>NUL', $cmd);
    }
    return trim((string)@shell_exec($cmd));
}

if ($canShell) {
    chdir($root); // shell_exec mewarisi cwd proses PHP
    $err = PHP_OS_FAMILY === 'Windows' ? '2>NUL' : '2>/dev/null';
    $oneline = sh("git log -1 --oneline $err");           // "abc1234 pesan commit"
    $short   = sh("git rev-parse --short HEAD $err");
    $clean   = sh("git status --porcelain $err");
    $origin  = sh("git rev-parse --short origin/main $err");
    $behind  = sh("git rev-list --count HEAD..origin/main $err");

    $line("Commit ter-deploy", $oneline ?: '(git tidak tersedia / bukan repo)', (bool)$oneline);
    if ($short && $origin) {
        $same = ($short === $origin);
        $line("Sudah = origin/main", $short . " vs origin " . $origin . ($behind !== '' ? " (behind {$behind})" : ''), $same);
    }
    $line("Working tree", trim($clean) === '' ? 'bersih' : 'ADA perubahan tak ter-commit!', trim($clean) === '');
} else {
    $line("Git check", 'shell_exec disabled di hosting ini — jalankan manual di cPanel Terminal:', null);
    echo "    cd ~/public_html/cbt && git log -1 --oneline && git status --short\n";
    echo "    git rev-parse --short HEAD  (bandingkan dengan commit terbaru di GitHub)\n";
}

echo "\n── Fitur (file) ─────────────────────────────\n";
$files = [
    'M1  pwa/manifest.php (white-label)'          => 'pwa/manifest.php',
    'M1  logo proxy'                               => 'logo.php',
    'M1  helper theme color'                       => 'core/Helper.php',
    'M2  landing.php (publik)'                    => 'landing.php',
    'M2  bin/seed-demo.php'                        => 'bin/seed-demo.php',
    'SW  sw.js (service worker)'                   => 'sw.js',
    'SW  pwa/icon.php (ikon per sekolah)'          => 'pwa/icon.php',
    'CDN Helper::clientIp'                         => 'core/Helper.php',
    'STG superadmin/storage.php'                   => 'superadmin/storage.php',
];
foreach ($files as $label => $f) {
    $ok = is_file("$root/$f");
    $line($label, $ok ? 'ada' : 'HILANG', $ok);
}

// Marker versi di isi file
$sw = @file_get_contents("$root/sw.js") ?: '';
$line("sw.js versi", (strpos($sw, 'cbt-v4') !== false ? 'v4 (terbaru)' : 'LAMA/bukan v4'), strpos($sw, 'cbt-v4') !== false);
$helper = @file_get_contents("$root/core/Helper.php") ?: '';
$line("Helper::clientIp (CF-IP)", strpos($helper, 'function clientIp') !== false ? 'ada' : 'HILANG', strpos($helper, 'function clientIp') !== false);
$line("CBT_CLOUDFLARE dibaca", strpos($helper, 'CBT_CLOUDFLARE') !== false ? 'ya' : 'tidak', strpos($helper, 'CBT_CLOUDFLARE') !== false);

echo "\n── Database (kolom) ────────────────────────\n";
try {
    require "$root/core/Database.php";
    $has = function (string $table, string $col) {
        return (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?",
            [$table, $col]
        ) > 0;
    };
    $line("tenants.theme_color",   $has('tenants', 'theme_color') ? 'ada' : 'HILANG', $has('tenants', 'theme_color'));
    $line("exams.stagger_minutes", $has('exams', 'stagger_minutes') ? 'ada' : 'HILANG', $has('exams', 'stagger_minutes'));
    $line("exams.record_video",    $has('exams', 'record_video') ? 'ada' : 'HILANG', $has('exams', 'record_video'));
    $line("exam_sessions.video_chunks", $has('exam_sessions', 'video_chunks') ? 'ada' : 'HILANG', $has('exam_sessions', 'video_chunks'));

    echo "\n── Tenant demo (M2) ────────────────────────\n";
    $demo = Database::fetch("SELECT id, name, code, subdomain, theme_color FROM tenants WHERE code = 'DEMO'");
    if ($demo) {
        $line("Tenant DEMO", "#{$demo['id']} {$demo['name']} (tema {$demo['theme_color']})", true);
        $stu = (int)Database::fetchColumn("SELECT COUNT(*) FROM students WHERE nis = 'demo2026' AND tenant_id = ?", [(int)$demo['id']]);
        $line("Siswa demo (demo2026)", $stu ? 'ada' : 'HILANG (jalankan seed-demo)', $stu > 0);
        $exam = (int)Database::fetchColumn("SELECT COUNT(*) FROM exams WHERE title = 'Try-Out Demo' AND tenant_id = ?", [(int)$demo['id']]);
        $line("Try-Out Demo", $exam ? 'ada' : 'HILANG (jalankan seed-demo)', $exam > 0);
    } else {
        $line("Tenant DEMO", 'BELUM ADA — jalankan: php bin/seed-demo.php', false);
    }
} catch (Throwable $e) {
    $line("Koneksi DB", 'GAGAL: ' . substr($e->getMessage(), 0, 60), false);
}

echo "\n── Retensi / cron ───────────────────────────\n";
$marker = "$root/storage/.last-video-cleanup";
if (is_file($marker)) {
    $m = json_decode((string)file_get_contents($marker), true);
    $ageH = (int)(((time() - (int)($m['ts'] ?? 0)) / 3600));
    $line("Pembersih video terakhir", date('Y-m-d H:i', (int)($m['ts'] ?? 0)) . " ({$ageH} jam lalu)", $ageH <= 26);
} else {
    $line("Pembersih video", 'belum pernah jalan (cron belum terdaftar?)', false);
}
$opcache = @file_get_contents("$root/clear-opcache.php") ? 'ada' : 'tidak ada';
$line("Endpoint clear-opcache", $opcache, $opcache === 'ada');

echo "\n════════ HASIL ════════════════════════════════\n";
echo "Jika ada baris [!!]: perbaiki sesuai labelnya.\n";
echo "Untuk sinkron penuh: git pull --ff-only  lalu  buka https://…/clear-opcache.php\n";
