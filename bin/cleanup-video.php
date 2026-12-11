<?php
/**
 * Retensi rekaman video pengawasan (UU PDP: sorotan wajah siswa tidak
 * disimpan tanpa batas waktu).
 *
 * Menghapus folder chunk video (assets/uploads/webcam-video/sess_<id>)
 * untuk sesi berstatus completed/blocked yang selesainya lebih dari
 * VIDEO_RETENTION_DAYS hari (default 7), lalu menandai video_chunks=0
 * agar tab Video di Live Monitor ikut disembunyikan.
 *
 * Cara pakai:
 *  - Cron cPanel (harian):
 *      0 4 * * * php /home/<user>/public_html/cbt/bin/cleanup-video.php
 *  - Manual: php bin/cleanup-video.php
 *  - Retensi bisa diubah via env CBT_VIDEO_RETENTION_DAYS (hari).
 *
 * Idempoten: aman dijalankan berulang; folder yang sudah hilang di-skip.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Script ini hanya dapat dijalankan via CLI (cron).');
}

require __DIR__ . '/../core/Database.php';

$days = max(1, (int)(getenv('CBT_VIDEO_RETENTION_DAYS') ?: 7));
$before = date('Y-m-d H:i:s', strtotime("-{$days} days"));

$rows = Database::fetchAll(
    "SELECT id FROM exam_sessions
     WHERE status IN ('completed', 'blocked')
       AND COALESCE(finish_time, end_time, DATE_SUB(NOW(), INTERVAL 1 DAY)) < ?",
    [$before]
);

$removed = 0;
$skipped = 0;
$freedBytes = 0;

foreach ($rows as $row) {
    $sid = (int)$row['id'];
    $dir = __DIR__ . '/../assets/uploads/webcam-video/sess_' . $sid;

    if (!is_dir($dir)) {
        $skipped++;
        continue; // belum ada folder (browser tanpa MediaRecorder / retensi sudah jalan)
    }

    // Hapus seluruh isi folder lalu foldernya
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        if ($f->isDir()) {
            @rmdir($f->getPathname());
        } else {
            $sz = @filesize($f->getPathname());
            if ($sz > 0) { $freedBytes += $sz; }
            @unlink($f->getPathname());
        }
    }
    @rmdir($dir);

    // Sembunyikan tab Video di Live Monitor (kolom belum ada → lewati)
    try {
        Database::update('exam_sessions', [
            'video_chunks' => 0,
            'video_mime'   => null,
        ], 'id = ?', [$sid]);
    } catch (Throwable $e) {
        // Kolom video belum bermigrasi di DB lama — folder sudah terhapus, cukup log
        error_log("[cleanup-video] sesi {$sid}: update DB gagal: {$e->getMessage()}");
    }

    $removed++;
}

echo "Cleanup video selesai: {$removed} sesi dihapus, {$skipped} tanpa folder (retensi {$days} hari, cutoff {$before}).\n";

// Marker terakhir-pembersihan (dibaca panel Storage superadmin untuk
// menunjukkan status cron: "cron sehat / mungkin belum terdaftar")
$markerDir = dirname(__DIR__) . '/storage';
if (!is_dir($markerDir)) {
    @mkdir($markerDir, 0750, true);
}
@file_put_contents($markerDir . '/.last-video-cleanup', json_encode([
    'at'             => date('Y-m-d H:i:s'),
    'ts'             => time(),
    'removed'        => $removed,
    'skipped'        => $skipped,
    'freed_mb'       => round($freedBytes / 1048576, 2),
    'retention_days' => $days,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
