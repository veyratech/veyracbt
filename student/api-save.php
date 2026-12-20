<?php
/**
 * API — Exam engine endpoint (dipanggil assets/js/exam-engine.js selama ujian).
 *
 * Actions:
 *   save_answer    — simpan jawaban PG/essay (auto-koreksi PG di server)
 *   toggle_doubt   — tandai ragu-ragu
 *   log_violation  — catat pelanggaran; blokir otomatis saat mencapai batas
 *   heartbeat      — perbarui last_activity + status sesi + broadcast pengawas
 *   finish_exam    — penanda pengumpulan (penyelesaian dilakukan finish.php)
 *   webcam_status  — status izin kamera siswa
 *   upload_webcam  — simpan frame webcam terakhir untuk monitor pengawas
 *
 * Semua request membawa csrf_token dari engine; sesi harus milik siswa
 * yang login dan berstatus in_progress (kecuali heartbeat yang juga
 * melaporkan status blocked/completed).
 */
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache');
require_once __DIR__ . '/../core/session-init.php';
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Auth.php';

// ── Proctoring Config ─────────────────────────────────────────
$proc = require __DIR__ . '/../config/proctoring.php';

// Helper singkat untuk akses config
$webcamMaxFrame   = $proc['webcam']['max_frame_size'];
$webcamMinFrame   = $proc['webcam']['min_frame_size'];
$webcamMaxTotal   = $proc['webcam']['max_total_size'];
$videoMaxChunk    = $proc['video']['max_chunk_size'];
$videoMaxTotal    = $proc['video']['max_total_size'];
$videoMinInterval = $proc['video']['min_chunk_interval'];
$videoValidMimes  = $proc['video']['valid_mimes'];
$rateLimits       = $proc['rate_limits'];

Auth::requireStudent();
Auth::checkTimeout();
Auth::refreshActivity();

$data   = json_decode(file_get_contents('php://input'), true) ?: [];
$action = (string)($data['action'] ?? 'save_answer');
$sessionId = (int)($data['session_id'] ?? 0);
$isPractice = !empty($_SESSION['practice_mode']) && $_SESSION['practice_mode'] === true;

$me = Auth::user();

// ── Rate Limiting per Action (from config) ────────────────────
$rateLimitKey = "api_{$action}_{$sessionId}_{$me['id']}";
if (isset($rateLimits[$action])) {
    $rl = $rateLimits[$action];
    $rlMax = (int)($rl['max'] ?? 60);
    $rlWindow = (int)($rl['window'] ?? 900);
    $lock = Helper::loginRateStatus($rateLimitKey, $rlMax, $rlWindow);
    if ($lock > 0) {
        http_response_code(429);
        echo json_encode(['success' => false, 'error' => 'Rate limit exceeded', 'retry_after' => $lock]);
        exit;
    }
    Helper::loginRateFail($rateLimitKey, $rlWindow);
}

// ── CSRF: token dari payload atau header ──
$csrf     = (string)($data['csrf_token'] ?? $data['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
$expected = (string)($_SESSION['csrf_token'] ?? '');
if ($expected === '' || !hash_equals($expected, $csrf)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Token keamanan (CSRF) tidak valid. Muat ulang halaman.']);
    exit;
}

$me = Auth::user();
if ($sessionId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'session_id wajib diisi']);
    exit;
}

$session = Database::fetch(
    "SELECT es.*, e.max_violations
     FROM exam_sessions es
     JOIN exams e ON es.exam_id = e.id
     WHERE es.id = ? AND es.student_id = ? AND es.tenant_id = ?",
    [$sessionId, (int)$me['id'], (int)$me['tenant_id']]
);
// Untuk mode latihan: cek juga via practice_sessions
if (!$session) {
    $ps = Database::fetch(
        "SELECT ps.id, ps.bank_id, ps.total_questions, ps.score,
                q.title as bank_title, e.title as exam_title
         FROM practice_sessions ps
         JOIN question_banks q ON ps.bank_id = q.id
         LEFT JOIN exams e ON e.id = ps.bank_id
         WHERE ps.id = ? AND ps.student_id = ? AND ps.tenant_id = ?",
        [$sessionId, (int)$me['id'], (int)$me['tenant_id']]
    );
    if ($ps) {
        $isPractice = true;
        $session = [
            'id' => $ps['id'], 'tenant_id' => (int)$me['tenant_id'],
            'status' => 'in_progress', 'max_violations' => 999,
            'exam_id' => 0, 'extra_time_minutes' => 0,
        ];
    }
}
if (!$session) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Sesi ujian tidak ditemukan']);
    exit;
}

$tenantId = (int)$session['tenant_id'];
$effEndTs = strtotime($session['end_time']) + ((int)$session['extra_time_minutes'] * 60);
$remaining = max(0, $effEndTs - time());
$status    = $session['status'];

$touch = function () use ($sessionId): void {
    Database::update('exam_sessions', ['last_activity' => date('Y-m-d H:i:s')], 'id = ?', [$sessionId]);
};

$blockedResp = function () use ($status) {
    echo json_encode(['success' => false, 'blocked' => true, 'session_status' => $status]);
    exit;
};

// Skor sementara: benar / total_PG × 100 (essay tidak ikut)
// Hanya hitung PG yang sudah pernah dikerjakan (is_correct IS NOT NULL)
$currentScore = function () use ($sessionId): float {
    $row = Database::fetch(
        "SELECT
            SUM(CASE WHEN question_type = 'pg' AND is_correct IS NOT NULL THEN 1 ELSE 0 END) AS pg_count,
            SUM(CASE WHEN question_type = 'pg' AND is_correct = 1 THEN 1 ELSE 0 END) AS correct_pg
         FROM exam_answers ea
         JOIN questions q ON ea.question_id = q.id
         WHERE ea.session_id = ?",
        [$sessionId]
    );
    $pgCount   = (int)($row['pg_count'] ?? 0);
    $correctPg = (int)($row['correct_pg'] ?? 0);
    return $pgCount > 0 ? round(($correctPg / $pgCount) * 100, 2) : 0.0;
};

/* ────────────────────────────────────────────────────────────────
 * HEARTBEAT — denyut jantung monitor live (setiap 10 detik)
 * Mode latihan: heartbeat tetap jalan tapi tanpa cek status ujian resmi
 * ──────────────────────────────────────────────────────────────── */
if ($action === 'heartbeat') {
    $touch();

    if ($isPractice) {
        // Mode latihan: heartbeat ringan, tidak perlu broadcast
        echo json_encode([
            'success'            => true,
            'session_status'     => 'in_progress',
            'extra_time_minutes' => 0,
            'remaining_seconds'  => -1,  // -1 = tak terbatas untuk latihan
            'time_expired'       => false,
            'announcements'      => [],
        ]);
        exit;
    }

    $announcements = [];
    if (Database::tableExists('exam_broadcasts')) {
        $lastBroadcastId = (int)($data['last_broadcast_id'] ?? 0);
        $announcements = Database::fetchAll(
            "SELECT id, sender_name, message
             FROM exam_broadcasts
             WHERE tenant_id = ? AND exam_id = ? AND id > ?
               AND (session_id IS NULL OR session_id = ?)
             ORDER BY id ASC LIMIT 20",
            [$tenantId, (int)$session['exam_id'], $lastBroadcastId, $sessionId]
        );
    }

    echo json_encode([
        'success'            => true,
        'session_status'     => $status,
        'extra_time_minutes' => (int)$session['extra_time_minutes'],
        'remaining_seconds'  => $remaining,
        'time_expired'       => $remaining <= 0 && $status === 'in_progress',
        'announcements'      => $announcements,
    ]);
    exit;
}

/* ────────────────────────────────────────────────────────────────
 * LOG PELANGGARAN — dihitung di server, blokir saat mencapai batas
 * Mode latihan: abaikan pelanggaran (latihan tidak ada proctoring)
 * ──────────────────────────────────────────────────────────────── */
if ($action === 'log_violation') {
    if ($isPractice) {
        echo json_encode(['success' => true, 'ignored' => true, 'session_status' => $status]);
        exit;
    }
    if ($status === 'blocked') $blockedResp();
    if ($status !== 'in_progress') {
        echo json_encode(['success' => true, 'ignored' => true, 'session_status' => $status]);
        exit;
    }

    $reason = mb_substr(trim((string)($data['reason'] ?? '')), 0, 255) ?: 'Pelanggaran terdeteksi';
    $reason = htmlspecialchars($reason, ENT_QUOTES, 'UTF-8');
    $maxV   = (int)$session['max_violations'];

    // ── Atomic violation increment with transaction ─────────────
    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT total_violations, max_violations, status FROM exam_sessions WHERE id = ? AND tenant_id = ? FOR UPDATE");
        $stmt->execute([$sessionId, $tenantId]);
        $sess = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$sess || $sess['status'] !== 'in_progress') {
            $pdo->rollBack();
            $blockedResp();
        }

        $newCount = $sess['total_violations'] + 1;
        $maxV = (int)$sess['max_violations'];
        $nowBlocked = false;

        if ($maxV > 0 && $newCount >= $maxV) {
            $nowBlocked = true;
        }

        $stmt = $pdo->prepare("UPDATE exam_sessions SET total_violations = ?, status = CASE WHEN ? THEN 'blocked' ELSE status END, last_activity = NOW() WHERE id = ?");
        $stmt->execute([$newCount, $nowBlocked, $sessionId]);

        if (Database::tableExists('activity_logs')) {
            Database::insert('activity_logs', [
                'tenant_id'  => $tenantId,
                'session_id' => $sessionId,
                'event_type' => $nowBlocked ? 'violation_blocked' : 'violation',
                'message'    => "Siswa {$me['name']} pelanggaran ke-{$newCount}: {$reason}" . ($nowBlocked ? " — otomatis diblokir (batas {$maxV})" : ''),
                'ip_address' => Helper::clientIp(),
            ]);
        }

        $pdo->commit();

        echo json_encode([
            'success'        => !$nowBlocked,
            'blocked'        => $nowBlocked,
            'violations'     => $newCount,
            'max_violations' => $maxV,
        ]);
        exit;
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[log_violation] Transaction failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Server error']);
        exit;
    }
}

/* ────────────────────────────────────────────────────────────────
 * Aksi berikut butuh sesi masih berjalan
 * ──────────────────────────────────────────────────────────────── */
$requireRunning = function () use ($status, $blockedResp, $remaining, $currentScore, $isPractice) {
    if ($status === 'blocked') $blockedResp();
    if ($status !== 'in_progress') {
        echo json_encode(['success' => false, 'blocked' => true, 'session_status' => $status]);
        exit;
    }
    // Mode latihan: tidak ada batasan waktu
    if (!$isPractice && $remaining <= 0) {
        echo json_encode(['success' => false, 'time_expired' => true, 'score' => $currentScore()]);
        exit;
    }
};

/* ────────────────────────────────────────────────────────────────
 * SIMPAN JAWABAN — auto-koreksi pilihan ganda di server
 * ──────────────────────────────────────────────────────────────── */
if ($action === 'save_answer' || $action === 'toggle_doubt') {
    $requireRunning();

    $questionId = (int)($data['question_id'] ?? 0);
    if ($questionId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'question_id wajib diisi']);
        exit;
    }

    $q = Database::fetch(
        "SELECT id, question_type, correct_answer FROM questions WHERE id = ? AND tenant_id = ?",
        [$questionId, $tenantId]
    );
    if (!$q) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Soal tidak ditemukan']);
        exit;
    }

    $exists = Database::fetch(
        "SELECT id FROM exam_answers WHERE session_id = ? AND question_id = ?",
        [$sessionId, $questionId]
    );
    if (!$exists) {
        // Baris dibuat saat sesi dimulai; buat darurat bila hilang
        // Penting: is_correct = NULL berarti belum pernah dikerjakan
        Database::insert('exam_answers', [
            'tenant_id'     => $tenantId,
            'session_id'    => $sessionId,
            'question_id'   => $questionId,
            'student_answer'=> null,
            'answer_text'   => null,
            'is_doubt'      => 0,
            'is_correct'    => null,  // NULL = belum dinilai
        ]);
    }

    $touch();

    if ($action === 'toggle_doubt') {
        $isDoubt = !empty($data['is_doubt']) ? 1 : 0;
        Database::update(
            'exam_answers',
            ['is_doubt' => $isDoubt],
            'session_id = ? AND question_id = ?',
            [$sessionId, $questionId]
        );
        echo json_encode(['success' => true, 'is_doubt' => $isDoubt]);
        exit;
    }

    // save_answer
    $answerRaw  = strtoupper(trim((string)($data['answer'] ?? '')));
    $answerText = isset($data['answer_text']) ? trim((string)$data['answer_text']) : null;
    $isDoubt    = !empty($data['is_doubt']) ? 1 : 0;

    $update = ['is_doubt' => $isDoubt];

    if ($q['question_type'] === 'pg') {
        if ($answerRaw !== '' && !in_array($answerRaw, ['A', 'B', 'C', 'D', 'E'], true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Jawaban tidak valid']);
            exit;
        }
        $update['student_answer'] = $answerRaw !== '' ? $answerRaw : null;
        $update['answer_text']    = null;
        // FIX: Re-shuffle soal pakai seed yang sama seperti exam.php
        // Seed = exam_id|question_id|student_id (deterministik per siswa per soal)
        $seed = "{$session['exam_id']}|{$questionId}|{$me['id']}";
        $shuffledQ = \Helper::shuffleOptions($q, $seed);
        $correctAnswer = $shuffledQ['correct_answer'];
        // Koreksi PG selalu dihitung ulang di server (jawaban boleh berubah)
        $update['is_correct'] = ($answerRaw !== '' && $answerRaw === $correctAnswer) ? 1 : 0;
    } else {
        // Essay: simpan teks; penilaian oleh guru (is_correct tidak diubah)
        $update['answer_text']    = mb_substr((string)$answerText, 0, 8000);
        $update['student_answer'] = null;
    }

    Database::update('exam_answers', $update, 'session_id = ? AND question_id = ?', [$sessionId, $questionId]);

    echo json_encode(['success' => true]);
    exit;
}

/* ────────────────────────────────────────────────────────────────
 * FINISH — finish.php yang menyelesaikan & menilai sesi
 * Mode latihan: hitung skor → simpan ke practice_sessions
 * ──────────────────────────────────────────────────────────────── */
if ($action === 'finish_exam') {
    if ($isPractice) {
        // Hitung skor: benar / total_PG × 100 (essay tidak ikut)
        $stats = Database::fetch(
            "SELECT
                SUM(CASE WHEN question_type = 'pg' AND is_correct = 1 THEN 1 ELSE 0 END) AS correct,
                SUM(CASE WHEN question_type = 'pg' AND is_correct = 0 THEN 1 ELSE 0 END) AS wrong,
                SUM(CASE WHEN question_type = 'pg' AND is_correct IS NULL THEN 1 ELSE 0 END) AS blank_pg,
                SUM(CASE WHEN question_type = 'essay' THEN 1 ELSE 0 END) AS essay_count
             FROM exam_answers ea
             JOIN questions q ON ea.question_id = q.id
             WHERE ea.session_id = ?",
            [$sessionId]
        );
        $correctPg   = (int)($stats['correct'] ?? 0);
        $wrongPg     = (int)($stats['wrong'] ?? 0);
        $blankPg     = (int)($stats['blank_pg'] ?? 0);
        $essayCount  = (int)($stats['essay_count'] ?? 0);
        $totalPg     = $correctPg + $wrongPg + $blankPg;
        $score       = $totalPg > 0 ? round(($correctPg / $totalPg) * 100, 2) : 0;

        // Simpan ke practice_sessions (bukan exam_sessions)
        $psId = (int)($_SESSION['practice_session_id'] ?? 0);
        if ($psId > 0) {
            Database::update('practice_sessions', [
                'score'         => $score,
                'correct_count' => $correctPg,
                'wrong_count'   => $wrongPg,
                'blank_count'   => $blankPg,
            ], 'id = ? AND tenant_id = ?', [$psId, $tenantId]);
        }

        $_SESSION['practice_mode'] = false;
        echo json_encode(['success' => true, 'session_status' => 'completed', 'score' => $score]);
        exit;
    }
    if ($status === 'blocked') $blockedResp();
    if ($status === 'completed') {
        echo json_encode(['success' => true, 'session_status' => 'completed']);
        exit;
    }
    if ($remaining <= 0) {
        echo json_encode(['success' => false, 'time_expired' => true, 'score' => $currentScore()]);
        exit;
    }
    echo json_encode(['success' => true, 'session_status' => 'in_progress']);
    exit;
}

/* ────────────────────────────────────────────────────────────────
 * WEBCAM — status izin & frame terakhir untuk monitor pengawas
 * Mode latihan: abaikan (tidak ada proctoring)
 * ──────────────────────────────────────────────────────────────── */
if ($action === 'webcam_status') {
    if ($isPractice) { echo json_encode(['success' => true, 'ignored' => true]); exit; }
    $st = (string)($data['status'] ?? '');
    if (!in_array($st, ['active', 'denied', 'disabled'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Status webcam tidak valid']);
        exit;
    }
    Database::update('exam_sessions', ['webcam_status' => $st], 'id = ? AND tenant_id = ?', [$sessionId, $tenantId]);
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'upload_webcam') {
    if ($isPractice || $status !== 'in_progress') {
        echo json_encode(['success' => false, 'ignored' => true]);
        exit;
    }
    $img = (string)($data['image_data'] ?? '');
    if (!preg_match('#^data:image/jpeg;base64,#', $img)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Format frame harus JPEG base64']);
        exit;
    }
    $b64 = substr($img, strpos($img, ',') + 1);
    // Fix base64 padding
    if (strlen($b64) % 4 !== 0) $b64 .= str_repeat('=', 4 - strlen($b64) % 4);
    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) < 100 || strlen($bin) > 600 * 1024 || substr($bin, 0, 2) !== "\xFF\xD8") {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Frame webcam tidak valid']);
        exit;
    }

    $dir = __DIR__ . '/../assets/uploads/webcam';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    // Use timestamp to avoid overwrite race
    $relPath = 'assets/uploads/webcam/sess_' . $sessionId . '_' . time() . '.jpg';
    if (@file_put_contents($dir . '/sess_' . $sessionId . '_' . time() . '.jpg', $bin, LOCK_EX) === false) {
        echo json_encode(['success' => false, 'error' => 'Gagal menyimpan frame']);
        exit;
    }

    Database::update('exam_sessions', [
        'last_webcam_frame' => $relPath,
        'last_webcam_at'    => date('Y-m-d H:i:s'),
    ], 'id = ? AND tenant_id = ?', [$sessionId, $tenantId]);

    // ── REKAMAN PUTAR ULANG: simpan frame berkala (min. 20 dtk antar-frame) ──
    // Dipakai fitur "Putar Ulang" di Live Monitor (slideshow + timestamp)
    // setelah ujian selesai. Batas 540 frame/sesi (~3 jam @20 dtk).
    $replayDir = $dir . '/sess_' . $sessionId;
    $lastReplayTs = 0;
    $replayFiles = glob($replayDir . '/frame_*.jpg') ?: [];
    if ($replayFiles !== []) {
        $lastName = max($replayFiles); // frame_YYYYmmdd_HHMMSS.jpg → leksikografis = kronologis
        if (preg_match('/frame_(\d{8})_(\d{6})\.jpg$/', basename($lastName), $rm)) {
            $lastReplayTs = strtotime($rm[1] . ' ' . $rm[2]) ?: 0;
        }
    }
    if (time() - $lastReplayTs >= 20) {
        if (!is_dir($replayDir)) {
            if (!@mkdir($replayDir, 0755, true)) {
                // Gagal buat folder rekaman → log ke error log cPanel (Metrics > Errors)
                error_log('[replay-webcam] gagal mkdir ' . $replayDir . ' — ' . ((error_get_last()['message'] ?? 'izin/permision FPM')));
            }
        }
        if (is_dir($replayDir)) {
            $rf = $replayDir . '/frame_' . date('Ymd_His') . '.jpg';
            if (@file_put_contents($rf, $bin, LOCK_EX) === false) {
                error_log('[replay-webcam] gagal simpan frame ' . $rf);
            } else {
                $all = glob($replayDir . '/frame_*.jpg') ?: [];
                if (count($all) > $proc['webcam']['max_replay_frames']) {
                    sort($all);
                    foreach (array_slice($all, 0, count($all) - $proc['webcam']['max_replay_frames']) as $old) {
                        @unlink($old);
                    }
                }
            }
        }
    }

    echo json_encode(['success' => true]);
    exit;
}

/* ────────────────────────────────────────────────────────────────
 * REKAMAN VIDEO WEBCAM (MediaRecorder chunked) — Putar Ulang Video
 * Chunk ~30 dtk @ ±100 kbps (base64 di JSON, < 1 MB/request).
 * Simpan ke assets/uploads/webcam-video/sess_<id>/chunk_NNNN.<ext>.
 * Retensi: bin/cleanup-video.php (hapus sesi selesai > 7 hari).
 * ──────────────────────────────────────────────────────────────── */
if ($action === 'upload_webcam_video') {
    if ($isPractice) {
        echo json_encode(['success' => false, 'ignored' => true]);
        exit;
    }
    // Sesi sudah selesai/diblokir → hentikan antrean upload di client
    if ($status !== 'in_progress') {
        echo json_encode(['success' => true, 'ignored' => true]);
        exit;
    }

    Helper::ensureVideoColumns();

    // Toggle per-ujian (kolom belum ada → default 1 = ON)
    $recVideo = 1;
    if ((int)($session['exam_id'] ?? 0) > 0) {
        try {
            $rv = Database::fetchColumn("SELECT record_video FROM exams WHERE id = ?", [(int)$session['exam_id']]);
            if ($rv !== null) $recVideo = (int)$rv;
        } catch (Throwable $e) {
            $recVideo = 1; // kolom record_video belum ada (migrasi gagal) → ON
        }
    }
    if ($recVideo === 0) {
        echo json_encode(['success' => true, 'disabled' => true]);
        exit;
    }

    $chunkNo = (int)($data['chunk_no'] ?? 0);
    $mime    = (string)($data['mime'] ?? '');
    $b64     = (string)($data['video_data'] ?? '');
    if ($chunkNo <= 0 || $chunkNo > 5000) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Nomor chunk tidak valid']);
        exit;
    }

    // ── Sequence validation ───────────────────────────────────
    $expectedChunkNo = (int)($session['video_chunks'] ?? 0) + 1;
    if ($chunkNo !== $expectedChunkNo) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => "Chunk sequence mismatch: expected {$expectedChunkNo}, got {$chunkNo}"]);
        exit;
    }

    // ── HMAC validation ───────────────────────────────────────
    $sessionSecret = hash_hmac('sha256', "{$sessionId}|{$me['id']}", $csrf);
    $clientSig = (string)($data['chunk_sig'] ?? '');
    $expectedSig = hash_hmac('sha256', "{$chunkNo}|{$mime}|{$b64}", $sessionSecret);
    if (!hash_equals($expectedSig, $clientSig)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid chunk signature']);
        exit;
    }

    // ── Disk quota per session ────────────────────────────────
    // $videoMaxTotal already defined from config
    $videoDir = __DIR__ . '/../assets/uploads/webcam-video/sess_' . $sessionId;
    $videoBytes = 0;
    if (is_dir($videoDir)) {
        foreach (glob($videoDir . '/chunk_*.webm') as $f) $videoBytes += filesize($f);
        foreach (glob($videoDir . '/chunk_*.mp4') as $f) $videoBytes += filesize($f);
    }
    if (($videoBytes + strlen($bin)) > $videoMaxTotal) {
        echo json_encode(['success' => false, 'error' => 'Video quota exceeded (500MB/session)']);
        exit;
    }

    if (!in_array($mime, $videoValidMimes, true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Mime type rekaman tidak dikenali']);
        exit;
    }
    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) < 2000 || strlen($bin) > 8 * 1024 * 1024) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Data chunk video tidak valid (size)']);
        exit;
    }

    // Throttle: min 5 detik antar chunk (anti spam kuota disk)
    $lastAt = $session['video_last_at'] ?? null;
    if ($chunkNo > 1 && $lastAt && (time() - strtotime($lastAt)) < 5) {
        echo json_encode(['success' => false, 'throttled' => true]);
        exit;
    }

    $ext = (strpos($mime, 'mp4') !== false) ? 'mp4' : 'webm'; // valid mimes already checked
    $vdir = __DIR__ . '/../assets/uploads/webcam-video/sess_' . $sessionId;
    if (!is_dir($vdir)) {
        if (!@mkdir($vdir, 0755, true)) {
            error_log('[replay-video] gagal mkdir ' . $vdir . ' — ' . (error_get_last()['message'] ?? 'izin/permission FPM'));
            echo json_encode(['success' => false, 'error' => 'Gagal menyiapkan direktori rekaman']);
            exit;
        }
    }
    $vfile = $vdir . '/chunk_' . str_pad((string)$chunkNo, 4, '0', STR_PAD_LEFT) . '.' . $ext;
    if (@file_put_contents($vfile, $bin, LOCK_EX) === false) {
        error_log('[replay-video] gagal simpan chunk ' . $vfile);
        echo json_encode(['success' => false, 'error' => 'Gagal menyimpan chunk video']);
        exit;
    }

    // Update best-effort: file sudah tersimpan — kegagalan DB (mis. kolom
    // belum migrasi / privilege) tidak boleh menggagalkan upload (500),
    // cukup log; tab Video di monitor akan muncul setelah migrasi jalan.
    try {
        Database::update('exam_sessions', [
            'video_chunks'  => max($chunkNo, (int)($session['video_chunks'] ?? 0)),
            'video_mime'    => $mime,
            'video_last_at' => date('Y-m-d H:i:s'),
        ], 'id = ? AND tenant_id = ?', [$sessionId, $tenantId]);
    } catch (Throwable $e) {
        error_log('[replay-video] update metadata chunk gagal: ' . $e->getMessage());
    }

    echo json_encode(['success' => true, 'chunk' => $chunkNo]);
    exit;
}

http_response_code(400);
echo json_encode(['success' => false, 'error' => 'Aksi tidak dikenal: ' . $action]);
