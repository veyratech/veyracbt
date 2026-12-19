<?php
/**
 * Pengaturan Sekolah (Tenant) — khusus role admin
 */

$pageTitle = "Pengaturan Sekolah";
require_once __DIR__ . '/_bootstrap.php';

if ($user['role'] !== 'admin') {
    Helper::setFlash('warning', 'Hanya admin sekolah yang dapat mengubah pengaturan sekolah.');
    Helper::redirect('admin/index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Helper::verifyCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $name = trim($_POST['name'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $phone = trim($_POST['phone'] ?? '');

        if ($name === '') {
            Helper::setFlash('danger', 'Nama sekolah wajib diisi.');
            Helper::redirect('admin/settings.php');
        }

        $data = [
            'name'    => $name,
            'address' => $address !== '' ? $address : null,
            'phone'   => $phone !== '' ? $phone : null,
        ];

        // Warna brand sekolah (white-label) — opsional; kosong/invalid = null (pakai warna platform)
        $themeColor = strtolower(trim($_POST['theme_color'] ?? ''));
        if ($themeColor !== '' && $themeColor[0] !== '#') { $themeColor = '#' . $themeColor; }
        if (!preg_match('/^#[0-9a-f]{6}$/', $themeColor)) { $themeColor = ''; }
        $data['theme_color'] = $themeColor !== '' ? $themeColor : null;

        // Baris instansi/yayasan pada kop dokumen resmi (transkrip, BAU, kartu, dll)
        $institutionLine = trim((string)($_POST['institution_line'] ?? ''));
        if (mb_strlen($institutionLine) > 255) { $institutionLine = mb_substr($institutionLine, 0, 255); }
        $data['institution_line'] = $institutionLine !== '' ? $institutionLine : null;

        // Upload logo (opsional) — update DB langsung agar tidak tercampur dengan field lain
        if (!empty($_FILES['logo']['tmp_name']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['logo'];
            if ($file['size'] > 20 * 1024 * 1024) {
                Helper::setFlash('danger', 'Ukuran logo maksimal 20 MB.');
                Helper::redirect('admin/settings.php');
            }
            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);
            if (!isset($allowed[$mime]) || @getimagesize($file['tmp_name']) === false) {
                Helper::setFlash('danger', 'Format logo harus berupa file gambar valid (JPG, PNG, atau WEBP).');
                Helper::redirect('admin/settings.php');
            }
            $ext = $allowed[$mime];
            $nameFile = 'logo_t' . $tenantId . '_' . bin2hex(random_bytes(6)) . '_' . time() . '.' . $ext;
            $destDir = __DIR__ . '/../assets/uploads/logos';
            $dirOk = is_dir($destDir);
            if (!$dirOk) { @mkdir($destDir, 0755, true); $dirOk = is_dir($destDir); }
            $dst = $destDir . '/' . $nameFile;
            $copyOk = $dirOk ? @copy($file['tmp_name'], $dst) : false;
            if ($copyOk) {
                // Pastikan file bisa DIBACA Apache (4xx/403 kalau owner-only / 600)
                @chmod($dst, 0644);
                Helper::optimizeQuestionImage($dst);
                $newLogoUrl = 'assets/uploads/logos/' . $nameFile;
                // Update DB langsung (pisah dari update profil utama agar tidak bentrok parameter named)
                Database::update('tenants', ['logo_url' => $newLogoUrl], 'id = ?', [(int)$tenantId]);
                $_SESSION['school_logo'] = $newLogoUrl;
                $previewLogo = $newLogoUrl;
            } else {
                // Diagnostik: laporkan penyebab spesifik agar tidak menebak-nebak
                $writable = is_dir($destDir) ? is_writable($destDir) : false;
                $phpUser = function_exists('posix_get_current_user') ? posix_get_current_user() : '?';
                error_log('[CBT logo] copy gagal: dir=' . ($dirOk ? 'exists' : 'MISSING')
                    . ' writable=' . ($writable ? 'yes' : 'NO')
                    . ' php_user=' . $phpUser
                    . ' dest=' . $dst
                    . ' err=' . ((error_get_last()['message'] ?? 'n/a')));
                Helper::setFlash('danger', 'Gagal menyimpan file logo. Folder tujuan tidak bisa ditulis oleh server
                    (php_user=' . $phpUser . ', writable=' . ($writable ? 'ya' : 'tidak') . ').
                    Hubungi admin hosting untuk set permission folder assets/uploads (lihat pesan error log).');
                Helper::redirect('admin/settings.php');
            }
        }

        Database::update('tenants', $data, 'id = ?', [$tenantId]);
        $_SESSION['school_name'] = $name;
        Helper::setFlash('success', 'Pengaturan sekolah berhasil diperbarui.');
        Helper::redirect('admin/settings.php');
    }
}

// Muat ulang data terbaru — langsung query DB untuk menghindari cache stale dari Tenant::get()
$freshSchool = Database::fetch("SELECT * FROM tenants WHERE id = ?", [$tenantId]);
$school = $freshSchool ?: Tenant::get();
$previewLogo = !empty($school['logo_url'])
    ? $school['logo_url']
    : ($_SESSION['school_logo'] ?? null);
// Fallback: scan folder fisik jika path di DB/session tidak ada atau hilang
if (!$previewLogo || !file_exists(__DIR__ . '/../' . ltrim(str_replace('../', '', $previewLogo), '/'))) {
    $fallbackDir = __DIR__ . '/../assets/uploads/logos';
    if (is_dir($fallbackDir)) {
        // GLOB_BRACE tidak support di Windows → loop per ekstensi
        $candidates = [];
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
            $candidates = array_merge($candidates, glob($fallbackDir . '/logo_t' . $tenantId . '_*.' . $ext));
        }
        if (!empty($candidates)) {
            $latest = max($candidates);
            $previewLogo = 'assets/uploads/logos/' . basename($latest);
        }
    }
}
if ($previewLogo && !str_starts_with($previewLogo, 'http') && !str_starts_with($previewLogo, '/') && !str_starts_with($previewLogo, 'data:')) {
    if (file_exists(__DIR__ . '/../' . $previewLogo)) {
        $previewLogo = '../' . $previewLogo;
    } else {
        $previewLogo = null;
    }
}
// Di host yang memblokir serve statis uploads (404/403), preview logo
// dialihkan ke proxy PHP (admin/logo-frame.php).
if ($previewLogo && str_starts_with($previewLogo, '../assets/uploads/')) {
    $previewLogo = 'logo-frame.php';
}

require_once __DIR__ . '/header.php';
?>
<div style="max-width: 760px;">
    <div class="card">
        <div class="card-header">
            <h3 class="card-title">Profil Sekolah</h3>
        </div>
        <div class="card-body">
            <form method="POST" enctype="multipart/form-data">
                <?= Helper::csrfField() ?>
                <input type="hidden" name="action" value="update_profile">

                <div style="display: flex; align-items: center; gap: 18px; margin-bottom: 22px;">
                    <?php if (!empty($previewLogo)): ?>
                        <img src="<?= Helper::cacheBust(htmlspecialchars($previewLogo)) ?>" alt="Logo Sekolah" style="width: 72px; height: 72px; object-fit: contain; border-radius: 14px; border: 1px solid var(--border-light); background: #fff;">
                    <?php else: ?>
                        <div style="width: 72px; height: 72px; border-radius: 14px; background: var(--primary-light); color: var(--primary-dark); display: flex; align-items: center; justify-content: center; font-size: 28px; font-weight: 800;">
                            <?= htmlspecialchars(substr((string)($school['name'] ?? ''), 0, 1)) ?>
                        </div>
                    <?php endif; ?>
                    <div class="form-group" style="flex: 1; margin-bottom: 0;">
                        <label class="form-label">Logo Sekolah (maks 20 MB: JPG, PNG, WEBP)</label>
                        <input type="file" name="logo" class="form-control" accept="image/jpeg,image/png,image/webp">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Nama Sekolah / Lembaga</label>
                    <input type="text" name="name" class="form-control" value="<?= htmlspecialchars($school['name'] ?? 'CBT Online') ?>" required>
                </div>

                <div class="form-group">
                    <label class="form-label">Alamat</label>
                    <textarea name="address" class="form-control" rows="2" placeholder="Alamat sekolah..."><?= htmlspecialchars($school['address'] ?? '') ?></textarea>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Telepon / Kontak</label>
                        <input type="text" name="phone" class="form-control" value="<?= htmlspecialchars($school['phone'] ?? '') ?>" placeholder="021-xxxxxxx">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Kode Tenant (tidak bisa diubah)</label>
                        <input type="text" class="form-control" value="<?= htmlspecialchars($school['code']) ?>" disabled>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Paket Layanan</label>
                        <input type="text" class="form-control" value="<?= strtoupper(htmlspecialchars($school['package'])) ?>" disabled>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Kuota Siswa</label>
                        <input type="text" class="form-control" value="<?= (int)$school['student_quota'] ?> siswa" disabled>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Baris Instansi / Yayasan (Kop Dokumen) <span style="font-weight: 400; color: var(--text-muted);">(opsional)</span></label>
                    <input type="text" name="institution_line" class="form-control" value="<?= htmlspecialchars($school['institution_line'] ?? '') ?>" placeholder="Contoh: YAYASAN PENDIDIKAN ... / PEMERINTAH PROVINSI ... / DINAS PENDIDIKAN" maxlength="255">
                    <div style="font-size: 11px; color: var(--text-muted); margin-top: 6px;">Tampil di kop transkrip, berita acara, kartu siswa, dan dokumen resmi. Kosongkan untuk memakai teks bawaan.</div>
                </div>

                <div class="form-group" style="margin-top: 6px; padding: 16px; background: #f8fafc; border: 1px solid var(--border-light, #e2e8f0); border-radius: 12px;">
                    <label class="form-label">Warna Brand Sekolah <span style="font-weight: 400; color: var(--text-muted);">(white-label — opsional)</span></label>
                    <div style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                        <input type="color" id="settingThemeColorPicker" value="<?= !empty($school['theme_color']) ? htmlspecialchars($school['theme_color']) : '#0b63e5' ?>" style="width: 52px; height: 42px; padding: 2px; border: 1px solid var(--border-light, #e2e8f0); border-radius: 8px; background: #fff; cursor: pointer;">
                        <input type="text" name="theme_color" id="settingThemeColorText" class="form-control" value="<?= htmlspecialchars($school['theme_color'] ?? '') ?>" placeholder="#RRGGBB — kosongkan untuk warna platform" maxlength="7" style="max-width: 240px; font-family: monospace;">
                        <span id="settingThemePreview" style="display: inline-block; padding: 9px 16px; border-radius: 9999px; color: #fff; font-size: 12px; font-weight: 700; background: <?= !empty($school['theme_color']) ? htmlspecialchars($school['theme_color']) : '#0b63e5' ?>; transition: background .2s;">Pratinjau Portal</span>
                    </div>
                    <div style="font-size: 11px; color: var(--text-muted); margin-top: 6px;">
                        Warna ini dipakai di portal siswa, halaman login, aksen PWA, dan splash sekolah. Kosongkan untuk kembali ke warna biru platform.
                    </div>
                </div>

                <script>
                    (function () {
                        var p = document.getElementById('settingThemeColorPicker');
                        var t = document.getElementById('settingThemeColorText');
                        var pv = document.getElementById('settingThemePreview');
                        if (!p || !t || !pv) return;
                        function applyPreview(hex) { pv.style.background = hex; }
                        p.addEventListener('input', function () {
                            t.value = p.value;
                            applyPreview(p.value);
                        });
                        t.addEventListener('input', function () {
                            var v = t.value.trim();
                            if (/^#?[0-9a-f]{6}$/i.test(v)) {
                                var norm = (v[0] === '#' ? v : '#' + v).toLowerCase();
                                p.value = norm;
                                applyPreview(norm);
                            }
                        });
                    })();
                </script>

                <div style="text-align: right;">
                    <button type="submit" class="btn btn-primary">Simpan Pengaturan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
