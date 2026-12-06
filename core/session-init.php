<?php
/**
 * Cross-platform session save path initialization
 * Set session.save_path to project's .sessions/ directory before session_start()
 *
 * Usage: require_once __DIR__ . '/core/session-init.php';
 * Place this require BEFORE any session_start() call
 */

if (session_status() === PHP_SESSION_NONE) {
    $sessionDir = dirname(__DIR__) . '/.sessions';
    if (!is_dir($sessionDir)) {
        @mkdir($sessionDir, 0755, true);
        // Proteksi web + placeholder (host baru tanpa .sessions dari git)
        if (is_dir($sessionDir) && !file_exists($sessionDir . '/.htaccess')) {
            @file_put_contents($sessionDir . '/.htaccess', "Require all denied\n");
        }
    }

    if (is_dir($sessionDir) && is_writable($sessionDir)) {
        // Normal: pakai folder .sessions milik proyek
        ini_set('session.save_path', $sessionDir);
    } else {
        // FALLBACK: .sessions tidak writable (permission salah / rusak setelah deploy).
        // Tanpa fallback, session_start() gagal total -> setiap request mendapat
        // sesi baru -> CSRF token mismatch di semua form (403 "Permintaan ditolak").
        // Pakai save_path default host (pasti writable oleh user web), lalu
        // log warning agar masalah permission terdeteksi.
        ini_set('session.save_path', '');
        error_log('[CBT Session] .sessions tidak writable (' . $sessionDir . '). Memakai save_path default PHP. Perbaiki permission folder .sessions (owner = user cPanel, 755).');
    }

    // Sesuaikan lifetime session PHP dengan timeout aplikasi
    // (Admin/Guru 1 jam, Siswa 2 jam — lihat config/session.php).
    // Default host yang terlalu pendek (mis. 1440 detik) membuat file sesi
    // idle di-GC PHP sebelum timeout aplikasi berjalan -> user "tergologout".
    ini_set('session.gc_maxlifetime', '43200'); // 12 jam, aman untuk semua role
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
}
