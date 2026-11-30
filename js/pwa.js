/* Makes NEUMed installable.
   - registers the service worker (sw.js)
   - shows "Install" buttons on Android/desktop Chrome, and "Add to Home Screen" help on iPhone
   Elements it controls (all start hidden):
     [data-install-wrap]   a menu row with a [data-install] button      (Profile)
     [data-install-banner] a dismissible banner with [data-install]     (Home)
     [data-ios-help]       iPhone instructions                          (Profile)
     [data-ios-banner]     iPhone banner with [data-install-dismiss]    (Home)
     [data-installed]      "Installed" message                          (Profile)
     [data-app-title]      the "App" heading, shown only if something under it is visible   */
(function () {
    var ua = navigator.userAgent || '';
    var inApp = /NEUMedApp/.test(ua); // the Android Studio app adds this to its user agent
    var standalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;
    var isIOS = /iphone|ipad|ipod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    var KEY = 'neumed-install-dismissed';
    var deferred = null;

    document.documentElement.classList.toggle('is-standalone', standalone || inApp);

    // The service worker needs HTTPS (or localhost). It is skipped inside the Android app.
    if ('serviceWorker' in navigator && !inApp) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register('sw.js').catch(function () {});
        });
    }

    function dismissed() { try { return localStorage.getItem(KEY) === '1'; } catch (e) { return false; } }

    function setVisible(selector, on) {
        document.querySelectorAll(selector).forEach(function (el) {
            el.hidden = !on;
            // Some classes (like d-flex) override the hidden attribute, so set the display directly too
            el.style.display = on ? '' : 'none';
        });
    }

    function refresh() {
        var canPrompt = !!deferred && !standalone && !inApp;
        var showIos = isIOS && !standalone && !inApp;
        var installed = standalone && !inApp;
        setVisible('[data-install-wrap]', canPrompt);
        setVisible('[data-install-banner]', canPrompt && !dismissed());
        setVisible('[data-ios-help]', showIos);
        setVisible('[data-ios-banner]', showIos && !dismissed());
        setVisible('[data-installed]', installed);
        setVisible('[data-app-title]', canPrompt || showIos || installed);
    }

    window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault();
        deferred = e;
        refresh();
    });

    window.addEventListener('appinstalled', function () {
        deferred = null;
        standalone = true;
        refresh();
        if (window.NeuUI) NeuUI.toast('NEUMed installed! Find it on your home screen.', 'fa-circle-check');
    });

    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-install]')) {
            if (deferred) {
                deferred.prompt();
                deferred.userChoice.then(function () { deferred = null; refresh(); });
            } else if (window.NeuUI) {
                NeuUI.toast('Open your browser menu, then tap Install app or Add to Home screen.', 'fa-circle-info');
            }
            return;
        }
        if (e.target.closest('[data-install-dismiss]')) {
            try { localStorage.setItem(KEY, '1'); } catch (err) {}
            refresh();
        }
    });

    document.addEventListener('DOMContentLoaded', refresh);
})();