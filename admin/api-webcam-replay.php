<?php
/**
 * API daftar frame webcam rekaman untuk fitur "Putar Ulang".
 * Mengembalikan frame historis (assets/uploads/webcam/sess_<id>/frame_*.jpg)
 * beserta metadata sesi — untuk modal replay di Live Monitor.
 * Keamanan: auth admin/guru tenant + session harus milik tenant aktif.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

require_once __DIR__ . '/_bootstrap.php';

$sessionId = (int)($_GET['session_id'] ?? 0);
if ($sessionId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'session_id diperlukan']);
    exit;
}

$sess = Database::fetch(
    "SELECT es.id, es.status, es.start_time, es.end_time, es.finish_time,
            es.score, es.total_violations, es.last_webcam_frame,
            st.name as student_name, st.nis, c.name as class_name
     FROM exam_sessions es
     JOIN students st ON es.student_id = st.id
     LEFT JOIN classes c ON st.class_id = c.id
     WHERE es.id = ? AND es.tenant_id = ?",
    [$sessionId, $tenantId]
);
if (!$sess) {
    http_response_code(404);
    echo json_encode(['error' => 'Sesi tidak ditemukan']);
    exit;
}

$dir   = __DIR__ . '/../assets/uploads/webcam/sess_' . $sessionId;
$files = glob($dir . '/frame_*.jpg') ?: [];
sort($files); // frame_YYYYmmdd_HHMMSS.jpg → leksikografis = kronologis

$frames = [];
foreach ($files as $f) {
    $ts = '';
    if (preg_match('/frame_(\d{8})_(\d{6})\.jpg$/', basename($f), $m)) {
        $ts = $m[1] . ' ' . $m[2];
    }
    $frames[] = [
        'file' => basename($f),
        'ts'   => $ts,
        'url'  => 'webcam-replay-frame.php?session_id=' . $sessionId . '&f=' . rawurlencode(basename($f)),
    ];
}

// Metadata rekaman video (MediaRecorder chunked) — try/catch agar tetap
// berfungsi bila kolom video belum bermigrasi di DB lama.
$video = ['chunks' => 0, 'mime' => null];
try {
    $v = Database::fetch(
        "SELECT video_chunks, video_mime FROM exam_sessions WHERE id = ? AND tenant_id = ?",
        [$sessionId, $tenantId]
    );
    if ($v) {
        $video['chunks'] = (int)$v['video_chunks'];
        $video['mime']   = $v['video_mime'];
    }
} catch (Throwable $e) {
    // kolom belum ada → video tab disembunyikan client
}

echo json_encode([
    'session' => $sess,
    'frame_count' => count($frames),
    'frames' => $frames,
    'video' => $video,
]);
