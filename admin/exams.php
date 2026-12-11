<?php
/**
 * Manajemen Jadwal Ujian per Tenant
 */

$pageTitle = "Jadwal Ujian";
require_once __DIR__ . '/_bootstrap.php';

// ── AUTO MIGRATION: dukungan ujian susulan ─────────────────────────────────
// parent_exam_id  : menandai ujian klon (susulan) dari ujian utama
// merged_to_session_id : penanda sesi susulan yang nilainya sudah digabung
try {
    if (!Database::fetch("SHOW COLUMNS FROM exams LIKE 'parent_exam_id'")) {
        Database::query("ALTER TABLE exams
                         ADD COLUMN parent_exam_id INT NULL,
                         ADD KEY idx_exams_parent (parent_exam_id)");
    }
    if (!Database::fetch("SHOW COLUMNS FROM exam_sessions LIKE 'merged_to_session_id'")) {
        Database::query("ALTER TABLE exam_sessions ADD COLUMN merged_to_session_id INT NULL");
    }
} catch (Throwable $e) {
    error_log('[exams-migration] ' . $e->getMessage());
}

// ── SCOPE PER-MAPEL (role guru) ───────────────────────────────────────
// null  → admin/proktor (tanpa pembatasan)
// array → guru hanya melihat/mengelola ujian di mapel yang diampu
$teacherSubs = Auth::teacherSubjectIds();
$teacherIn   = ($teacherSubs !== null && !empty($teacherSubs)) ? implode(',', $teacherSubs) : null;

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Helper::verifyCsrf();
    $action = $_POST['action'] ?? '';

    // Guard: guru hanya boleh mengusik ujian di mapel yang diampu
    $guardExamScope = function (int $examId) {
        if (Auth::examInScope($examId)) return;
        Helper::setFlash('danger', 'Jadwal ujian ini tidak termasuk mapel yang Anda ampu.');
        Helper::redirect('admin/exams.php');
    };

    if ($action === 'create' || $action === 'update') {
        $title = trim($_POST['title'] ?? '');
        $bankId = (int)($_POST['bank_id'] ?? 0);
        $classId = (int)($_POST['class_id'] ?? 0) ?: null;
        $duration = max(5, (int)($_POST['duration_minutes'] ?? 60));
        $token = strtoupper(trim($_POST['token'] ?? Helper::generateToken(6)));
        $startTime = date('Y-m-d H:i:s', strtotime($_POST['start_time'] ?? 'now'));
        $endTime = date('Y-m-d H:i:s', strtotime($_POST['end_time'] ?? '+7 days'));
        $randomize = isset($_POST['randomize_questions']) ? 1 : 0;
        $showScore = isset($_POST['show_score_immediately']) ? 1 : 0;
        $recordVideo = isset($_POST['record_video']) ? 1 : 0;
        $maxViolations = max(1, (int)($_POST['max_violations'] ?? 3));
        $questionCount = max(0, (int)($_POST['question_count'] ?? 0));
        $questionCount = $questionCount > 0 ? $questionCount : null;
        $staggerMinutes = max(0, min(120, (int)($_POST['stagger_minutes'] ?? 0)));

        if (empty($title) || $bankId <= 0) {
            Helper::setFlash('danger', 'Judul ujian dan bank soal wajib diisi.');
            Helper::redirect('admin/exams.php');
        }

        // Validasi kepemilikan bank soal terhadap tenant aktif (mencegah IDOR antar-sekolah)
        $bankCheck = Database::fetch("SELECT id FROM question_banks WHERE id = ? AND tenant_id = ?", [$bankId, $tenantId]);
        if (!$bankCheck) {
            Helper::setFlash('danger', 'Bank soal tidak valid atau bukan milik sekolah Anda.');
            Helper::redirect('admin/exams.php');
        }
        // Guru: bank soal harus di dalam mapel yang diampu
        if (!Auth::bankInScope($bankId)) {
            Helper::setFlash('danger', 'Bank soal itu tidak termasuk mapel yang Anda ampu.');
            Helper::redirect('admin/exams.php');
        }

        // Validasi kepemilikan kelas jika dipilih
        if ($classId !== null) {
            $classCheck = Database::fetch("SELECT id FROM classes WHERE id = ? AND tenant_id = ?", [$classId, $tenantId]);
            if (!$classCheck) {
                $classId = null;
            }
        }

        if ($endTime <= $startTime) {
            Helper::setFlash('danger', 'Waktu selesai ujian harus setelah waktu mulai.');
            Helper::redirect('admin/exams.php');
        }

        $data = [
            'bank_id'                => $bankId,
            'class_id'               => $classId,
            'title'                  => $title,
            'duration_minutes'       => $duration,
            'token'                  => $token,
            'start_time'             => $startTime,
            'end_time'               => $endTime,
            'randomize_questions'    => $randomize,
            'show_score_immediately' => $showScore,
            'record_video'           => $recordVideo,
            'max_violations'         => $maxViolations,
            'question_count'         => $questionCount,
            'stagger_minutes'        => $staggerMinutes,
        ];

        if ($action === 'create') {
            $data['tenant_id'] = $tenantId;
            $data['is_active'] = 1;
            try {
                Database::insert('exams', $data);
                Helper::setFlash('success', "Jadwal ujian '{$title}' dengan Token [{$token}] berhasil dibuat.");
            } catch (Throwable $e) {
                error_log('[exams create] ' . $e->getMessage());
                Helper::setFlash('danger', 'Gagal menyimpan jadwal ujian: ' . $e->getMessage());
            }
        } else {
            $id = (int)($_POST['id'] ?? 0);
            $guardExamScope($id);
            try {
                Database::update('exams', $data, 'id = :id AND tenant_id = :tenant_id', ['id' => $id, 'tenant_id' => $tenantId]);
                Helper::setFlash('success', "Jadwal ujian '{$title}' berhasil diperbarui.");
            } catch (Throwable $e) {
                error_log('[exams update] ' . $e->getMessage());
                Helper::setFlash('danger', 'Gagal memperbarui jadwal ujian: ' . $e->getMessage());
            }
        }
        Helper::redirect('admin/exams.php');

    } elseif ($action === 'toggle_active') {
        $id = (int)($_POST['id'] ?? 0);
        $guardExamScope($id);
        $current = (int)Database::fetchColumn("SELECT is_active FROM exams WHERE id = ? AND tenant_id = ?", [$id, $tenantId]);
        Database::update('exams', ['is_active' => $current ? 0 : 1], 'id = :id AND tenant_id = :tenant_id', ['id' => $id, 'tenant_id' => $tenantId]);
        Helper::setFlash('success', $current ? 'Jadwal ujian dinonaktifkan.' : 'Jadwal ujian diaktifkan kembali.');
        Helper::redirect('admin/exams.php');

    } elseif ($action === 'regenerate_token') {
        $id = (int)($_POST['id'] ?? 0);
        $guardExamScope($id);
        $newToken = Helper::generateToken(6);
        $updated = Database::update('exams', ['token' => $newToken], 'id = :id AND tenant_id = :tenant_id', ['id' => $id, 'tenant_id' => $tenantId]);
        Helper::setFlash($updated ? 'success' : 'warning', $updated
            ? "Token ujian berhasil diganti menjadi [{$newToken}]. Beritahu siswa token baru."
            : 'Ujian tidak ditemukan.');
        Helper::redirect('admin/exams.php');

    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $guardExamScope($id);
        Database::delete('exams', 'id = :id AND tenant_id = :tenant_id', ['id' => $id, 'tenant_id' => $tenantId]);
        Helper::setFlash('success', 'Jadwal ujian berhasil dihapus.');
        Helper::redirect('admin/exams.php');

    } elseif ($action === 'make_susulan') {
        $id = (int)($_POST['id'] ?? 0);
        // Operasi panitia: khusus admin sekolah
        if ($user['role'] !== 'admin') {
            Helper::setFlash('warning', 'Ujian susulan hanya dapat dibuat admin sekolah.');
            Helper::redirect('admin/exams.php');
        }
        $orig = Database::fetch("SELECT * FROM exams WHERE id = ? AND tenant_id = ?", [$id, $tenantId]);
        if (!$orig) {
            Helper::setFlash('danger', 'Ujian tidak ditemukan.');
            Helper::redirect('admin/exams.php');
        }
        if ((int)($orig['parent_exam_id'] ?? 0) > 0) {
            Helper::setFlash('warning', 'Ujian ini sendiri adalah susulan — tidak bisa membuat susulan dari susulan.');
            Helper::redirect('admin/exams.php');
        }
        $startTime = date('Y-m-d H:i:s', strtotime($_POST['start_time'] ?? '+1 hour'));
        $duration  = max(5, (int)$orig['duration_minutes']);
        $endTime   = date('Y-m-d H:i:s', strtotime($startTime) + $duration * 60);
        $token     = 'SUS-' . strtoupper(Helper::generateToken(4));

        Database::insert('exams', [
            'tenant_id'                => $tenantId,
            'parent_exam_id'           => $id,
            'bank_id'                  => $orig['bank_id'],
            'class_id'                 => $orig['class_id'],
            'title'                    => $orig['title'] . ' (SUSULAN)',
            'duration_minutes'         => $duration,
            'token'                    => $token,
            'start_time'               => $startTime,
            'end_time'                 => $endTime,
            'randomize_questions'      => (int)($orig['randomize_questions'] ?? 0),
            'show_score_immediately'   => 0,
            'record_video'             => (int)($orig['record_video'] ?? 1),
            'max_violations'           => (int)($orig['max_violations'] ?? 3),
            'question_count'           => $orig['question_count'] ?? null,
            'stagger_minutes'          => (int)($orig['stagger_minutes'] ?? 0),
            'is_active'               => 1,
        ]);
        Helper::setFlash('success',
            "Ujian susulan dibuat: \"{$orig['title']} (SUSULAN)\" — {$startTime} s/d {$endTime} ({$duration} mnt), token [{$token}]. " .
            'Bagikan token hanya ke siswa terkait. Setelah mereka selesai, klik tombol "Gabung Nilai" pada baris susulan.');
        Helper::redirect('admin/exams.php');

    } elseif ($action === 'merge_susulan') {
        $id = (int)($_POST['id'] ?? 0);
        // Operasi panitia: khusus admin sekolah
        if ($user['role'] !== 'admin') {
            Helper::setFlash('warning', 'Gabung nilai susulan hanya dapat dilakukan admin sekolah.');
            Helper::redirect('admin/exams.php');
        }
        $sus = Database::fetch("SELECT * FROM exams WHERE id = ? AND tenant_id = ?", [$id, $tenantId]);
        if (!$sus || (int)($sus['parent_exam_id'] ?? 0) <= 0) {
            Helper::setFlash('danger', 'Ujian ini bukan ujian susulan.');
            Helper::redirect('admin/exams.php');
        }
        $parentId = (int)$sus['parent_exam_id'];
        $merged = 0;
        $skipped = 0;
        try {
            // Sesi susulan: sudah SELESAI dan belum pernah digabung
            $susSessions = Database::fetchAll(
                "SELECT es.id, es.student_id, es.score, es.start_time, es.finish_time
                 FROM exam_sessions es
                 WHERE es.exam_id = ? AND es.status = 'completed' AND es.merged_to_session_id IS NULL",
                [$id]
            );
            foreach ($susSessions as $ss) {
                // DEFENSE: siswa yang sudah SELESAI di ujian utama → nilai utamanya
                // tetap berlaku; jangan ciptakan sesi ganda di rekap. Tandai sesi
                // susulannya "sudah diproses" agar tidak terulang saat merge lagi.
                $mainCompleted = Database::fetch(
                    "SELECT id FROM exam_sessions
                     WHERE exam_id = ? AND student_id = ? AND tenant_id = ? AND status = 'completed'
                     LIMIT 1",
                    [$parentId, $ss['student_id'], $tenantId]
                );
                if ($mainCompleted) {
                    Database::update('exam_sessions', ['merged_to_session_id' => (int)$mainCompleted['id']], 'id = ?', [$ss['id']]);
                    $skipped++;
                    $stName = Database::fetchColumn("SELECT name FROM students WHERE id = ?", [$ss['student_id']]) ?: 'Siswa';
                    if (Database::tableExists('activity_logs')) {
                        Database::insert('activity_logs', [
                            'tenant_id'  => $tenantId,
                            'session_id' => (int)$mainCompleted['id'],
                            'event_type' => 'susulan_skip',
                            'message'    => "Nilai susulan #{$ss['id']} diabaikan: {$stName} sudah menyelesaikan ujian utama (nilai utama tetap berlaku).",
                            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
                        ]);
                    }
                    continue;
                }
                // Cari sesi aslinya (biasanya berstatus 'blocked')
                $origSess = Database::fetch(
                    "SELECT id FROM exam_sessions
                     WHERE exam_id = ? AND student_id = ? AND status <> 'completed'
                     ORDER BY id DESC LIMIT 1",
                    [$parentId, $ss['student_id']]
                );
                if ($origSess) {
                    Database::update('exam_sessions', [
                        'status'      => 'completed',
                        'score'       => $ss['score'],
                        'finish_time' => date('Y-m-d H:i:s'),
                    ], 'id = ?', [$origSess['id']]);
                    $origSessId = (int)$origSess['id'];
                } else {
                    // Tidak punya sesi asli → buat sesi "selesai" di ujian utama
                    Database::insert('exam_sessions', [
                        'tenant_id'    => $tenantId,
                        'exam_id'      => $parentId,
                        'student_id'   => $ss['student_id'],
                        'status'       => 'completed',
                        'score'        => $ss['score'],
                        'start_time'   => $ss['start_time'],
                        'end_time'     => $ss['finish_time'],
                        'finish_time'  => date('Y-m-d H:i:s'),
                    ]);
                    $origSessId = (int)Database::fetchColumn("SELECT LAST_INSERT_ID()");
                }

                Database::update('exam_sessions', ['merged_to_session_id' => $origSessId], 'id = ?', [$ss['id']]);

                $stName = Database::fetchColumn("SELECT name FROM students WHERE id = ?", [$ss['student_id']]) ?: 'Siswa';
                if (Database::tableExists('activity_logs')) {
                    Database::insert('activity_logs', [
                        'tenant_id'  => $tenantId,
                        'session_id' => $origSessId,
                        'event_type' => 'susulan_merge',
                        'message'    => "Nilai susulan digabungkan: {$stName} — nilai " . number_format((float)$ss['score'], 1) . " (dari sesi susulan #{$ss['id']})",
                        'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
                    ]);
                }
                $merged++;
            }
            $parts = [];
            if ($merged > 0) {
                $parts[] = "{$merged} nilai susulan berhasil digabungkan ke ujian utama. Sesi yang tadinya blocked kini tercatat SELESAI dengan nilai susulan.";
            }
            if ($skipped > 0) {
                $parts[] = "{$skipped} sesi susulan DILEWATI karena siswanya sudah menyelesaikan ujian utama (nilai utama tetap berlaku).";
            }
            if (empty($parts)) {
                $parts[] = 'Tidak ada nilai susulan yang belum digabungkan.';
            }
            Helper::setFlash($merged > 0 ? 'success' : 'info', implode(' ', $parts));
        } catch (Throwable $e) {
            error_log('[merge-susulan] ' . $e->getMessage());
            Helper::setFlash('danger', 'Gagal menggabungkan nilai: ' . $e->getMessage());
        }
        Helper::redirect('admin/exams.php');

    } elseif ($action === 'clear_all') {
        Helper::verifyCsrf();
        // Operasi bahaya: khusus admin sekolah
        if ($user['role'] !== 'admin') {
            Helper::setFlash('warning', 'Hapus semua jadwal hanya dapat dilakukan admin sekolah.');
            Helper::redirect('admin/exams.php');
        }
        try {
            // Cascade: answers → sessions → broadcasts → exams
            Database::query("DELETE ea FROM exam_answers ea JOIN exam_sessions es ON ea.session_id = es.id WHERE es.tenant_id = ?", [$tenantId]);
            Database::query("DELETE es FROM exam_sessions es WHERE es.tenant_id = ?", [$tenantId]);
            Database::delete('exam_broadcasts', 'exam_id IN (SELECT id FROM exams WHERE tenant_id = ?)', [$tenantId]);
            Database::delete('exams', 'tenant_id = ?', [$tenantId]);
            Helper::setFlash('success', 'Semua jadwal ujian, sesi, dan jawaban terkait berhasil dihapus.');
        } catch (Throwable $e) {
            error_log('[exams clear_all] Error: ' . $e->getMessage());
            Helper::setFlash('danger', 'Gagal menghapus semua ujian: ' . $e->getMessage());
        }
        Helper::redirect('admin/exams.php');
    }
}

// Data untuk dropdown
if ($teacherIn !== null) {
    // Guru: hanya bank soal di mapel yang diampu
    $banks = Database::fetchAll(
        "SELECT qb.* FROM question_banks qb WHERE qb.tenant_id = ? AND qb.subject_id IN ($teacherIn) ORDER BY qb.title ASC",
        [$tenantId]
    );
} else {
    $banks = Database::fetchAll("SELECT * FROM question_banks WHERE tenant_id = ? ORDER BY title ASC", [$tenantId]);
}
$classes = Database::fetchAll("SELECT * FROM classes WHERE tenant_id = ? ORDER BY name ASC", [$tenantId]);

// Search + Pagination
$q = trim($_GET['q'] ?? '');
$countParams = ['tenant_id' => $tenantId];
$countSql = "SELECT COUNT(*) FROM exams e JOIN question_banks qb ON e.bank_id = qb.id WHERE e.tenant_id = :tenant_id";
if ($q !== '') {
    $countSql .= " AND e.title LIKE :qt";
    $countParams['qt'] = '%' . $q . '%';
}
if ($teacherIn !== null) {
    $countSql .= " AND qb.subject_id IN ($teacherIn)";
}
$totalExams = (int)Database::fetchColumn($countSql, $countParams);
$pg = Helper::paginate($totalExams, 15);

$listParams = ['tenant_id' => $tenantId];
$listSql = "SELECT e.*, qb.title as bank_title, s.name as subject_name, c.name as class_name,
            (SELECT COUNT(*) FROM exam_sessions WHERE exam_id = e.id) as total_participants
     FROM exams e
     JOIN question_banks qb ON e.bank_id = qb.id
     JOIN subjects s ON qb.subject_id = s.id
     LEFT JOIN classes c ON e.class_id = c.id
     WHERE e.tenant_id = :tenant_id";
if ($q !== '') {
    $listSql .= " AND e.title LIKE :qt";
    $listParams['qt'] = '%' . $q . '%';
}
if ($teacherIn !== null) {
    $listSql .= " AND qb.subject_id IN ($teacherIn)";
}
$listSql .= " ORDER BY e.id DESC LIMIT " . ((int)$pg['per_page']) . " OFFSET " . ((int)$pg['offset']);
$exams = Database::fetchAll($listSql, $listParams);

// Data untuk modal edit
$editExam = null;
if (isset($_GET['edit'])) {
    $editExam = Database::fetch(
        "SELECT * FROM exams WHERE id = ? AND tenant_id = ?",
        [(int)$_GET['edit'], $tenantId]
    );
    // Guru: jangan membuka edit ujian di luar mapelnya
    if ($editExam && !Auth::examInScope((int)$editExam['id'])) {
        $editExam = null;
    }
}

function dtLocal(?string $dt): string {
    return $dt ? date('Y-m-d\TH:i', strtotime($dt)) : '';
}

$nowStr = date('Y-m-d H:i:s');
$liveSql = "SELECT COUNT(*) FROM exams e JOIN question_banks qb ON e.bank_id = qb.id WHERE e.tenant_id = ? AND e.is_active = 1 AND e.start_time <= ? AND e.end_time >= ?";
$upcSql  = "SELECT COUNT(*) FROM exams e JOIN question_banks qb ON e.bank_id = qb.id WHERE e.tenant_id = ? AND e.is_active = 1 AND e.start_time > ?";
$sesSql  = "SELECT COUNT(*) FROM exam_sessions es JOIN exams e ON es.exam_id = e.id JOIN question_banks qb ON e.bank_id = qb.id WHERE es.tenant_id = ?";
if ($teacherIn !== null) {
    $liveSql .= " AND qb.subject_id IN ($teacherIn)";
    $upcSql  .= " AND qb.subject_id IN ($teacherIn)";
    $sesSql  .= " AND qb.subject_id IN ($teacherIn)";
}
$liveExamsCnt = (int)Database::fetchColumn($liveSql, [$tenantId, $nowStr, $nowStr]);
$upcomingExamsCnt = (int)Database::fetchColumn($upcSql, [$tenantId, $nowStr]);
$totalSessionsCnt = (int)Database::fetchColumn($sesSql, [$tenantId]);

require_once __DIR__ . '/header.php';
?>

<!-- RINGKASAN JADWAL UJIAN -->
<div class="fan-kpi-grid" style="margin-bottom: 22px;">
    <div class="fan-kpi-card fan-kpi-pink">
        <div class="fan-kpi-top">
            <div>
                <div class="fan-kpi-info-label">Total Jadwal Ujian</div>
                <div class="fan-kpi-info-val"><?= number_format($totalExams, 0, ',', '.') ?></div>
            </div>
            <div class="fan-kpi-icon-pill">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
            </div>
        </div>
        <div class="fan-kpi-sub"><span>Seluruh sesi terjadwal</span></div>
    </div>

    <div class="fan-kpi-card fan-kpi-green">
        <div class="fan-kpi-top">
            <div>
                <div class="fan-kpi-info-label">Sedang Berlangsung</div>
                <div class="fan-kpi-info-val"><?= number_format($liveExamsCnt, 0, ',', '.') ?></div>
            </div>
            <div class="fan-kpi-icon-pill">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
            </div>
        </div>
        <div class="fan-kpi-sub"><span>Ruang ujian terbuka saat ini</span></div>
    </div>

    <div class="fan-kpi-card fan-kpi-purple">
        <div class="fan-kpi-top">
            <div>
                <div class="fan-kpi-info-label">Jadwal Mendatang</div>
                <div class="fan-kpi-info-val"><?= number_format($upcomingExamsCnt, 0, ',', '.') ?></div>
            </div>
            <div class="fan-kpi-icon-pill">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline></svg>
            </div>
        </div>
        <div class="fan-kpi-sub"><span>Menunggu waktu mulai</span></div>
    </div>

    <div class="fan-kpi-card fan-kpi-orange">
        <div class="fan-kpi-top">
            <div>
                <div class="fan-kpi-info-label">Total Partisipasi Sesi</div>
                <div class="fan-kpi-info-val"><?= number_format($totalSessionsCnt, 0, ',', '.') ?></div>
            </div>
            <div class="fan-kpi-icon-pill">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle></svg>
            </div>
        </div>
        <div class="fan-kpi-sub"><span>Akumulasi peserta ujian</span></div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div>
            <h3 class="card-title">Daftar Jadwal Ujian CBT (<?= $totalExams ?> Sesi)</h3>
            <div style="font-size: 12px; color: #64748b; margin-top: 2px;">Atur token akses, durasi pengerjaan, batas pelanggaran, dan pantau ruang ujian</div>
        </div>
        <button type="button" class="btn btn-primary btn-sm" onclick="document.getElementById('modalAddExam').classList.add('show')">
            + Buat Jadwal Ujian Baru
        </button>

        <?php if ($totalExams > 0): ?>
        <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus semua <?= number_format($totalExams, 0, ',', '.') ?> jadwal ujian beserta seluruh sesi & jawaban? Tindakan ini tidak dapat dibatalkan.')">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(Helper::csrfToken()) ?>">
            <input type="hidden" name="action" value="clear_all">
            <button type="submit" class="btn btn-danger btn-sm" title="Hapus semua jadwal ujian, sesi & jawaban" style="white-space:nowrap;">
                🗑 Hapus Semua
            </button>
        </form>
        <?php endif; ?>
    </div>
    <div class="card-body" style="padding: 0;">
        <div style="padding: 16px 24px;">
            <form method="GET" style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: 0;">
                <div style="flex: 1; min-width: 220px; max-width: 360px;">
                    <input type="text" name="q" class="form-control" placeholder="Cari judul ujian..." value="<?= htmlspecialchars($q) ?>">
                </div>
                <button type="submit" class="btn btn-outline btn-sm">Cari</button>
                <?php if ($q !== ''): ?>
                    <a href="exams.php" class="btn btn-outline btn-sm">Reset</a>
                <?php endif; ?>
            </form>
        </div>

        <?php if (empty($exams)): ?>
            <p style="padding: 36px; text-align: center; color: var(--text-muted);">Belum ada jadwal ujian<?= $q !== '' ? ' pada pencarian ini' : '' ?>. Silakan buat jadwal baru.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th style="width: 50px;">No</th>
                            <th>Nama Ujian &amp; Jadwal</th>
                            <th>Mata Pelajaran &amp; Bank Soal</th>
                            <th>Target Kelas</th>
                            <th>Token &amp; Aturan</th>
                            <th>Status</th>
                            <th>Peserta</th>
                            <th style="text-align: right;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $nowTs = time();
                        foreach ($exams as $idx => $ex): 
                            $startTs = strtotime($ex['start_time']);
                            $endTs   = strtotime($ex['end_time']);
                        ?>
                            <tr>
                                <td style="font-weight: 700; color: #64748b;"><?= $pg['offset'] + $idx + 1 ?></td>
                                <td>
                                    <div style="font-weight: 700; color: #0f172a;">
                                        <?php if ((int)($ex['parent_exam_id'] ?? 0) > 0): ?>
                                            <span class="badge badge-primary" title="Susulan dari ujian #<?= (int)$ex['parent_exam_id'] ?>" style="margin-right: 6px; vertical-align: 1px;">SUSULAN</span>
                                        <?php endif; ?>
                                        <?= htmlspecialchars($ex['title']) ?>
                                    </div>
                                    <div style="font-size: 11.5px; color: #64748b; margin-top: 3px;">
                                        <?= date('d M Y, H:i', $startTs) ?> &ndash; <?= date('d M Y, H:i', $endTs) ?>
                                    </div>
                                </td>
                                <td>
                                    <div style="font-weight: 600; color: #1e293b;"><?= htmlspecialchars($ex['subject_name']) ?></div>
                                    <small style="color: #64748b;"><?= htmlspecialchars($ex['bank_title']) ?></small>
                                </td>
                                <td><span class="badge badge-neutral"><?= htmlspecialchars($ex['class_name'] ?: 'Semua Kelas') ?></span></td>
                                <td>
                                    <div style="display: flex; align-items: center; gap: 6px; margin-bottom: 4px;">
                                        <span style="font-family: monospace; font-size: 12px; font-weight: 800; letter-spacing: 0.06em; padding: 3px 8px; border-radius: 6px; background: #f1f5f9; color: #0f172a; border: 1px solid #cbd5e1;">
                                            <?= htmlspecialchars($ex['token']) ?>
                                        </span>
                                        <form method="POST" style="display: inline; margin: 0;" onsubmit="return confirm('Ganti token ujian <?= htmlspecialchars(addslashes($ex['title'])) ?>?')">
                                            <?= Helper::csrfField() ?>
                                            <input type="hidden" name="action" value="regenerate_token">
                                            <input type="hidden" name="id" value="<?= $ex['id'] ?>">
                                            <button type="submit" class="btn btn-outline btn-sm" style="padding: 2px 7px; font-size: 10.5px;" title="Acak ulang token">&#x21bb;</button>
                                        </form>
                                    </div>
                                    <div style="font-size: 11px; color: #64748b;">
                                        <b><?= (int)$ex['duration_minutes'] ?> mnt</b> &middot;
                                        <?= $ex['question_count'] ? (int)$ex['question_count'] . ' soal' : 'Semua soal' ?>
                                        &middot; Maks <?= (int)$ex['max_violations'] ?>x
                                        <?php if ((int)($ex['stagger_minutes'] ?? 0) > 0): ?>
                                            &middot; <span title="Pembukaan bertahap: siswa mulai tersebar dalam N menit setelah waktu mulai" style="color:#059669;font-weight:600;">Bertahap <?= (int)$ex['stagger_minutes'] ?>m</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <?php if (!$ex['is_active']): ?>
                                        <span class="badge badge-danger">Nonaktif</span>
                                    <?php elseif ($nowTs >= $startTs && $nowTs <= $endTs): ?>
                                        <span class="badge badge-success">Berlangsung</span>
                                    <?php elseif ($nowTs < $startTs): ?>
                                        <span class="badge badge-primary">Terjadwal</span>
                                    <?php else: ?>
                                        <span class="badge badge-neutral">Selesai</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="monitor.php?exam_id=<?= $ex['id'] ?>" class="badge badge-success" style="text-decoration: none;">
                                        <?= (int)$ex['total_participants'] ?> Peserta
                                    </a>
                                </td>
                                <td style="text-align: right; white-space: nowrap;">
                                    <div style="display: inline-flex; align-items: center; gap: 5px; flex-wrap: wrap; justify-content: flex-end;">
                                        <a href="monitor.php?exam_id=<?= $ex['id'] ?>" class="btn btn-primary btn-sm" title="Monitor Pengawas">
                                            Monitor
                                        </a>
                                        <a href="results.php?exam_id=<?= $ex['id'] ?>" class="btn btn-outline btn-sm" title="Rekap Nilai & Analisis Butir">
                                            Nilai
                                        </a>
                                        <a href="exams.php?edit=<?= $ex['id'] ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>" class="btn btn-outline btn-sm">Edit</a>

                                        <form method="POST" style="display: inline; margin: 0;">
                                            <?= Helper::csrfField() ?>
                                            <input type="hidden" name="action" value="toggle_active">
                                            <input type="hidden" name="id" value="<?= $ex['id'] ?>">
                                            <button type="submit" class="btn btn-outline btn-sm"><?= $ex['is_active'] ? 'Off' : 'On' ?></button>
                                        </form>

                                        <form method="POST" style="display: inline; margin: 0;" onsubmit="return confirm('Hapus jadwal ujian <?= htmlspecialchars(addslashes($ex['title'])) ?>?')">
                                            <?= Helper::csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= $ex['id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm" title="Hapus Jadwal">&times;</button>
                                        </form>

                                        <?php if ((int)($ex['parent_exam_id'] ?? 0) > 0): ?>
                                            <?php
                                            $pendingMerge = (int)Database::fetchColumn(
                                                "SELECT COUNT(*) FROM exam_sessions
                                                 WHERE exam_id = ? AND status = 'completed' AND merged_to_session_id IS NULL",
                                                [$ex['id']]
                                            );
                                            ?>
                                            <div style="margin-top: 5px;">
                                                <form method="POST" style="display: inline; margin: 0;"
                                                    onsubmit="return confirm('Gabungkan <?= $pendingMerge ?> nilai susulan ini ke ujian UTAMA? Sesi utama yang tadinya blocked akan tercatat SELESAI dengan nilai susulan.')">
                                                    <?= Helper::csrfField() ?>
                                                    <input type="hidden" name="action" value="merge_susulan">
                                                    <input type="hidden" name="id" value="<?= $ex['id'] ?>">
                                                    <button type="submit" class="btn btn-success btn-sm" <?= $pendingMerge === 0 ? 'disabled style="opacity:.5;cursor:not-allowed;"' : '' ?>
                                                        title="<?= $pendingMerge === 0 ? 'Belum ada nilai susulan yang selesai' : 'Gabungkan ' . $pendingMerge . ' nilai ke ujian utama' ?>">
                                                        ⇧ Gabung Nilai (<?= $pendingMerge ?>)
                                                    </button>
                                                </form>
                                            </div>
                                        <?php else: ?>
                                            <div style="margin-top: 5px;">
                                                <form method="POST" style="display: inline-flex; align-items: center; gap: 5px; margin: 0;"
                                                    onsubmit="return confirm('Buat ujian SUSULAN (bank soal & aturan sama, token baru, durasi sama) untuk &quot;<?= htmlspecialchars(addslashes($ex['title'])) ?>&quot;?')">
                                                    <?= Helper::csrfField() ?>
                                                    <input type="hidden" name="action" value="make_susulan">
                                                    <input type="hidden" name="id" value="<?= $ex['id'] ?>">
                                                    <input type="datetime-local" name="start_time" value="<?= date('Y-m-d\TH:i', strtotime('+1 hour')) ?>"
                                                        style="font-size: 11px; padding: 3px 6px; border: 1px solid var(--border, #e2e8f0); border-radius: 6px; color: var(--text, #0f172a); background: #fff;"
                                                        title="Waktu mulai susulan">
                                                    <button type="submit" class="btn btn-outline btn-sm" style="font-size: 11px;"
                                                        title="Buat ujian susulan untuk siswa yang belum/terblokir di ujian ini">⧉ Susulan</button>
                                                </form>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?= Helper::paginationLinks($pg, $q !== '' ? ['q' => $q] : []) ?>
        <?php endif; ?>
    </div>
</div>

<!-- MODAL TAMBAH / EDIT JADWAL UJIAN -->
<div class="modal-backdrop <?= $editExam ? 'show' : '' ?>" id="modalAddExam">
    <div class="modal-dialog" style="max-width: 600px;">
        <form method="POST" action="./exams.php" data-no-fetch>
            <?= Helper::csrfField() ?>
            <input type="hidden" name="action" value="<?= $editExam ? 'update' : 'create' ?>">
            <?php if ($editExam): ?>
                <input type="hidden" name="id" value="<?= $editExam['id'] ?>">
            <?php endif; ?>
            <div class="modal-header">
                <h3 style="font-size: 16px; font-weight: 700;"><?= $editExam ? 'Edit Jadwal Ujian CBT' : 'Buat Jadwal Ujian CBT Baru' ?></h3>
                <?php if ($editExam): ?>
                    <a href="exams.php" class="btn btn-outline btn-sm">&times;</a>
                <?php else: ?>
                    <button type="button" class="btn btn-outline btn-sm" data-close-modal>&times;</button>
                <?php endif; ?>
            </div>
            <div class="modal-body" style="max-height: 75vh; overflow-y: auto;">
                <div class="form-group">
                    <label class="form-label">Judul / Nama Ujian</label>
                    <input type="text" name="title" class="form-control" placeholder="Contoh: Penilaian Akhir Semester Ganjil" value="<?= htmlspecialchars($editExam['title'] ?? '') ?>" required>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Pilih Bank Soal</label>
                        <select name="bank_id" class="form-control" required>
                            <option value="">-- Pilih Bank Soal --</option>
                            <?php foreach ($banks as $b): ?>
                                <option value="<?= $b['id'] ?>" <?= (int)($editExam['bank_id'] ?? 0) === (int)$b['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($b['title']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Sasaran Kelas</label>
                        <select name="class_id" class="form-control">
                            <option value="">-- Semua Kelas --</option>
                            <?php foreach ($classes as $c): ?>
                                <option value="<?= $c['id'] ?>" <?= (int)($editExam['class_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Durasi Pengerjaan (Menit)</label>
                        <input type="number" name="duration_minutes" class="form-control" value="<?= htmlspecialchars($editExam['duration_minutes'] ?? '60') ?>" min="5" required>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Token Ujian (Otomatis/Kustom)</label>
                        <input type="text" name="token" class="form-control" value="<?= htmlspecialchars($editExam['token'] ?? Helper::generateToken(6)) ?>" required style="text-transform: uppercase;">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Jumlah Soal per Siswa (Opsional)</label>
                    <input type="number" name="question_count" class="form-control" value="<?= htmlspecialchars($editExam['question_count'] ?? '') ?>" min="0" placeholder="0 = semua soal di bank">
                    <small style="color: var(--text-muted); font-size: 11.5px;">Isi lebih kecil dari total soal bank untuk mengacak N soal per siswa (mis. 40 dari 100). Kosongkan/0 = pakai semua soal.</small>
                </div>

                <div class="form-group">
                    <label class="form-label">Pembukaan Bertahap / Staggered Start (Menit, Opsional)</label>
                    <input type="number" name="stagger_minutes" class="form-control" value="<?= (int)($editExam['stagger_minutes'] ?? 0) ?>" min="0" max="120" placeholder="0 = semua siswa mulai bersamaan">
                    <small style="color: var(--text-muted); font-size: 11.5px;">
                        Anti lonjakan login saat ujian. Contoh: isi <b>10</b> → setiap siswa mendapat giliran mulai
                        (acak deterministik dari NIS, konsisten walau di-retry) yang tersebar dalam 10 menit setelah
                        "Waktu Mulai". Selama gilirannya belum tiba, siswa melihat hitung mundur di dashboard dan
                        start-nya ditolak halus. Kosongkan/0 = semua siswa boleh mulai bersamaan.
                    </small>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Waktu Mulai</label>
                        <input type="datetime-local" name="start_time" class="form-control" value="<?= $editExam ? dtLocal($editExam['start_time']) : date('Y-m-d\TH:i') ?>" required>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Waktu Selesai</label>
                        <input type="datetime-local" name="end_time" class="form-control" value="<?= $editExam ? dtLocal($editExam['end_time']) : date('Y-m-d\TH:i', strtotime('+7 days')) ?>" required>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Toleransi Pelanggaran Layar (Anti-Cheat)</label>
                    <input type="number" name="max_violations" class="form-control" value="<?= htmlspecialchars($editExam['max_violations'] ?? '3') ?>" min="1" max="10" required>
                    <small style="color: var(--text-muted); font-size: 11.5px;">Batas maksimal siswa berpindah tab/layar sebelum ujian otomatis diblokir.</small>
                </div>

                <div style="background: var(--bg-subtle); padding: 14px; border-radius: 8px; border: 1px solid var(--border-light); margin-top: 14px;">
                    <label style="display: flex; align-items: center; gap: 8px; font-size: 13.5px; cursor: pointer; margin-bottom: 8px;">
                        <input type="checkbox" name="randomize_questions" value="1" <?= !isset($editExam['randomize_questions']) || $editExam['randomize_questions'] ? 'checked' : '' ?>>
                        <span>Acak urutan soal untuk setiap siswa</span>
                    </label>
                    <label style="display: flex; align-items: center; gap: 8px; font-size: 13.5px; cursor: pointer;">
                        <input type="checkbox" name="show_score_immediately" value="1" <?= !isset($editExam['show_score_immediately']) || $editExam['show_score_immediately'] ? 'checked' : '' ?>>
                        <span>Tampilkan nilai langsung kepada siswa setelah ujian selesai</span>
                    </label>
                    <label style="display: flex; align-items: center; gap: 8px; font-size: 13.5px; cursor: pointer; margin-top: 8px;">
                        <input type="checkbox" name="record_video" value="1" <?= (isset($editExam['record_video']) ? $editExam['record_video'] : 1) ? 'checked' : '' ?>>
                        <span>Rekam video webcam (pengawasan, bisa di-Putar Ulang di Live Monitor)</span>
                    </label>
                    <small style="display: block; color: var(--text-muted); font-size: 11.5px; margin-top: 6px;">Rekaman ~30 dtk/chunk (±100 kbps), retensi otomatis 7 hari. Browser siswa tanpa MediaRecorder tetap memakai frame 20 detik.</small>
                </div>
            </div>
            <div class="modal-footer">
                <?php if ($editExam): ?>
                    <a href="exams.php" class="btn btn-outline">Batal</a>
                <?php else: ?>
                    <button type="button" class="btn btn-outline" data-close-modal>Batal</button>
                <?php endif; ?>
                <button type="submit" class="btn btn-primary"><?= $editExam ? 'Simpan Perubahan' : 'Simpan Jadwal Ujian' ?></button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
