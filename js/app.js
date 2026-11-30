/* NEUMed UI helpers.
   Show a toast from JavaScript:   NeuUI.toast('Saved!', 'fa-circle-check')
   Or from PHP, drop this anywhere in the page:   <span data-toast="Saved!" data-toast-icon="fa-circle-check" hidden></span>
   Small vibration (Android phones; ignored elsewhere):   NeuUI.haptic('success' | 'error' | 'tap') */
(function () {
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function wrap() {
        var w = document.querySelector('.n-toast-wrap');
        if (!w) {
            w = document.createElement('div');
            w.className = 'n-toast-wrap';
            w.setAttribute('role', 'status');
            document.body.appendChild(w);
        }
        return w;
    }

    function haptic(kind) {
        if (reduceMotion || !navigator.vibrate) return;
        try {
            navigator.vibrate(kind === 'success' ? [12, 40, 18] : kind === 'error' ? [30, 40, 30] : 8);
        } catch (e) {}
    }

    window.NeuUI = {
        haptic: haptic,
        toast: function (message, icon) {
            var t = document.createElement('div');
            t.className = 'n-toast';
            var i = document.createElement('i');
            i.className = 'fas ' + (icon || 'fa-circle-check');
            var s = document.createElement('span');
            s.textContent = message; // textContent keeps it safe
            t.appendChild(i);
            t.appendChild(s);
            wrap().appendChild(t);
            haptic(/triangle|xmark|exclamation/.test(icon || '') ? 'error' : 'success');
            setTimeout(function () {
                t.classList.add('out');
                setTimeout(function () { t.remove(); }, 320);
            }, 3200);
        }
    };

    // A tiny tap on the bottom nav and on buttons
    document.addEventListener('click', function (e) {
        if (e.target.closest('.dock a, .n-btn')) haptic('tap');
    });

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-toast]').forEach(function (el) {
            NeuUI.toast(el.getAttribute('data-toast'), el.getAttribute('data-toast-icon'));
            el.remove();
        });
        // Remove ?success=1 from the address so a refresh doesn't repeat the toast
        if (window.history.replaceState && /[?&]success=/.test(location.search)) {
            var u = new URL(location.href);
            u.searchParams.delete('success');
            window.history.replaceState(null, '', u.pathname + u.search + u.hash);
        }
    });
})();