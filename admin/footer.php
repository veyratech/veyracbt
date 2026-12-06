    </main>
</div>

<script>
// Auto dismiss flash alerts or common modal behaviors
document.querySelectorAll('[data-close-modal]').forEach(b => {
    b.addEventListener('click', (e) => {
        const modal = b.closest('.modal-backdrop');
        if (modal) modal.classList.remove('show');
    });
});
document.querySelectorAll('.modal-backdrop').forEach(m => {
    m.addEventListener('click', (e) => {
        if (e.target === m && !e.target.querySelector('form')) m.classList.remove('show');
    });
});
document.querySelectorAll('.modal-backdrop form').forEach(f => {
    if (f.hasAttribute('data-no-fetch')) return;
    f.addEventListener('submit', (e) => {
        e.preventDefault();
        // Refresh session keep-alive sebelum async submit
        new Image().src = '../api/ping.php?_=' + Date.now();
        const action = f.getAttribute('action');
        const url = action
            ? new URL(action, window.location.href)
            : new URL(window.location.href);
        const method = (f.method || 'GET').toUpperCase();
        const formData = new FormData(f);
        const fullUrl = url.toString();
        const btn = f.querySelector('button[type="submit"]');
        const origBtnText = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = 'Memproses...'; }
        console.log('[CBT] Modal submit →', fullUrl, 'csrf=' + (!!formData.get('_csrf')), 'file=' + (formData.get('csv_file')?.name || 'none'));
        // PENTING: jangan set header Content-Type manual. Body FormData
        // di-serialisasi browser sebagai multipart/form-data (+boundary).
        // Kalau dipaksa "application/x-www-form-urlencoded", PHP memilih
        // parser urlencoded untuk body multipart → $_POST jadi KOSONG →
        // verifyCsrf gagal (post_has=NO) → 403. Biarkan browser set header.
        fetch(fullUrl, { method, body: formData, credentials: 'same-origin' })
            .then(r => {
                console.log('[CBT] Modal response status=' + r.status);
                const loc = r.headers.get('Location');
                if (r.ok && loc) {
                    window.location.replace(loc);
                } else if (r.ok) {
                    window.location.reload();
                } else if (r.status === 403) {
                    // 403 CSRF = form ter-render dari sesi lama (idle timeout, logout,
                    // atau login ulang SSO mengubah/membuang sesi). Token form sudah
                    // tidak valid — reload untuk mengambil token segar, tampilkan
                    // notice + diagnostik server, dan JANGAN alert (halaman sedang pergi).
                    return r.text().then(txt => {
                        console.error('[CBT CSRF 403] ' + txt);
                        if (/CSRF-403/i.test(txt)) {
                            var m = txt.match(/\[CSRF-403[^\]]*\]/);
                            try {
                                sessionStorage.setItem('__cbt_csrf_notice__', '1');
                                if (m) sessionStorage.setItem('__cbt_csrf_diag__', m[0]);
                            } catch (err) {}
                            window.location.reload();
                            return;
                        }
                        Promise.reject(new Error("HTTP " + r.status + ': ' + txt.substring(0, 300)));
                    });
                } else {
                    return r.text().then(txt => Promise.reject(new Error("HTTP " + r.status + ': ' + txt.substring(0, 200))));
                }
            })
            .catch(function(err) {
                console.error('[CBT] Modal submit error:', err);
                alert('Permintaan gagal, silakan coba lagi.\n' + err.message);
                if (btn) { btn.disabled = false; btn.textContent = origBtnText; }
            });
    }, true);
});
console.log('[CBT] Modal submit handlers attached to ' + document.querySelectorAll('.modal-backdrop form').length + ' forms');

// Notice sekali: jika halaman ini hasil auto-reload karena 403 CSRF
// (sesi berubah saat form terbuka), beri tahu user bahwa data form hilang,
// plus detail diagnostik server (kalau ada) agar mudah dilaporkan.
(function () {
    var KEY = '__cbt_csrf_notice__';
    var show = false;
    var diag = '';
    try {
        show = sessionStorage.getItem(KEY) === '1';
        sessionStorage.removeItem(KEY);
        diag = sessionStorage.getItem('__cbt_csrf_diag__') || '';
        sessionStorage.removeItem('__cbt_csrf_diag__');
    } catch (e) {}
    if (!show) return;
    var d = document.createElement('div');
    d.setAttribute('role', 'alert');
    d.style.cssText = 'position:fixed;top:14px;left:50%;transform:translateX(-50%);z-index:99999;background:#fef3c7;border:1px solid #f59e0b;color:#92400e;padding:10px 16px;border-radius:10px;font-size:13px;font-weight:600;box-shadow:0 8px 24px rgba(0,0,0,.12);max-width:90vw;text-align:center;white-space:pre-line;';
    d.textContent = '⚠️ Sesi Anda diperbarui (idle timeout / masuk ulang). Data form sebelumnya tidak tersimpan — silakan ulangi.' + (diag ? '\n\n' + diag : '');
    var attach = function () {
        document.body.appendChild(d);
        setTimeout(function () { d.remove(); }, 20000);
    };
    if (document.body) attach();
    else document.addEventListener('DOMContentLoaded', attach);
})();

// Toggle mode gelap / terang (tersimpan di localStorage)
(function () {
    var btn = document.getElementById('themeToggle');
    if (!btn) return;
    btn.addEventListener('click', function () {
        var root = document.documentElement;
        var next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
        root.setAttribute('data-theme', next);
        try { localStorage.setItem('cbt_theme', next); } catch (e) {}
    });
})();

// Dropdown notifikasi & menu user (delegasi aman)
(function () {
    if (typeof window.toggleFanDropdown === 'function') {
        return; // Sudah ditangani secara responsif di header.php
    }
    function bindToggle(btnId, menuId) {
        var btn = document.getElementById(btnId);
        var menu = document.getElementById(menuId);
        if (!btn || !menu) return;
        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            document.querySelectorAll('.dropdown-menu.show').forEach(function (m) {
                if (m !== menu) m.classList.remove('show');
            });
            menu.classList.toggle('show');
        });
    }
    bindToggle('notifBell', 'notifMenu');
    bindToggle('userPillBtn', 'userMenu');
    document.addEventListener('click', function (e) {
        if (!e.target.closest('.dropdown-wrap')) {
            document.querySelectorAll('.dropdown-menu.show').forEach(function (m) {
                m.classList.remove('show');
            });
        }
    });
})();

// Session timeout: ping every 60s, warn 2 min before logout
(function () {
    var timeout = parseInt('<?= Auth::getTimeout() ?>') * 1000;
    var warnBefore = parseInt('<?= Auth::getWarningBefore() ?>') * 1000;
    var lastActivity = <?= (int)($_SESSION['last_activity'] ?? time()) ?>;
    var warned = false;
    var modal = document.getElementById('idleTimeoutModal');
    var countdownEl = document.getElementById('idleCountdown');

    function ping() {
        // Gunakan Image beacon, bukan fetch, agar tidak men-trigger ERR_INTERNET_DISCONNECTED
        // palsu di Chrome saat DevTools buka/tutup (Chromium compositor glitch).
        new Image().src = '../api/ping.php?_=' + Date.now();
        if (typeof navigator.sendBeacon === 'function') {
            try { navigator.sendBeacon('../api/ping.php'); } catch (e) {}
        }
    }

    setInterval(ping, 60000);

    document.addEventListener('mousemove', function () { lastActivity = Math.floor(Date.now() / 1000); warned = false; if (modal) modal.style.display = 'none'; });
    document.addEventListener('keydown', function () { lastActivity = Math.floor(Date.now() / 1000); warned = false; if (modal) modal.style.display = 'none'; });
    document.addEventListener('click', function () { lastActivity = Math.floor(Date.now() / 1000); warned = false; if (modal) modal.style.display = 'none'; });

    setInterval(function () {
        var elapsed = Math.floor(Date.now() / 1000) - lastActivity;
        var remaining = timeout - elapsed * 1000;
        var warnThreshold = timeout - warnBefore;
        if (elapsed * 1000 >= warnThreshold && !warned) {
            warned = true;
            if (modal) {
                modal.style.display = 'flex';
                var secsLeft = Math.ceil((remaining) / 1000);
                if (countdownEl) countdownEl.textContent = Math.max(1, Math.ceil(secsLeft / 60));
            }
        }
        if (elapsed * 1000 >= timeout) {
            window.location.href = '../logout.php';
        }
    }, 10000);
})();

// ── Page Transition: fade out → navigate → fade in on next load ──
(function () {
    var transitioning = false;
    var mainEl = document.querySelector('.fan-main-content');

    function startExit() {
        if (!mainEl || transitioning) return;
        transitioning = true;
        mainEl.style.animation = 'none';          // break any enter animation
        mainEl.offsetHeight;                       // force reflow
        mainEl.style.opacity = '0';
        mainEl.style.transform = 'translateY(6px)';
        mainEl.style.transition = 'opacity .2s ease, transform .2s ease';
        setTimeout(function () { transitioning = false; }, 220);
    }

    document.addEventListener('click', function (e) {
        var link = e.target.closest('a[href]');
        if (!link || !mainEl) return;
        var href = link.getAttribute('href');
        // Hanya tangani link internal yang bukan modal / target="_blank" / download / hash-only
        if (link.hasAttribute('target') || link.hasAttribute('download') || !href || href.startsWith('#') || href.startsWith('javascript:') || href.startsWith('mailto:')) return;
        // Abaikan jika klik di dalam form atau tombol aksi halaman ini
        if (link.closest('form') || link.closest('.modal-backdrop')) return;
        e.preventDefault();
        startExit();
        setTimeout(function () { window.location.href = href; }, 230);
    });
})();
</script>

</body>
</html>
