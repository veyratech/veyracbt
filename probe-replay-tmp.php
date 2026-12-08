<?php
/**
 * PROBE SEMENTARA — cek apakah PHP-FPM live bisa membuat folder + file
 * di assets/uploads/webcam/ (prasyarat fitur Rekaman Putar Ulang webcam).
 *
 * Cara pakai:
 *   cd ~/public_html/cbt && git pull --ff-only
 *   curl -s -H "Host: cbt.veyraccreative.site" http://127.0.0.1/probe-replay-tmp.php
 * (atau jalankan lewat terminal cPanel di VPS)
 *
 * File ini AMAN: hanya membuat/menghapus 2 file uji di folder webcam,
 * tidak menyentuh data lain. HAPUS file ini setelah diagnosis (git rm).
 */

$base = __DIR__ . '/assets/uploads/webcam';
$out = [];

// 1. Direktori webcam ada?
$webcamDir = is_dir($base);

// 2. Coba buat subfolder + file di dalamnya (simulasi rekaman putar ulang)
$testDir  = $base . '/_probe_tmp_' . getmypid();
$canMkdir = false;
$canWrite = false;
if ($webcamDir) {
    $canMkdir = @mkdir($testDir, 0755, true);
    if ($canMkdir) {
        $canWrite = @file_put_contents($testDir . '/test.jpg', str_repeat('x', 500), LOCK_EX) !== false;
        @unlink($testDir . '/test.jpg');
        @rmdir($testDir);
    }
}

// 3. Coba tulis file di root webcam (folder live frames)
$testFile  = $base . '/_probe_file_' . getmypid();
$canRoot   = $webcamDir && @file_put_contents($testFile, 'x', LOCK_EX) !== false;
@unlink($testFile);

// 4. Kondisi folder rekaman yang sudah ada (info)
$existingSess = $webcamDir ? glob($base . '/sess_*/') ?: [] : [];

header('Content-Type: application/json');
echo json_encode([
    'probe'                => 'replay-webcam',
    'time'                 => date('Y-m-d H:i:s'),
    'webcam_dir_exists'    => $webcamDir,
    'can_mkdir_subdir'     => $canMkdir,
    'can_write_in_subdir'  => $canWrite,
    'can_write_webcam_root'=> $canRoot,
    'existing_replay_dirs' => count($existingSess),
    'diagnosis'            => (!$webcamDir)
        ? 'FAIL - folder webcam tidak ada'
        : (($canMkdir && $canWrite)
            ? 'OK - FPM bisa merekam putar ulang (folder+frame). Jika sess_*/ masih 0 artinya belum ada upload webcam SEJAK kode replay ter-deploy'
            : 'FAIL - FPM tidak bisa menulis (cek permission folder / user nobody)'),
], JSON_UNESCAPED_UNICODE), "\n";
