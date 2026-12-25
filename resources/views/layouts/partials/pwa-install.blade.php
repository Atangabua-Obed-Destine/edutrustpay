{{--
    The console as an app (PWA), as PosInnova's: registers the service worker
    (public/sw.js, the offline page only) and shows every [data-etp-install]
    element (kept display:none) when this device can install the app: the
    browser offered it (Chrome, Edge, Android), or an iPhone or iPad (Share →
    Add to Home Screen, explained on a click). Nothing once the app runs
    installed (html.etp-app).
--}}
<script>
(function () {
    if (window.top !== window) { return; }
    var SW = @json(asset('sw.js')), SCOPE = @json(url('/').'/'), IOS_TEXT = @json(__('To install it on an iPhone or iPad: tap the Share button at the bottom of Safari, then "Add to Home Screen".'));
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function () { navigator.serviceWorker.register(SW, { scope: SCOPE }).catch(function () {}); });
    }
    var standalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;
    if (standalone) { document.documentElement.classList.add('etp-app'); return; }
    // A body with its own address ready installs there: "Install the app" goes to it.
    var homeMeta = document.querySelector('meta[name=etp-app-home]'), HOME = homeMeta ? homeMeta.content : '';
    var deferred = null, ua = navigator.userAgent || '';
    var isIOS = /iphone|ipad|ipod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    function show(on) {
        [].forEach.call(document.querySelectorAll('[data-etp-install]'), function (e) { e.style.display = on ? '' : 'none'; });
    }
    function showWhenReady() {
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { show(true); }); } else { show(true); }
    }
    if (HOME || isIOS) { showWhenReady(); }
    window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); deferred = e; showWhenReady(); });
    window.addEventListener('appinstalled', function () { deferred = null; show(false); });
    document.addEventListener('click', function (e) {
        var t = e.target.closest ? e.target.closest('[data-etp-install-btn]') : null;
        if (!t) { return; }
        e.preventDefault();
        if (HOME) {
            window.location.href = HOME;
        } else if (deferred) {
            deferred.prompt();
            deferred.userChoice.then(function () { deferred = null; show(false); }, function () {});
        } else if (isIOS) {
            alert(IOS_TEXT);
        }
    });
    // Arrived to install (?install=1): the button stands out.
    if (/[?&]install=1/.test(location.search)) { document.documentElement.classList.add('etp-install-ask'); }
})();
</script>
