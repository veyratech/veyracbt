<?php
/**
 * Bootstrap admin: auth + context tanpa output HTML.
 * Include ini di paling atas halaman admin SEBELUM handler POST/ekspor.
 */

// Disable error display in production
if (php_sapi_name() !== 'cli') {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
}

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Tenant.php';
require_once __DIR__ . '/../core/Auth.php';
require_once __DIR__ . '/../core/Helper.php';

if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

Auth::requireTenantAdmin();
Auth::checkTimeout();
Auth::refreshActivity();
$user = Auth::user();
$school = Tenant::get();
$tenantId = (int)$school['id'];

// ── AUTO MIGRATION: guru pengampu mapel (teacher_subjects) ──────────
// Menetapkan mapel yang diampu oleh akun guru (user_id ↔ subject_id).
// Guru hanya melihat data (ujian, bank soal, nilai, analitik, koreksi)
// dari mapel yang diampu. Admin/proctor tidak terpengaruh.
try {
    Database::query("CREATE TABLE IF NOT EXISTS teacher_subjects (
        id INT AUTO_INCREMENT PRIMARY KEY,
        tenant_id INT NOT NULL,
        user_id INT NOT NULL,
        subject_id INT NOT NULL,
        UNIQUE KEY uq_ts_user_subject (user_id, subject_id),
        KEY idx_ts_tenant (tenant_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} catch (Throwable $e) {
    error_log('[teacher-subjects-migration] ' . $e->getMessage());
}

// ── AUTO MIGRATION: rekaman video pengawasan (MediaRecorder chunked) ──
// exams.record_video (toggle per-ujian) + exam_sessions.video_chunks/_mime/_last_at.
Helper::ensureVideoColumns();

// ── AUTO MIGRATION: white-label — warna brand per sekolah ──
Helper::ensureTenantThemeColumn();
Helper::ensureTenantInstitutionLineColumn();
// ── AUTO MIGRATION: pembukaan bertahap (staggered start) ujian ──
Helper::ensureExamStaggerColumn();

// Generate token + mirror cookie SEKARANG (sebelum HTML di-output), agar
// Set-Cookie belum terlambat. Ini membuat "form terakhir" selalu recoverable
// walau sesi berubah (SSO re-login / idle) — lihat Helper::csrfToken/verifyCsrf.
Helper::csrfToken();

// Force password change if using default credentials
if (Auth::isDefaultPassword($user['id'], $user['role'])) {
    $_SESSION['force_password_change'] = true;
}
