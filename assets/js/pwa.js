/**
 * Installable app: registers the service worker and (admin only) offers "Install app".
 *   Android / Chrome / Edge: native prompt through beforeinstallprompt
 *   iPhone / iPad: a short "Share → Add to Home Screen" tip
 * Hidden when the app is already running standalone. "Not now" is remembered for 30 days.
 */
(function () {
    'use strict';
    var script = document.currentScript;
    if (!script || window.self !== window.top) return;      // not inside the <iframe> embed

    if ('serviceWorker' in navigator && window.isSecureContext) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register(script.dataset.sw, { scope: script.dataset.scope }).catch(function () { /* the site works without it */ });
        });
    }

    var box = document.getElementById('installPrompt');
    if (!box) return;
    var KEY = 'sched.install.dismissed';
    var ua = navigator.userAgent;
    var standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    if (standalone) return;

    var isIos = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
    var inApp = /FBAN|FBAV|Instagram|Line\//.test(ua);
    var deferred = null;
    var triggers = document.querySelectorAll('[data-install]');

    function recentlyDismissed() {
        try { return Date.now() - Number(localStorage.getItem(KEY) || 0) < 30 * 864e5; } catch (e) { return false; }
    }
    function show() { box.classList.remove('hidden'); }
    function hide() { box.classList.add('hidden'); }
    function triggersVisible(on) { triggers.forEach(function (t) { t.classList.toggle('hidden', !on); t.classList.toggle('flex', on); }); }

    box.querySelector('[data-install-dismiss]').addEventListener('click', function () {
        hide();
        try { localStorage.setItem(KEY, String(Date.now())); } catch (e) { /* private mode */ }
    });

    window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault();
        deferred = e;
        box.dataset.mode = 'native';
        triggersVisible(true);
        if (!recentlyDismissed()) show();
    });
    function install() {
        if (!deferred) { show(); return; }                  // iOS: show the steps
        deferred.prompt();
        deferred.userChoice.then(function () { deferred = null; hide(); triggersVisible(false); });
    }
    box.querySelector('[data-install-now]').addEventListener('click', install);
    triggers.forEach(function (t) { t.addEventListener('click', install); });
    window.addEventListener('appinstalled', function () { hide(); triggersVisible(false); });

    if (isIos && !inApp) {
        box.dataset.mode = 'ios';
        triggersVisible(true);
        if (!recentlyDismissed()) setTimeout(show, 1500);
    }
})();
