# RUNBOOK White-Label & Skalabilitas — CBT Online (M1)

> Status: siap eksekusi. Bagian **Kode** sudah masuk repo (commit M1).
> Bagian **cPanel / DNS / Cloudflare** dilakukan manual di hosting.
> Ganti `<DOMAIN>` dengan domain live CBT (mis. `cbtonline.id`).

---

## 1. Apa yang Sudah Siap di Kode (M1)

| Komponen | Status | Keterangan |
|---|---|---|
| Resolver subdomain | ✅ | `Tenant::init()` — GET param → sesi → cookie `veyra_cbt_school` → label subdomain host |
| Rewrite wildcard | ✅ | `.htaccess` baris 40: `*.<DOMAIN>` (file fisik tak ada) → `index.php` |
| Proxy logo publik | ✅ | `logo.php?t=<tenant_id>` — `?t=` meng-scope cache browser per sekolah (max-age 1 jam) |
| PWA per sekolah | ✅ | `pwa/manifest.php` + `pwa/splash.php` — nama, logo, **theme_color**, splash dinamis (GD) mengikuti tenant aktif |
| Warna brand per sekolah | ✅ | Kolom `tenants.theme_color` (migrasi otomatis idempoten, `Helper::ensureTenantThemeColumn()`) |
| Form warna brand | ✅ | Superadmin → Data Tenant (tambah/edit) + Admin Sekolah → Pengaturan Sekolah (dengan pratinjau) |
| Halaman siswa + login | ✅ | Sidebar, gradien, tombol, splash in-app, meta `theme-color` mengikuti warna sekolah (fallback biru platform `#0b63e5`) |
| Retensi video | ✅ | `bin/cleanup-video.php` (7 hari) — **belum terdaftar di cron live** (lihat §6) |

Kebijakan warna: sekolah tanpa `theme_color` selalu memakai warna biru platform — tidak ada yang rusak jika field dikosongkan.

---

## 2. Ceklist Menambah Sekolah Baru (per tenant)

1. **Superadmin** (`<DOMAIN>/superadmin/tenants.php`): *Tambah Sekolah Baru*
   - Isi nama, kode, **subdomain** (huruf kecil + strip), paket, kuota, akun admin pertama.
   - (Opsional) **Warna Brand Sekolah** — hex `#RRGGBB` sesuai identitas sekolah.
2. **cPanel → Subdomains**: buat subdomain yang sama (`<subdomain>.<DOMAIN>`).
   - AutoSSL biasanya menerbitkan sertifikat per subdomain otomatis (tunggu ±15 menit, cek di *Domains → SSL*).
3. **Smoke test** (ganti `<sub>` dengan subdomain-nya):
   ```
   https://<sub>.<DOMAIN>/student/login.php          → halaman login + warna brand sekolah
   https://<sub>.<DOMAIN>/pwa/manifest.php           → JSON: name + theme_color + logo.php?t=<id>
   https://<sub>.<DOMAIN>/pwa/splash.php?id=<id>     → PNG 1080x1920, aksen warna brand
   https://<sub>.<DOMAIN>/logo.php?t=<id>            → logo sekolah (atau fallback logo platform)
   ```
4. Login siswa pertama lewat subdomain → ikon PWA & splash ter-branding sekolah.

> Catatan: tenant dengan subdomain sama akan di-resolve di **semua** domain yang label pertamanya cocok
> (lihat §4 — jaga keunikan label antar domain).

---

## 3. Wildcard DNS (opsional, untuk subdomain yang belum dibuat di cPanel)

Agar subdomain baru langsung ter-serve Apache tanpa menunggu *cPanel → Subdomains*:

- **cPanel → Zone Editor → `<DOMAIN>`**: tambahkan record `A` dengan host `*` → IP server.
- Atau **Cloudflare** (§5): type `A`, name `*.<DOMAIN>`, proxy ON/OFF bebas.
- Apache vhost akun cPanel tetap melayani host tak dikenal di IP itu (default vhost), jadi `.htaccess`
  wildcard rewrite menangani sisanya.
- Batas: wildcard DNS **tidak** mengcover sertifikat SSL per-subdomain — tetap perlu buat subdomain
  di cPanel agar AutoSSL menerbitkan sertifikatnya (atau gunakan sertifikat wildcard, §4).

---

## 4. Domain Kustom Sekolah (CNAME / A record)

Untuk sekolah yang ingin memakai domainnya sendiri (mis. `ujian.smasekolah.sch.id`):

1. Di DNS sekolah: `CNAME ujian → <DOMAIN>` (atau `A` apex ke IP server — apex tak bisa CNAME,
   pakai A/ALIAS tergantung provider DNS-nya).
2. **cPanel → Domains** (bukan Subdomains): tambahkan host `ujian.smasekolah.sch.id` → docroot akun.
   AutoSSL menerbitkan sertifikat per hostname.
3. Di **Superadmin**, isi field *Subdomain* tenant dengan label pertama domain kustom (mis. `ujian`).
   Resolver CBT memakai label pertama `HTTP_HOST`, jadi hostname itu akan teresolusi ke tenant-nya.
   - ⚠️ Label harus **unik antar semua sekolah** (`ujian` dipakai 2 sekolah = tabrakan).
   - Selalu ada fallback: link berisi `?code=XXX` / cookie `veyra_cbt_school` bekerja di host apa pun.
4. Alternatif tanpa menambah domain di cPanel: minta sekolah memakai **subdomain di domain CBT**
   (jalur §2) — lebih murah, SSL otomatis, tanpa sentuhan hosting sekolah.

---

## 5. Cloudflare (CDN + DNS)

Tujuan: kecepatan siswa di seluruh Indonesia + proteksi dasar. Konfigurasi:

1. Add site `<DOMAIN>` ke Cloudflare (DNS mode Full/Full(strict) setelah A `*` & apex diarahkan ke server).
2. **Page Rules / Cache Rules — BYPASS untuk route dinamis** (wajib, jangan di-cache panjang):
   - `*<DOMAIN>/pwa/manifest.php` → Cache Eligibility: **Bypass** (atau Edge TTL 0).
   - `*<DOMAIN>/pwa/splash.php*` → Bypass (dinamis per tenant).
   - `*<DOMAIN>/logo.php*` → Edge TTL **5 menit** sudah cukup (`?t=` meng-scope per tenant).
   - Route `*/index.php*`, `*/student/*`, `*/admin/*`, `*/api/*` tidak di-cache (dynamic by default).
3. **Aset statis boleh di-cache**: `assets/css/*`, `assets/js/*`, `pwa/icon-*.png` —
   Cache Rules: Cache Everything, Edge TTL 4 jam, Browser TTL 1 hari.
4. Aktifkan: **Always Use HTTPS**, **Brotli** (atau Auto Minify), **Arbitrary Mitigation**.
5. Setelah pindah DNS, hapus record DNS lama di cPanel (biar tunggal sumber) — atau biarkan cPanel
   DNS aktif dan Cloudflare hanya untuk zone tambahan; yang penting **satu** resolver jadi sumber utama.
6. **Aktifkan IP-asli di aplikasi** — setelah Cloudflare terhubung, tambah baris ini di `.env`
   server (bukan di repo), lalu clear OPcache:
   ```
   CBT_CLOUDFLARE=1
   ```
   Efek: rate-limit login & log IP proctoring (`exam_sessions.ip_address`, `activity_logs`)
   memakai IP siswa asli, bukan IP edge Cloudflare. Tanpa flag ini, semua request terlihat
   datang dari IP Cloudflare — limit brute-force per-IP jadi tak efektif.
   (Flag default kosong/off = aman untuk host yang belum pakai Cloudflare.)

> Catatan OPcache server tetap berlaku di sisi Apache — Cloudflare tidak mengganti itu.

---

## 6. Kuota Storage & Retensi Video

- cPanel → *Metrics → Disk Usage / Quota*: pantau pemakaian; set quota dengan margin
  (mis. 2–5× estimasi pemakaian video).
- Video proctoring tersimpan chunked dan **dibersihkan otomatis 7 hari** oleh `bin/cleanup-video.php`
  (retensi bisa diubah via env `CBT_VIDEO_RETENTION_DAYS`).
- **Daftarkan cron live (belum dilakukan)** — cPanel → Cron Jobs (sesuai header `bin/cleanup-video.php`):
  ```
  0 4 * * *  php /home/<user>/public_html/cbt/bin/cleanup-video.php
  ```
  (ganti `<user>` dengan username akun cPanel; path live sesuai `deploy.ps1`: `~/public_html/cbt`).
- **Pantau dari Superadmin → "Storage & Retensi"** (`superadmin/storage.php`):
  ukuran per folder uploads, jumlah sesi video + chunk, status cron pembersih
  (sehat / >26 jam / belum pernah jalan), dan ambang peringatan bila
  `CBT_STORAGE_WARN_MB` diisi di .env. Setiap pembersihan menulis marker
  `storage/.last-video-cleanup` yang dibaca panel ini.

---

## 7. Tindakan Pendek Secepatnya (pre-launch)

1. **Pull di live** (path sesuai `deploy.ps1`):
   - cPanel → Terminal: `cbt-deploy` (shortcut yang sudah ada), atau
   - SSH: `ssh <user>@<host> "cd ~/public_html/cbt && git pull --ff-only"`
   - menarik sekaligus commit video MVP `9463d75` **dan** commit M1 `4357b7c`.
2. **Clear OPcache**: buka `https://cbt.veyraccreative.site/clear-opcache.php`
   (atau restart PHP di cPanel).
3. Jalankan sekali manual untuk uji: `php ~/public_html/cbt/bin/cleanup-video.php` (via SSH).
4. Daftarkan cron retensi (§6).
5. Smoke test satu subdomain sekolah sesuai §2.3.

---

## 8. Koneksi Terputus saat Banyak Siswa Login Bersamaan (login storm)

Gejala: saat seluruh siswa login serentak (awal ujian), koneksi sering "putus"/
hangs Padahal jaringan (internet sekolah) normal. Ini **bukan** bug jaringan —
penyebabnya di sisi server & beratnya per-request saat concurrent melonjak:

### Penyebab (diurutkan dari yang paling mungkin)

1. **Limit concurrency shared hosting** — PHP-FPM `pm.max_children` default kecil
   (sering 5), MySQL `max_user_connections` (batas per user cPanel, biasanya 20–50),
   dan Entry-Process Limit akun (CloudLinux/LVE). Saat 100+ login/menit, antrian
   request menumpuk → browser timeout → "koneksi putus". **Ini di luar kode** —
   harus dinaikkan oleh pihak hosting (lihat checklist di bawah).
2. **CSS tak pernah ter-cache (sudah difix di commit performa)** — link
   `style.css?v=...&t=<?= time() ?>` & `exam.css?...&t=<?= time() ?>` membuat URL
   berubah tiap detik → setiap navigasi siswa men-download ulang CSS penuh.
   Saat login storm, amplifikasi bandwidth & koneksi HTTP sangat besar.
   ✅ Fix: parameter `&t=time()` dihapus (cache busting cukup `?v=filemtime`).
3. **Query `information_schema` di SETIAP request (sudah difix)** — cek kolom migrasi
   (`ensureVideoColumns`, `ensureTenantThemeColumn`) berjalan tiap halaman dibuka.
   ✅ Fix: file marker `storage/.migrations/*.done` — setelah migrasi sukses sekali,
   24 jam berikutnya **nol query DB** per request (marker kedaluwarsa otomatis).
4. **Render GD berat per request di `pwa/splash.php` (sudah difix)** — splash 1080×1920
   dirender ulang tiap cache browser kedaluwarsa (5 menit) → CPU spike saat banyak
   PWA terbuka serentak. ✅ Fix: hasil GD di-cache ke file `pwa/cache/` (key = hash
   konten), GD hanya jalan saat konten berubah; `flock()` mencegah render gandakan.

### Checklist sisi hosting (minta ke hoster / atur di cPanel)

- [ ] **PHP-FPM**: naikkan `pm.max_children` (mis. 25–50 sesuai RAM; rumus:
      `max_children ≈ (RAM per PHP - 50MB) / ~30MB`). Di cPanel: *Software →
      MultiPHP* tidak memapernya → minta hoster, atau via SSH edit
      `/opt/cpanel/ea-phpXX/root/etc/php-fpm.d/www.conf`.
- [ ] **MySQL**: minta hoster naikkan `max_user_connections` untuk user DB Anda
      (batas global server tetap berlaku).
- [ ] **Entry-Process Limit / Throttling**: cPanel → *Metrics → Throttling* &
      *Resource Usage* — cek apakah limit entry-process tercapai saat login storm;
      minta hoster naikkan limitnya.
- [ ] **OPcache aktif & jumbo**: pastikan `opcache.enable=1`,
      `opcache.memory_consumption` ≥ 128, `opcache.max_accelerated_scripts` ≥ 20000.
- [ ] **LiteSpeed vs Apache**: jika host memakai LiteSpeed, sesuaikan
      `lsapi`/`lscache` (minta hoster) — efeknya sama dengan PHP-FPM.
- [ ] **Cloudflare** (§5): CDN meredam beban statis dari uplink sekolah; tetap
      bypass cache untuk route dinamis.

### Mitigasi di sisi sekolah (tanpa coding)

- Stagger awal ujian: bagi login per kelas/jam (mis. 5 menit antar angkatan) —
  antrian tak menumpuk serentak.
- Pastikan siswa membuka lewat **satu** tab (PWA atau browser) — multi-tab
  memperbanyak koneksi ganda.
