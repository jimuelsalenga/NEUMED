/* Student Home extras: welcome tour, confetti, announcements, pull to refresh.
   Reads <body data-uid="..." data-cleared="1|0">. */
(function () {
    var body = document.body;
    var uid = body.getAttribute('data-uid') || '0';
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var inApp = /NEUMedApp/.test(navigator.userAgent || '');

    function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
    function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

    /* ---------------- Clinic announcements (with loading skeleton) ---------------- */
    var annTitle = document.getElementById('annTitle');
    var annList = document.getElementById('annList');

    function renderAnnouncements(items) {
        annList.innerHTML = '';
        if (!items.length) {
            annTitle.hidden = true;
            annList.hidden = true;
            return;
        }
        annTitle.hidden = false;
        annList.hidden = false;
        items.forEach(function (a, i) {
            var card = document.createElement('div');
            card.className = 'n-card n-ann rise';
            card.style.setProperty('--i', i);

            var head = document.createElement('div');
            head.className = 'd-flex align-items-center gap-3';
            var bubble = document.createElement('span');
            bubble.className = 'n-bubble ok';
            bubble.innerHTML = '<i class="fas fa-bullhorn"></i>';
            var text = document.createElement('div');
            var t = document.createElement('div');
            t.className = 'title';
            t.textContent = a.title;           // textContent keeps clinic text safe
            var ago = document.createElement('div');
            ago.className = 'sub';
            ago.textContent = a.ago;
            text.appendChild(t);
            text.appendChild(ago);
            head.appendChild(bubble);
            head.appendChild(text);

            var msg = document.createElement('p');
            msg.className = 'msg';
            msg.textContent = a.body;

            card.appendChild(head);
            card.appendChild(msg);
            annList.appendChild(card);
        });
    }

    function loadAnnouncements() {
        if (!annList) return;
        fetch('home_feed.php', { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) {
                if (r.status === 401) { window.location.href = 'index.php?timeout=1'; return null; }
                return r.ok ? r.json() : Promise.reject();
            })
            .then(function (data) { if (data) renderAnnouncements(data.announcements || []); })
            .catch(function () { annTitle.hidden = true; annList.hidden = true; });
    }
    loadAnnouncements();

    /* ---------------- Welcome tour (first time on this phone) ---------------- */
    var slides = [
        { icon: 'fa-cloud-arrow-up', title: 'Upload your results', text: 'Take a photo or choose a file of your Chest X-Ray and Physical Exam form.' },
        { icon: 'fa-bell',           title: 'Follow the review',   text: 'The clinic checks your documents. You get a notification and an email when something changes.' },
        { icon: 'fa-id-card',        title: 'Show your Medical ID', text: 'When everything is approved, your Medical ID shows you are cleared to enroll.' }
    ];

    function showTour() {
        var step = 0;
        var overlay = document.createElement('div');
        overlay.className = 'n-tour';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-label', 'Welcome to NEUMed');
        overlay.innerHTML =
            '<div class="box">' +
            '<button type="button" class="skip" id="tourSkip">Skip</button>' +
            '<div class="icon" id="tourIcon"></div>' +
            '<h2 id="tourTitle"></h2>' +
            '<p id="tourText"></p>' +
            '<div class="dots" id="tourDots"></div>' +
            '<button type="button" class="n-btn n-btn-primary n-btn-block" id="tourNext">Next</button>' +
            '</div>';
        document.body.appendChild(overlay);

        var icon = overlay.querySelector('#tourIcon'),
            title = overlay.querySelector('#tourTitle'),
            text = overlay.querySelector('#tourText'),
            dots = overlay.querySelector('#tourDots'),
            next = overlay.querySelector('#tourNext');

        function draw() {
            var s = slides[step];
            icon.innerHTML = '<i class="fas ' + s.icon + '"></i>';
            icon.classList.remove('pop'); void icon.offsetWidth; icon.classList.add('pop');
            title.textContent = s.title;
            text.textContent = s.text;
            dots.innerHTML = slides.map(function (_, i) { return '<span class="' + (i === step ? 'on' : '') + '"></span>'; }).join('');
            next.textContent = step === slides.length - 1 ? 'Get started' : 'Next';
        }
        function done() {
            lsSet('neumed-tour-' + uid, '1');
            overlay.remove();
            document.removeEventListener('keydown', onKey);
        }
        function onKey(e) { if (e.key === 'Escape') done(); }

        next.addEventListener('click', function () {
            if (step < slides.length - 1) { step++; draw(); } else { done(); }
        });
        overlay.querySelector('#tourSkip').addEventListener('click', done);
        document.addEventListener('keydown', onKey);
        draw();
        next.focus();
        return overlay;
    }

    var tourShown = false;
    if (!lsGet('neumed-tour-' + uid) || /[?&]tour=1/.test(location.search)) {
        tourShown = true;
        setTimeout(showTour, 700);
    }

    /* ---------------- Confetti when the student gets cleared ---------------- */
    function confetti() {
        var canvas = document.createElement('canvas');
        canvas.className = 'n-confetti';
        var dpr = window.devicePixelRatio || 1;
        var W = window.innerWidth, H = window.innerHeight;
        canvas.width = W * dpr; canvas.height = H * dpr;
        canvas.style.width = W + 'px'; canvas.style.height = H + 'px';
        document.body.appendChild(canvas);
        var ctx = canvas.getContext('2d');
        ctx.scale(dpr, dpr);

        var colors = ['#137a3a', '#ffcf1f', '#d62839', '#ffffff', '#6ee09a'];
        var parts = [];
        for (var i = 0; i < 140; i++) {
            parts.push({
                x: W / 2 + (Math.random() - 0.5) * W * 0.4,
                y: H * 0.35,
                vx: (Math.random() - 0.5) * 9,
                vy: -Math.random() * 10 - 3,
                size: 6 + Math.random() * 6,
                rot: Math.random() * 6,
                vr: (Math.random() - 0.5) * 0.4,
                color: colors[i % colors.length]
            });
        }

        var start = performance.now();
        (function frame(now) {
            var t = now - start;
            ctx.clearRect(0, 0, W, H);
            parts.forEach(function (p) {
                p.vy += 0.22; p.vx *= 0.995;
                p.x += p.vx; p.y += p.vy; p.rot += p.vr;
                ctx.save();
                ctx.globalAlpha = Math.max(0, 1 - t / 3600);
                ctx.translate(p.x, p.y);
                ctx.rotate(p.rot);
                ctx.fillStyle = p.color;
                ctx.fillRect(-p.size / 2, -p.size / 3, p.size, p.size * 0.6);
                ctx.restore();
            });
            if (t < 3600) requestAnimationFrame(frame); else canvas.remove();
        })(start);
    }

    function celebrate() {
        if (window.NeuUI) {
            NeuUI.haptic('success');
            NeuUI.toast("You're medically cleared!", 'fa-circle-check');
        }
        if (!reduce) confetti();
    }

    if (body.getAttribute('data-cleared') === '1' && !lsGet('neumed-celebrated-' + uid)) {
        lsSet('neumed-celebrated-' + uid, '1');
        setTimeout(celebrate, tourShown ? 4000 : 700);
    }

    /* ---------------- Pull to refresh (installed app on iPhone; Android Chrome has its own) ---------------- */
    var standalone = document.documentElement.classList.contains('is-standalone');
    if (standalone && !inApp) {
        document.documentElement.style.overscrollBehaviorY = 'contain'; // stop the browser's own version

        var ptr = document.createElement('div');
        ptr.className = 'n-ptr';
        ptr.innerHTML = '<i class="fas fa-arrow-down"></i>';
        document.body.appendChild(ptr);

        var startY = null, pull = 0, THRESHOLD = 90, busy = false;

        window.addEventListener('touchstart', function (e) {
            startY = (window.scrollY <= 0 && !busy) ? e.touches[0].clientY : null;
            pull = 0;
        }, { passive: true });

        window.addEventListener('touchmove', function (e) {
            if (startY === null) return;
            pull = Math.max(0, e.touches[0].clientY - startY);
            if (pull > 0) {
                var shown = Math.min(pull * 0.55, 80);
                ptr.style.transform = 'translate(-50%, ' + (shown - 50) + 'px)';
                ptr.style.opacity = Math.min(1, pull / THRESHOLD);
                ptr.classList.toggle('ready', pull >= THRESHOLD);
            }
        }, { passive: true });

        window.addEventListener('touchend', function () {
            if (startY === null) return;
            if (pull >= THRESHOLD && !busy) {
                busy = true;
                ptr.classList.add('spin');
                ptr.innerHTML = '<i class="fas fa-rotate"></i>';
                ptr.style.transform = 'translate(-50%, 24px)';
                if (window.NeuUI) NeuUI.haptic('tap');
                setTimeout(function () { window.location.reload(); }, 350);
            } else {
                ptr.style.transform = 'translate(-50%, -50px)';
                ptr.style.opacity = 0;
            }
            startY = null;
        });
    }
})();