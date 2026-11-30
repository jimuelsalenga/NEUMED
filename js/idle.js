/* Signs the user out after a period of inactivity, with a warning first.
   Settings come from window.NEUMED (written by includes/app_foot.php):
     idleTimeout  seconds of inactivity before sign-out
     idleWarn     seconds before sign-out to show the warning
     csrf         token for the "stay signed in" request
   A page can opt out by adding the attribute  data-no-idle  to <body>
   (useful for the Medical ID screen, which stays open while shown to a professor). */
(function () {
    var cfg = window.NEUMED || {};
    if (!cfg.idleTimeout) return;

    var TIMEOUT = cfg.idleTimeout * 1000;
    var WARN = (cfg.idleWarn || 60) * 1000;
    var KEY = 'neumed-last-active';
    var PING_EVERY = 60 * 1000;

    var last = Date.now();
    var lastPing = Date.now();
    var overlay = null;

    function stored() {
        try { return parseInt(localStorage.getItem(KEY) || '0', 10) || 0; } catch (e) { return 0; }
    }
    function remember(t) {
        try { localStorage.setItem(KEY, String(t)); } catch (e) {}
    }
    function exempt() { return document.body && document.body.hasAttribute('data-no-idle'); }

    // Ask the server to count this as activity (otherwise the server would sign us out while we scroll)
    function ping() {
        lastPing = Date.now();
        var fd = new FormData();
        fd.append('act', 'extend');
        fd.append('csrf', cfg.csrf || '');
        return fetch('session_ping.php', { method: 'POST', body: fd, credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) {
                if (r.status === 401) { logout(); return false; }
                return r.ok;
            })
            .catch(function () { return false; });
    }

    function logout() { window.location.href = 'logout.php?timeout=1'; }

    function activity() {
        if (overlay) return; // while the warning shows, only the buttons count
        var now = Date.now();
        if (now - last < 1000) return;
        last = now;
        remember(now);
        if (now - lastPing > PING_EVERY) ping();
    }

    ['pointerdown', 'keydown', 'touchstart', 'scroll', 'mousemove'].forEach(function (ev) {
        window.addEventListener(ev, activity, { passive: true });
    });

    // ----- warning dialog -----
    var css = document.createElement('style');
    css.textContent =
        '.neu-idle{position:fixed;inset:0;z-index:3000;display:flex;align-items:center;justify-content:center;padding:24px;background:rgba(6,30,16,.6);-webkit-backdrop-filter:blur(6px);backdrop-filter:blur(6px)}' +
        '.neu-idle .box{width:100%;max-width:340px;text-align:center;padding:28px 22px;border-radius:26px;background:var(--surface,#fff);color:var(--text,#10231a);box-shadow:0 24px 60px rgba(0,0,0,.35);animation:neuIdleIn .35s cubic-bezier(.2,1.2,.4,1) both}' +
        '.neu-idle .ico{width:64px;height:64px;margin:0 auto 14px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:1.6rem;background:var(--amber-soft,#fff1d0);color:var(--amber,#a86400)}' +
        '.neu-idle h2{font-size:1.25rem;font-weight:800;margin:0 0 6px}' +
        '.neu-idle p{margin:0 0 18px;color:var(--muted,#5b6b62);font-size:.92rem}' +
        '.neu-idle .n-btn+.n-btn{margin-top:10px}' +
        '@keyframes neuIdleIn{from{opacity:0;transform:scale(.9) translateY(10px)}}';
    document.head.appendChild(css);

    function showWarning() {
        if (overlay) return;
        overlay = document.createElement('div');
        overlay.className = 'neu-idle';
        overlay.setAttribute('role', 'alertdialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-labelledby', 'neuIdleTitle');
        overlay.innerHTML =
            '<div class="box">' +
            '<div class="ico"><i class="fas fa-clock"></i></div>' +
            '<h2 id="neuIdleTitle">Still there?</h2>' +
            '<p>For your privacy, we\'ll sign you out in <strong id="neuIdleLeft">60</strong> seconds.</p>' +
            '<button type="button" class="n-btn n-btn-primary n-btn-block" id="neuIdleStay">Stay signed in</button>' +
            '<button type="button" class="n-btn n-btn-ghost n-btn-block" id="neuIdleOut">Sign out now</button>' +
            '</div>';
        document.body.appendChild(overlay);

        document.getElementById('neuIdleStay').addEventListener('click', function () {
            last = Date.now();
            remember(last);
            hideWarning();
            ping();
        });
        document.getElementById('neuIdleOut').addEventListener('click', logout);
        document.getElementById('neuIdleStay').focus();
    }

    function hideWarning() {
        if (overlay) { overlay.remove(); overlay = null; }
    }

    function check() {
        if (exempt()) { hideWarning(); return; }
        var idle = Date.now() - Math.max(last, stored()); // also counts activity in other open tabs
        if (idle >= TIMEOUT) { logout(); return; }
        if (idle >= TIMEOUT - WARN) {
            showWarning();
            var left = Math.max(0, Math.ceil((TIMEOUT - idle) / 1000));
            var el = document.getElementById('neuIdleLeft');
            if (el) el.textContent = left;
        } else {
            hideWarning();
        }
    }

    setInterval(check, 1000);
    // After the phone wakes up from sleep, check straight away
    document.addEventListener('visibilitychange', function () { if (!document.hidden) check(); });

    remember(last);
})();