<?php
/**
 * Detail Jawaban Siswa — tampilkan semua soal + jawaban satu sesi ujian.
 * Dicap dari kolom "Aksi" di Rekap Nilai (results.php).
 *
 * Akses:
 *  - admin / proktor : semua ujian tenant
 *  - teacher          : hanya ujian di mapel yang diampu (Auth::examInScope)
 */

$pageTitle = "Detail Jawaban Siswa";
require_once __DIR__ . '/_bootstrap.php';

$examId    = (int)($_GET['exam_id'] ?? 0);
$sessionId = (int)($_GET['session_id'] ?? 0);

// Guru: hanya boleh membuka ujian di mapel yang diampu
if ($examId > 0 && !Auth::examInScope($examId)) {
    Helper::setFlash('danger', 'Ujian itu tidak termasuk mapel yang Anda ampu.');
    Helper::redirect('admin/results.php');
}

// ── Sesi + identitas siswa + judul ujian ──────────────────────────────
$session = Database::fetch(
    "SELECT es.*, st.name AS student_name, st.nis AS nis, c.name AS class_name,
            e.title AS exam_title, e.token AS exam_token, s.name AS subject_name
     FROM exam_sessions es
     JOIN students st  ON es.student_id = st.id
     JOIN exams e      ON es.exam_id = e.id
     JOIN question_banks qb ON e.bank_id = qb.id
     JOIN subjects s    ON qb.subject_id = s.id
     LEFT JOIN classes c ON st.class_id = c.id
     WHERE es.id = ? AND es.tenant_id = ?",
    [$sessionId, $tenantId]
);

if (!$session || (int)$session['exam_id'] !== $examId) {
    Helper::setFlash('danger', 'Data jawaban tidak ditemukan.');
    Helper::redirect('admin/results.php');
}

$bankId = (int)Database::fetchColumn("SELECT bank_id FROM exams WHERE id = ? AND tenant_id = ?", [$examId, $tenantId]);

// ── Urutan soal sesuai yang diterima siswa (question_order sesi) ─────
$qIds = json_decode((string)($session['question_order'] ?? '[]'), true) ?: [];
$orderedQs = [];
$bankedQs = [];
if (!empty($qIds) && $bankId > 0) {
    $in = implode(',', array_map('intval', $qIds));
    $qRows = Database::fetchAll("SELECT * FROM questions WHERE bank_id = ? AND id IN ($in)", [$bankId]);
    foreach ($qRows as $qr) $bankedQs[(int)$qr['id']] = $qr;
    foreach ($qIds as $qid) {
        if (isset($bankedQs[(int)$qid])) $orderedQs[] = $bankedQs[(int)$qid];
    }
}

// ── Jawaban siswa untuk sesi ini ──────────────────────────────────────
$ansRows = Database::fetchAll(
    "SELECT question_id, student_answer, answer_text, is_correct, essay_score, is_doubt
     FROM exam_answers WHERE session_id = ? AND tenant_id = ?",
    [$sessionId, $tenantId]
);
$ansMap = [];
foreach ($ansRows as $ar) $ansMap[(int)$ar['question_id']] = $ar;

// ── Ringkasan untuk header ────────────────────────────────────────────
$score      = (float)$session['score'];
$pgTotal    = 0; $pgCorrect = 0; $pgWrong = 0;
$essayTotal = 0; $essayScored = 0;
$essayPoints = 0.0;
foreach ($orderedQs as $q) {
    $a = $ansMap[(int)$q['id']] ?? null;
    if (($q['question_type'] ?? 'pg') === 'essay') {
        $essayTotal++;
        $essayPoints += (float)$q['points'];
        if ($a && $a['answer_text'] !== null && $a['answer_text'] !== '') $essayScored++;
    } else {
        $pgTotal++;
        if ($a && $a['is_correct'] === 1) $pgCorrect++;
        elseif ($a && $a['student_answer'] !== null && $a['student_answer'] !== '') $pgWrong++;
    }
}

$statusLabel = [
    'completed' => 'Selesai',
    'in_progress' => 'Sedang Berjalan',
    'blocked' => 'Ditandai / Blok',
];

require_once __DIR__ . '/header.php';
?>

<style>
    .av-wrap { max-width: 860px; }
    .av-head { background:#fff; border:1px solid #e2e8f0; border-radius:16px; padding:18px 20px; box-shadow:0 2px 8px rgba(0,0,0,.04); margin-bottom:18px; }
    html[data-theme="dark"] .av-head { background:#1e293b; border-color:#334155; }
    .av-head-top { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; }
    .av-student { display:flex; align-items:center; gap:14px; }
    .av-avatar { width:52px; height:52px; border-radius:50%; background:#eef2ff; color:#4f46e5; display:flex; align-items:center; justify-content:center; font-weight:800; font-size:20px; flex:none; }
    html[data-theme="dark"] .av-avatar { background:#312e81; color:#a5b4fc; }
    .av-name { font-size:18px; font-weight:800; color:#0f172a; line-height:1.2; }
    html[data-theme="dark"] .av-name { color:#e2e8f0; }
    .av-meta { font-size:12px; color:#64748b; margin-top:3px; }
    .av-score { text-align:center; }
    .av-score .val { font-size:34px; font-weight:900; line-height:1; }
    .av-score .lbl { font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:.6px; color:#64748b; margin-top:4px; }
    .av-stats { display:flex; gap:8px; flex-wrap:wrap; margin-top:16px; }
    .av-stat { flex:1; min-width:110px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:10px 12px; }
    html[data-theme="dark"] .av-stat { background:#0f172a; border-color:#334155; }
    .av-stat .n { font-size:18px; font-weight:800; color:#0f172a; }
    html[data-theme="dark"] .av-stat .n { color:#e2e8f0; }
    .av-stat .t { font-size:10.5px; color:#64748b; font-weight:600; margin-top:2px; }

    .av-q { background:#fff; border:1px solid #e2e8f0; border-radius:14px; padding:16px 18px; margin-bottom:14px; box-shadow:0 1px 3px rgba(0,0,0,.03); }
    html[data-theme="dark"] .av-q { background:#1e293b; border-color:#334155; }
    .av-q-top { display:flex; align-items:center; gap:8px; margin-bottom:10px; }
    .av-q-num { font-size:11px; font-weight:800; color:#fff; background:#4f46e5; border-radius:7px; padding:3px 9px; }
    .av-q-type { font-size:10px; font-weight:800; text-transform:uppercase; letter-spacing:.5px; padding:3px 8px; border-radius:7px; }
    .av-q-type.pg { background:#eef2ff; color:#4338ca; }
    .av-q-type.essay { background:#f5f3ff; color:#7c3aed; }
    html[data-theme="dark"] .av-q-type.pg { background:#312e81; color:#a5b4fc; }
    html[data-theme="dark"] .av-q-type.essay { background:#4c1d95; color:#c4b5fd; }
    .av-q-pts { margin-left:auto; font-size:11px; font-weight:700; color:#64748b; }
    .av-q-text { font-size:14px; color:#0f172a; line-height:1.6; margin-bottom:12px; }
    html[data-theme="dark"] .av-q-text { color:#e2e8f0; }
    .av-opt { display:flex; gap:10px; padding:8px 10px; border-radius:9px; border:1px solid #eef2f7; margin-bottom:6px; font-size:13.5px; color:#334155; }
    html[data-theme="dark"] .av-opt { background:#0f172a; border-color:#334155; color:#cbd5e1; }
    .av-opt .k { font-weight:800; width:16px; flex:none; }
    .av-opt.chosen { border-color:#4f46e5; background:#eef2ff; font-weight:600; }
    html[data-theme="dark"] .av-opt.chosen { background:#312e81; border-color:#6366f1; }
    .av-opt.chosen.correct { border-color:#059669; background:#ecfdf5; }
    html[data-theme="dark"] .av-opt.chosen.correct { background:#064e3b; border-color:#10b981; }
    .av-opt.chosen.wrong { border-color:#dc2626; background:#fef2f2; }
    html[data-theme="dark"] .av-opt.chosen.wrong { background:#7f1d1d; border-color:#ef4444; }
    .av-opt.iskey { border-style:dashed; }
    .av-opt.iskey::after { content:"KUNCI"; font-size:9px; font-weight:800; color:#059669; margin-left:auto; background:#d1fae5; padding:2px 6px; border-radius:5px; }
    html[data-theme="dark"] .av-opt.iskey::after { background:#064e3b; color:#34d399; }
    .av-essaybox { background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px; font-size:13.5px; color:#334155; line-height:1.6; white-space:pre-wrap; min-height:40px; }
    html[data-theme="dark"] .av-essaybox { background:#0f172a; border-color:#334155; color:#cbd5e1; }
    .av-essaybox.empty { color:#94a3b8; font-style:italic; }
    .av-status { margin-top:10px; font-size:12.5px; font-weight:700; }
    .av-status.correct { color:#059669; }
    .av-status.wrong { color:#dc2626; }
    .av-status.empty { color:#94a3b8; }
    .av-status.partial { color:#d97706; }

    .av-toolbar { display:flex; gap:8px; align-items:center; margin-bottom:16px; flex-wrap:wrap; }
    .av-toolbar .grow { flex:1; }

    @media print {
        aside, .fan-top-header, .fan-menu-toggle, .av-toolbar, .fan-sidebar-backdrop { display:none !important; }
        .fan-main-content { padding:0 !important; margin:0 !important; }
        .av-head, .av-q { box-shadow:none !important; break-inside:avoid; }
        body { background:#fff !important; }
    }
</style>

<?php if (empty($orderedQs)): ?>
    <div class="card">
        <div class="card-body" style="padding:40px;text-align:center;color:var(--text-muted);">
            Belum ada soal / jawaban untuk sesi ini.
        </div>
    </div>
<?php else: ?>

<div class="av-wrap">

    <!-- TOOLBAR -->
    <div class="av-toolbar">
        <a href="results.php?exam_id=<?= (int)$examId ?>" class="btn btn-outline btn-sm" style="display:inline-flex;align-items:center;gap:6px;">
            &larr; Kembali ke Rekap
        </a>
        <a href="answers-view.php?exam_id=<?= (int)$examId ?>&session_id=<?= (int)$sessionId ?>" target="_blank" class="btn btn-outline btn-sm" style="display:inline-flex;align-items:center;gap:6px;" onclick="window.print();return false;">
            &nbsp;🖨️ Cetak / Simpan PDF
        </a>
        <div class="grow"></div>
        <span class="badge badge-neutral"><?= htmlspecialchars($session['subject_name'] ?? '-') ?> &middot; <?= htmlspecialchars($session['exam_title'] ?? '') ?></span>
    </div>

    <!-- HEAD / RINGKASAN -->
    <div class="av-head">
        <div class="av-head-top">
            <div class="av-student">
                <div class="av-avatar"><?= strtoupper(mb_substr($session['student_name'], 0, 1)) ?></div>
                <div>
                    <div class="av-name"><?= htmlspecialchars($session['student_name']) ?></div>
                    <div class="av-meta">
                        NIS <b><?= htmlspecialchars($session['nis']) ?></b>
                        &middot; <?= htmlspecialchars($session['class_name'] ?: 'Umum') ?>
                        &middot; Status: <b><?= $statusLabel[$session['status']] ?? $session['status'] ?></b>
                        <?php if (!empty($session['finish_time'])): ?> &middot; Selesai <?= date('d/m/Y H:i', strtotime($session['finish_time'])) ?><?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="av-score">
                <div class="val" style="color:<?= $score >= 75 ? '#059669' : ($score >= 50 ? '#d97706' : '#dc2626') ?>"><?= number_format($score, 1) ?></div>
                <div class="lbl">Nilai Akhir</div>
            </div>
        </div>
        <div class="av-stats">
            <div class="av-stat"><div class="n"><?= $pgCorrect ?>/<?= $pgTotal ?></div><div class="t">Pilihan Ganda Benar</div></div>
            <div class="av-stat"><div class="n"><?= $pgWrong ?></div><div class="t">Pilihan Ganda Salah</div></div>
            <div class="av-stat"><div class="n"><?= $essayTotal ?></div><div class="t">Butir Essay</div></div>
            <div class="av-stat"><div class="n"><?= (int)$session['total_violations'] ?></div><div class="t">Pelanggaran</div></div>
        </div>
    </div>

    <!-- DETAIL SOAL PER SOAL -->
    <?php $i = 0; foreach ($orderedQs as $q): $i++; $a = $ansMap[(int)$q['id']] ?? null; $isEssay = ($q['question_type'] ?? 'pg') === 'essay'; ?>
        <div class="av-q">
            <div class="av-q-top">
                <span class="av-q-num">Soal <?= $i ?></span>
                <span class="av-q-type <?= $isEssay ? 'essay' : 'pg' ?>"><?= $isEssay ? 'Essay' : 'Pilihan Ganda' ?></span>
                <span class="av-q-pts"><?= (int)$q['points'] ?> poin</span>
            </div>
            <div class="av-q-text"><?= nl2br(htmlspecialchars($q['question_text'])) ?></div>

            <?php if (!$isEssay): ?>
                <?php
                $letters = ['a','b','c','d','e'];
                $chosen = $a ? strtoupper((string)$a['student_answer']) : '';
                $isCorrect = $a && $a['is_correct'] === 1;
                $isWrong   = $a && $a['student_answer'] !== null && $a['student_answer'] !== '' && !$isCorrect;
                ?>
                <?php foreach ($letters as $k): $val = $q['option_' . strtoupper($k)] ?? ''; if (trim((string)$val) === '') continue; $key = strtoupper($k); ?>
                    <div class="av-opt <?= $chosen === $key ? ('chosen ' . ($isCorrect ? 'correct' : 'wrong')) : '' ?> <?= $key === $q['correct_answer'] ? 'iskey' : '' ?>">
                        <span class="k"><?= $key ?></span>
                        <span><?= nl2br(htmlspecialchars($val)) ?></span>
                    </div>
                <?php endforeach; ?>
                <div class="av-status <?= $isCorrect ? 'correct' : ($isWrong ? 'wrong' : 'empty') ?>">
                    <?php if ($isCorrect): ?>✓ Jawaban benar (<?= $chosen ?>)
                    <?php elseif ($isWrong): ?>✗ Jawaban siswa: <?= $chosen ?> — kunci: <?= htmlspecialchars($q['correct_answer']) ?>
                    <?php else: ?>— Tidak dijawab / kosong
                    <?php endif; ?>
                </div>
                <?php if (!empty($q['explanation'])): ?>
                    <div style="margin-top:8px;font-size:12px;color:#64748b;background:#f8fafc;border-left:3px solid #cbd5e1;padding:8px 10px;border-radius:6px;">
                        <b>Pembahasan:</b> <?= nl2br(htmlspecialchars($q['explanation'])) ?>
                    </div>
                <?php endif; ?>

            <?php else: ?>
                <?php $etxt = $a ? (string)($a['answer_text'] ?? '') : ''; $escore = $a['essay_score'] ?? null; ?>
                <div class="av-essaybox <?= $etxt === '' ? 'empty' : '' ?>">
                    <?= $etxt === '' ? 'Siswa tidak mengisi jawaban essay.' : htmlspecialchars($etxt) ?>
                </div>
                <div class="av-status <?= $escore !== null ? (($escore >= $q['points']) ? 'correct' : 'partial') : 'empty' ?>">
                    <?php if ($escore !== null): ?>
                        Nilai essay: <b><?= number_format((float)$escore, 1) ?> / <?= (int)$q['points'] ?></b>
                        <?= (float)$escore >= (float)$q['points'] ? ' (penuh)' : ' (parsial)' ?>
                    <?php else: ?>
                        Menunggu koreksi manual guru
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>

</div>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
