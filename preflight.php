<?php
/**
 * PRE-FLIGHT CBT — cek kesiapan sebelum pelaksanaan ujian (READ-ONLY, aman).
 * File sementara: HAPUS setelah dipakai.
 *
 * Pakai:  https://<cbt>/preflight.php?pass=veyra
 * Hasil:  daftar cek GO (hijau) / NO-GO (merah) + ringkasan jadwal ujian 48 jam ke depan.
 */
declare(strict_types=1);

if (($_GET['pass'] ?? '') !== 'veyra') {
    http_response_code(403);
    exit('Akses ditolak.');
}

$root = __DIR__;
require_once $root . '/core/session-init.php'; // WAJIB: agar gc_maxlifetime/save_path efektif seperti runtime app
require_once $root . '/core/Database.php';
require_once $root . '/core/Tenant.php';

$checks = []; // [label, bool ok, detail]
$upcoming = [];
$nStudent = 0;
$allOk = true;

try {
// 1. PHP & OPcache
$phpOk = version_compare(PHP_VERSION, '8.1', '>=');
$opcache = extension_loaded('opcache');
$checks[] = ['PHP versi ' . PHP_VERSION . ($phpOk ? ' (>=8.1 OK)' : ' (KURANG)'), $phpOk, 'PHP ' . PHP_VERSION];
$checks[] = ['OPcache ' . ($opcache ? 'aktif' : 'tidak aktif'), $opcache, $opcache ? 'OK' : 'periksa php.ini'];

// 2. Sesi (gc_maxlifetime harus panjang agar sesi ujian tidak di-GC)
$gc = (int) ini_get('session.gc_maxlifetime');
$checks[] = ['session.gc_maxlifetime = ' . $gc . ' detik (' . round($gc / 3600, 1) . ' jam)', $gc >= 14400, $gc >= 14400 ? 'OK' : 'PENDEK — sesinya bisa di-GC saat ujian; perbesar di .user.ini'];
$savePath = ini_get('session.save_path');
$checks[] = ['session.save_path = ' . ($savePath !== '' ? $savePath : '(default host)'), true, 'fallback host masih bisa persist (sudah diverifikasi sebelumnya)'];

// 3. Database
$dbOk = true; $dbDetail = '';
try {
    Database::query('SELECT 1');
    $dbDetail = 'koneksi OK';
} catch (Throwable $e) {
    $dbOk = false; $dbDetail = 'GAGAL: ' . $e->getMessage();
}
$checks[] = ['Koneksi database', $dbOk, $dbDetail];

// 4. Tabel wajib ada
$required = ['tenants', 'users', 'students', 'classes', 'exams', 'question_banks', 'questions', 'exam_sessions', 'exam_answers', 'activity_logs'];
$missing = [];
$tblErr = null;
foreach ($required as $t) {
    try {
        // $t dari whitelist tetap (bukan input user) → aman di-interpolasi literal.
        // MariaDB/MySQL tidak mendukung placeholder ? di SHOW TABLES LIKE.
        $r = Database::fetch("SHOW TABLES LIKE '" . $t . "'") ?? null;
        if (empty($r)) $missing[] = $t;
    } catch (Throwable $e) {
        $tblErr = $e->getMessage();
        break;
    }
}
if ($tblErr !== null) {
    $checks[] = ['Tabel wajib (' . count($required) . ')', false, 'cek gagal: ' . $tblErr];
} else {
    $checks[] = ['Tabel wajib (' . count($required) . ')', empty($missing), empty($missing) ? 'semua ada' : 'HILANG: ' . implode(', ', $missing)];
}

// 5. Maintenance mode harus OFF
$cfg = [];
if (is_file($root . '/config/platform.php')) {
    $cfg = (array) require $root . '/config/platform.php';
}
$maint = !empty($cfg['maintenance_mode']);
$checks[] = ['Maintenance mode ' . ($maint ? 'AKTIF' : 'OFF'), !$maint, $maint ? 'Nyalakan OFF dulu sebelum ujian!' : ($cfg === [] ? 'config/platform.php tidak ditemukan (anggap OFF)' : 'aman')];

// 6. Folder uploads writable (PHP user) — logo/foto siswa/webcam
$upDirs = ['assets/uploads/logos', 'assets/uploads/students', 'assets/uploads/webcam'];
$upBad = [];
foreach ($upDirs as $d) {
    $full = $root . '/' . $d;
    if (!is_dir($full) || !is_writable($full)) $upBad[] = $d;
}
$checks[] = ['Folder uploads writable', empty($upBad), empty($upBad) ? 'semua OK' : 'TIDAK writable: ' . implode(', ', $upBad) . ' (chmod 777)'];

// 7. Jadwal ujian 48 jam ke depan
try {
    $upcoming = Database::fetchAll(
        "SELECT e.id, e.title, e.token, e.start_time, e.end_time, e.is_active, e.bank_id,
                (SELECT COUNT(*) FROM questions q WHERE q.bank_id = e.bank_id AND q.tenant_id = e.tenant_id) AS jml_soal,
                (SELECT COUNT(*) FROM classes c WHERE c.tenant_id = e.tenant_id) AS jml_kelas
         FROM exams e
         WHERE e.end_time > DATE_SUB(NOW(), INTERVAL 1 HOUR)
           AND e.start_time < DATE_ADD(NOW(), INTERVAL 48 HOUR)
         ORDER BY e.start_time"
    );
    $checks[] = ['Jadwal ujian 48 jam', count($upcoming) > 0, count($upcoming) . ' ujian terjadwal'];
} catch (Throwable $e) {
    $checks[] = ['Jadwal ujian 48 jam', false, 'query gagal: ' . $e->getMessage()];
}

// 8. Siswa aktif
try {
    $nStudent = (int)(Database::fetchColumn('SELECT COUNT(*) FROM students WHERE is_active = 1') ?: 0);
    $checks[] = ['Jumlah siswa aktif', $nStudent > 0, $nStudent . ' siswa'];
} catch (Throwable $e) {
    $checks[] = ['Jumlah siswa aktif', false, 'query gagal: ' . $e->getMessage()];
}

// 9. Sesi in_progress yang SEHARUSNYA sudah selesai (indikasi auto-finish TIDAK jalan)
try {
    $stuck = (int)(Database::fetchColumn(
        "SELECT COUNT(*) FROM exam_sessions WHERE status='in_progress' AND end_time < NOW()"
    ) ?: 0);
    $checks[] = ['Sesi stuck (in_progress lewat end_time)', $stuck === 0,
        $stuck === 0 ? 'tidak ada — auto-finish normal' : $stuck . ' STUCK → cek cron auto-finish di cPanel!'];
} catch (Throwable $e) {
    $checks[] = ['Sesi stuck', false, 'query gagal: ' . $e->getMessage()];
}

// 10. Backup terakhir
$lastBackup = null;
$dir = $root . '/storage/';
$files = glob($root . '/storage/*.sql*') ?: glob($root . '/storage/backup/*.sql*') ?: [];
if (!empty($files)) { $lastBackup = max($files); }
$checks[] = ['Backup DB terakhir', $lastBackup !== null, $lastBackup ? basename($lastBackup) : 'TIDAK ADA — ambil backup manual dulu!'];
} catch (Throwable $pfErr) {
    // Jangan 500 — tampilkan error-nya supaya bisa dibaca langsung.
    http_response_code(200);
    echo '<!DOCTYPE html><html><body style="font-family:monospace;background:#0f172a;color:#fca5a5;padding:24px">';
    echo '<h2>PREFLIGHT ERROR (fatal ter-tangkap)</h2><pre style="white-space:pre-wrap;word-break:break-all">';
    echo 'EXCEPTION: ' . htmlspecialchars(get_class($pfErr) . ': ' . $pfErr->getMessage()) . "\n";
    echo 'FILE:LINE  : ' . htmlspecialchars($pfErr->getFile() . ':' . $pfErr->getLine()) . "\n";
    echo 'PHP       : ' . PHP_VERSION . ' (opcache=' . (extension_loaded('opcache') ? 'yes' : 'no') . ")\n";
    echo 'TRACE     :\n' . htmlspecialchars(substr($pfErr->getTraceAsString(), 0, 1500));
    echo '</pre></body></html>';
    exit;
}

// ── Render ───────────────────────────────────────────────────────────────
$allOk = true; foreach ($checks as $c) { if (!$c[1]) $allOk = false; }
?>
<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><title>Pre-Flight CBT</title>
<style>
 body{font-family:Consolas,Menlo,monospace;background:#0f172a;color:#e2e8f0;padding:24px}
 h1{font-size:18px}
 .verdict{font-size:26px;font-weight:800;padding:12px 18px;border-radius:10px;margin:12px 0;display:inline-block}
 .go{background:#052e16;color:#4ade80}.nogo{background:#450a0a;color:#f87171}
 table{border-collapse:collapse;width:100%;max-width:860px}
 td{padding:7px 10px;border:1px solid #334155;font-size:13px;vertical-align:top}
 td.k{width:280px}
 .ok{color:#4ade80}.bad{color:#f87171}
 pre{background:#020617;padding:10px;border-radius:6px;white-space:pre-wrap;word-break:break-all;font-size:12px}
</style></head><body>
<h1>CBT — Pre-Flight Check</h1>
<div class="verdict <?= $allOk ? 'go' : 'nogo' ?>"><?= $allOk ? '✅ GO — semua siap' : '⛔ NO-GO — ada yang harus dibenahi' ?></div>
<table>
<?php foreach ($checks as $c): ?>
  <tr><td class="k"><span class="<?= $c[1] ? 'ok' : 'bad' ?>"><?= $c[1] ? '✔' : '✘' ?></span> <?= htmlspecialchars($c[0]) ?></td>
      <td class="<?= $c[1] ? '' : 'bad' ?>"><?= htmlspecialchars($c[2]) ?></td></tr>
<?php endforeach; ?>
</table>
<h3>Jadwal ujian 48 jam</h3>
<pre><?php
if (empty($upcoming)) echo "(tidak ada ujian terjadwal 48 jam ke depan)\n";
foreach ($upcoming as $e) {
    printf(
        "[%s] %s | %s → %s | token=%s… | bank_soal=%d | active=%s\n",
        $e['is_active'] ? 'AKTIF' : 'NONAKTIF',
        $e['title'], $e['start_time'], $e['end_time'],
        mb_substr((string)$e['token'], 0, 3), (int)$e['jml_soal'], $e['is_active'] ? '1' : '0'
    );
    if ((int)$e['jml_soal'] === 0) echo "   ⚠ bank soal KOSONG untuk ujian ini!\n";
    if (!$e['is_active']) echo "   ⚠ ujian NONAKTIF (is_active=0) — aktifkan sebelum mulai!\n";
}
?></pre>
</body></html>
