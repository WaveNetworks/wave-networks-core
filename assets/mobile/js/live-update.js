/**
 * live-update.js — OTA updates of the web layer (Capawesome Live Updates).
 *
 * The dry half of the wet/dry split (spec 05) normally needs a store release: markup
 * travels at runtime, but a view's BEHAVIOR is hoisted into the binary at build time.
 * This file removes that wait — the bundle itself is replaced over the air.
 *
 * It stays inside Apple 2.5.2 for the same reason the fragment path does: the downloaded
 * bundle is served from the SAME app-scheme origin as the baked-in one, so `script-src
 * 'self'` still holds. Nothing is fetched into an eval; the web layer is swapped wholesale
 * and the app restarts into it. Only binary-compatible changes may ship this way — a new
 * plugin or any native change still requires a store build.
 *
 * INERT unless two things are true, so every app can carry it unconditionally:
 *   1. we're on a device — `deviceready` never fires in a browser, so the listener below
 *      is simply never called on the web build (no protocol sniffing needed);
 *   2. the app installed @capawesome/cordova-live-update — apps that haven't get a no-op.
 *
 * CONFIG LIVES IN config.xml, NOT HERE. The shell repo's plugin block carries APP_ID and
 * DEFAULT_CHANNEL; release-mobile.sh rewrites DEFAULT_CHANNEL to match the binary's
 * version every build. Keeping the channel out of the JS is the point — a bundle must
 * never be able to talk itself onto a channel its native layer can't support.
 */
(function () {
    'use strict';

    document.addEventListener('deviceready', function () {
        var LiveUpdate = window.cordova && cordova.plugins && cordova.plugins.LiveUpdate;
        if (!LiveUpdate) { return; }   // plugin not installed — this app isn't on Live Updates

        function report(kind) {
            return function (err) {
                if (window.WnReport) {
                    WnReport.signal('live-update', kind + ': ' + ((err && err.message) || err));
                }
            };
        }

        /**
         * ready() is the anti-brick switch: until it is called, the plugin assumes the
         * bundle it just installed might be broken and rolls back to the last good one
         * after READY_TIMEOUT. So calling it at `deviceready` — before anything has
         * actually rendered — would throw that protection away: a bundle that boots the
         * runtime and then white-screens would mark itself healthy and stick.
         *
         * The honest signal is the first `wn:navigated`, which router.js fires from
         * activate() once a screen is really on screen. It covers both launch paths,
         * because a signed-out device routes to the bundled #/login screen and that
         * activates like any other page.
         *
         * There is deliberately NO timeout fallback here. If no screen ever renders, we
         * WANT ready() to go uncalled so the plugin rolls back — a timer that called it
         * anyway would convert a recoverable bad release into a bricked install.
         */
        /*
         * STALE CODE APPLIES SOONER (contactswipe task #2862). A staged bundle normally waits
         * for the next launch. Two cases cannot wait:
         *   - the app is still on the bundle BAKED into the store binary (getCurrentBundle()
         *     → null: a fresh install). That bake is as old as the store build, and a new user
         *     would spend the whole first session (sign-up, phone sync) on it;
         *   - the router refused a screen as needing a newer build (wn:needs-build).
         * Then the staged bundle is applied at the next screen change, never while a text
         * field has focus, so nothing typed is lost. A signed-in session survives the reload.
         *
         * A REFUSED SCREEN DOES NOT WAIT FOR THE NEXT ONE (Clonespeak 2026-12-29: "saved and went back
         * and the old whiteboard shows"). The website was deployed while the app was open, so the
         * refresh after a save was refused and the screen from before it stayed up. The one sync at
         * launch could not know. So a refusal looks for the new bundle at once (and again for two
         * minutes: it is published just after the website) and restarts into it on the same screen,
         * unless the person has touched the screen since, is typing, or has a dialog open. Then it is
         * applied at the next screen change, as before.
         */
        var DL_FAIL_KEY = 'wn_lu_dl_fail', DOWNLOAD_FAIL_REPORT_AT = 3;
        var stale = false, staged = false, applying = false, proven = false, touched = false, again = 0;
        ['pointerdown', 'keydown'].forEach(function (n) { document.addEventListener(n, function () { touched = true; }, true); });
        document.addEventListener('wn:needs-build', function () {
            stale = true; touched = false;
            if (proven) { clearTimeout(again); seek(0); }   // before that, the sync at launch is on its way
        });
        function applyNow() {
            if (!touched && !document.querySelector('.modal.show, dialog[open]')) { applyIfDue(); }
        }
        function seek(n) {
            if (staged) { applyNow(); return; }
            var later = function () { if (n < 6 && !staged) { again = setTimeout(function () { seek(n + 1); }, 20000); } };
            LiveUpdate.sync().then(function (res) {
                if (res && res.nextBundleId) { staged = true; applyNow(); } else { later(); }
            }, later);
        }
        function typing() {
            var a = document.activeElement;
            return !!a && (a.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName));
        }
        function applyIfDue() {
            if (!staged || !stale || applying || typing()) { return; }
            applying = true;
            try { localStorage.setItem('wn_lu_resume', JSON.stringify({ hash: location.hash, at: Date.now() })); } catch (e) {}   // router.js start()
            LiveUpdate.reload().catch(function (err) {
                applying = false; try { localStorage.removeItem('wn_lu_resume'); } catch (e) {}
                report('reload')(err);
            });
        }
        document.addEventListener('wn:navigated', function () { setTimeout(applyIfDue, 0); });

        document.addEventListener('wn:navigated', function () {
            LiveUpdate.ready()
                .then(function () {
                    // Only look for a new bundle once this one has proven it boots.
                    // sync() downloads and stages it; it takes effect on the next launch,
                    // so nothing is yanked out from under the user mid-session.
                    proven = true;
                    return LiveUpdate.sync();
                })
                .then(function (res) {
                    try { localStorage.removeItem(DL_FAIL_KEY); } catch (e) {}
                    if (!res || !res.nextBundleId) { if (stale) { seek(1); } return; }
                    staged = true;
                    if (stale) { applyNow(); }
                    if (typeof LiveUpdate.getCurrentBundle !== 'function') { applyIfDue(); return; }
                    return LiveUpdate.getCurrentBundle().then(function (cur) {
                        if (!cur || !cur.bundleId) { stale = true; }   // still the store bake
                    }, function () {});
                })
                .catch(function (err) {
                    // "Sync is already in progress" (pwt error 1044, nokemo task #2870): another
                    // sync — the plugin's own on start/resume, or a second boot of this file —
                    // got there first and is staging the same bundle. Nothing failed, so it is
                    // not an error report; that sync's result applies on the next launch.
                    var msg = String((err && err.message) || err);
                    if (/already in progress/i.test(msg)) { return; }
                    // "Request timed out" (pwt error 1126, nokemo task #2945) and its siblings are
                    // the phone's network, not the release: a weak signal or no connection when the
                    // first screen rendered. The running bundle is fine and the plugin syncs again
                    // on the next start/resume, so this is not an error report either.
                    if (/timed out|offline|not connected|network connection|could not connect|failed to fetch/i.test(msg)) { return; }
                    // "Bundle could not be downloaded." (nokemo task #2984) is the plugin's message for
                    // ANY failed bundle download: a dropped connection mid-download (one-off, retried on
                    // the next start/resume) or a release whose artifact is really unreachable (every
                    // launch). Only the second is ours to fix, so report it once it has failed on
                    // DOWNLOAD_FAIL_REPORT_AT launches in a row; a successful sync resets the count.
                    if (/could not be downloaded/i.test(msg)) {
                        var n = 0;
                        try { n = (parseInt(localStorage.getItem(DL_FAIL_KEY), 10) || 0) + 1; localStorage.setItem(DL_FAIL_KEY, String(n)); } catch (e) { n = DOWNLOAD_FAIL_REPORT_AT; }
                        if (n < DOWNLOAD_FAIL_REPORT_AT) { return; }
                        report('sync')(new Error(msg + ' (' + n + ' launches in a row)'));
                        return;
                    }
                    report('sync')(err);
                });
        }, { once: true });
    }, false);
})();
