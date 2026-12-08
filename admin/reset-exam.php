<?php
/**
 * Reset Data Ujian — Admin
 * Hapus data trial/gagal ujian (sesi + jawaban + log + file webcam).
 * Opsional: hapus ujian-nya sendiri juga (agar bisa dijadwalkan ulang dari nol).
 *
 * Halaman mandiri — tidak menyentuh engine ujian (exam-engine/start/api-save).
 */

$pageTitle = "Reset Data Ujian";
require_once __DIR__ . '/_bootstrap.php';

// Reset = operasi panitia: khusus admin sekolah
if ($user['role'] !== 'admin') {
    Helper::setFlash('warning', 'Reset data ujian hanya dapat dilakukan admin sekolah.');
    Helper::redirect('admin/index.php');
}

// ── POST ACTIONS ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Helper::verifyCsrf();
    $action = $_POST['action'] ?? '';
    $examId = (int)($_POST['exam_id'] ?? 0);

    if ($action === 'reset') {
        try {
            $exam = Database::fetch("SELECT * FROM exams WHERE id = ? AND tenant_id = ?", [$examId, $tenantId]);
            if (!$exam) {
                throw new RuntimeException("Ujian tidak ditemukan (id {$examId}).");
            }

            // Kumpulkan jalur file webcam SEBELUM sesi dihapus
            $frames = Database::fetchAll(
                "SELECT DISTINCT last_webcam_frame
                 FROM exam_sessions
                 WHERE exam_id = ? AND last_webcam_frame IS NOT NULL AND last_webcam_frame <> ''",
                [$examId]
            );

            $countSessions = (int)Database::fetchColumn("SELECT COUNT(*) FROM exam_sessions WHERE exam_id = ?", [$examId]);
            $countAnswers = (int)Database::fetchColumn(
                "SELECT COUNT(*) FROM exam_answers ea
                 JOIN exam_sessions es ON ea.session_id = es.id
                 WHERE es.exam_id = ?",
                [$examId]
            );
            $countLogs = 0;
            if (Database::tableExists('activity_logs')) {
                $countLogs = (int)Database::fetchColumn(
                    "SELECT COUNT(*) FROM activity_logs al
                     JOIN exam_sessions es ON al.session_id = es.id
                     WHERE es.exam_id = ?",
                    [$examId]
                );
            }

            // Urutan aman: jawaban → log → sesi
            Database::query(
                "DELETE ea FROM exam_answers ea
                 JOIN exam_sessions es ON ea.session_id = es.id
                 WHERE es.exam_id = ?",
                [$examId]
            );
            if (Database::tableExists('activity_logs')) {
                Database::query(
                    "DELETE al FROM activity_logs al
                     JOIN exam_sessions es ON al.session_id = es.id
                     WHERE es.exam_id = ?",
                    [$examId]
                );
            }
            Database::query("DELETE FROM exam_sessions WHERE exam_id = ?", [$examId]);

            // File webcam (hanya jalur di bawah assets/uploads — cegah traversal)
            $removedFiles = 0;
            foreach ($frames as $f) {
                $rel = $f['last_webcam_frame'];
                if (preg_match('#^assets/uploads/[A-Za-z0-9_\-./]+$#', $rel)) {
                    $full = __DIR__ . '/../' . $rel;
                    if (file_exists($full) && @unlink($full)) {
                        $removedFiles++;
                    }
                }
            }

            $summary = "{$countSessions} sesi, {$countAnswers} jawaban, {$countLogs} catatan log, {$removedFiles} file webcam";

            if (!empty($_POST['delete_exam'])) {
                Database::delete('exams', 'id = ? AND tenant_id = ?', [$examId, $tenantId]);
                Helper::setFlash('success', "Ujian '" . $exam['title'] . "' dihapus total. Data yang dibersihkan: {$summary}.");
            } else {
                Helper::setFlash('success', "Data ujian '" . $exam['title'] . "' direset. Dibersihkan: {$summary}. Ujian tetap ada — bisa dipakai lagi (mis. ujian ulang).");
            }
        } catch (Throwable $e) {
            error_log('[reset-exam] ' . $e->getMessage());
            Helper::setFlash('danger', 'Gagal reset: ' . $e->getMessage());
        }
        Helper::redirect('admin/reset-exam.php');
    }
}

// ── DAFTAR UJIAN + VOLUME DATANYA ────────────────────────────────────────────
$resetExams = Database::fetchAll(
    "SELECT e.id, e.title, e.is_active, e.start_time, e.end_time,
            (SELECT COUNT(*) FROM exam_sessions es WHERE es.exam_id = e.id) AS jml_sesi,
            (SELECT COUNT(*) FROM exam_answers ea JOIN exam_sessions es2 ON ea.session_id = es2.id WHERE es2.exam_id = e.id) AS jml_jawaban
     FROM exams e
     WHERE e.tenant_id = ?
     ORDER BY e.id DESC",
    [$tenantId]
);

require_once __DIR__ . '/header.php';
?>

<div class="card">
    <div class="card-header" style="flex-wrap: wrap; gap: 12px;">
        <div>
            <h3 class="card-title" style="margin: 0;">Reset Data Ujian</h3>
            <p style="font-size: 11.5px; color: var(--text-muted); margin: 3px 0 0 0;">
                Hapus sesi, jawaban, catatan log, dan file webcam untuk ujian tertentu —
                berguna untuk membereskan data trial atau menyiapkan ujian ulang.
            </p>
        </div>
    </div>
    <div class="card-body" style="padding: 0;">

        <div class="alert alert-danger" style="margin: 14px 16px 0; border-radius: 12px; font-size: 12px;">
            ⚠️ Tindakan ini <b>tidak bisa dibatalkan</b>. Nilai &amp; riwayat siswa untuk ujian yang dipilih
            akan hilang permanen. Pastikan sudah melakukan backup database untuk data ujian resmi yang sudah berjalan.
        </div>

        <?php if (empty($resetExams)): ?>
            <div style="padding: 48px 20px; text-align: center; color: var(--text-muted);">
                Belum ada ujian di sistem.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Ujian</th>
                            <th>Status</th>
                            <th>Periode</th>
                            <th style="text-align: center;">Sesi</th>
                            <th style="text-align: center;">Jawaban</th>
                            <th style="text-align: right;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($resetExams as $rx): ?>
                            <tr>
                                <td>
                                    <b><?= htmlspecialchars($rx['title']) ?></b>
                                    <div style="font-size: 10.5px; color: var(--text-muted);">ID #<?= (int)$rx['id'] ?></div>
                                </td>
                                <td>
                                    <?= $rx['is_active']
                                        ? '<span class="badge badge-success">Aktif</span>'
                                        : '<span class="badge badge-neutral">Nonaktif</span>' ?>
                                </td>
                                <td style="font-size: 11.5px; white-space: nowrap;">
                                    <?= date('d/m/Y H:i', strtotime($rx['start_time'])) ?> s/d <?= date('d/m/Y H:i', strtotime($rx['end_time'])) ?>
                                </td>
                                <td style="text-align: center;"><?= (int)$rx['jml_sesi'] ?></td>
                                <td style="text-align: center;"><?= (int)$rx['jml_jawaban'] ?></td>
                                <td style="text-align: right; white-space: nowrap;">
                                    <form method="POST" action="./reset-exam.php" data-no-fetch style="display: inline-flex; gap: 8px; align-items: center;">
                                        <?= Helper::csrfField() ?>
                                        <input type="hidden" name="action" value="reset">
                                        <input type="hidden" name="exam_id" value="<?= (int)$rx['id'] ?>">
                                        <label style="font-size: 11px; color: var(--text-muted); display: inline-flex; gap: 4px; align-items: center; cursor: pointer;">
                                            <input type="checkbox" name="delete_exam" value="1" style="margin: 0;"> hapus ujian juga
                                        </label>
                                        <button type="submit" class="btn btn-sm"
                                            style="background: #fef2f2; color: #dc2626; border: 1px solid #fecaca;"
                                            onclick="return confirm('Reset data ujian &quot;<?= htmlspecialchars(addslashes($rx['title'])) ?>&quot;?\\n\\n<?= (int)$rx['jml_sesi'] ?> sesi dan <?= (int)$rx['jml_jawaban'] ?> jawaban akan DIHAPUS PERMANEN (tidak bisa dibatalkan). Lanjutkan?');">
                                            ↺ Reset Data
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
    /* form memakai POST biasa (bukan fetch) — tidak perlu handler JS tambahan */
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
