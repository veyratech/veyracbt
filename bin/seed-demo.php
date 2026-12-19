<?php
/**
 * Seeder Tenant DEMO — Veyra CBT (idempoten, CLI-only).
 *
 * Membuat/refresh:
 *   - Tenant "Demo Veyra CBT" (kode DEMO, subdomain demo, tema sky #0ea5e9)
 *   - Kelas "Kelas Demo", mata pelajaran "Teknologi Informasi"
 *   - Bank soal demo (10 soal PG, lengkap penjelasan & poin)
 *   - Siswa demo: NIS demo2026 / sandi demo123
 *   - Admin demo:  demo_admin / Veyra#2026
 *   - Ujian "Try-Out Demo" — jendela otomatis diperpanjang tiap dijalankan
 *     (selalu "berlangsung" selama seeder masih pernah dijalankan 30 hari)
 *
 * Aman diulang (idempoten): yang sudah ada tidak dibuat ulang; data demo
 * terisolasi di tenant DEMO sehingga tidak menyentuh tenant sekolah nyata.
 *
 * Cara pakai (cPanel → Terminal / SSH, sekali saja, lalu ulang bila demo
 * kedaluwarsa):
 *   php ~/public_html/cbt/bin/seed-demo.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Script ini hanya dapat dijalankan via CLI.');
}

require __DIR__ . '/../core/Database.php';
require __DIR__ . '/../core/Helper.php';

// Pastikan kolom fitur sudah ada (migrasi idempoten)
Helper::ensureTenantThemeColumn();
Helper::ensureTenantInstitutionLineColumn();
Helper::ensureExamStaggerColumn();
Helper::ensureVideoColumns();

$tenantCode = 'DEMO';

// ── 1. Tenant DEMO ──
$tenant = Database::fetch("SELECT * FROM tenants WHERE code = ?", [$tenantCode]);
if (!$tenant) {
    $tenantId = Database::insert('tenants', [
        'name'          => 'Demo Veyra CBT',
        'code'          => $tenantCode,
        'slug'          => 'demo',
        'subdomain'     => 'demo',
        'package'       => 'super',
        'student_quota' => 20,
        'theme_color'   => '#0ea5e9',
        'is_active'     => 1,
    ]);
    echo "[OK] Tenant DEMO dibuat (id={$tenantId})\n";
} else {
    $tenantId = (int)$tenant['id'];
    echo "[..] Tenant DEMO sudah ada (id={$tenantId}) — dilewati\n";
}

// ── 2. Kelas + mapel demo ──
$class = Database::fetch(
    "SELECT id FROM classes WHERE tenant_id = ? AND name = 'Kelas Demo'",
    [$tenantId]
);
if (!$class) {
    Database::insert('classes', ['tenant_id' => $tenantId, 'name' => 'Kelas Demo', 'level' => 'XII']);
    echo "[OK] Kelas 'Kelas Demo' dibuat\n";
}
$classId = (int)($class['id'] ?? Database::fetchColumn("SELECT id FROM classes WHERE tenant_id = ?", [$tenantId]));

$subject = Database::fetch(
    "SELECT id FROM subjects WHERE tenant_id = ? AND name = 'Teknologi Informasi'",
    [$tenantId]
);
if (!$subject) {
    $subjectId = Database::insert('subjects', ['tenant_id' => $tenantId, 'code' => 'TI', 'name' => 'Teknologi Informasi']);
    echo "[OK] Mapel 'Teknologi Informasi' dibuat\n";
} else {
    $subjectId = (int)$subject['id'];
}

// ── 3. Bank soal demo (10 soal PG) ──
$bank = Database::fetch(
    "SELECT id FROM question_banks WHERE tenant_id = ? AND title = 'Bank Soal Demo - TIK'",
    [$tenantId]
);
$bankId = $bank ? (int)$bank['id'] : null;
if ($bankId === null) {
    $bankId = (int)Database::insert('question_banks', [
        'tenant_id'       => $tenantId,
        'subject_id'      => $subjectId,
        'title'           => 'Bank Soal Demo - TIK',
        'total_questions' => 10,
    ]);
    echo "[OK] Bank soal demo dibuat (id={$bankId})\n";
}

$demoQuestions = [
    [
        't' => 'Perangkat HTML untuk membuat tautan (link) ke halaman lain adalah…',
        'a' => '<a>', 'b' => '<link>', 'c' => '<url>', 'd' => '<href>',
        'k' => 'A', 'exp' => 'Tag <a> (anchor) adalah elemen standar HTML untuk tautan; atribut href-nya berisi tujuan link.',
    ],
    [
        't' => 'Di CSS, properti untuk memposisikan elemen tepat di tengah horizontal parent-nya (pada block dengan lebar tertentu) adalah…',
        'a' => 'margin: auto', 'b' => 'float: center', 'c' => 'text-align: middle', 'd' => 'position: center',
        'k' => 'A', 'exp' => 'margin: auto pada elemen block berlebar tetap akan memusatkan horizontal; text-align hanya mengatur isi teks.',
    ],
    [
        't' => 'Variabel JavaScript yang nilainya TIDAK bisa ditimpa (reassign) setelah di-deklarasikan adalah…',
        'a' => 'var', 'b' => 'let', 'c' => 'const', 'd' => 'static',
        'k' => 'C', 'exp' => 'const membuat binding yang immutable terhadap penugasan ulang; var dan let tetap bisa ditimpa.',
    ],
    [
        't' => 'Perintah SQL untuk mengambil (menampilkan) data dari sebuah tabel adalah…',
        'a' => 'GET', 'b' => 'SELECT', 'c' => 'FETCH', 'd' => 'PULL',
        'k' => 'B', 'exp' => 'SELECT adalah DML (Data Manipulation Language) untuk mengambil data; GET/FETCH/PULL bukan perintah SQL.',
    ],
    [
        't' => 'Status kode HTTP yang menyatakan "halaman tidak ditemukan" adalah…',
        'a' => '200', 'b' => '301', 'c' => '404', 'd' => '500',
        'k' => 'C', 'exp' => '404 = Not Found; 200 sukses, 301 pindah permanen, 500 error server.',
    ],
    [
        't' => 'Protokol yang digunakan browser untuk memuat halaman web secara aman (enkripsi) adalah…',
        'a' => 'FTP', 'b' => 'SMTP', 'c' => 'HTTPS', 'd' => 'POP3',
        'k' => 'C', 'exp' => 'HTTPS = HTTP di atas TLS/SSL (enkripsi). FTP untuk transfer file, SMTP/POP3 untuk email.',
    ],
    [
        't' => 'Struktur data yang bekerja dengan prinsip "Last In, First Out" (LIFO) adalah…',
        'a' => 'Queue', 'b' => 'Stack', 'c' => 'Array terurut', 'd' => 'Linked list',
        'k' => 'B', 'exp' => 'Stack memakai LIFO (seperti tumpukan piring); Queue memakai FIFO.',
    ],
    [
        't' => 'Klausul SQL untuk mengelompokkan baris hasil agar bisa dihitung per kelompok (mis. rata-rata nilai per kelas) adalah…',
        'a' => 'GROUP BY', 'b' => 'ORDER BY', 'c' => 'HAVING', 'd' => 'JOIN',
        'k' => 'A', 'exp' => 'GROUP BY membentuk kelompok; HAVING menyaring kelompok, ORDER BY mengurutkan, JOIN menggabungkan tabel.',
    ],
    [
        't' => 'Cara paling tepat untuk mencegah serangan XSS (Cross-Site Scripting) pada aplikasi web adalah…',
        'a' => 'Memakai CSS lebih banyak', 'b' => 'Menganakronkan (encode) output ke HTML sebelum ditampilkan', 'c' => 'Menyimpan data di cookie', 'd' => 'Menutup devtools browser',
        'k' => 'B', 'exp' => 'Contextual output encoding (mis. htmlspecialchars) membuat input pengguna tak bisa dieksekusi sebagai skrip; keamanan tidak boleh bergantung pada perilaku browser pengguna.',
    ],
    [
        't' => 'Perangkat jaringan yang bertugas menghubungkan beberapa jaringan lokal (LAN) yang berbeda dan meneruskan paket antar jaringan adalah…',
        'a' => 'Router', 'b' => 'Hub', 'c' => 'Repeater', 'd' => 'NIC',
        'k' => 'A', 'exp' => 'Router meneruskan paket antar jaringan (mis. LAN ke internet); hub/repeater bekerja di level fisik.',
    ],
];

$have = (int)Database::fetchColumn(
    "SELECT COUNT(*) FROM questions WHERE bank_id = ? AND tenant_id = ?",
    [$bankId, $tenantId]
);
if ($have < 10) {
    $stmt = Database::getConnection()->prepare(
        "INSERT INTO questions (tenant_id, bank_id, question_type, question_text, option_a, option_b, option_c, option_d, option_e, correct_answer, points, explanation)
         VALUES (?, ?, 'pg', ?, ?, ?, ?, ?, NULL, ?, 10, ?)"
    );
    $add = 0;
    foreach (array_slice($demoQuestions, $have, 10 - $have) as $q) {
        $stmt->execute([$tenantId, $bankId, $q['t'], $q['a'], $q['b'], $q['c'], $q['d'], $q['k'], $q['exp']]);
        $add++;
    }
    Database::update('question_banks', ['total_questions' => (int)Database::fetchColumn(
        "SELECT COUNT(*) FROM questions WHERE bank_id = ? AND tenant_id = ?", [$bankId, $tenantId]
    )], 'id = ?', [$bankId]);
    echo "[OK] Ditambahkan {$add} soal demo ke bank\n";
} else {
    echo "[..] 10 soal demo sudah ada — dilewati\n";
}

// ── 4. Siswa demo (pastikan kredensial selalu valid) ──
$student = Database::fetch("SELECT id FROM students WHERE tenant_id = ? AND nis = 'demo2026'", [$tenantId]);
if (!$student) {
    Database::insert('students', [
        'tenant_id' => $tenantId,
        'class_id'  => $classId,
        'nis'       => 'demo2026',
        'name'      => 'Siswa Demo',
        'password'  => password_hash('demo123', PASSWORD_BCRYPT),
        'gender'    => 'L',
        'is_active' => 1,
    ]);
    echo "[OK] Siswa demo dibuat (NIS demo2026)\n";
} else {
    // Reset sandi ke standar demo agar link demo di landing tidak mati
    Database::query(
        "UPDATE students SET password = ? WHERE id = ? AND tenant_id = ?",
        [password_hash('demo123', PASSWORD_BCRYPT), (int)$student['id'], $tenantId]
    );
    echo "[..] Siswa demo sudah ada — sandi di-set ulang ke demo123\n";
}

// ── 5. Admin demo (untuk mengelola tenant demo / impersonate dari superadmin) ──
$admin = Database::fetch("SELECT id FROM users WHERE tenant_id = ? AND username = 'demo_admin'", [$tenantId]);
if (!$admin) {
    Database::insert('users', [
        'tenant_id' => $tenantId,
        'username'  => 'demo_admin',
        'password'  => password_hash('Veyra#2026', PASSWORD_BCRYPT),
        'name'      => 'Admin Demo',
        'role'      => 'admin',
        'is_active' => 1,
    ]);
    echo "[OK] Admin demo dibuat (demo_admin)\n";
}

// ── 6. Ujian Try-Out Demo — jendela "abadi": diperpanjang tiap seeder dijalankan ──
$exam = Database::fetch(
    "SELECT id, start_time, end_time FROM exams WHERE tenant_id = ? AND title = 'Try-Out Demo'",
    [$tenantId]
);
$now = date('Y-m-d H:i:s');
$windowEnd = date('Y-m-d H:i:s', time() + 30 * 86400);
if (!$exam) {
    Database::insert('exams', [
        'tenant_id'              => $tenantId,
        'bank_id'                => $bankId,
        'class_id'               => $classId,
        'title'                  => 'Try-Out Demo',
        'duration_minutes'       => 15,
        'token'                  => 'DEMO123',
        'start_time'             => date('Y-m-d H:i:s', time() - 3600),
        'end_time'               => $windowEnd,
        'randomize_questions'    => 1,
        'show_score_immediately' => 1,
        'record_video'           => 0,
        'max_violations'         => 3,
        'stagger_minutes'        => 0,
        'is_active'              => 1,
    ]);
    echo "[OK] Ujian 'Try-Out Demo' dibuat (token DEMO123)\n";
} else {
    // Perpanjang bila jendela sudah habis / hampir habis (agar demo selalu bisa dicoba)
    if (strtotime($exam['end_time']) < time() + 86400) {
        Database::query(
            "UPDATE exams SET start_time = ?, end_time = ? WHERE id = ? AND tenant_id = ?",
            [date('Y-m-d H:i:s', time() - 3600), $windowEnd, (int)$exam['id'], $tenantId]
        );
        echo "[..] Jendela Try-Out Demo diperpanjang s/d {$windowEnd}\n";
    } else {
        echo "[..] Try-Out Demo masih aktif s/d " . $exam['end_time'] . "\n";
    }
}

echo "\n══ SEED DEMO SELESAI ══════════════════════════════\n";
echo "Portal demo : student/login.php?code=DEMO\n";
echo "Akun siswa  : NIS demo2026  ·  sandi demo123\n";
echo "Akun admin  : demo_admin    ·  sandi Veyra#2026\n";
echo "Token ujian : DEMO123 (Try-Out Demo, 15 menit)\n";
echo "════════════════════════════════════════════════════\n";
