<?php
/**
 * Student Dashboard — Sidebar Layout with Card-Based Modern Design
 */
require_once __DIR__ . '/bootstrap.php';

$pageTitle = 'Dashboard';
$pageKey   = 'dashboard';
require_once __DIR__ . '/header.php';

// ── Data fetching ──────────────────────────────────────────────
$now = date('Y-m-d H:i:s');

$examSql = "SELECT e.*, qb.title as bank_title, s.name as subject_name,
             es.id as session_id, es.status as session_status, es.score, es.finish_time,
             (SELECT COUNT(*) FROM exam_answers ea JOIN exam_sessions es2 ON ea.session_id = es2.id WHERE es2.exam_id = e.id AND es2.student_id = ? AND (ea.student_answer IS NOT NULL OR ea.answer_text IS NOT NULL)) as answered_questions,
             COALESCE(qb.total_questions, 0) as total_questions
      FROM exams e
      JOIN question_banks qb ON e.bank_id = qb.id
      JOIN subjects s ON qb.subject_id = s.id
      LEFT JOIN exam_sessions es ON (es.exam_id = e.id AND es.student_id = ?)
      WHERE e.tenant_id = ? AND e.is_active = 1";
$examParams = [(int)($student['id'] ?? 0), (int)($student['id'] ?? 0), $tenantId];
if (!empty($student['class_id'])) {
    $examSql .= " AND (e.class_id IS NULL OR e.class_id = ?)";
    $examParams[] = (int)$student['class_id'];
}
$examSql .= " AND e.start_time <= ? AND e.end_time >= ? ORDER BY e.start_time ASC";
$examParams[] = $now;
$examParams[] = $now;
$exams = Database::fetchAll($examSql, $examParams);

$upcomingSql = "SELECT e.*, qb.title as bank_title, s.name as subject_name
      FROM exams e JOIN question_banks qb ON e.bank_id = qb.id
      JOIN subjects s ON qb.subject_id = s.id
      WHERE e.tenant_id = ? AND e.is_active = 1";
$upcomingParams = [$tenantId];
if (!empty($student['class_id'])) {
    $upcomingSql .= " AND (e.class_id IS NULL OR e.class_id = ?)";
    $upcomingParams[] = (int)$student['class_id'];
}
$upcomingSql .= " AND e.start_time > ? ORDER BY e.start_time ASC LIMIT 5";
$upcomingParams[] = $now;
$upcomingExams = Database::fetchAll($upcomingSql, $upcomingParams);

$completedCount = (int)Database::fetchColumn(
    "SELECT COUNT(*) FROM exam_sessions es JOIN exams e ON es.exam_id = e.id
     WHERE es.student_id = ? AND e.tenant_id = ? AND es.status = 'completed'",
    [(int)$student['id'], $tenantId]);

$bestAvg = Database::fetchColumn(
    "SELECT ROUND(AVG(score), 1) FROM exam_sessions WHERE student_id = ? AND status = 'completed' AND tenant_id = ?",
    [(int)$student['id'], $tenantId]);
$bestAvg = ($bestAvg !== null && $bestAvg !== '') ? (float)$bestAvg : 0;

// ── Data Performansi: riwayat nilai + ringkasan per mata pelajaran ──────
$scoreHistory = Database::fetchAll(
    "SELECT es.score, e.title, COALESCE(es.finish_time, es.start_time) AS ts
     FROM exam_sessions es
     JOIN exams e ON es.exam_id = e.id
     WHERE es.student_id = ? AND es.tenant_id = ? AND es.status = 'completed' AND es.score IS NOT NULL
     ORDER BY ts ASC
     LIMIT 30",
    [(int)$student['id'], $tenantId]
);

$subjectSummary = Database::fetchAll(
    "SELECT s.name AS subject_name,
            COUNT(*) AS jml_ujian,
            COALESCE(ROUND(AVG(es.score), 1), 0) AS rata,
            COALESCE(MAX(es.score), 0) AS tertinggi,
            COALESCE(MIN(es.score), 0) AS terendah
     FROM exam_sessions es
     JOIN exams e ON es.exam_id = e.id
     JOIN question_banks qb ON e.bank_id = qb.id
     JOIN subjects s ON qb.subject_id = s.id
     WHERE es.student_id = ? AND es.tenant_id = ? AND es.status = 'completed' AND es.score IS NOT NULL
     GROUP BY s.name
     ORDER BY rata DESC",
    [(int)$student['id'], $tenantId]
);

$chartData = [
    'labels' => array_map(fn($r) => date('d M', strtotime($r['ts'])), $scoreHistory),
    'scores' => array_map(fn($r) => (float)$r['score'], $scoreHistory),
    'titles' => array_map(fn($r) => $r['title'], $scoreHistory),
];
$chartJson = json_encode($chartData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);

// ── Gamification Data ──────────────────────────────────────
// Learning streak: hitung hari berturut-turut ada aktivitas (exam atau practice)
$_streakDays = (int)Database::fetchColumn(
    "SELECT COUNT(DISTINCT DATE(start_time)) FROM (
        SELECT start_time FROM exam_sessions WHERE student_id=? AND status='completed' AND start_time>=DATE_SUB(CURDATE(),INTERVAL 30 DAY)
        UNION ALL
        SELECT created_at FROM practice_sessions WHERE student_id=? AND created_at>=DATE_SUB(CURDATE(),INTERVAL 30 DAY)
     ) AS a ORDER BY 1",
    [(int)$student['id'], (int)$student['id']]
);
// Simplified streak: 3+ hari aktivitas = streak 3, else hitung unik
$_activeDays = (int)Database::fetchColumn(
    "SELECT COUNT(*) FROM (
        SELECT DISTINCT DATE(start_time) AS d FROM exam_sessions WHERE student_id=? AND status='completed' AND start_time>=DATE_SUB(CURDATE(),INTERVAL 14 DAY)
        UNION
        SELECT DISTINCT DATE(created_at) AS d FROM practice_sessions WHERE student_id=? AND created_at>=DATE_SUB(CURDATE(),INTERVAL 14 DAY)
     ) AS x",
    [(int)$student['id'], (int)$student['id']]
);
$streakCount = min($_activeDays, 7); // cap visual di 7

// Daily goal: target 5 soal/hari dari practice
$_todayStarted = date('Y-m-d');
$practiceToday = (int)Database::fetchColumn(
    "SELECT COUNT(DISTINCT ea.question_id) FROM exam_answers ea
     JOIN practice_sessions ps ON ea.session_id = ps.id
     WHERE ps.student_id=? AND DATE(ea.updated_at)=? AND ea.student_answer IS NOT NULL",
    [(int)$student['id'], $_todayStarted]
);
$dailyGoal = 5;
$goalPct = min(100, round(($practiceToday / $dailyGoal) * 100));

// Total practice completed
$practiceCompleted = (int)Database::fetchColumn(
    "SELECT COUNT(*) FROM practice_sessions WHERE student_id=? AND score>0",
    [(int)$student['id']]
);

// Badges (conditional)
$badges = [];
// Badges (conditional) — SVG icons, no emoji
if ($completedCount > 0) $badges[] = ['icon'=>"<svg width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\"><circle cx=\"12\" cy=\"12\" r=\"10\"/><circle cx=\"12\" cy=\"12\" r=\"6\"/><circle cx=\"12\" cy=\"12\" r=\"2\"/></svg>",'label'=>'Ujian Pertama','cls'=>'first'];
if ($bestAvg >= 90 && $completedCount > 0) $badges[] = ['icon'=>"<svg width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\"><path d=\"M12 2L8 7H3l5 4-2 7 6-4 6 4-2-7 5-4h-5z\"/></svg>",'label'=>'Skor Sempurna','cls'=>'perfect'];
if ($practiceCompleted > 0) $badges[] = ['icon'=>"<svg width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\"><path d=\"M4 19.5A2.5 2.5 0 0 1 6.5 17H20\"/><path d=\"M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z\"/></svg>",'label'=>'Practice Master','cls'=>'practice'];
if ($_activeDays >= 3) $badges[] = ['icon'=>"<svg width=\"16\" height=\"16\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\"><path d=\"M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.15.5-2.5 1-3.5.5.5 1 1.5 1.5 2.5z\"/></svg>",'label'=>"{$streakCount} Hari Streak",'cls'=>"streak"];

$inProgress = 0;
foreach ($exams as $ex) {
    if ($ex['session_status'] === 'in_progress') $inProgress++;
}

$jsCountdowns = [];
foreach ($exams as $ex) {
    if ($ex['session_status'] === 'in_progress' && !empty($ex['end_time'])) {
        $jsCountdowns[] = [
            'id' => (int)$ex['id'],
            'title' => addslashes($ex['title']),
            'subject' => addslashes($ex['subject_name']),
            'end' => strtotime($ex['end_time']),
            'answered' => (int)($ex['answered_questions'] ?? 0),
            'total' => (int)($ex['total_questions'] ?? 0),
        ];
    }
}
$jsCountdownsJson = json_encode($jsCountdowns, JSON_UNESCAPED_UNICODE);

$hour = (int)date('H');
$greeting = $hour < 10 ? 'Selamat Pagi' : ($hour < 15 ? 'Selamat Siang' : ($hour < 18 ? 'Selamat Sore' : 'Selamat Malam'));
$classInfo = $student['class_name'] ?? 'Umum';
$tenantName = $school['name'] ?? '';
?>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Sora:wght@600;700;800&family=JetBrains+Mono:wght@500;700;800&display=swap" rel="stylesheet">

<style>
/* ── CONTROL DECK HERO — Refined Light ─────────────────
   Kartu putih halus, hairline indigo di tepi atas, widget
   goal-ring / ujian berikutnya / nilai terbaru (kanan). */
.dash-hero {
    background:#FFFFFF;border:1px solid #E7EAF3;border-radius:16px;margin-bottom:20px;padding:22px;
    position:relative;overflow:hidden;
    box-shadow:0 1px 2px rgba(16,24,40,.04),0 8px 24px rgba(16,24,40,.05);
    display:flex;align-items:center;justify-content:space-between;gap:18px;flex-wrap:wrap;
}
.dash-hero::before { content:'';position:absolute;top:0;left:0;right:0;height:3px;
    background:linear-gradient(90deg,var(--primary, #4F46E5) 0%,#22D3EE 55%,rgba(34,211,238,0) 100%); }
.hero-l { position:relative; z-index:1; min-width:0; }
.hero-r { position:relative; z-index:1; display:flex;gap:12px;flex-wrap:wrap; }
.dh-greeting { font-size:10.5px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:var(--primary-mid, #6366F1);display:flex;align-items:center;gap:6px; }
.dh-name { font-family:'Sora',sans-serif;font-size:26px;font-weight:800;margin:6px 0 12px;letter-spacing:-.5px;color:#111827; }
.dh-meta { display:flex;gap:7px;flex-wrap:wrap; }
.dh-pill { background:#F5F6FA;border:1px solid #E7EAF3;border-radius:999px;padding:3px 11px;font-size:10.5px;font-weight:600;color:#4B5563; }
.dh-dot { display:inline-block;width:6px;height:6px;border-radius:50%;background:#10B981;margin-right:3px;animation:pulse 1.5s infinite; }
@keyframes pulse { 0%,100%{opacity:1}50%{opacity:.3} }
.hk-card { min-width:148px;background:#FBFCFE;border:1px solid #E7EAF3;border-radius:12px;padding:12px 14px;transition:border-color .15s ease; }
.hk-card:hover { border-color:var(--primary-soft2, #C7D2FE); }
.hk-lbl { font-size:9.5px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:#9CA3AF;margin-bottom:7px;display:flex;align-items:center;gap:5px; }
.hk-val { font-family:'Sora',sans-serif;font-size:22px;font-weight:700;color:#111827;line-height:1;letter-spacing:-.3px; }
.hk-sub { font-size:10.5px;color:#6B7280;margin-top:5px;font-weight:500; }
.hk-card.accent { border-color:var(--primary-soft2, #C7D2FE);background:#F5F7FF; }
.hk-card.accent .hk-val { color:var(--primary, #4F46E5); }
/* Goal ring */
.ring-wrap { display:flex;align-items:center;gap:11px; }
.ring-bg { stroke:#E5E9F2; }
.ring-fg { stroke:url(#ringGrad);transition:stroke-dashoffset 1.1s cubic-bezier(.22,1,.36,1); }
.ring-num { font-family:'Sora',sans-serif;font-size:15px;font-weight:700;fill:#111827;text-anchor:middle; }
/* Reveal stagger */
[data-rise] { opacity:0;transform:translateY(10px);animation:rise .55s cubic-bezier(.22,1,.36,1) forwards;animation-delay:var(--d,0s); }
@keyframes rise { to{opacity:1;transform:none} }
@media (prefers-reduced-motion: reduce) {
    [data-rise]{ opacity:1;transform:none;animation:none; }
    .dh-dot{ animation:none; }
}
@media (max-width:640px){
    .dash-hero { padding:18px; }
    .hero-r { width:100%; }
    .hk-card { flex:1 1 140px; min-width:0; }
}
/* Tipografi: judul seksi = Sora, data/angka = JetBrains Mono */
.sec-title { font-family:'Sora',sans-serif; }
.ds-val, .score-val, .streak-count, .subj-nums b { font-family:'JetBrains Mono',monospace; }

/* ── GRID DASHBOARD: kolom utama (ujian) + rail samping (jadwal & gamifikasi) ── */
.dash-grid { display:grid;grid-template-columns:1.55fr 1fr;gap:22px;align-items:start;margin-bottom:22px; }
.dash-grid.single { grid-template-columns:1fr; }
.dg-col-main, .dg-col-side { display:flex;flex-direction:column;gap:20px;min-width:0; }
.dash-grid .exam-list, .dash-grid .up-list { margin-bottom:0; }
.dash-grid .gamify-streak-bar, .dash-grid .gamify-row, .dash-grid .gamify-badges-row { margin-bottom:0; }
.dash-grid .gamify-row { grid-template-columns:1fr; }
.dash-grid .sec-head { margin-bottom:8px; }
@media(max-width:980px){ .dash-grid { grid-template-columns:1fr; } }
@media(max-width:640px){ .dash-grid { gap:16px; } }
</style>

<style>
.dash-stats { display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:22px; }
.ds-card { background:#fff;border:1px solid #E7EAF3;border-radius:14px;padding:14px 10px;text-align:center;transition:transform .15s,border-color .15s;box-shadow:0 1px 2px rgba(16,24,40,.03); }
.ds-card:hover { transform:translateY(-2px);border-color:var(--primary-soft2, #C7D2FE); }
.ds-icon { font-size:20px;margin-bottom:5px; }
.ds-val { font-family:'Sora',sans-serif;font-size:24px;font-weight:800;color:#111827;line-height:1;letter-spacing:-.5px; }
.ds-lbl { font-size:9.5px;color:#9CA3AF;font-weight:700;margin-top:4px;text-transform:uppercase;letter-spacing:.6px; }

/* ── WIDGET PERFORMANSI: grafik penuh + ringkasan mapel grid 4 ── */
.perf-grid { display:block; margin-bottom:22px; }
.perf-card { background:var(--card);border:1px solid var(--border);border-radius:14px;padding:16px;margin-bottom:14px; }
.pc-head { display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;gap:8px; }
.pc-title { font-size:13px;font-weight:800;color:var(--text);display:flex;align-items:center;gap:6px; }
.pc-note { font-size:10px;color:var(--muted);font-weight:600; }
.pc-canvas-wrap { position:relative;height:220px; }
.pc-fallback { font-size:12px;color:var(--muted);line-height:1.7; }
.pc-fallback .fb-row { display:flex;justify-content:space-between;gap:8px;padding:6px 0;border-bottom:1px dashed var(--border); }
.pc-fallback .fb-row:last-child { border-bottom:none; }
.pc-fallback .fb-title { color:var(--text);font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:70%; }
.subj-list { display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px; }
@media (max-width:1100px){ .subj-list{ grid-template-columns:repeat(2,minmax(0,1fr)); } }
@media (max-width:620px){ .subj-list{ grid-template-columns:1fr; } }
.subj-item { border:1px solid var(--border);border-radius:12px;padding:10px 12px;background:var(--bg,#f8fafc); }

/* ── JADWAL MENDATANG: grid 4 kartu (pola sama dengan menu Riwayat) ── */
.jadwal-grid { display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:22px; }
@media (max-width:1100px){ .jadwal-grid{ grid-template-columns:repeat(2,minmax(0,1fr)); } }
@media (max-width:620px){ .jadwal-grid{ grid-template-columns:1fr; } }
.jadwal-card { background:#fff;border:1px solid #E7EAF3;border-radius:14px;padding:14px;display:flex;flex-direction:column;gap:7px;overflow:hidden;box-shadow:0 1px 2px rgba(16,24,40,.03);transition:border-color .15s; }
.jadwal-card:hover { border-color:var(--primary-soft2, #C7D2FE); }
.jc-top { display:flex;justify-content:space-between;align-items:center;gap:8px; }
.jc-sub { font-size:10px;font-weight:800;color:#9CA3AF;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis; }
.jc-chip { font-size:10px;font-weight:800;padding:3px 9px;border-radius:999px;white-space:nowrap; }
.jc-chip.wait { background:var(--primary-soft, #EEF2FF);color:var(--primary-deep, #4338CA); }
.jc-chip.go { background:#FFF7ED;color:#C2410C; }
.jc-title { font-family:'Sora',sans-serif;font-size:13.5px;font-weight:700;color:#111827;line-height:1.3;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;min-height:2.6em;letter-spacing:-.1px; }
.jc-time { font-size:11px;color:#6B7280;line-height:1.5; }
.jc-cta { margin-top:auto;display:block;text-align:center;font-size:12px;font-weight:800;color:var(--primary, #4F46E5);text-decoration:none;padding:8px 10px;border-radius:9px;background:var(--primary-soft, #EEF2FF);transition:background .15s; }
.jc-cta:hover { background:var(--primary-soft, #E0E7FF); }
.jc-cta.locked { color:#9CA3AF;background:#F5F6FA;cursor:default; }
.subj-top { display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px; }
.subj-name { font-size:12.5px;font-weight:800;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis; }
.subj-cnt { font-size:10px;color:var(--muted);font-weight:700;white-space:nowrap; }
.subj-bar { height:6px;background:var(--border);border-radius:3px;overflow:hidden;margin-bottom:6px; }
.subj-bar-fill { height:100%;border-radius:3px; }
.subj-nums { display:flex;gap:12px;font-size:10.5px;color:var(--muted); }
.subj-nums b { color:var(--text); }

.sec-head { display:flex;align-items:center;justify-content:space-between;margin-bottom:10px; }
.sec-title { font-size:14px;font-weight:800;color:var(--text);display:flex;align-items:center;gap:6px; }
.sec-badge { font-size:10px;font-weight:700;background:#eff6ff;color:var(--primary-mid, #0284C7);padding:2px 8px;border-radius:999px; }

.live-card {
    background:#FFFFFF;border:1px solid #E7EAF3;border-radius:16px;
    padding:18px;color:#111827;margin-bottom:18px;position:relative;overflow:hidden;
    box-shadow:0 1px 2px rgba(16,24,40,.04),0 8px 24px rgba(16,24,40,.05);
}
.live-card::before { content:'';position:absolute;top:0;left:0;bottom:0;width:3px;
    background:linear-gradient(180deg,var(--primary, #4F46E5),#22D3EE); }
.lc-header { display:flex;align-items:center;gap:7px;margin-bottom:12px; }
.lc-badge { background:var(--primary-soft, #EEF2FF);border:1px solid var(--primary-soft2, #C7D2FE);color:var(--primary-deep, #4338CA);border-radius:999px;padding:3px 10px;font-size:10px;font-weight:700;display:flex;align-items:center;gap:4px; }
.lc-dot { width:5px;height:5px;border-radius:50%;background:#10B981;animation:pulse 1s infinite; }
.lc-body { display:flex;align-items:center;gap:14px;flex-wrap:wrap; }
.lc-info { flex:1;min-width:0; }
.lc-title { font-family:'Sora',sans-serif;font-size:15px;font-weight:700;margin:0 0 2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:#111827;letter-spacing:-.2px; }
.lc-subj  { font-size:11px;color:#6B7280; }
.lc-timer { text-align:center; }
.lc-tl { font-size:9px;color:#9CA3AF;font-weight:700;letter-spacing:.14em;text-transform:uppercase; }
.lc-time { font-family:'Sora',sans-serif;font-size:28px;font-weight:800;letter-spacing:-.5px;line-height:1;color:var(--primary, #4F46E5); }
.lc-btn { background:var(--primary, #4F46E5);color:#fff;padding:9px 18px;border-radius:10px;font-size:12px;font-weight:700;text-decoration:none;box-shadow:0 4px 12px var(--primary-glow, rgba(79,70,229,.25));transition:all .15s;white-space:nowrap; }
.lc-btn:hover { background:var(--primary-deep, #4338CA);transform:translateY(-1px); }

.empty-state { background:var(--card);border:1.5px dashed var(--border);border-radius:16px;padding:24px;text-align:center;margin-bottom:18px; }
.es-icon { font-size:36px;margin-bottom:8px; }
.es-title { font-size:14px;font-weight:800;color:var(--text);margin-bottom:5px; }
.es-desc { font-size:12px;color:var(--muted);line-height:1.5;max-width:260px;margin:0 auto 12px; }

.exam-list { display:flex;flex-direction:column;gap:10px;margin-bottom:22px; }
.exam-card { background:#fff;border:1px solid #E7EAF3;border-radius:14px;overflow:hidden;box-shadow:0 1px 2px rgba(16,24,40,.03);transition:border-color .15s,box-shadow .15s; }
.exam-card:hover { border-color:var(--primary-soft2, #C7D2FE);box-shadow:0 6px 18px rgba(79,70,229,.08); }
.exam-bar { height:3px; }
.exam-bar.blue   { background:linear-gradient(90deg,var(--primary-mid, #6366F1),var(--primary-bright, #818CF8)); }
.exam-bar.green  { background:linear-gradient(90deg,#059669,#34D399); }
.exam-bar.orange { background:linear-gradient(90deg,#D97706,#F59E0B); }
.exam-bar.red    { background:linear-gradient(90deg,#DC2626,#F87171); }
.exam-body { padding:14px 16px; }
.exam-top { display:flex;align-items:center;justify-content:space-between;margin-bottom:7px; }
.exam-tag { font-size:10px;font-weight:800;background:var(--primary-soft, #EEF2FF);color:var(--primary-deep, #4338CA);padding:2px 8px;border-radius:7px;text-transform:uppercase;letter-spacing:.3px; }
.exam-dur { font-size:10px;color:#9CA3AF;font-weight:600; }
html[data-theme="dark"] .exam-tag { background:rgba(99,102,241,.18);color:var(--primary-mid, #A5B4FC); }
.exam-name { font-family:'Sora',sans-serif;font-size:13.5px;font-weight:700;color:#111827;margin-bottom:7px;line-height:1.4;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;letter-spacing:-.1px; }
.exam-row { display:flex;align-items:center;gap:4px;font-size:11px;color:#6B7280;margin-bottom:2px; }
.exam-actions { display:flex;flex-direction:column;gap:6px;margin-top:10px; }
.chip { display:inline-flex;align-items:center;gap:3px;padding:2px 8px;border-radius:999px;font-size:10px;font-weight:700; }
.chip.available  { background:var(--primary-soft, #EEF2FF);color:var(--primary-deep, #4338CA); }
.chip.in-prog    { background:#FFF7ED;color:#C2410C; }
.chip.done       { background:#ECFDF5;color:#047857; }
.chip.blocked    { background:#FEF2F2;color:#B91C1C; }
html[data-theme="dark"] .chip.available  { background:rgba(99,102,241,.18);color:var(--primary-mid, #A5B4FC); }
html[data-theme="dark"] .chip.in-prog    { background:rgba(194,65,12,.16);color:#FDBA74; }
html[data-theme="dark"] .chip.done       { background:rgba(4,120,87,.16);color:#6EE7B7; }
html[data-theme="dark"] .chip.blocked    { background:rgba(185,28,28,.16);color:#FCA5A5; }
.btn { display:block;width:100%;padding:9px;border-radius:10px;font-size:12px;font-weight:700;text-align:center;text-decoration:none;border:none;cursor:pointer;transition:all .15s; }
.btn.pri  { background:var(--primary, #4F46E5);color:#fff;box-shadow:0 4px 12px rgba(79,70,229,.2); }
.btn.pri:hover { background:var(--primary-deep, #4338CA); }
.btn.warn { background:#D97706;color:#fff; }
.btn.ok   { background:#059669;color:#fff; }
.btn.outl { background:#fff;border:1px solid #E7EAF3;color:#374151; }
.btn.outl:hover { border-color:var(--primary-soft2, #C7D2FE);color:var(--primary, #4F46E5); }

.score-box { background:#F8FAFC;border:1px solid #E7EAF3;border-radius:10px;padding:9px;text-align:center;margin-bottom:5px; }
.score-lbl { font-size:9.5px;font-weight:800;color:#9CA3AF;text-transform:uppercase;letter-spacing:.5px; }
.score-val { font-family:'Sora',sans-serif;font-size:22px;font-weight:800;color:var(--primary, #4F46E5);letter-spacing:-.5px; }
.blocked-box { background:#FEF2F2;border:1px solid #FECACA;border-radius:10px;padding:9px;text-align:center;margin-bottom:5px; }
.bb-title { font-size:11px;font-weight:800;color:#B91C1C;margin-bottom:2px; }
.bb-msg   { font-size:11px;color:#DC2626; }

.up-list { display:flex;flex-direction:column;gap:8px;margin-bottom:22px; }
.up-item { background:#fff;border:1px solid #E7EAF3;border-radius:12px;padding:11px 13px;display:flex;align-items:center;gap:11px;box-shadow:0 1px 2px rgba(16,24,40,.03);transition:border-color .15s; }
.up-item:hover { border-color:var(--primary-soft2, #C7D2FE); }
.up-date { background:var(--primary-soft, #EEF2FF);border:1px solid var(--primary-soft2, #C7D2FE);border-radius:9px;padding:5px 7px;text-align:center;min-width:42px;flex-shrink:0; }
.up-day  { font-family:'Sora',sans-serif;font-size:14px;font-weight:800;color:var(--primary-deep, #4338CA);line-height:1; }
.up-month { font-size:8px;font-weight:700;color:var(--primary-mid, #6366F1);opacity:.75;text-transform:uppercase;letter-spacing:.4px; }
.up-info { flex:1;min-width:0; }
.up-title { font-size:12px;font-weight:700;color:#111827;white-space:nowrap;overflow:hidden;text-overflow:ellipsis; }
.up-sub { font-size:10px;color:#9CA3AF;margin-top:2px; }

.modal-bg { display:none;position:fixed;inset:0;background:rgba(15,23,42,.65);backdrop-filter:blur(4px);z-index:9999;align-items:center;justify-content:center;padding:20px; }
.modal-bg.show { display:flex; }
.modal-box { background:#fff;border-radius:18px;width:100%;max-width:380px;padding:22px;box-shadow:0 20px 50px rgba(0,0,0,.25);animation:popIn .25s cubic-bezier(.34,1.56,.64,1); }
@keyframes popIn { from{transform:scale(.92);opacity:0}to{transform:scale(1);opacity:1} }
.modal-close { border:none;background:none;font-size:20px;color:#94a3b8;cursor:pointer;float:right; }
.modal-label { font-size:11px;font-weight:700;color:var(--text);text-transform:uppercase;letter-spacing:.5px; }
.modal-input { width:100%;padding:12px;border:2px solid var(--border);border-radius:9px;font-size:17px;font-weight:800;text-align:center;letter-spacing:3px;outline:none;margin:7px 0 10px;background:var(--bg);transition:border-color .15s; }
.modal-input:focus { border-color:var(--primary-mid, #0284C7); }
.modal-hint { font-size:11px;text-align:center;margin-bottom:12px;font-weight:600; }
.modal-footer { display:flex;gap:7px; }
.modal-footer .btn { flex:1; }

@media(max-width:640px){
    .dash-stats { grid-template-columns:repeat(2,1fr);gap:7px; }
    .ds-card { padding:10px 7px; }
    .ds-val { font-size:19px; }
    .dash-hero { margin:0 0 14px;padding:18px;border-radius:14px; }
    .dh-name { font-size:18px; }
    .live-card { margin:0 0 14px; }
    .exam-list { margin:0 0 14px; }
    .up-list  { margin:0 0 14px; }
}

/* ── GAMIFICATION (satu aksen hangat, tanpa glow berlebihan) ───────────── */
.gamify-streak-bar {
    background: #FFF7ED; border: 1px solid #FDE8C8;
    border-radius: 14px; padding: 14px 18px; margin-bottom: 18px;
    display: flex; align-items: center; gap: 14px;
    color: #9A3412; position: relative; overflow: hidden;
}
.gamify-streak-bar::before {
    content: ''; position: absolute; inset: 0;
    background: radial-gradient(circle at 85% 50%, rgba(249,115,22,.12), transparent 60%);
}
.streak-flame { font-size: 32px; animation: flame 0.6s ease-in-out infinite alternate; flex-shrink: 0; }
@keyframes flame { from{transform:scale(1) rotate(-3deg)}to{transform:scale(1.08) rotate(3deg)} }
.streak-info { flex: 1; }
.streak-label { font-size: 10px; font-weight: 800; color: #B45309; text-transform: uppercase; letter-spacing: .6px; }
.streak-count { font-family:'Sora',sans-serif;font-size: 22px; font-weight: 800; line-height: 1.1; color: #7C2D12; letter-spacing:-.3px; }
.streak-sub { font-size: 11px; color: #B45309; margin-top: 2px; opacity: .8; }

.gamify-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 18px; }
.gamify-goal-card {
    background: #fff; border: 1px solid #E7EAF3; border-radius: 14px;
    padding: 14px; box-shadow: 0 1px 2px rgba(16,24,40,.03);
}
.gamify-goal-title { font-size: 10px; font-weight: 800; color: #9CA3AF; text-transform: uppercase; letter-spacing: .5px; margin-bottom: 8px; display: flex; align-items: center; gap: 5px; }
.gamify-progress-track { height: 8px; background: #EEF1F6; border-radius: 999px; overflow: hidden; margin-bottom: 6px; }
.gamify-progress-fill { height: 100%; border-radius: 999px; transition: width .5s ease; background: linear-gradient(90deg, var(--primary, #4F46E5), #22D3EE); }
.gamify-progress-fill.done { background: linear-gradient(90deg, #D97706, #F59E0B); }
.gamify-goal-text { font-size: 12px; color: #6B7280; font-weight: 500; }

.gamify-badges-row { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 18px; }
.gamify-badge {
    background: #fff; border: 1px solid #E7EAF3; border-radius: 12px;
    padding: 10px 12px; display: flex; align-items: center; gap: 7px;
    font-size: 12px; font-weight: 700; color: #111827; cursor: default;
    transition: transform .15s, box-shadow .15s, border-color .15s;
    box-shadow: 0 1px 2px rgba(16,24,40,.03);
}
.gamify-badge:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(16,24,40,.08); border-color:var(--primary-soft2, #C7D2FE); }
.gamify-badge.locked { opacity: .4; filter: grayscale(1); }
.gamify-badge-icon { font-size: 18px; }
.gamify-badge.cls-first   { border-color: var(--primary-soft2, #C7D2FE); background: var(--primary-soft, #EEF2FF); color:#3730A3; }
.gamify-badge.cls-perfect { border-color: #A7F3D0; background: #ECFDF5; color:#065F46; }
.gamify-badge.cls-practice{ border-color: #FDE68A; background: #FFFBEB; color:#92400E; }
.gamify-badge.cls-streak  { border-color: #FECACA; background: #FEF2F2; color:#B91C1C; }

html[data-theme="dark"] .gamify-streak-bar { background:#2A1D10;border:1px solid #4B2E15;color:#FDBA74; }
html[data-theme="dark"] .gamify-streak-bar .streak-count { color:#FFF7ED; }
html[data-theme="dark"] .gamify-goal-card { background: #141A2B; border-color: #263050; box-shadow:none; }
html[data-theme="dark"] .gamify-badge { background: #141A2B; border-color: #263050; color: #F3F5FB; box-shadow:none; }
html[data-theme="dark"] .gamify-badge.cls-first   { background: rgba(2,132,199,.12); border-color: rgba(2,132,199,.3); }
html[data-theme="dark"] .gamify-badge.cls-perfect { background: rgba(5,150,105,.12); border-color: rgba(5,150,105,.3); }
html[data-theme="dark"] .gamify-badge.cls-practice{ background: rgba(245,158,11,.12); border-color: rgba(245,158,11,.3); }
html[data-theme="dark"] .gamify-badge.cls-streak  { background: rgba(239,68,68,.12);  border-color: rgba(239,68,68,.3); }

html[data-theme="dark"] .dash-hero { background:#141A2B;border-color:#263050; }
html[data-theme="dark"] .dh-name { color:#F3F5FB; }
html[data-theme="dark"] .dh-pill { background:#1B2338;border-color:#2A3554;color:#A7B0C6; }
html[data-theme="dark"] .hk-card { background:#10162A;border-color:#263050; }
html[data-theme="dark"] .hk-card:hover { border-color:#3A4880; }
html[data-theme="dark"] .hk-val { color:#F3F5FB; }
html[data-theme="dark"] .hk-lbl, html[data-theme="dark"] .hk-sub { color:#8A93A8; }
html[data-theme="dark"] .hk-card.accent { background:#171E33;border-color:#3A4880; }
html[data-theme="dark"] .ring-bg { stroke:#2A3554; }
html[data-theme="dark"] .ring-num { fill:#F3F5FB; }
html[data-theme="dark"] .live-card { background:#141A2B;border-color:#263050;box-shadow:none; }
html[data-theme="dark"] .lc-title { color:#F3F5FB; }
html[data-theme="dark"] .lc-subj, html[data-theme="dark"] .lc-tl { color:#8A93A8; }
html[data-theme="dark"] .ds-card, html[data-theme="dark"] .exam-card, html[data-theme="dark"] .up-item,
html[data-theme="dark"] .empty-state, html[data-theme="dark"] .perf-card, html[data-theme="dark"] .subj-item,
html[data-theme="dark"] .score-box, html[data-theme="dark"] .btn.outl { background:#141A2B;border-color:#263050;box-shadow:none; }
html[data-theme="dark"] .exam-name, html[data-theme="dark"] .up-title, html[data-theme="dark"] .ds-val { color:#F3F5FB; }
html[data-theme="dark"] .modal-box { background:#141A2B; }

/* ── DARK MODE SYNC (Refined Light) ─────────────────────────────
   Satu palet gelap konsisten: surface #141A2B / #10162A, border #263050,
   teks #F3F5FB, muted #97A0B8, aksen indigo terang var(--primary-bright, #818CF8)/var(--primary-mid, #A5B4FC). */
html[data-theme="dark"] .dh-greeting { color:var(--primary-mid, #A5B4FC); }
html[data-theme="dark"] .lc-time { color:var(--primary-bright, #818CF8); }
html[data-theme="dark"] .lc-badge { background:rgba(99,102,241,.16);border-color:rgba(129,140,248,.35);color:var(--primary-mid, #A5B4FC); }
html[data-theme="dark"] .lc-btn { background:var(--primary-mid, #6366F1); }
html[data-theme="dark"] .lc-btn:hover { background:var(--primary, #4F46E5); }
html[data-theme="dark"] .exam-row, html[data-theme="dark"] .exam-dur, html[data-theme="dark"] .up-sub,
html[data-theme="dark"] .pc-note, html[data-theme="dark"] .subj-cnt, html[data-theme="dark"] .gamify-goal-text,
html[data-theme="dark"] .ds-lbl, html[data-theme="dark"] .modal-hint { color:#97A0B8; }
html[data-theme="dark"] .pc-title, html[data-theme="dark"] .subj-name { color:#F3F5FB; }
html[data-theme="dark"] .gamify-goal-title { color:#97A0B8; }
html[data-theme="dark"] .up-date { background:rgba(99,102,241,.14);border-color:rgba(129,140,248,.30); }
html[data-theme="dark"] .up-day { color:var(--primary-mid, #A5B4FC); }
html[data-theme="dark"] .up-month { color:var(--primary-bright, #818CF8);opacity:1; }
html[data-theme="dark"] .score-box { background:#10162A;border-color:#263050; }
html[data-theme="dark"] .score-val { color:var(--primary-bright, #818CF8); }
html[data-theme="dark"] .subj-bar { background:#263050; }
html[data-theme="dark"] .subj-item { background:#10162A; }
html[data-theme="dark"] .gamify-progress-track { background:#263050; }
html[data-theme="dark"] .btn.outl { background:#141A2B;color:#E5E9F5; }
html[data-theme="dark"] .btn.outl:hover { border-color:var(--primary-bright, #818CF8);color:var(--primary-mid, #A5B4FC); }
html[data-theme="dark"] .modal-input { background:#10162A; }
html[data-theme="dark"] .modal-label { color:#F3F5FB; }
html[data-theme="dark"] .empty-state { background:transparent;border-color:#263050; }
html[data-theme="dark"] .es-title { color:#F3F5FB; }
html[data-theme="dark"] .es-desc { color:#97A0B8; }
html[data-theme="dark"] .exam-bar { opacity:.85; }
html[data-theme="dark"] .gamify-badge.cls-first   { background:rgba(99,102,241,.16);border-color:rgba(129,140,248,.40);color:var(--primary-soft2, #C7D2FE); }
html[data-theme="dark"] .gamify-badge.cls-perfect { background:rgba(16,185,129,.14);border-color:rgba(52,211,153,.40);color:#6EE7B7; }
html[data-theme="dark"] .gamify-badge.cls-practice{ background:rgba(245,158,11,.14);border-color:rgba(251,191,36,.40);color:#FDE68A; }
html[data-theme="dark"] .gamify-badge.cls-streak  { background:rgba(239,68,68,.14);border-color:rgba(248,113,113,.40);color:#FCA5A5; }
html[data-theme="dark"] .gamify-streak-bar .streak-count { color:#FFF7ED; }
html[data-theme="dark"] .hk-card .hk-val { color:#F3F5FB; }
html[data-theme="dark"] .hk-card.accent .hk-val { color:var(--primary-mid, #A5B4FC); }
html[data-theme="dark"] .ring-num { fill:#F3F5FB; }
/* grid jadwal + ringkasan mapel (dark) */
html[data-theme="dark"] .jadwal-card { background:#141A2B;border-color:#263050;box-shadow:none; }
html[data-theme="dark"] .jadwal-card:hover { border-color:#3A4880; }
html[data-theme="dark"] .jc-title { color:#F3F5FB; }
html[data-theme="dark"] .jc-sub, html[data-theme="dark"] .jc-time { color:#97A0B8; }
html[data-theme="dark"] .jc-chip.wait { background:rgba(99,102,241,.20);color:var(--primary-mid, #A5B4FC); }
html[data-theme="dark"] .jc-chip.go { background:rgba(249,115,22,.18);color:#FDBA74; }
html[data-theme="dark"] .jc-cta { background:rgba(99,102,241,.14);color:var(--primary-mid, #A5B4FC); }
html[data-theme="dark"] .jc-cta.locked { background:#10162A;color:#8A93A8; }
html[data-theme="dark"] .subj-item { background:#10162A; }

@media(max-width:640px){ .gamify-row { grid-template-columns: 1fr; } }
</style>

<?php $lastScoreRow = $scoreHistory ? $scoreHistory[count($scoreHistory) - 1] : null; ?>

<!-- CONTROL DECK -->
<div class="dash-hero" data-rise style="--d:0s">
    <div class="hero-l">
        <div class="dh-greeting"><span class="dh-dot"></span><?= $greeting ?> &middot; <?= date('d F Y') ?></div>
        <div class="dh-name"><?= htmlspecialchars($student['name'] ?? '-') ?></div>
        <div class="dh-meta">
            <span class="dh-pill"><span class="dh-dot"></span>Online</span>
            <span class="dh-pill"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-1px;margin-right:3px;"><path d="M3 21h18M3 7V4a1 1 0 0 1 1-1h16a1 1 0 0 1 1 1v3M5 7v14m14-14v14"/><path d="M9 21V11h6v10"/></svg><?= htmlspecialchars($tenantName) ?></span>
            <span class="dh-pill"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-1px;margin-right:3px;"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>Kelas <?= htmlspecialchars($classInfo) ?></span>
        </div>
    </div>
    <div class="hero-r">
        <!-- Goal harian (ring) -->
        <div class="hk-card">
            <div class="hk-lbl">Goal Harian &middot; <?= $practiceToday ?>/<?= $dailyGoal ?> soal</div>
            <div class="ring-wrap">
                <svg class="ring" width="58" height="58" viewBox="0 0 58 58" aria-hidden="true">
                    <defs>
                        <linearGradient id="ringGrad" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="var(--primary, #4F46E5)"/>
                            <stop offset="100%" stop-color="#22D3EE"/>
                        </linearGradient>
                    </defs>
                    <circle class="ring-bg" cx="29" cy="29" r="24" fill="none" stroke-width="6"></circle>
                    <circle id="goalRingFg" class="ring-fg" cx="29" cy="29" r="24" fill="none" stroke-width="6" stroke-linecap="round"
                        stroke-dasharray="150.8" stroke-dashoffset="150.8" transform="rotate(-90 29 29)"
                        data-target="<?= round(150.8 * (1 - $goalPct / 100), 1) ?>"></circle>
                    <text class="ring-num" x="29" y="33"><?= $goalPct ?>%</text>
                </svg>
                <div class="hk-sub"><?= $goalPct >= 100 ? 'Tercapai — mantap!' : 'Lanjutkan! ' . ($dailyGoal - $practiceToday) . ' soal lagi' ?></div>
            </div>
        </div>
        <!-- Ujian berikutnya / belum ada jadwal -->
        <?php if (!empty($upcomingExams)): $nextEx = $upcomingExams[0]; $nextTs = strtotime($nextEx['start_time']); ?>
            <div class="hk-card accent">
                <div class="hk-lbl"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="#22D3EE" stroke-width="2.5" style="vertical-align:-1px;"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>Ujian Berikutnya</div>
                <div class="hk-val" id="nextExamCount" data-target="<?= $nextTs ?>">--:--:--</div>
                <div class="hk-sub"><?= htmlspecialchars(mb_strimwidth($nextEx['title'], 0, 28, '…')) ?><br><?= date('d M H:i', $nextTs) ?> &middot; <?= (int)$nextEx['duration_minutes'] ?> menit</div>
            </div>
        <?php else: ?>
            <div class="hk-card">
                <div class="hk-lbl">Jadwal</div>
                <div class="hk-val" style="font-size:13px;color:#94A3B8;">Belum ada jadwal</div>
                <a href="practice.php?cbt_n=<?= time() ?>" style="font-size:11px;color:#22D3EE;font-weight:700;text-decoration:none;display:inline-block;margin-top:4px;">Pemanasan latihan &rarr;</a>
            </div>
        <?php endif; ?>
        <!-- Nilai terbaru -->
        <div class="hk-card">
            <div class="hk-lbl">Nilai Terbaru</div>
            <div class="hk-val" style="color:<?= $lastScoreRow ? ((float)$lastScoreRow['score'] >= 75 ? '#34D399' : ((float)$lastScoreRow['score'] >= 60 ? '#FBBF24' : '#F87171')) : '#94A3B8'; ?>">
                <?= $lastScoreRow ? number_format((float)$lastScoreRow['score'], 1) : '—' ?>
            </div>
            <div class="hk-sub"><?= $lastScoreRow ? htmlspecialchars(mb_strimwidth($lastScoreRow['title'], 0, 26, '…')) : 'Belum ada nilai' ?></div>
        </div>
    </div>
</div>

<!-- LIVE COUNTDOWN -->
<?php if ($inProgress > 0): ?>
<div class="live-card" id="liveCard" data-rise style="--d:.05s">
    <div class="lc-header">
        <span class="lc-badge"><span class="lc-dot"></span>SEDANG BERLANGSUNG</span>
    </div>
    <div class="lc-body">
        <div class="lc-info">
            <div class="lc-title" id="lcTitle">—</div>
            <div class="lc-subj" id="lcSubject"></div>
        </div>
        <div class="lc-timer">
            <div class="lc-tl">Sisa Waktu</div>
            <div class="lc-time" id="lcTime">00:00:00</div>
        </div>
        <a href="#" class="lc-btn" id="lcStartBtn"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-2px;margin-right:4px;"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>Kerjakan</a>
    </div>
</div>
<?php else:
    $nextUp = !empty($upcomingExams) ? $upcomingExams[0] : null;
?>
<?php if ($nextUp): $nSts = strtotime($nextUp['start_time']);
    // Pembukaan bertahap (stagger): hitung giliran mulai per siswa —
    // harus SAMA PERSIS dengan gate di start.php (hash yang sama).
    $staggerMin  = (int)($nextUp['stagger_minutes'] ?? 0);
    $nPersonalTs = $nSts;
    $staggerOn   = false;
    if ($staggerMin > 0 && $nSts > 0) {
        $staggerOn = true;
        $nisKey   = (string)($student['nis'] ?: 'sid' . (int)$student['id']);
        $delaySec = crc32('cbt-stagger-' . $nextUp['id'] . '-' . $nisKey) % ($staggerMin * 60);
        $nPersonalTs = $nSts + $delaySec;
    }
?>
<div class="live-card" data-rise style="--d:.05s">
    <div class="lc-header">
        <span class="lc-badge"><span class="lc-dot"></span>MENUNGGU UJIAN</span>
    </div>
    <div class="lc-body">
        <div class="lc-info">
            <div class="lc-title"><?= htmlspecialchars($nextUp['title']) ?></div>
            <div class="lc-subj"><?= htmlspecialchars($nextUp['subject_name']) ?> · <?= (int)$nextUp['duration_minutes'] ?> menit</div>
            <div style="font-size:10.5px;color:#9CA3AF;margin-top:5px;">
                <?php if ($staggerOn): ?>
                    Pembukaan bertahap — giliran Anda pukul <b style="color:var(--primary, #4F46E5);"><?= date('H:i', $nPersonalTs) ?></b>. Token ujian akan dibagikan pengawas saat sesi dimulai.
                <?php else: ?>
                    Token ujian akan dibagikan pengawas saat sesi dimulai.
                <?php endif; ?>
            </div>
        </div>
        <div class="lc-timer">
            <div class="lc-tl"><?= $staggerOn ? 'Giliran Anda Dalam' : 'Memulai Dalam' ?></div>
            <div class="lc-time" data-cd="<?= $nPersonalTs ?>">--:--:--</div>
        </div>
        <a href="#jadwalMendatang" class="lc-btn">Lihat Jadwal</a>
    </div>
</div>
<?php else: ?>
<div class="empty-state">
    <div class="es-icon">
        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="var(--muted)" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
    </div>
    <div class="es-title">Tidak Ada Ujian Berlangsung</div>
    <div class="es-desc">Saat ini tidak ada ujian yang sedang dikerjakan,<br>dan belum ada jadwal mendatang untuk kelas kamu.<br>Tunggu pengumuman dari guru.</div>
</div>
<?php endif; ?>
<?php endif; ?>

<!-- STATS -->
<div class="sec-head" data-rise style="--d:.1s"><div class="sec-title">
    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-2px;"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
    Statistik Nilai</div></div>
<div class="dash-stats" data-rise style="--d:.15s">
    <div class="ds-card"><div class="ds-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="var(--primary-mid, #0284C7)" stroke-width="2" style="vertical-align:-3px;"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg></div><div class="ds-val" data-count="<?= count($exams) ?>">0</div><div class="ds-lbl">Ujian Aktif</div></div>
    <div class="ds-card"><div class="ds-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="2" style="vertical-align:-3px;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></div><div class="ds-val" data-count="<?= $completedCount ?>">0</div><div class="ds-lbl">Selesai</div></div>
    <div class="ds-card"><div class="ds-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#d97706" stroke-width="2" style="vertical-align:-3px;"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></div><div class="ds-val" data-count="<?= count($upcomingExams) ?>">0</div><div class="ds-lbl">Akan Datang</div></div>
    <div class="ds-card"><div class="ds-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="2" style="vertical-align:-3px;"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5C7 4 9 7 12 7s5-3 7.5-3a2.5 2.5 0 0 1 0 5H18"/><path d="M6 9v11a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V9"/><polyline points="9 12 12 15 16 10"/></svg></div><div class="ds-val" data-count="<?= $bestAvg > 0 ? $bestAvg : 0 ?>" data-decimals="1" style="color:#059669;"><?= $bestAvg > 0 ? '0.0' : '—' ?></div><div class="ds-lbl">Rata-rata</div></div>
</div>

<?php $hasSideContent = $streakCount > 0 || $practiceToday > 0 || !empty($badges); ?>
<div class="dash-grid<?= $hasSideContent ? '' : ' single' ?>">
<div class="dg-col-main">
<!-- UJIAN HARI INI -->
<div class="sec-head" data-rise style="--d:.2s"><div class="sec-title">
    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-2px;"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
    Ujian Hari Ini</div><span class="sec-badge"><?= count($exams) ?> Tersedia</span></div>
<div class="exam-list" id="ujianHariIni" data-rise style="--d:.25s">
    <?php if (empty($exams)): ?>
        <div class="empty-state">
            <div class="es-icon">
                <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="var(--muted)" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
            </div>
            <div class="es-title">Belum Ada Ujian Aktif</div>
            <div class="es-desc">Saat ini tidak ada jadwal ujian untuk kelas kamu.<br>Tunggu pengumuman dari guru.</div>
            <a href="history.php?tab=ujian" class="btn outl" style="display:inline-block;width:auto;padding:9px 18px;margin-top:8px;"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-2px;margin-right:4px;"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>Lihat Riwayat</a>
        </div>
    <?php else: foreach ($exams as $ex):
        $bar = match($ex['session_status']) { 'completed'=>'green','in_progress'=>'orange','blocked'=>'red',default=>'blue' };
        $chip = match($ex['session_status']) {
            'completed'=>['label'=>'<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg> Selesai','cls'=>'done'],
            'in_progress'=>['label'=>'<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg> Sedang Berjalan','cls'=>'in-prog'],
            'blocked'=>['label'=>'<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg> Terblokir','cls'=>'blocked'],
            default=>['label'=>"<svg width='10' height='10' viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='3'><polygon points='5 3 19 12 5 21 5 3'/></svg> Siap Diikuti",'cls'=>'available']
        };
    ?>
        <article class="exam-card">
            <div class="exam-bar <?= $bar ?>"></div>
            <div class="exam-body">
                <div class="exam-top">
                    <span class="exam-tag"><?= htmlspecialchars($ex['subject_name']) ?></span>
                    <span class="exam-dur"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-1px;margin-right:3px;"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg><?= $ex['duration_minutes'] ?> menit</span>
                </div>
                <div class="exam-name" title="<?= htmlspecialchars($ex['title']) ?>"><?= htmlspecialchars($ex['title']) ?></div>
                <div class="exam-row"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-1px;margin-right:3px;"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg><span><?= htmlspecialchars($ex['bank_title']) ?></span></div>
                <div class="exam-row"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-1px;margin-right:3px;"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg><span>Maks <?= $ex['max_violations'] ?>× pelanggaran</span></div>
                <div class="exam-row"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-1px;margin-right:3px;"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg><span>Batas akhir: <b><?= date('d M Y, H:i', strtotime($ex['end_time'])) ?></b></span></div>
                <div class="exam-actions">
                    <span class="chip <?= $chip['cls'] ?>"><?= $chip['label'] ?></span>
                    <?php if ($ex['session_status'] === 'completed'): ?>
                        <div class="score-box">
                            <div class="score-lbl">Nilai Kamu</div>
                            <div class="score-val"><?= $ex['show_score_immediately'] ? number_format($ex['score'],1) : 'Terkirim' ?></div>
                        </div>
                        <a href="result.php?session_id=<?= (int)$ex['session_id'] ?>" class="btn ok"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-2px;margin-right:4px;"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>Lihat Hasil</a>
                    <?php elseif ($ex['session_status'] === 'blocked'): ?>
                        <div class="blocked-box">
                            <div class="bb-title"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-2px;margin-right:4px;"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg> Sesi Terblokir</div>
                            <div class="bb-msg">Batas pelanggaran terlampaui. Hubungi Pengawas.</div>
                        </div>
                    <?php elseif ($ex['session_status'] === 'in_progress'): ?>
                        <a href="exam.php?session_id=<?= (int)$ex['session_id'] ?>" class="btn warn"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-2px;margin-right:4px;"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>Lanjutkan Ujian</a>
                    <?php else: ?>
                        <button type="button" class="btn pri" data-modal-open data-exam-id="<?= (int)$ex['id'] ?>" data-exam-title="<?= htmlspecialchars(addslashes($ex['title'])) ?>" data-exam-token="<?= $isAdminPreview ? htmlspecialchars(addslashes($ex['token'])) : '' ?>">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-2px;margin-right:4px;"><polygon points="5 3 19 12 5 21 5 3"/></svg>Mulai Kerjakan</button>
                    <?php endif; ?>
                </div>
            </div>
        </article>
    <?php endforeach; endif; ?>
</div>
</div><!-- /dg-col-main -->
<div class="dg-col-side">

<!-- GAMIFICATION: Streak + Goal + Badge (kolom samping) -->
<?php if ($streakCount > 0 || $practiceToday > 0): ?>
<div class="gamify-streak-bar" data-rise style="--d:.4s">
    <div class="streak-flame">
        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#f97316" stroke-width="2" style="vertical-align:-4px;"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.15.5-2.5 1-3.5.5.5 1 1.5 1.5 2.5z"/></svg>
    </div>
    <div class="streak-info">
        <div class="streak-label">Learning Streak</div>
        <div class="streak-count"><?= $streakCount ?> Hari Berturut-turut</div>
        <div class="streak-sub">Terus latihan untuk menjaga api semangatmu!</div>
    </div>
</div>
<?php endif; ?>

<div class="gamify-row" data-rise style="--d:.45s">
    <div class="gamify-goal-card">
        <div class="gamify-goal-title"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" style="vertical-align:-1px;margin-right:2px;"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/></svg> Target Harian</div>
        <div class="gamify-progress-track">
            <div class="gamify-progress-fill<?= $goalPct >= 100 ? ' done' : '' ?>" style="width:<?= $goalPct ?>%"></div>
        </div>
        <div class="gamify-goal-text"><?= $practiceToday ?> / <?= $dailyGoal ?> soal hari ini<?= $goalPct >= 100 ? ' — Tercapai!' : '' ?></div>
    </div>
    <div class="gamify-goal-card">
        <div class="gamify-goal-title"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" style="vertical-align:-1px;margin-right:2px;"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg> Rekor Pribadi</div>
        <div style="display:flex;gap:12px;margin-top:4px;">
            <div style="flex:1;text-align:center;">
                <div style="font-size:22px;font-weight:900;color:#059669;line-height:1;"><?= $completedCount ?></div>
                <div style="font-size:10px;color:var(--muted);font-weight:700;margin-top:2px;">UJIAN</div>
            </div>
            <div style="flex:1;text-align:center;">
                <div style="font-size:22px;font-weight:900;color:var(--primary-mid, #0284C7);line-height:1;"><?= $bestAvg > 0 ? number_format($bestAvg,0) : '—' ?></div>
                <div style="font-size:10px;color:var(--muted);font-weight:700;margin-top:2px;">NILAI TERBAIK</div>
            </div>
            <div style="flex:1;text-align:center;">
                <div style="font-size:22px;font-weight:900;color:#d97706;line-height:1;"><?= $practiceCompleted ?></div>
                <div style="font-size:10px;color:var(--muted);font-weight:700;margin-top:2px;">LATIHAN</div>
            </div>
        </div>
    </div>
</div>

<!-- BADGES -->
<?php if (!empty($badges)): ?>
<div class="sec-head"><div class="sec-title">
    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-2px;"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
    Pencapaian</div><span class="sec-badge"><?= count($badges) ?> Terbuka</span></div>
<div class="gamify-badges-row" data-rise style="--d:.5s">
    <?php foreach ($badges as $b): ?>
        <div class="gamify-badge cls-<?= $b['cls'] ?>">
            <span class="gamify-badge-icon"><?= $b['icon'] ?></span>
            <span><?= htmlspecialchars($b['label']) ?></span>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

</div><!-- /dg-col-side -->
</div><!-- /dash-grid -->

<?php if (!empty($upcomingExams)): ?>
<!-- JADWAL MENDATANG: grid 4 kartu (pola sama dengan menu Riwayat) -->
<div class="sec-head" id="jadwalMendatang" data-rise style="--d:.4s"><div class="sec-title">
    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-2px;"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
    Jadwal Mendatang</div><span class="sec-badge"><?= count($upcomingExams) ?></span></div>
<div class="jadwal-grid" data-rise style="--d:.45s">
    <?php foreach ($upcomingExams as $av): $aSts = strtotime($av['start_time']); $inWin = $aSts <= time(); ?>
        <div class="jadwal-card<?= $inWin ? ' open' : '' ?>">
            <div class="jc-top">
                <span class="jc-sub"><?= htmlspecialchars($av['subject_name']) ?></span>
                <span class="jc-chip <?= $inWin ? 'go' : 'wait' ?>"><?= $inWin ? 'Bisa Kerjakan' : 'Belum Mulai' ?></span>
            </div>
            <div class="jc-title" title="<?= htmlspecialchars($av['title']) ?>"><?= htmlspecialchars($av['title']) ?></div>
            <div class="jc-time">Mulai <?= date('d M H:i', $aSts) ?><br>Selesai <?= date('d M H:i', strtotime($av['end_time'])) ?></div>
            <?php if ($inWin): ?>
                <a class="jc-cta" href="#ujianHariIni">Kerjakan &rarr;</a>
            <?php else: ?>
                <span class="jc-cta locked">Pukul <?= date('H:i', $aSts) ?></span>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($scoreHistory)): ?>
<!-- PERFORMANSI: grafik nilai + ringkasan per mata pelajaran -->
<div class="sec-head" data-rise style="--d:.35s"><div class="sec-title">
    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="vertical-align:-2px;"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
    Performansi Nilai</div><span class="sec-badge"><?= count($scoreHistory) ?> Ujian Terekam</span></div>
<div class="perf-grid">
    <div class="perf-card">
        <div class="pc-head">
            <span class="pc-title"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--primary-mid, #0284C7)" stroke-width="2.5" style="vertical-align:-2px;"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/></svg>Tren Nilai Ujian</span>
            <span class="pc-note">hijau &ge;75 &middot; kuning 60&ndash;74 &middot; merah &lt;60</span>
        </div>
        <div class="pc-canvas-wrap"><canvas id="scoreChart"></canvas></div>
        <div id="scoreChartFallback" style="display:none;" class="pc-fallback">
            <?php foreach (array_slice($scoreHistory, -5) as $fh): ?>
                <div class="fb-row"><span class="fb-title"><?= htmlspecialchars($fh['title']) ?></span><span><?= date('d M', strtotime($fh['ts'])) ?> &mdash; <b><?= number_format((float)$fh['score'], 1) ?></b></span></div>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="perf-card">
        <div class="pc-head"><span class="pc-title"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="2.5" style="vertical-align:-2px;"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>Ringkasan Per Mata Pelajaran</span></div>
        <div class="subj-list">
            <?php if (empty($subjectSummary)): ?>
                <div class="pc-note">Belum ada nilai per mapel.</div>
            <?php else: foreach ($subjectSummary as $ss):
                $pct = (int)min(100, (float)$ss['rata']);
                $barColor = $pct >= 75 ? '#059669' : ($pct >= 60 ? '#d97706' : '#dc2626');
            ?>
                <div class="subj-item">
                    <div class="subj-top">
                        <span class="subj-name"><?= htmlspecialchars($ss['subject_name']) ?></span>
                        <span class="subj-cnt"><?= (int)$ss['jml_ujian'] ?> ujian</span>
                    </div>
                    <div class="subj-bar"><div class="subj-bar-fill" style="width:<?= $pct ?>%;background:<?= $barColor ?>;"></div></div>
                    <div class="subj-nums">
                        <span>Rata-rata <b><?= number_format((float)$ss['rata'], 1) ?></b></span>
                        <span>Tinggi <b><?= number_format((float)$ss['tertinggi'], 1) ?></b></span>
                        <span>Rendah <b><?= number_format((float)$ss['terendah'], 1) ?></b></span>
                    </div>
                </div>
            <?php endforeach; endif; ?>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.js"></script>
<script>
(function () {
    'use strict';
    var D = <?= $chartJson ?>;
    var cv = document.getElementById('scoreChart');
    if (!cv || !D.labels || !D.labels.length) return;
    if (typeof Chart === 'undefined') {
        // CDN tidak muat (offline dsb) → fallback: tampilkan daftar nilai terakhir
        cv.parentElement.style.display = 'none';
        document.getElementById('scoreChartFallback').style.display = 'block';
        return;
    }
    var ctx = cv.getContext('2d');
    var grad = ctx.createLinearGradient(0, 0, 0, 220);
    grad.addColorStop(0, 'rgba(2,132,199,.25)');
    grad.addColorStop(1, 'rgba(2,132,199,0)');
    new Chart(ctx, {
        type: 'line',
        data: {
            labels: D.labels,
            datasets: [{
                label: 'Nilai',
                data: D.scores,
                borderColor: 'var(--primary-mid, #0284C7)',
                backgroundColor: grad,
                fill: true,
                tension: 0.35,
                pointRadius: 4,
                pointHoverRadius: 6,
                pointBorderColor: '#fff',
                pointBorderWidth: 2,
                pointBackgroundColor: D.scores.map(function (s) {
                    return s >= 75 ? '#059669' : (s >= 60 ? '#d97706' : '#dc2626');
                })
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        title: function (items) { return D.titles[items[0].dataIndex]; },
                        label: function (c) { return 'Nilai: ' + c.parsed.y; }
                    }
                }
            },
            scales: {
                y: { min: 0, max: 100, ticks: { stepSize: 25, font: { size: 10 } }, grid: { color: 'rgba(148,163,184,.15)' } },
                x: { ticks: { font: { size: 10 }, maxRotation: 0, autoSkip: true } }
            }
        }
    });
})();
</script>
<?php endif; ?>

<!-- MODAL TOKEN -->
<div class="modal-bg" id="modalStart">
    <div class="modal-box">
        <form method="POST" action="start.php">
            <?= Helper::csrfField() ?>
            <input type="hidden" name="exam_id" id="modalExamId">
            <button type="button" class="modal-close" data-modal-close>&times;</button>
            <div style="clear:both;"></div>
            <h3 id="modalExamTitle" style="font-size:15px;font-weight:800;color:var(--text);margin:7px 0 4px;">Konfirmasi Ujian</h3>
            <p style="font-size:12px;color:var(--muted);margin-bottom:14px;line-height:1.5;">Pastikan sudah siap di ruang ujian. Token hanya bisa dipakai satu kali!</p>
            <label class="modal-label">Token Ujian</label>
            <input type="text" name="token" id="modalTokenInput" class="modal-input" placeholder="MASUKKAN TOKEN" required autocomplete="off">
            <div id="tokenHint" class="modal-hint" style="color:var(--primary-mid, #0284C7);"></div>
            <div class="modal-footer">
                <button type="button" class="btn outl" data-modal-close>Batal</button>
                <button type="submit" class="btn pri">Verifikasi & Mulai</button>
            </div>
        </form>
    </div>
</div>

<!-- Countdown data — consumed by student-portal.js -->
<div id="cbtCountdownData" data-countdowns='<?= htmlspecialchars($jsCountdownsJson) ?>' style="display:none;"></div>

<!-- Deck interaksi: goal ring, countdown ujian berikutnya, count-up statistik -->
<script>
(function () {
    'use strict';
    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* ── Goal ring: gambar dari kosong ke persentase ── */
    var ring = document.getElementById('goalRingFg');
    if (ring) {
        var target = parseFloat(ring.getAttribute('data-target')) || 0;
        if (reduced) { ring.style.strokeDashoffset = target; }
        else { setTimeout(function () { ring.style.strokeDashoffset = target; }, 250); }
    }

    /* ── Countdown detik-ke-detik (hero "Ujian Berikutnya" + kartu "Menunggu Ujian") ── */
    var pad2 = function (n) { return String(n).length < 2 ? '0' + n : String(n); };
    function bindCd(el, endTs) {
        var tick = function () {
            var d = endTs - Math.floor(Date.now() / 1000);
            if (d <= 0) {
                el.textContent = 'MULAI!';
                el.style.color = '#059669';
                clearInterval(el._t);
                return;
            }
            var dd = Math.floor(d / 86400), hh = Math.floor(d % 86400 / 3600),
                mm = Math.floor(d % 3600 / 60), ss = d % 60;
            el.textContent = (dd > 0 ? dd + 'h ' : '') + pad2(hh) + ':' + pad2(mm) + ':' + pad2(ss);
        };
        tick();
        el._t = setInterval(tick, 1000);
    }
    var nx = document.getElementById('nextExamCount');
    if (nx) bindCd(nx, parseInt(nx.getAttribute('data-target'), 10) || 0);
    document.querySelectorAll('.lc-time[data-cd]').forEach(function (el) {
        bindCd(el, parseInt(el.getAttribute('data-cd'), 10) || 0);
    });

    /* ── Count-up statistik ── */
    if (!reduced) {
        document.querySelectorAll('.ds-val[data-count]').forEach(function (el) {
            var t = parseFloat(el.getAttribute('data-count')) || 0;
            if (t <= 0) return;
            var dec = el.getAttribute('data-decimals') ? 1 : 0;
            var start = null, dur = 900;
            var step = function (ts) {
                if (!start) start = ts;
                var p = Math.min(1, (ts - start) / dur);
                var eased = 1 - Math.pow(1 - p, 3);
                el.textContent = (t * eased).toFixed(dec);
                if (p < 1) requestAnimationFrame(step);
            };
            requestAnimationFrame(step);
        });
    } else {
        document.querySelectorAll('.ds-val[data-count]').forEach(function (el) {
            var t = parseFloat(el.getAttribute('data-count')) || 0;
            if (t > 0) el.textContent = el.getAttribute('data-decimals') ? t.toFixed(1) : String(t);
        });
    }
})();
</script>

<!-- Controller dashboard (tombol Mulai Kerjakan / data-modal-open, countdown, stat switcher).
     Sebelumnya TIDAK pernah di-load — makanya tombol "Mulai Kerjakan" mati. -->
<script src="../assets/js/dashboard.js?v=<?= filemtime(__DIR__ . '/../assets/js/dashboard.js') ?>"></script>

<?php require_once __DIR__ . '/footer.php'; ?>