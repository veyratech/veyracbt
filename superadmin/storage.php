<?php
/**
 * Panel Storage & Retensi — Superadmin
 * Memantau konsumsi disk (uploads + video proctoring) agar kuota
 * cPanel tidak kejebak penuh saat musim ujian. Data di-cache 30 menit
 * (scan rekursif folder uploads mahal saat file video banyak).
 */

$pageTitle = "Storage & Retensi";
require_once __DIR__ . '/_bootstrap.php';

$uploadsRoot = dirname(__DIR__) . '/assets/uploads';
$cacheDir    = dirname(__DIR__) . '/storage/.cache';
$cacheFile   = $cacheDir . '/storage-stats.json';
$cacheTtl    = 1800; // 30 menit

// ── Hitung ukuran per folder uploads (dengan cache) ──
function fmtMb(float $bytes): string {
    return number_format($bytes / 1048576, 1) . ' MB';
}

function dirStats(string $dir): array {
    $files = 0;
    $bytes = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $f) {
        if ($f->isFile()) {
            $files++;
            $bytes += $f->getSize() ?: 0;
        }
    }
    return ['files' => $files, 'bytes' => $bytes];
}

// Paksa scan ulang bila ?refresh=1 (klik tautan di kartu header)
if (isset($_GET['refresh'])) {
    @unlink($cacheFile);
}

$stats = null;
if (is_file($cacheFile) && (time() - (int)@filemtime($cacheFile)) < $cacheTtl) {
    $stats = json_decode((string)file_get_contents($cacheFile), true);
}
if (!is_array($stats)) {
    $stats = [];
    foreach (['logos', 'students', 'webcam', 'webcam-video'] as $sub) {
        $p = $uploadsRoot . '/' . $sub;
        $stats[$sub] = is_dir($p) ? dirStats($p) : ['files' => 0, 'bytes' => 0];
    }
    // Folder lain (jika ada)
    $other = ['files' => 0, 'bytes' => 0];
    if (is_dir($uploadsRoot)) {
        foreach (scandir($uploadsRoot) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === 'logos' || $entry === 'students' || $entry === 'webcam' || $entry === 'webcam-video') continue;
            $full = $uploadsRoot . '/' . $entry;
            if (is_file($full)) {
                $other['files']++;
                $other['bytes'] += filesize($full);
            } elseif (is_dir($full)) {
                $s = dirStats($full);
                $other['files'] += $s['files'];
                $other['bytes'] += $s['bytes'];
            }
        }
    }
    $stats['other'] = $other;
    $stats['at'] = time();

    // Simpan cache (folder .cache dibuat bila belum ada)
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0750, true);
    }
    @file_put_contents($cacheFile, json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

$totalFiles = 0;
$totalBytes = 0;
foreach ($stats as $sub => $s) {
    if (is_array($s) && isset($s['files'])) {
        $totalFiles += (int)$s['files'];
        $totalBytes += (int)$s['bytes'];
    }
}

// ── Statistik video proctoring (DB) ──
$videoSessions = 0;
$totalChunks = 0;
try {
    $videoSessions = (int)Database::fetchColumn("SELECT COUNT(*) FROM exam_sessions WHERE video_chunks > 0");
    $totalChunks   = (int)Database::fetchColumn("SELECT COALESCE(SUM(video_chunks), 0) FROM exam_sessions WHERE video_chunks > 0");
} catch (Throwable $e) {
    // Kolom belum ada (sebelum migrasi video MVP) — biarkan 0
}
$retentionDays = max(1, (int)(getenv('CBT_VIDEO_RETENTION_DAYS') ?: 7));

// ── Status cron pembersih (marker dari bin/cleanup-video.php) ──
$lastCleanup = null;
$markerFile = dirname(__DIR__) . '/storage/.last-video-cleanup';
if (is_file($markerFile)) {
    $lastCleanup = json_decode((string)file_get_contents($markerFile), true);
}
$cronHealthy = null; // null = belum pernah jalan
if (is_array($lastCleanup)) {
    $ageH = (time() - (int)($lastCleanup['ts'] ?? 0)) / 3600;
    $cronHealthy = $ageH <= 26; // harian → harus ada marker < 26 jam
}

// ── Ambang peringatan (opsional, via .env) ──
$warnMbRaw = getenv('CBT_STORAGE_WARN_MB');
$warnMb    = is_numeric($warnMbRaw) ? (float)$warnMbRaw : null;
$warnLevel = null; // null | 'warn' | 'danger'
if ($warnMb !== null && $warnMb > 0) {
    $pct = ($totalBytes / 1048576) / $warnMb * 100;
    $warnLevel = $pct >= 100 ? 'danger' : ($pct >= 80 ? 'warn' : null);
}

require_once __DIR__ . '/header.php';
?>

<!-- HEADER KARTU -->
<div class="card" style="background: linear-gradient(135deg, #1e293b 0%, #334155 100%); color: #fff; border: none; margin-bottom: 22px;">
    <div class="card-body" style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px; padding: 24px 28px;">
        <div>
            <h3 class="card-title" style="color:#fff;">Storage &amp; Retensi Video</h3>
            <p style="font-size: 12.5px; color: #cbd5e1; margin-top: 4px;">
                Pemantauan konsumsi disk akun hosting — penting menjelang ujian serentak (video proctoring adalah konsumen terbesar).
            </p>
        </div>
        <div style="text-align: right;">
            <div style="font-size: 11px; color: #94a3b8; text-transform: uppercase; letter-spacing: .08em; font-weight: 700;">Total uploads</div>
            <div style="font-size: 26px; font-weight: 800; letter-spacing: -.5px;"><?= fmtMb($totalBytes) ?></div>
            <div style="font-size: 11px; color: #94a3b8;"><?= number_format($totalFiles) ?> file · perbarui scan <a href="storage.php?refresh=1" style="color:#7dd3fc;text-decoration:underline;">sekarang</a></div>
        </div>
    </div>
</div>

<?php if ($warnLevel === 'danger'): ?>
    <div class="card" style="border-color: #fca5a5; margin-bottom: 18px;">
        <div class="card-body" style="padding: 14px 18px; display:flex; gap:10px; align-items:center;">
            <span style="color:#dc2626;font-size:18px;">&#9888;</span>
            <div style="font-size: 13px; color:#7f1d1d;">
                <b>Melebihi ambang peringatan</b> (<?= number_format($warnMb) ?> MB dari <code>CBT_STORAGE_WARN_MB</code>).
                Jalankan <code>bin/cleanup-video.php</code> dan pertimbangkan naikkan kuota cPanel.
            </div>
        </div>
    </div>
<?php elseif ($warnLevel === 'warn'): ?>
    <div class="card" style="border-color: #fcd34d; margin-bottom: 18px;">
        <div class="card-body" style="padding: 14px 18px; display:flex; gap:10px; align-items:center;">
            <span style="color:#d97706;font-size:18px;">&#9888;</span>
            <div style="font-size: 13px; color:#78350f;">
                <b>Mendekati ambang peringatan</b> (≥80% dari <?= number_format($warnMb) ?> MB). Persiapkan kuota sebelum ujian besar.
            </div>
        </div>
    </div>
<?php endif; ?>

<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 16px; margin-bottom: 22px;">
    <?php
    $labels = ['logos' => 'Logo Sekolah', 'students' => 'Foto Siswa', 'webcam' => 'Frame Webcam (20 dtk)', 'webcam-video' => 'Video Pengawasan (chunk)', 'other' => 'Lainnya'];
    foreach ($labels as $key => $label):
        $s = $stats[$key] ?? ['files' => 0, 'bytes' => 0];
        $pctTotal = $totalBytes > 0 ? min(100, round($s['bytes'] / $totalBytes * 100)) : 0;
    ?>
    <div class="card">
        <div class="card-body" style="padding: 16px 18px;">
            <div style="font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: .06em; font-weight: 700;"><?= $label ?></div>
            <div style="font-size: 22px; font-weight: 800; margin: 6px 0 2px;"><?= fmtMb((float)$s['bytes']) ?></div>
            <div style="font-size: 11.5px; color: var(--text-muted);"><?= number_format($s['files']) ?> file</div>
            <div style="height: 5px; background: #f1f5f9; border-radius: 999px; margin-top: 10px; overflow: hidden;">
                <div style="height: 100%; width: <?= $pctTotal ?>%; background: <?= $key === 'webcam-video' ? '#0ea5e9' : '#64748b' ?>; border-radius: 999px;"></div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- VIDEO PROCTORING + CRON -->
<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 22px;">
    <div class="card">
        <div class="card-header"><h3 class="card-title">Rekaman Video Pengawasan</h3></div>
        <div class="card-body" style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
            <div>
                <div style="font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: .06em; font-weight: 700;">Sesi dengan video</div>
                <div style="font-size: 24px; font-weight: 800;"><?= number_format($videoSessions) ?></div>
            </div>
            <div>
                <div style="font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: .06em; font-weight: 700;">Total chunk</div>
                <div style="font-size: 24px; font-weight: 800;"><?= number_format($totalChunks) ?></div>
            </div>
            <div style="grid-column: 1 / -1; font-size: 12.5px; color: var(--text-muted); line-height: 1.6;">
                Retensi <b style="color: var(--text-heading);"><?= $retentionDays ?> hari</b>
                (ubah via <code>CBT_VIDEO_RETENTION_DAYS</code> di .env).
                Video hanya sesi selesai/blokir yang lewat masa retensi yang dihapus.
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3 class="card-title">Pembersih Otomatis (Cron)</h3></div>
        <div class="card-body">
            <?php if ($cronHealthy === null): ?>
                <div style="display: flex; gap: 10px; align-items: flex-start;">
                    <span style="background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 800; padding: 4px 10px; border-radius: 999px; flex-shrink: 0;">BELUM PERNAH JALAN</span>
                    <div style="font-size: 13px; color: var(--text-muted); line-height: 1.6;">
                        <code>bin/cleanup-video.php</code> belum pernah berjalan di server ini.
                        Daftarkan cron harian (cPanel → Cron Jobs):
                        <div style="margin-top: 8px; background: #0f172a; color: #a5f3fc; font-family: monospace; font-size: 11.5px; padding: 10px 12px; border-radius: 8px; white-space: nowrap; overflow-x: auto;">
                            0 4 * * * php /home/&lt;user&gt;/public_html/cbt/bin/cleanup-video.php
                        </div>
                    </div>
                </div>
            <?php elseif ($cronHealthy): ?>
                <div style="display: flex; gap: 10px; align-items: flex-start;">
                    <span style="background: #d1fae5; color: #065f46; font-size: 11px; font-weight: 800; padding: 4px 10px; border-radius: 999px; flex-shrink: 0;">SEHAT</span>
                    <div style="font-size: 13px; color: var(--text-muted); line-height: 1.6;">
                        Pembersihan terakhir: <b style="color: var(--text-heading);"><?= htmlspecialchars((string)($lastCleanup['at'] ?? '-')) ?></b>
                        — <?= (int)($lastCleanup['removed'] ?? 0) ?> sesi dihapus
                        (± <?= number_format((float)($lastCleanup['freed_mb'] ?? 0), 1) ?> MB bebas).
                    </div>
                </div>
            <?php else: ?>
                <div style="display: flex; gap: 10px; align-items: flex-start;">
                    <span style="background: #fee2e2; color: #991b1b; font-size: 11px; font-weight: 800; padding: 4px 10px; border-radius: 999px; flex-shrink: 0;">PERLU PERHATIAN</span>
                    <div style="font-size: 13px; color: var(--text-muted); line-height: 1.6;">
                        Cron terakhir tercatat <b style="color: var(--text-heading);"><?= htmlspecialchars((string)($lastCleanup['at'] ?? '-')) ?></b>
                        — sudah &gt; 26 jam. Video lama mungkin menumpuk. Cek cron di cPanel.
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- PETUNJUK -->
<div class="card">
    <div class="card-header"><h3 class="card-title">Panduan Cepat</h3></div>
    <div class="card-body" style="font-size: 13px; color: var(--text-muted); line-height: 1.7;">
        <ul style="margin: 0; padding-left: 18px; display: grid; gap: 6px;">
            <li><b style="color: var(--text-heading);">Kuota cPanel</b> tidak bisa dibaca dari PHP — cek di cPanel → <i>Metrics → Disk Usage</i>. Panel ini membantu memperkirakan sisi aplikasi; atur <code>CBT_STORAGE_WARN_MB</code> di .env sesuai sisa kuota Anda.</li>
            <li><b style="color: var(--text-heading);">Sebelum ujian besar:</b> jalankan <code>php bin/cleanup-video.php</code> sekali agar video lama tidak memblokir upload baru.</li>
            <li><b style="color: var(--text-heading);">Video = konsumen terbesar</b> saat proctoring aktif. Matangkan perekaman per ujian bila storage terbatas (form ujian → centang "Rekam video").</li>
            <li>Data scan di-cache 30 menit (klik "perbarui scan sekarang" untuk memaksa ulang).</li>
        </ul>
    </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
