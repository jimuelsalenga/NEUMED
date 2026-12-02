/* Review page: document viewer (zoom, rotate, drag, pinch, full screen) and the decision form. */
(function () {
    /* ---------------- Viewer ---------------- */
    var stage = document.getElementById('stage');
    var img = document.getElementById('docImg');

    if (stage && img) {
        var scale = 1, rot = 0, x = 0, y = 0;
        var pts = {}, startDist = 0, startScale = 1, last = null;

        function apply() {
            img.style.transform = 'translate(' + x + 'px,' + y + 'px) scale(' + scale + ') rotate(' + rot + 'deg)';
        }
        function setScale(s) {
            scale = Math.min(6, Math.max(0.5, s));
            if (scale <= 1) { x = 0; y = 0; }
            apply();
        }
        function reset() { scale = 1; rot = 0; x = 0; y = 0; apply(); }
        function dist() {
            var k = Object.keys(pts), a = pts[k[0]], b = pts[k[1]];
            return Math.hypot(a.x - b.x, a.y - b.y);
        }

        document.querySelectorAll('[data-view]').forEach(function (b) {
            b.addEventListener('click', function () {
                var a = b.getAttribute('data-view');
                if (a === 'in') setScale(scale + 0.5);
                else if (a === 'out') setScale(scale - 0.5);
                else if (a === 'rotate') { rot = (rot + 90) % 360; apply(); }
                else if (a === 'reset') reset();
                else if (a === 'full') {
                    if (stage.requestFullscreen) stage.requestFullscreen();
                    else if (stage.webkitRequestFullscreen) stage.webkitRequestFullscreen();
                }
            });
        });

        stage.addEventListener('pointerdown', function (e) {
            pts[e.pointerId] = { x: e.clientX, y: e.clientY };
            last = { x: e.clientX, y: e.clientY };
            if (Object.keys(pts).length === 2) { startDist = dist(); startScale = scale; }
            try { stage.setPointerCapture(e.pointerId); } catch (err) {}
        });
        stage.addEventListener('pointermove', function (e) {
            if (!pts[e.pointerId]) return;
            pts[e.pointerId] = { x: e.clientX, y: e.clientY };
            var n = Object.keys(pts).length;
            if (n === 2 && startDist > 0) {
                setScale(startScale * dist() / startDist);            // two fingers: pinch to zoom
            } else if (n === 1 && scale > 1) {
                x += e.clientX - last.x; y += e.clientY - last.y;     // one finger: drag when zoomed in
                apply();
            }
            last = { x: e.clientX, y: e.clientY };
        });
        function up(e) { delete pts[e.pointerId]; }
        stage.addEventListener('pointerup', up);
        stage.addEventListener('pointercancel', up);
        stage.addEventListener('wheel', function (e) { e.preventDefault(); setScale(scale - e.deltaY * 0.002); }, { passive: false });
        stage.addEventListener('dblclick', reset);
    }

    /* ---------------- Decision form ---------------- */
    var form = document.getElementById('decideForm');
    if (!form) return;

    var box = document.getElementById('reasonBox'),
        remarks = document.getElementById('remarks'),
        btn = document.getElementById('decideBtn'),
        chips = form.querySelectorAll('[data-reason]'),
        approveNote = document.getElementById('approveNote');

    function chosen() {
        var r = form.querySelector('input[name="decision"]:checked');
        return r ? r.value : '';
    }

    function refresh() {
        var v = chosen();
        box.classList.toggle('d-none', v !== 'reject');
        if (approveNote) approveNote.classList.toggle('d-none', v !== 'approve');
        btn.disabled = !(v === 'approve' || (v === 'reject' && remarks.value.trim().length >= 5));
        btn.className = 'n-btn n-btn-block ' + (v === 'reject' ? 'n-btn-danger' : 'n-btn-primary');
        btn.innerHTML = v === 'reject' ? '<i class="fas fa-rotate-right"></i> Send back to student'
                      : v === 'approve' ? '<i class="fas fa-check"></i> Approve'
                      : 'Choose a decision';
        chips.forEach(function (c) { c.classList.toggle('on', remarks.value.indexOf(c.getAttribute('data-reason')) !== -1); });
    }

    chips.forEach(function (c) {
        c.addEventListener('click', function () {
            var t = c.getAttribute('data-reason'), v = remarks.value;
            if (v.indexOf(t) !== -1) {
                remarks.value = v.replace(t + '. ', '').replace(t, '').trim();
            } else {
                remarks.value = (v.trim() ? v.trim().replace(/\.?$/, '. ') : '') + t + '. ';
            }
            refresh();
        });
    });

    form.addEventListener('change', refresh);
    remarks.addEventListener('input', refresh);
    form.addEventListener('submit', function () {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving...';
    });
    refresh();
})();