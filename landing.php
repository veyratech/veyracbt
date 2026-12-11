<?php
/**
 * Landing Page Publik — Veyra CBT
 * Halaman marketing untuk sekolah calon mitra. TANPA login.
 * CTA utama: coba portal demo (tenant DEMO, seed via bin/seed-demo.php)
 * dan kontak WhatsApp helpdesk.
 */
declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
}

require_once __DIR__ . '/core/Database.php';
require_once __DIR__ . '/core/Helper.php';

$platform   = @include __DIR__ . '/config/platform.php' ?: [];
$appName    = (string)($platform['app_name'] ?? 'Veyra CBT');
$tagline    = (string)($platform['app_tagline'] ?? 'Pusat Ujian Komputer Berbasis Web Multi-Sekolah');
$helpEmail  = (string)($platform['helpdesk_email'] ?? '');
// 0857... → 628... (format wa.me)
$waRaw    = preg_replace('/\D+/', '', (string)($platform['helpdesk_phone'] ?? ''));
$waLink   = $waRaw !== '' ? 'https://wa.me/6' . ltrim($waRaw, '0') : '';
$waMsg    = rawurlencode('Halo, saya ingin menanyakan Veyra CBT untuk sekolah kami.');

// Tenant demo terpasang di server ini? (seeder: bin/seed-demo.php)
$demoTenant = null;
try {
    $demoTenant = Database::fetch("SELECT id, name, theme_color FROM tenants WHERE code = 'DEMO' AND is_active = 1");
} catch (Throwable $e) {
    $demoTenant = null;
}
$demoUrl = 'student/login.php?code=DEMO';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Veyra CBT — Platform Ujian Online & CBT Multi-Sekolah</title>
<meta name="description" content="Jalankan ujian online/CBT untuk seluruh sekolah Anda: jadwal, pengawasan webcam dengan putar ulang, nilai masuk otomatis, dan portal ber-logo sekolah (white-label). Coba demo gratis.">
<meta property="og:title" content="Veyra CBT — Ujian Online yang Rapi, Diawasi, Nilai Otomatis">
<meta property="og:description" content="Platform CBT multi-sekolah: proctoring webcam, rekap otomatis, white-label per sekolah, jalan di HP tanpa unduh. Coba portal demo sekarang.">
<meta property="og:type" content="website">
<meta property="og:image" content="pwa/icon-512.png">
<link rel="icon" href="pwa/icon-192.png?v=2">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
<style>
/* ════════════════════════════════════════════════════════════
   Veyra CBT Landing — "ruang ujian" aesthetic
   Palet: paper #F7F8FB · ink #0B1B3A · blue #0B63E5 ·
   blue-deep #084FC2 · sky #38BDF8 · ok #059669
   Tipografi: Plus Jakarta Sans (display, jarang) · Inter (body)
   · mono (data: timer, NIS, token)
   Signature: kartu ujian live (timer berjalan + soal berganti
   + strip status pengawasan) di hero.
   ════════════════════════════════════════════════════════════ */
:root{
    --paper:#F7F8FB; --ink:#0B1B3A; --ink-soft:#41546E; --ink-mut:#7A8AA0;
    --blue:#0B63E5; --blue-deep:#084FC2; --sky:#38BDF8; --ok:#059669;
    --line:#E3E8F0; --card:#FFFFFF; --dark:#0B1B3A;
    --font-body:'Inter',system-ui,-apple-system,sans-serif;
    --font-disp:'Plus Jakarta Sans',var(--font-body);
    --font-mono:ui-monospace,'SF Mono','Cascadia Mono',Consolas,monospace;
}
*{box-sizing:border-box;margin:0;padding:0;}
html{scroll-behavior:smooth;}
@media (prefers-reduced-motion:reduce){ html{scroll-behavior:auto;} }
body{background:var(--paper);color:var(--ink);font-family:var(--font-body);font-size:16px;line-height:1.65;-webkit-font-smoothing:antialiased;}
img{max-width:100%;}
a{color:var(--blue);}
.wrap{max-width:1120px;margin:0 auto;padding:0 22px;}
section{padding:72px 0;}
.eyebrow{font-size:12px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:var(--blue);margin-bottom:14px;}
h2{font-family:var(--font-disp);font-weight:800;font-size:clamp(26px,3.4vw,36px);letter-spacing:-.02em;line-height:1.2;color:var(--ink);}
.sec-sub{color:var(--ink-soft);max-width:640px;margin-top:10px;font-size:15.5px;}

/* ── NAV ── */
.nav{position:sticky;top:0;z-index:50;background:rgba(247,248,251,.86);backdrop-filter:blur(10px);border-bottom:1px solid var(--line);}
.nav-in{display:flex;align-items:center;gap:18px;height:62px;}
.brand{display:flex;align-items:center;gap:9px;font-weight:800;font-size:16.5px;font-family:var(--font-disp);color:var(--ink);text-decoration:none;letter-spacing:-.01em;}
.brand-mark{width:30px;height:30px;border-radius:8px;background:linear-gradient(135deg,var(--blue),#1E4FD8);display:flex;align-items:center;justify-content:center;color:#fff;font-size:15px;font-weight:800;}
.nav-links{display:flex;gap:22px;margin-left:14px;}
.nav-links a{font-size:13.5px;font-weight:600;color:var(--ink-soft);text-decoration:none;}
.nav-links a:hover{color:var(--blue);}
.nav .grow{flex:1;}
.btn{display:inline-flex;align-items:center;gap:8px;font-weight:700;font-size:14px;border-radius:10px;padding:10px 20px;text-decoration:none;border:1.5px solid transparent;cursor:pointer;font-family:var(--font-body);transition:transform .12s,box-shadow .12s,background .12s;}
.btn:active{transform:translateY(1px);}
.btn-primary{background:var(--blue);color:#fff;box-shadow:0 4px 14px rgba(11,99,229,.25);}
.btn-primary:hover{background:var(--blue-deep);}
.btn-ghost{background:transparent;color:var(--ink);border-color:var(--line);}
.btn-ghost:hover{border-color:var(--blue);color:var(--blue);}
.btn:focus-visible{outline:3px solid var(--sky);outline-offset:2px;}
@media (max-width:760px){ .nav-links{display:none;} }

/* ── HERO + KARTU UJIAN LIVE (signature) ── */
.hero{padding:70px 0 60px;}
.hero-grid{display:grid;grid-template-columns:1.05fr .95fr;gap:48px;align-items:center;}
.hero h1{font-family:var(--font-disp);font-weight:800;font-size:clamp(30px,4.4vw,48px);line-height:1.14;letter-spacing:-.025em;color:var(--ink);}
.hero h1 em{font-style:normal;color:var(--blue);}
.hero-sub{margin:18px 0 26px;color:var(--ink-soft);font-size:16.5px;max-width:520px;}
.hero-cta{display:flex;gap:12px;flex-wrap:wrap;align-items:center;}
.hero-note{margin-top:16px;font-size:12.5px;color:var(--ink-mut);}
.hero-note b{color:var(--ink-soft);}

/* Kartu ujian — mock yang "hidup": timer berdetak, soal berganti, status pengawasan */
.exam-card{position:relative;background:var(--card);border:1px solid var(--line);border-radius:16px;box-shadow:0 24px 60px -20px rgba(11,27,58,.22);overflow:hidden;}
.ec-top{display:flex;align-items:center;gap:10px;padding:14px 18px;border-bottom:1px solid var(--line);}
.ec-dot{width:9px;height:9px;border-radius:50%;background:var(--ok);box-shadow:0 0 0 4px rgba(5,150,105,.15);}
.ec-title{font-size:13.5px;font-weight:700;}
.ec-title small{display:block;font-weight:500;color:var(--ink-mut);font-size:11px;}
.ec-top .grow{flex:1;}
.ec-timer{font-family:var(--font-mono);font-size:14px;font-weight:700;color:var(--blue-deep);background:rgba(11,99,229,.07);border:1px solid rgba(11,99,229,.16);border-radius:8px;padding:5px 10px;letter-spacing:.04em;}
.ec-body{padding:20px 18px 6px;min-height:186px;}
.ec-qno{font-family:var(--font-mono);font-size:11px;color:var(--ink-mut);letter-spacing:.06em;margin-bottom:8px;}
.ec-q{font-size:15px;font-weight:600;line-height:1.5;min-height:44px;transition:opacity .4s;}
.ec-q.fade{opacity:0;}
.ec-opts{margin-top:14px;display:grid;gap:8px;}
.ec-opt{display:flex;align-items:center;gap:10px;font-size:13.5px;color:var(--ink-soft);border:1px solid var(--line);border-radius:9px;padding:9px 12px;background:#FBFCFE;transition:opacity .4s;}
.ec-opt.fade{opacity:0;}
.ec-opt .k{font-family:var(--font-mono);font-weight:700;font-size:11.5px;color:var(--ink-mut);width:16px;}
.ec-opt.sel{border-color:var(--blue);background:rgba(11,99,229,.06);color:var(--ink);}
.ec-opt.sel .k{color:var(--blue);}
.ec-strip{display:flex;gap:16px;padding:12px 18px;background:#FBFCFE;border-top:1px solid var(--line);font-size:12px;color:var(--ink-soft);flex-wrap:wrap;}
.ec-strip span{display:inline-flex;align-items:center;gap:6px;}
.ec-strip i{width:7px;height:7px;border-radius:50%;display:inline-block;}
.ec-strip .ok i{background:var(--ok);}
.ec-strip .warn i{background:#D97706;}
.ec-badge{position:absolute;top:-12px;right:18px;background:var(--ink);color:#fff;font-size:11px;font-weight:700;letter-spacing:.05em;padding:6px 12px;border-radius:999px;box-shadow:0 6px 16px rgba(11,27,58,.3);}
@media (max-width:860px){
    .hero-grid{grid-template-columns:1fr;}
    .exam-card{max-width:460px;}
}

/* ── STRIP KEMAMPUAN (chips jujur, bukan angka palsu) ── */
.caps{padding:26px 0;border-top:1px solid var(--line);border-bottom:1px solid var(--line);background:var(--card);}
.caps-in{display:flex;gap:28px;flex-wrap:wrap;justify-content:center;}
.caps-in div{font-size:13.5px;font-weight:600;color:var(--ink-soft);display:flex;align-items:center;gap:8px;}
.caps-in svg{flex-shrink:0;}

/* ── ALUR (4 langkah nyata — urutan membawa informasi) ── */
.steps{display:grid;grid-template-columns:repeat(4,1fr);gap:20px;margin-top:36px;counter-reset:step;}
.step{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:20px 18px;position:relative;}
.step .n{font-family:var(--font-mono);font-size:12px;font-weight:700;color:var(--blue);letter-spacing:.1em;}
.step h3{font-size:15px;font-weight:700;margin:10px 0 6px;font-family:var(--font-disp);}
.step p{font-size:13.5px;color:var(--ink-soft);line-height:1.55;}
.step .who{display:inline-block;margin-top:10px;font-size:11px;font-weight:700;color:var(--ink-mut);border:1px solid var(--line);border-radius:999px;padding:3px 10px;}
@media (max-width:900px){ .steps{grid-template-columns:repeat(2,1fr);} }
@media (max-width:540px){ .steps{grid-template-columns:1fr;} }

/* ── FITUR 3x2 ── */
.feat-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:18px;margin-top:36px;}
.feat{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:22px;}
.feat .ic{width:40px;height:40px;border-radius:10px;background:rgba(11,99,229,.08);display:flex;align-items:center;justify-content:center;color:var(--blue);margin-bottom:14px;}
.feat h3{font-size:15.5px;font-weight:700;font-family:var(--font-disp);margin-bottom:6px;}
.feat p{font-size:13.5px;color:var(--ink-soft);line-height:1.6;}
@media (max-width:900px){ .feat-grid{grid-template-columns:repeat(2,1fr);} }
@media (max-width:560px){ .feat-grid{grid-template-columns:1fr;} }

/* ── DEMO (panel gelap — kontras satu-satunya di halaman) ── */
.demo{background:var(--dark);color:#E6ECF6;position:relative;overflow:hidden;}
.demo::before{content:"";position:absolute;inset:0;background:radial-gradient(600px 300px at 85% 10%,rgba(56,189,248,.16),transparent 70%);pointer-events:none;}
.demo .wrap{position:relative;}
.demo h2{color:#fff;}
.demo .sec-sub{color:#9DAAC0;}
.demo-grid{display:grid;grid-template-columns:1.1fr .9fr;gap:44px;align-items:center;}
.cred-card{background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.12);border-radius:14px;padding:20px;}
.cred-row{display:flex;align-items:center;gap:10px;font-family:var(--font-mono);font-size:13.5px;padding:9px 0;border-bottom:1px dashed rgba(255,255,255,.12);}
.cred-row:last-of-type{border-bottom:none;}
.cred-row .lbl{color:#9DAAC0;width:86px;flex-shrink:0;font-family:var(--font-body);font-weight:600;font-size:12.5px;}
.cred-row .val{color:#fff;font-weight:700;letter-spacing:.03em;}
.cred-copy{margin-left:auto;background:rgba(255,255,255,.1);border:none;color:#CFD9EA;font-size:11px;font-weight:700;border-radius:7px;padding:5px 10px;cursor:pointer;font-family:var(--font-body);}
.cred-copy:hover{background:rgba(255,255,255,.2);}
.demo-cta{display:flex;gap:12px;margin-top:22px;flex-wrap:wrap;}
.demo .btn-primary{background:var(--sky);color:var(--dark);box-shadow:0 6px 18px rgba(56,189,248,.25);}
.demo .btn-primary:hover{background:#5BC6F8;}
.demo .btn-ghost{color:#E6ECF6;border-color:rgba(255,255,255,.25);}
.demo .btn-ghost:hover{border-color:var(--sky);color:var(--sky);}
.demo-warn{margin-top:18px;font-size:12.5px;color:#9DAAC0;}
.demo-off{margin-top:22px;font-size:13px;color:#F5C6C6;background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.3);border-radius:10px;padding:12px 16px;}
@media (max-width:860px){ .demo-grid{grid-template-columns:1fr;} }

/* ── PAKET ── */
.pk-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:18px;margin-top:36px;}
.pk{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:26px 22px;display:flex;flex-direction:column;position:relative;}
.pk.hot{border-color:var(--blue);box-shadow:0 14px 40px -14px rgba(11,99,229,.35);}
.pk .tag{position:absolute;top:-11px;left:22px;background:var(--blue);color:#fff;font-size:10.5px;font-weight:800;letter-spacing:.08em;border-radius:999px;padding:4px 12px;}
.pk h3{font-family:var(--font-disp);font-size:17px;font-weight:800;}
.pk .per{font-size:12.5px;color:var(--ink-mut);margin:4px 0 16px;}
.pk ul{list-style:none;display:grid;gap:8px;margin-bottom:22px;flex:1;}
.pk li{font-size:13.5px;color:var(--ink-soft);display:flex;gap:8px;align-items:flex-start;}
.pk li svg{flex-shrink:0;margin-top:3px;}
.pk li b{color:var(--ink);}
@media (max-width:860px){ .pk-grid{grid-template-columns:1fr;max-width:420px;margin-left:auto;margin-right:auto;} }

/* ── FAQ ── */
.faq{max-width:760px;margin:36px auto 0;}
.faq details{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:16px 20px;margin-bottom:10px;}
.faq summary{font-weight:700;font-size:14.5px;cursor:pointer;list-style:none;display:flex;justify-content:space-between;align-items:center;gap:12px;font-family:var(--font-disp);}
.faq summary::-webkit-details-marker{display:none;}
.faq summary::after{content:"+";font-size:20px;color:var(--blue);font-weight:400;}
.faq details[open] summary::after{content:"–";}
.faq p{margin-top:10px;font-size:13.5px;color:var(--ink-soft);line-height:1.65;}

/* ── CTA AKHIR + FOOTER ── */
.cta-final{background:linear-gradient(135deg,var(--blue) 0%,#084FC2 70%,#072E8F 100%);color:#fff;text-align:center;border-radius:20px;padding:56px 30px;position:relative;overflow:hidden;}
.cta-final::before{content:"";position:absolute;inset:0;background:radial-gradient(500px 240px at 50% 0%,rgba(56,189,248,.35),transparent 70%);}
.cta-final .wrap{position:relative;}
.cta-final h2{color:#fff;max-width:560px;margin:0 auto 12px;}
.cta-final p{color:rgba(255,255,255,.85);font-size:15px;max-width:520px;margin:0 auto 26px;}
.cta-final .btn-light{background:#fff;color:var(--ink);font-weight:800;}
.cta-final .btn-light:hover{background:var(--sky);color:var(--dark);}
footer{padding:44px 0 60px;}
.foot-in{display:flex;justify-content:space-between;gap:20px;flex-wrap:wrap;align-items:flex-start;font-size:13px;color:var(--ink-mut);}
.foot-in .brand{font-size:15px;}
.foot-in a{color:var(--ink-soft);text-decoration:none;font-weight:600;}
.foot-in a:hover{color:var(--blue);}

/* ── Reveal saat scroll (diam bila reduced-motion) ── */
.rv{opacity:0;transform:translateY(14px);transition:opacity .5s ease,transform .5s ease;}
.rv.on{opacity:1;transform:none;}
@media (prefers-reduced-motion:reduce){ .rv{opacity:1;transform:none;transition:none;} }
</style>
</head>
<body>

<!-- ═══ NAV ═══ -->
<nav class="nav">
    <div class="wrap nav-in">
        <a class="brand" href="index.php"><span class="brand-mark">V</span>Veyra&nbsp;CBT</a>
        <div class="nav-links">
            <a href="#alur">Alur</a>
            <a href="#fitur">Fitur</a>
            <a href="#paket">Paket</a>
            <a href="#demo">Demo</a>
            <a href="#faq">FAQ</a>
        </div>
        <div class="grow"></div>
        <a class="btn btn-primary" href="<?= $demoUrl ?>" target="_blank" rel="noopener">Coba Demo</a>
    </div>
</nav>

<!-- ═══ HERO + KARTU UJIAN LIVE ═══ -->
<header class="hero">
    <div class="wrap hero-grid">
        <div>
            <div class="eyebrow">Platform Ujian Online · Multi-Sekolah</div>
            <h1>Ujian yang <em>rapi</em>, diawasi, dan nilai masuknya <em>otomatis</em>.</h1>
            <p class="hero-sub">
                Veyra CBT menjalankan ujian computer-based untuk seluruh sekolah Anda:
                jadwal per kelas, pengawasan webcam dengan putar ulang, anti-curang,
                dan rekap nilai langsung — tanpa unduh apa pun di perangkat siswa.
            </p>
            <div class="hero-cta">
                <a class="btn btn-primary" href="#demo">Coba Portal Demo <span aria-hidden="true">→</span></a>
                <?php if ($waLink !== ''): ?>
                <a class="btn btn-ghost" href="<?= $waLink ?>?text=<?= $waMsg ?>" target="_blank" rel="noopener">Tanya via WhatsApp</a>
                <?php endif; ?>
            </div>
            <p class="hero-note">Berlangsung di browser HP maupun PC · <b>opsional</b> dipasang sebagai aplikasi (PWA)</p>
        </div>

        <!-- Signature: kartu ujian yang "hidup" -->
        <div class="exam-card" aria-label="Pratinjau tampilan ujian">
            <span class="ec-badge">RUANG UJIAN · LANGSUNG</span>
            <div class="ec-top">
                <span class="ec-dot" aria-hidden="true"></span>
                <div class="ec-title">Try-Out TIK — 25 soal<small>Kelas XII RPL · Token UJIAN-25</small></div>
                <div class="grow"></div>
                <div class="ec-timer" id="ecTimer">47:12</div>
            </div>
            <div class="ec-body">
                <div class="ec-qno" id="ecQno">SOAL 7 / 25</div>
                <div class="ec-q" id="ecQ">Kode status HTTP yang menyatakan halaman tidak ditemukan adalah…</div>
                <div class="ec-opts" id="ecOpts">
                    <div class="ec-opt sel"><span class="k">A</span> 200 OK</div>
                    <div class="ec-opt"><span class="k">B</span> 404 Not Found</div>
                    <div class="ec-opt"><span class="k">C</span> 500 Server Error</div>
                    <div class="ec-opt"><span class="k">D</span> 301 Moved</div>
                </div>
            </div>
            <div class="ec-strip">
                <span class="ok"><i></i>Webcam pengawas aktif</span>
                <span class="warn"><i></i>Beralih tab 0 / 3</span>
                <span class="ok"><i></i>Simpan otomatis tiap jawaban</span>
            </div>
        </div>
    </div>
</header>

<!-- ═══ STRIP KEMAMPUAN ═══ -->
<div class="caps">
    <div class="wrap caps-in">
        <div><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#0B63E5" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>Nilai masuk otomatis, rekap per kelas &amp; sekolah</div>
        <div><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#0B63E5" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>Rekaman pengawasan bisa di-putar ulang</div>
        <div><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#0B63E5" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>Portal ber-logo &amp; berwarna sekolah (white-label)</div>
        <div><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#0B63E5" stroke-width="2.4"><polyline points="20 6 9 17 4 12"/></svg>Jalan di HP tanpa unduh aplikasi</div>
    </div>
</div>

<!-- ═══ ALUR ═══ -->
<section id="alur">
    <div class="wrap">
        <div class="rv">
            <div class="eyebrow">Alur kerja</div>
            <h2>Empat langkah dari jadwal sampai nilai terkumpul.</h2>
            <p class="sec-sub">Yang menyiapkan hanya panitia; siswa tinggal masuk, mengerjakan, dan selesai. Urutannya memang seperti itu.</p>
        </div>
        <div class="steps">
            <div class="step rv"><div class="n">01</div><h3>Daftarkan sekolah</h3><p>Mitra Veyra mendaftarkan sekolah Anda: logo, warna portal, kuota siswa, dan subdomain sekolah.</p><span class="who">Panitia Veyra</span></div>
            <div class="step rv"><div class="n">02</div><h3>Jadwalkan ujian</h3><p>Guru membuat bank soal, menetapkan kelas, durasi, dan token. Opsional: pembukaan bertahap agar tidak serentak.</p><span class="who">Guru</span></div>
            <div class="step rv"><div class="n">03</div><h3>Siswa mengerjakan</h3><p>Diawasi webcam, anti-pindah tab, dan auto-save setiap jawaban. Jaringan putus? Jawaban aman, lanjut lagi.</p><span class="who">Siswa</span></div>
            <div class="step rv"><div class="n">04</div><h3>Nilai terkumpul</h3><p>PG &amp; pilihan dinilai otomatis; esai dinilai guru. Rekap per kelas, kartu nilai, dan putar ulang rekaman bila perlu.</p><span class="who">Guru / Panitia</span></div>
        </div>
    </div>
</section>

<!-- ═══ FITUR ═══ -->
<section id="fitur" style="background:var(--card);border-top:1px solid var(--line);border-bottom:1px solid var(--line);">
    <div class="wrap">
        <div class="rv">
            <div class="eyebrow">Fitur</div>
            <h2>Dibangun untuk sekolah, bukan untuk developer.</h2>
            <p class="sec-sub">Semuanya berjalan dari browser — guru dan siswa tidak perlu menginstal apa pun.</p>
        </div>
        <div class="feat-grid">
            <div class="feat rv">
                <div class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="M21 15l-5-5L5 21"/></svg></div>
                <h3>White-label per sekolah</h3>
                <p>Logo, nama, warna, dan subdomain sendiri. Portal siswa, halaman login, dan aplikasi PWA terasa milik sekolah — bukan milik penyedia.</p>
            </div>
            <div class="feat rv">
                <div class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3l8 4v5c0 5-3.5 8-8 9-4.5-1-8-4-8-9V7l8-4z"/><path d="M9 12l2 2 4-4"/></svg></div>
                <h3>Anti-curang bawaan</h3>
                <p>Deteksi pindah tab/layar dengan toleransi pelanggaran, paksa layar penuh, blokir devtools &amp; salin-tempel, dan catat setiap kejadian ke log pengawasan.</p>
            </div>
            <div class="feat rv">
                <div class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="10" r="6"/><path d="M12 10l3-3"/><path d="M8 16l-1 6 5-3 5 3-1-6"/></svg></div>
                <h3>Rekaman pengawasan</h3>
                <p>Webcam siswa direkam otomatis (opsional per ujian) dan bisa di-putar ulang pengawas. Rekaman disimpan 7 hari sesuai prinsip privasi, lalu dibersihkan otomatis.</p>
            </div>
            <div class="feat rv">
                <div class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 19V5m0 14h16M8 15l3-4 3 2 4-6"/></svg></div>
                <h3>Rekap nilai otomatis</h3>
                <p>Pilihan ganda &amp; benar-salah dinilai detik itu juga. Esai antre untuk dinilai guru. Kartu nilai dan rekap per kelas siap diekspor.</p>
            </div>
            <div class="feat rv">
                <div class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="6" y="2" width="12" height="20" rx="2.5"/><line x1="10" y1="18" x2="14" y2="18"/></svg></div>
                <h3>Jalan di HP, tanpa unduh</h3>
                <p>Portal berupa PWA: bisa dipasang ke layar beranda seperti aplikasi, tetap ringan, dan tetap memakai jaringan sekolah yang ada.</p>
            </div>
            <div class="feat rv">
                <div class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3.5 3 14 0 18M12 3c-3 3.5-3 14 0 18"/></svg></div>
                <h3>Terhubung ekosistem Veyra</h3>
                <p>Integrasi SSO dengan Veyra Educate dan Veyra Presisi — satu login untuk siswa dan guru, data sekolah tidak perlu diinput ulang.</p>
            </div>
        </div>
    </div>
</section>

<!-- ═══ DEMO ═══ -->
<section id="demo" class="demo">
    <div class="wrap demo-grid">
        <div class="rv">
            <div class="eyebrow" style="color:var(--sky);">Coba sendiri</div>
            <h2>Masuk portal demo dalam 1 menit.</h2>
            <p class="sec-sub">
                Kami menyiapkan sekolah demo lengkap: jadwal ujian, bank soal,
                dan akun siswa. Kerjakan try-out 15 menitnya, lihat nilai masuk
                otomatis, dan rasakan alurnya dari sisi siswa.
            </p>
            <?php if ($demoTenant): ?>
            <div class="demo-cta">
                <a class="btn btn-primary" href="<?= $demoUrl ?>" target="_blank" rel="noopener">Buka Portal Demo <span aria-hidden="true">→</span></a>
            </div>
            <p class="demo-warn">Data demo terpisah dari sekolah manapun dan bisa diulang kapan saja. Token ujian: <b style="color:#fff;font-family:var(--font-mono);">DEMO123</b></p>
            <?php else: ?>
            <div class="demo-off">
                <b>Demo belum dipasang di server ini.</b><br>
                Hubungi tim Veyra untuk mengaktifkan portal demo — atau bagi Anda pengelola: jalankan
                <code style="font-family:var(--font-mono);background:rgba(255,255,255,.1);padding:2px 6px;border-radius:5px;">php bin/seed-demo.php</code> di server.
            </div>
            <?php endif; ?>
        </div>

        <?php if ($demoTenant): ?>
        <div class="rv">
            <div class="cred-card">
                <div class="cred-row">
                    <span class="lbl">NIS demo</span>
                    <span class="val" id="cNis">demo2026</span>
                    <button class="cred-copy" data-copy="demo2026">Salin</button>
                </div>
                <div class="cred-row">
                    <span class="lbl">Sandi</span>
                    <span class="val" id="cPass">demo123</span>
                    <button class="cred-copy" data-copy="demo123">Salin</button>
                </div>
                <div class="cred-row">
                    <span class="lbl">Token ujian</span>
                    <span class="val">DEMO123</span>
                    <button class="cred-copy" data-copy="DEMO123">Salin</button>
                </div>
                <div class="cred-row">
                    <span class="lbl">Admin demo</span>
                    <span class="val">demo_admin / Veyra#2026</span>
                    <button class="cred-copy" data-copy="demo_admin">Salin</button>
                </div>
                <p style="font-size:11.5px;color:#9DAAC0;margin-top:14px;line-height:1.6;">
                    Masuk lewat portal demo di atas → dashboard siswa → klik "Try-Out Demo".
                    Setelah selesai, nilai langsung tampil dan tercatat di riwayat.
                </p>
            </div>
        </div>
        <?php endif; ?>
    </div>
</section>

<!-- ═══ PAKET ═══ -->
<section id="paket">
    <div class="wrap">
        <div class="rv">
            <div class="eyebrow">Paket</div>
            <h2>Pilih yang sesuai skala sekolah Anda.</h2>
            <p class="sec-sub">Semua paket termasuk portal white-label, pengawasan, dan dukungan. Kuota dapat ditingkatkan sewaktu-waktu.</p>
        </div>
        <div class="pk-grid">
            <div class="pk rv">
                <h3>Semester</h3>
                <div class="per">Untuk 6 bulan · mulai dari ujian semester</div>
                <ul>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span><b>250 siswa</b> · 10 guru</span></li>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span>Bank soal tak terbatas</span></li>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span>Proctoring standar (webcam + anti-curang)</span></li>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span>Portal white-label + PWA</span></li>
                </ul>
                <a class="btn btn-ghost" href="<?= $waLink ?>?text=<?= rawurlencode('Halo, saya ingin Paket Semester Veyra CBT untuk sekolah kami.') ?>" target="_blank" rel="noopener" style="justify-content:center;">Pilih Semester</a>
            </div>
            <div class="pk hot rv">
                <span class="tag">PALING POPULER</span>
                <h3>1 Tahun Penuh</h3>
                <div class="per">Untuk 12 bulan · seluruh kegiatan ujian tahunan</div>
                <ul>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span><b>750 siswa</b> · guru tak terbatas</span></li>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span>Proctoring lengkap + putar ulang rekaman</span></li>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span>Cetak kartu nilai aktif</span></li>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span>Prioritas dukungan &amp; setup</span></li>
                </ul>
                <a class="btn btn-primary" href="<?= $waLink ?>?text=<?= rawurlencode('Halo, saya ingin Paket 1 Tahun Penuh Veyra CBT untuk sekolah kami.') ?>" target="_blank" rel="noopener" style="justify-content:center;">Pilih 1 Tahun</a>
            </div>
            <div class="pk rv">
                <h3>Super</h3>
                <div class="per">Untuk 12 bulan · sekolah besar / multi-cabang</div>
                <ul>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span><b>Siswa &amp; guru tak terbatas</b></span></li>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span>Full proctoring + prioritas respons</span></li>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span>Domain kustom sekolah (CNAME)</span></li>
                    <li><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg><span>Sesi onboarding &amp; pelatihan panitia</span></li>
                </ul>
                <a class="btn btn-ghost" href="<?= $waLink ?>?text=<?= rawurlencode('Halo, saya ingin Paket Super Veyra CBT untuk sekolah kami.') ?>" target="_blank" rel="noopener" style="justify-content:center;">Pilih Super</a>
            </div>
        </div>
    </div>
</section>

<!-- ═══ FAQ ═══ -->
<section id="faq" style="padding-top:40px;">
    <div class="wrap">
        <div class="rv" style="text-align:center;">
            <div class="eyebrow">Pertanyaan umum</div>
            <h2>Yang paling sering ditanyakan sekolah.</h2>
        </div>
        <div class="faq">
            <details class="rv">
                <summary>Apakah siswa harus menginstal aplikasi?</summary>
                <p>Tidak. Ujian berjalan di browser HP maupun PC. Jika ingin lebih cepat, portal bisa dipasang ke layar beranda sebagai aplikasi (PWA) — tetap tanpa unduh file installer.</p>
            </details>
            <details class="rv">
                <summary>Bagaimana kalau jaringan sekolah sedang lemot atau putus?</summary>
                <p>Jawaban siswa di-simpan otomatis ke server setiap ketik (auto-save) dan browser. Saat jaringan pulih, pengerjaan lanjut dari titik yang sama. Timer ujian tetap berjalan jujur di sisi server.</p>
            </details>
            <details class="rv">
                <summary>Apakah rekaman webcam siswa disimpan selamanya?</summary>
                <p>Tidak. Rekaman pengawasan disimpan maksimal 7 hari lalu dibersihkan otomatis (sesuai prinsip perlindungan data pribadi). Fitur ini juga bisa dimatikan per ujian bila sekolah memilih tanpa rekaman.</p>
            </details>
            <details class="rv">
                <summary>Bisakah portal memakai logo dan warna sekolah sendiri?</summary>
                <p>Bisa. Setiap sekolah mendapat portal white-label: logo, nama, warna, dan subdomain sendiri — sampai ke ikon dan aplikasi PWA-nya. Sekolah paket Super juga bisa memakai domain sekolah sendiri.</p>
            </details>
            <details class="rv">
                <summary>Berapa banyak siswa yang bisa ujian bersamaan?</summary>
                <p>Tergantung paket (250 / 750 / tak terbatas). Untuk ujian besar, panitia bisa memakai pembukaan bertahap agar lonjakan akses tersebar, dan kami membantu penyetelan server sebelum hari-H.</p>
            </details>
        </div>
    </div>
</section>

<!-- ═══ CTA AKHIR ═══ -->
<section style="padding-top:0;">
    <div class="wrap">
        <div class="cta-final rv">
            <h2>Mau lihat sekolah Anda di sini?</h2>
            <p>Coba demo dulu, atau langsung konsultasi — kami bantu dari pendaftaran sekolah sampai ujian pertama berjalan.</p>
            <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap;">
                <a class="btn btn-light" href="<?= $demoUrl ?>" target="_blank" rel="noopener">Coba Portal Demo</a>
                <?php if ($waLink !== ''): ?>
                <a class="btn btn-ghost" style="border-color:rgba(255,255,255,.4);color:#fff;" href="<?= $waLink ?>?text=<?= $waMsg ?>" target="_blank" rel="noopener">Konsultasi WhatsApp</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<!-- ═══ FOOTER ═══ -->
<footer>
    <div class="wrap foot-in">
        <div>
            <a class="brand" href="index.php"><span class="brand-mark">V</span>Veyra&nbsp;CBT</a>
            <div style="margin-top:8px;"><?= htmlspecialchars($tagline) ?> · <?= date('Y') ?></div>
        </div>
        <div>
            <?php if ($waLink !== ''): ?><a href="<?= $waLink ?>" target="_blank" rel="noopener">WhatsApp Helpdesk</a><?php endif; ?>
            <?php if ($helpEmail !== ''): ?> · <a href="mailto:<?= htmlspecialchars($helpEmail) ?>"><?= htmlspecialchars($helpEmail) ?></a><?php endif; ?>
            <div style="margin-top:6px;"><a href="index.php">Masuk ke Portal Ujian</a></div>
        </div>
    </div>
</footer>

<script>
(function () {
    'use strict';
    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* ── Kartu ujian live: timer berdetak + soal berganti (mock, bukan data nyata) ── */
    var timer = document.getElementById('ecTimer');
    var left = 47 * 60 + 12;
    if (timer && !reduced) {
        setInterval(function () {
            left = Math.max(0, left - 1);
            var m = Math.floor(left / 60), s = left % 60;
            timer.textContent = (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
        }, 1000);
    }
    var qs = [
        { no: 7, q: 'Kode status HTTP yang menyatakan halaman tidak ditemukan adalah…', opts: ['200 OK', '404 Not Found', '500 Server Error', '301 Moved'], sel: 0 },
        { no: 8, q: 'Perangkat CSS untuk memusatkan elemen block secara horizontal…', opts: ['float: center', 'margin: auto', 'align: middle', 'center: true'], sel: 1 },
        { no: 9, q: 'Perintah SQL untuk mengambil data dari tabel adalah…', opts: ['GET', 'SELECT', 'FETCH', 'PULL'], sel: 1 }
    ];
    var qEl = document.getElementById('ecQ'),
        qNo = document.getElementById('ecQno'),
        oBox = document.getElementById('ecOpts');
    if (qEl && oBox && !reduced) {
        var qi = 0;
        setInterval(function () {
            qi = (qi + 1) % qs.length;
            qEl.classList.add('fade');
            oBox.querySelectorAll('.ec-opt').forEach(function (o) { o.classList.add('fade'); });
            setTimeout(function () {
                var q = qs[qi];
                qNo.textContent = 'SOAL ' + q.no + ' / 25';
                qEl.textContent = q.q;
                oBox.innerHTML = q.opts.map(function (o, i) {
                    return '<div class="ec-opt' + (i === q.sel ? ' sel' : '') + '"><span class="k">' + 'ABCD'[i] + '</span> ' + o + '</div>';
                }).join('');
                qEl.classList.remove('fade');
                oBox.querySelectorAll('.ec-opt').forEach(function (o) { o.classList.remove('fade'); });
            }, 420);
        }, 6000);
    }

    /* ── Salin kredensial demo ── */
    document.querySelectorAll('.cred-copy').forEach(function (b) {
        b.addEventListener('click', function () {
            var v = b.getAttribute('data-copy');
            function done() { b.textContent = 'Tersalin ✓'; setTimeout(function () { b.textContent = 'Salin'; }, 1800); }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(v).then(done, done);
            } else {
                var t = document.createElement('textarea');
                t.value = v; document.body.appendChild(t); t.select();
                document.execCommand('copy'); document.body.removeChild(t); done();
            }
        });
    });

    /* ── Reveal saat scroll ── */
    if (!reduced && 'IntersectionObserver' in window) {
        var io = new IntersectionObserver(function (es) {
            es.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add('on'); io.unobserve(e.target); } });
        }, { threshold: 0.12 });
        document.querySelectorAll('.rv').forEach(function (el) { io.observe(el); });
    } else {
        document.querySelectorAll('.rv').forEach(function (el) { el.classList.add('on'); });
    }
})();
</script>
</body>
</html>
