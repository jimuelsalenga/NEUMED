/* Accessibility helpers, loaded on every page by includes/app_foot.php.
   1) "Skip to main content" link for keyboard and screen-reader users
   2) keeps the Tab key inside pop-up dialogs (the welcome tour, the "Still there?" box) */
(function () {
    document.addEventListener('DOMContentLoaded', function () {
        var main = document.querySelector('main');
        if (!main || document.querySelector('.skip-link')) return;
        if (!main.id) main.id = 'main-content';
        main.setAttribute('tabindex', '-1');

        var link = document.createElement('a');
        link.className = 'skip-link';
        link.href = '#' + main.id;
        link.textContent = 'Skip to main content';
        link.addEventListener('click', function (e) {
            e.preventDefault();
            main.focus();
            main.scrollIntoView();
        });
        document.body.insertBefore(link, document.body.firstChild);
    });

    // Focus trap: while a dialog is open, Tab cycles inside it
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Tab') return;
        var dialogs = document.querySelectorAll('[aria-modal="true"]');
        if (!dialogs.length) return;
        var d = dialogs[dialogs.length - 1];
        var f = d.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])');
        if (!f.length) return;
        var first = f[0], last = f[f.length - 1];

        if (!d.contains(document.activeElement)) { first.focus(); e.preventDefault(); return; }
        if (e.shiftKey && document.activeElement === first) { last.focus(); e.preventDefault(); }
        else if (!e.shiftKey && document.activeElement === last) { first.focus(); e.preventDefault(); }
    });
})();