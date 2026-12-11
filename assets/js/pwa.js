/**
 * Service Worker Registration — CBT Online Student PWA
 * Menangani: instalasi app, notifikasi push, cache offline
 */
(function () {
    'use strict';

    // ── SERVICE WORKER ──────────────────────────────────────────────────
    // sw.js v4: BASE di-derivasikan dari scope (lokal /cbtonline/ vs live /),
    // aset cache SWR, halaman network-first + offline fallback, data POST/API
    // selalu network-only. Registrasi dibutuhkan agar browser menampilkan
    // prompt install aplikasi.
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register('../sw.js', { scope: '../' })
                .then(function (reg) {
                    // Update otomatis: saat SW baru terunduh, langsung activate
                    // (tanpa menunggu reload manual dua kali).
                    reg.addEventListener('updatefound', function () {
                        var nw = reg.installing;
                        if (!nw) return;
                        nw.addEventListener('statechange', function () {
                            if (nw.state === 'installed' && reg.waiting) {
                                reg.waiting.postMessage({ type: 'SKIP_WAITING' });
                            }
                        });
                    });
                    updateSwStatus(reg);
                })
                .catch(function () { /* SW gagal — halaman tetap normal */ });
        });
    }

    // ── CTA INSTALL APLIKASI ────────────────────────────────────────────
    // Android/Windows/desktop: beforeinstallprompt → tombol install native.
    // iPhone/iPad: tidak ada event → tampilkan panduan "Add to Home Screen".
    var pwaDeferred = null;
    var pwaIsIOS = /iPad|iPhone|iPod/.test(navigator.userAgent);
    var pwaDismissed = false;
    try { pwaDismissed = sessionStorage.getItem('cbt_pwa_dismissed') === '1'; } catch (e) {}

    function pwaBuildCard() {
        if (document.getElementById('pwaInstallCard')) return;
        var card = document.createElement('div');
        card.id = 'pwaInstallCard';
        card.style.cssText = 'position:fixed;bottom:16px;left:50%;transform:translateX(-50%);z-index:99998;' +
            'background:#fff;border:1px solid #E7EAF3;border-radius:14px;box-shadow:0 10px 30px rgba(16,24,40,.18);' +
            'padding:12px 14px;display:flex;align-items:center;gap:12px;max-width:94vw;flex-wrap:wrap;' +
            'font-family:Inter,system-ui,sans-serif;';

        var ico = document.createElement('img');
        ico.src = '../pwa/icon-512.png';
        ico.alt = '';
        ico.style.cssText = 'width:42px;height:42px;border-radius:10px;object-fit:cover;';

        var txt = document.createElement('div');
        txt.style.cssText = 'min-width:0;flex:1;';
        txt.innerHTML = '<div style="font-size:13px;font-weight:800;color:#111827;">Install Aplikasi CBT</div>' +
            '<div style="font-size:11px;color:#6B7280;margin-top:2px;">' +
            (pwaIsIOS
                ? 'Buka lewat menu Share, pilih "Tambah ke Home Screen" — ujian jadi seperti aplikasi.'
                : 'Jalankan ujian langsung dari home screen / desktop, seperti aplikasi asli.') +
            '</div>';

        var actions = document.createElement('div');
        actions.style.cssText = 'display:flex;gap:8px;align-items:center;flex-shrink:0;';

        var btnMain = document.createElement('button');
        btnMain.type = 'button';
        btnMain.textContent = pwaIsIOS ? 'Lihat Cara Install' : 'Install Aplikasi';
        btnMain.style.cssText = 'padding:8px 16px;border:none;border-radius:10px;background:var(--primary, #4F46E5);color:#fff;' +
            'font-size:12px;font-weight:800;cursor:pointer;box-shadow:0 4px 12px var(--primary-glow, rgba(79,70,229,.25));';

        var btnX = document.createElement('button');
        btnX.type = 'button';
        btnX.textContent = '\u00D7';
        btnX.style.cssText = 'width:30px;height:30px;border:1px solid #E7EAF3;border-radius:9px;background:#F5F6FA;' +
            'color:#6B7280;font-size:15px;cursor:pointer;';

        var guide = document.createElement('div');
        guide.style.cssText = 'display:none;width:100%;font-size:11.5px;color:#374151;line-height:1.7;padding:8px 10px;' +
            'background:#F5F7FF;border:1px solid var(--primary-soft2, #C7D2FE);border-radius:10px;';
        guide.innerHTML = '<b style="color:var(--primary, #4F46E5);">Install di iPhone / iPad:</b><br>' +
            '1. Buka situs ini di <b>Safari</b><br>' +
            '2. Ketuk tombol <b>Share</b> (kotak dengan panah ke atas) di bagian bawah<br>' +
            '3. Gulir ke bawah, pilih <b>"Tambah ke Home Screen"</b><br>' +
            '4. Ketuk <b>Install</b> — aplikasi CBT muncul di home screen 📲';

        function doInstall() {
            if (pwaIsIOS) {
                guide.style.display = guide.style.display === 'none' ? 'block' : 'none';
                return;
            }
            if (pwaDeferred) {
                pwaDeferred.prompt();
                pwaDeferred.userChoice.then(function (res) {
                    if (res && res.outcome === 'accepted') {
                        card.remove();
                    }
                }).catch(function () {});
            } else {
                guide.style.display = 'block';
                guide.innerHTML = '<b style="color:var(--primary, #4F46E5);">Kalau tombol install tidak muncul:</b><br>' +
                    'Aplikasi mungkin sudah terpasang — cari ikon CBT di home screen, ' +
                    'atau gunakan menu browser: <b>\u22EE \u2192 "Install CBT Online" / "Pasang aplikasi"</b>.';
            }
        }
        btnMain.addEventListener('click', doInstall);
        btnX.addEventListener('click', function () {
            try { sessionStorage.setItem('cbt_pwa_dismissed', '1'); } catch (e) {}
            card.remove();
        });

        actions.appendChild(btnMain);
        actions.appendChild(btnX);
        card.appendChild(ico);
        card.appendChild(txt);
        card.appendChild(actions);
        card.appendChild(guide);
        document.body.appendChild(card);
    }

    window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault();
        pwaDeferred = e;
        if (!pwaDismissed) pwaBuildCard();
    });
    // iOS: tidak ada beforeinstallprompt → tampilkan kartu dengan panduan
    if (pwaIsIOS && !pwaDismissed) {
        setTimeout(pwaBuildCard, 3500);
    }

    // ── Push notification permission (untuk pengumuman guru) ─────
    function requestNotifPermission() {
        if (!('Notification' in window)) return;
        const prefKey = 'cbt_notif_pref';
        const stored = localStorage.getItem(prefKey);
        if (stored === 'granted' || stored === 'denied') return; // sudah ditanya sebelumnya
        Notification.requestPermission().then(function (perm) {
            localStorage.setItem(prefKey, perm);
            if (perm === 'granted') showToast('Notifikasi diaktifkan');
        });
    }
    // Tampilkan tombol notifikasi setelah 5 detik (user sudah familiar)
    setTimeout(requestNotifPermission, 5000);

    // ── Update badge/install status UI ────────────────────────────
    function updateSwStatus(reg) {
        const el = document.getElementById('pwa-status');
        if (!el || !reg.active) return;
        const state = reg.installing ? 'Menginstal...' :
                      reg.waiting   ? 'Siap offline' : 'Aktif';
        el.textContent = 'PWA: ' + state;
    }

    // ── Toast notification helper ──────────────────────────────────
    function showToast(msg) {
        let t = document.getElementById('pwa-toast');
        if (!t) {
            t = document.createElement('div');
            t.id = 'pwa-toast';
            t.style.cssText = 'position:fixed;bottom:80px;left:50%;transform:translateX(-50%);' +
                              'background:#0f172a;color:#fff;padding:10px 20px;border-radius:12px;' +
                              'font-size:13px;font-weight:700;z-index:99999;box-shadow:0 4px 20px rgba(0,0,0,.3);' +
                              'transition:opacity .3s;pointer-events:none;max-width:90vw;text-align:center;';
            document.body.appendChild(t);
        }
        t.textContent = msg;
        t.style.opacity = '1';
        clearTimeout(t._timer);
        t._timer = setTimeout(function () { t.style.opacity = '0'; }, 3000);
    }
    window.__pwaToast = showToast;
})();
