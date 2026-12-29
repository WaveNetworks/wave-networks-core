/**
 * router.js — CSS routing + fragment loading (spec 05).
 *
 * Every screen is a <section data-screen="dinner">; the router flips [data-active].
 * No framework, no virtual DOM — the same CSS-routing pattern the ecosystem's other
 * Cordova app proved, and the same hash-route shape (#/dinner?id=42).
 *
 * What it puts INSIDE a section is the point of the whole design: markup rendered
 * by views/dinner.php — the very file the desktop renders — fetched through the
 * app's own ?page= router in mobile mode. There is no mobile implementation of the
 * dinner screen, and there is no build step that transforms one into the other.
 */
window.WnRouter = (function () {
    'use strict';

    var mount = null;
    var current = null;
    var stack = [];

    // The screen a bare launch / a fresh login lands on. Most apps have a `dashboard`
    // view; an app whose home is something else (one app's is `map`) names it as
    // HOME_PAGE in its env.js. Hard-coding dashboard sent such an app to a screen its
    // bundle does not have: refused as "needs an app update", and the home screen's own
    // code never ran.
    function home() { return (window.WN_ENV && window.WN_ENV.HOME_PAGE) || 'dashboard'; }

    function parse(hash) {
        var h = (hash || location.hash || '#/' + home()).replace(/^#\/?/, '');
        var qi = h.indexOf('?');
        return {
            page: (qi === -1 ? h : h.slice(0, qi)) || home(),
            params: qi === -1 ? '' : h.slice(qi + 1)
        };
    }

    function section(page) {
        var el = mount.querySelector('[data-screen="' + page + '"]');
        if (!el) {
            el = document.createElement('section');
            el.setAttribute('data-screen', page);
            mount.appendChild(el);
        }
        return el;
    }

    function activate(page, keepScroll) {
        mount.querySelectorAll('[data-screen]').forEach(function (s) {
            s.removeAttribute('data-active');
        });
        section(page).setAttribute('data-active', '');
        closeSheets(page !== current);

        // Login owns the whole viewport — the template chrome (sidebar/topnav) is hidden.
        document.body.classList.toggle('wn-chromeless', page === 'login');

        // A new screen starts at the top. The SAME screen re-drawn (the fresh fragment replacing
        // the cached one, or a reload after a write) keeps the reader where they were: scrolling
        // here yanked them to the top a moment after they started reading (pwt journey, 11-28).
        if (!keepScroll) window.scrollTo(0, 0);
        current = page;

        // Let shell.js reflect the active screen in the template's sidebar/topnav.
        document.dispatchEvent(new CustomEvent('wn:navigated', { detail: { page: page } }));
    }

    /**
     * Moving to another screen closes any sheet (Bootstrap modal / offcanvas) still open: screens are
     * kept and only hidden, and apps lift modals to <body>, so a form posted from a sheet that lands
     * on another screen (clonespeak "New funnel" → the canvas) left the sheet and its backdrop over
     * the new screen (nokemo task #3072). A redraw of the same screen only drops a backdrop whose
     * sheet the new markup replaced.
     */
    function closeSheets(leaving) {
        var B = window.bootstrap;
        if (leaving) {
            document.querySelectorAll('.modal.show, .offcanvas.show').forEach(function (el) {
                var C = B && (el.classList.contains('modal') ? B.Modal : B.Offcanvas);
                var inst = C && C.getInstance(el);
                if (inst) inst.hide(); else el.classList.remove('show');
            });
        }
        if (!document.querySelector('.modal.show')) {
            document.querySelectorAll('.modal-backdrop').forEach(function (b) { b.remove(); });
            document.body.classList.remove('modal-open');
            document.body.style.removeProperty('overflow');
            document.body.style.removeProperty('padding-right');
        }
        if (!document.querySelector('.offcanvas.show')) {
            document.querySelectorAll('.offcanvas-backdrop').forEach(function (b) { b.remove(); });
        }
    }

    /**
     * Render markup into a screen, then let the screen's own code wake up.
     *
     * The hoisted view scripts were written to run against freshly-rendered markup
     * (that is what a page load gave them). They listen for the same event desktop
     * SPA nav fires — spa:contentLoaded — so firing it here means the views' code
     * needs no mobile-specific entry point. Same code, same signal.
     */
    function render(page, markup, placeholder) {
        var el = section(page);
        // App hook: rewrite the fragment before it is drawn, e.g. point media the bundle
        // carries at the bundle instead of the server (pwt packages its card art). Optional;
        // a filter that throws or returns nothing leaves the markup as it was.
        if (typeof window.wnMarkupFilter === 'function') {
            try { markup = window.wnMarkupFilter(markup, page) || markup; } catch (e) {}
        }
        var same = current === page && el.hasAttribute('data-active');
        var y = window.scrollY || window.pageYOffset || 0;
        // Sheets this screen lifted to <body> go with the markup they came from: each redraw left another
        // copy behind, with the same ids. One that is open stays until the next redraw.
        (el._wnSheets || []).forEach(function (m) {
            if (m.parentNode === document.body && !m.classList.contains('show')) m.remove();
        });
        el.innerHTML = markup;
        el._wnSheets = (el._wnSheets || []).filter(function (m) { return m.parentNode === document.body; })
            .concat(Array.prototype.slice.call(el.querySelectorAll('.modal, .offcanvas')));
        activate(page, same);
        if (same && y) {
            window.scrollTo(0, y);
            // The new markup's images can still be loading; hold the place once more after layout.
            requestAnimationFrame(function () { if (Math.abs((window.scrollY || 0) - y) > 2) window.scrollTo(0, y); });
        }
        document.body.classList.add('wn-ready');

        // A placeholder (offline / couldn't reach the server / needs an app update) is
        // not the view's markup, so the view's code has nothing to bind to: running it
        // threw on the first missing element, e.g. '[viv] screen "oracle" failed to
        // initialise: Cannot read properties of null (reading 'addEventListener')'
        // (pwt, nokemo task #2869). Draw it and stop: no init, no deps, no
        // spa:contentLoaded (its listeners reach for the same markup).
        if (placeholder) return;

        // NOW run the screen's own code — the markup it was written against exists.
        // This is the moment a page load would have given it (see js/screens.js).
        WnScreens.init(page);

        // Load the screen's external scripts (chat → viv-chat.js, gallery → viv-upload.js,
        // …). The splitter stripped them from the fragment, so they live vendored in the
        // bundle; the manifest lists them per screen. They are IIFEs that bind to the
        // freshly-rendered markup at load, so — exactly like desktop spa-nav — we re-execute
        // them on every render by injecting a fresh <script> element. Without this, chat and
        // gallery render their shell but never wire up ("messages not loading").
        loadScreenDeps(page);

        document.dispatchEvent(new CustomEvent('spa:contentLoaded', {
            detail: { container: el, page: page }
        }));
    }

    // A thin top-of-viewport progress bar during a fragment fetch — the mobile equivalent
    // of desktop spa-nav's loading bar. Ref-counted so overlapping navigations don't hide
    // it early.
    var loadingCount = 0;
    var loadingEl = null;
    function showLoading() {
        loadingCount++;
        if (loadingEl) return;
        loadingEl = document.createElement('div');
        loadingEl.id = 'wn-loading';
        document.body.appendChild(loadingEl);
    }
    function hideLoading() {
        loadingCount = Math.max(0, loadingCount - 1);
        if (loadingCount > 0 || !loadingEl) return;
        loadingEl.remove();
        loadingEl = null;
    }

    function loadScreenDeps(page) {
        var meta = (WnStore.screens && WnStore.screens()[page]) || {};
        (meta.deps || []).forEach(function (src) {
            // Fresh element each time so the IIFE re-runs against the new DOM. The browser
            // still serves the file from cache, so this is cheap.
            var s = document.createElement('script');
            s.src = src;
            s.async = false;
            document.body.appendChild(s);
        });
    }

    /** Fetch the server's render of this view — the WET path. */
    function fetchFragment(page, params, cb) {
        var url = window.WN_ENV.APP_BASE + 'index.php?page=' + encodeURIComponent(page)
                + (params ? '&' + params : '')
                + '&reloadView=true&mobile=1';

        fetch(url, {
            headers: window.WnApi.headers(),
            credentials: window.WN_ENV.BUNDLED ? 'omit' : 'same-origin',
            cache: 'no-store'
        })
            .then(function (r) {
                // A bundled client gets a clean 401 (core answers Bearer requests that
                // way on purpose). Mobile WEB has no token, so core does what it does
                // for any signed-out browser: 302 → auth/login.php. fetch follows that
                // redirect silently and hands us a 200 full of HTML, and .json() then
                // throws — which would surface as "couldn't reach the server" when the real
                // answer is "you're signed out". Catch it as what it is.
                if (r.status === 401 || r.status === 403) throw new Error('unauthorized');

                // A 5xx is the server (or the proxy in front of it) having a bad moment, not
                // a signed-out user — a proxy's 502 page is HTML, and the check below would
                // otherwise bounce a signed-in user to the login screen.
                if (r.status >= 500) throw new Error('http-' + r.status);

                var type = r.headers.get('content-type') || '';
                if (r.redirected || type.indexOf('json') === -1) throw new Error('unauthorized');

                return r.json();
            })
            .then(function (json) { cb(null, json); })
            .catch(function (err) { cb(err); });
    }

    function go(hash, push, fresh) {
        var r = parse(hash);
        var page = r.page;
        var params = r.params;

        // Tell the page we are LEAVING before anything of the next one arrives. Desktop
        // spa-nav.js dispatches this pair — spa:navigate on the way out, spa:contentLoaded
        // on the way in — and things that own per-screen state hang their teardown on the
        // first one. GameLoop binds exitLevel() to it, which is what stops a level's
        // animation, clears its level-scoped timers and removes its particles.
        //
        // This router only ever dispatched spa:contentLoaded, so on the device a level was
        // entered and never exited: the dashboard's reveal cycle kept spawning particles
        // into the radar for the rest of the session, on every screen, accumulating with
        // each visit. On the web app the same code stops cleanly, which is the tell that
        // this is a parity gap rather than a dashboard bug.
        document.dispatchEvent(new CustomEvent('spa:navigate', { detail: { page: page } }));

        // Login is the one screen that is NOT a view: it must work with no session and
        // no network, so it is bundled rather than fetched (see js/login.js).
        if (page === 'login') {
            // An app may show its own first-launch screens ONCE, before sign-in (pwt spec 4.1: splash + three
            // screens). Opt-in: the app defines window.WnIntro {wanted(), markup(), bind(done)}; done('register')
            // opens the sign-up panel, done() the sign-in. Apps without it are untouched.
            if (window.WnIntro && typeof WnIntro.wanted === 'function' && WnIntro.wanted()) {
                render(page, WnIntro.markup());
                WnIntro.bind(function (then) {
                    render(page, WnLogin.markup());
                    WnLogin.bind();
                    if (then === 'register') { var r = document.getElementById('wnRegister'); if (r) r.click(); }
                });
                return;
            }
            render(page, WnLogin.markup());
            WnLogin.bind();
            return;
        }

        // Show the cached render immediately — the app should never look dead while
        // the network is thinking. It is replaced in place when the fetch lands.
        // NOT on a reload (fresh): a reload follows a write, and the cached markup is the state
        // from BEFORE it. Rendering it re-ran the screen's code on stale state: pwt's journey
        // scene still said "new", started the scene again, the server answered "done" at once,
        // the screen reloaded again, and so on ~50 times until the fetch won the race.
        // (The screen already on show stays up meanwhile, and stays if the fetch fails.)
        var cached = WnStore.get(page, params), old = null;
        // A copy kept by an EARLIER bundle is markup this bundle's code was not written against: the
        // screen looked right and its buttons were dead (clonespeak 2026-12-29, "edit drawing doesn't do
        // anything": the website was a version ahead, so the fresh markup was refused and the old copy
        // stayed). Such a copy is only shown when there is nothing else: offline, or the fetch failed.
        if (cached && !fresh && !WnStore.canRender(page, cached.js_hash, cached.js_hash2)) { old = cached; cached = null; }
        if (cached && !fresh) render(page, cached.markup);

        if (!Platform.online()) {
            document.body.classList.add('wn-offline');
            if (old) render(page, old.markup);
            else if (!cached) renderEmpty(page, 'You\'re offline, and this screen hasn\'t been opened on this device yet.');
            return;
        }
        document.body.classList.remove('wn-offline');

        // Show a progress bar while the fragment is in flight — same feedback the web app's
        // spa-nav gives, so a tap doesn't feel dead while the next screen loads.
        showLoading();

        fetchFragment(page, params, function done(err, json, retried) {
            // One retry for a transient failure. On a cold start or a resume from background
            // the WebView reports online before its network is actually up, so the first
            // fragment (the home screen, before any view is current) rejects with a bare
            // "Failed to fetch" while the server is fine — that is what kept filing
            // '[mobile:fetch-fail] map (view: —)'. A second try a moment later lands.
            if (err && !retried && err.message !== 'unauthorized' && Platform.online()) {
                return setTimeout(function () {
                    fetchFragment(page, params, function (e, j) { done(e, j, true); });
                }, 1500);
            }
            hideLoading();
            if (err) {
                if (err.message === 'unauthorized') return toLogin();
                // A genuine fetch failure while online is worth surfacing (a broken/renamed
                // fragment endpoint, a server error) — not mere offline, which is expected.
                // Say WHY, so a real one can be told from a network blip.
                if (Platform.online() && window.WnReport) {
                    WnReport.signal('fetch-fail', page + ' [' + (err.message || err.name || 'error') + ', after retry]');
                }
                if (old) render(page, old.markup);
                else if (!cached) renderEmpty(page, 'Couldn\'t reach the server. Pull down to try again.');
                return;
            }

            // The reader moved on while this was in flight: keep the fresh markup for next time,
            // but never draw it. Drawing it re-activated the screen they had left, sidebar and all
            // (pwt task #2936: a slow #/gallery landing after #/journal left "Gallery" highlighted).
            if (parse().page !== page) {
                if (WnStore.canRender(page, json.js_hash, json.js_hash2)) WnStore.put(page, params, json.markup, { view_hash: json.view_hash, js_hash: json.js_hash, js_hash2: json.js_hash2 });
                return;
            }
            land(page, params, json, cached, fresh);
        });

        if (push !== false) stack.push(page);
    }

    /** Put a fetched fragment on screen — after a navigation or after a form post. */
    function land(page, params, json, cached, fresh) {
        // THE REFUSAL. If this view's behavior has changed since the binary was
        // built, its markup expects handlers we do not have. Keep what we shipped.
        if (!WnStore.canRender(page, json.js_hash, json.js_hash2)) {
            console.warn('[viv] ' + page + ' needs a newer build — showing the bundled version');
            if (window.WnReport) WnReport.signal('needs-build', page);
            // live-update.js applies a staged bundle at the next screen change instead of the
            // next launch once this has happened (contactswipe task #2862).
            document.dispatchEvent(new CustomEvent('wn:needs-build', { detail: { page: page } }));
            if (!cached) renderEmpty(page, 'This screen was just updated. The app is getting the new version, which can take a minute or two.');
            // A refresh after a write: what is on screen is from before it. Say so; live-update.js is fetching the new one.
            else if (fresh && window.showToast) showToast('info', 'Updating the app to show your latest changes…');
            toasts(json);
            return;
        }

        WnStore.put(page, params, json.markup, {
            view_hash: json.view_hash,
            js_hash: json.js_hash,
            js_hash2: json.js_hash2
        });
        render(page, json.markup);
        toasts(json);
    }

    function toasts(json) {
        if (json.toast && window.showToast) {
            ['success', 'error', 'warning', 'info'].forEach(function (k) {
                if (json.toast[k]) showToast(k === 'error' ? 'danger' : k, json.toast[k]);
            });
        }
    }

    // Query params of a ?page= URL, minus the router's own and the transport flags.
    function routeParams(query) {
        return (query || '').replace(/^[?&]/, '')
            .split('&')
            .filter(function (kv) { return kv && !/^(page|reloadView|mobile|wn_flash|wn_flash_sig)=/.test(kv); })
            .join('&');
    }

    /**
     * Where a form goes, as a route: {page, params}, or null when it isn't ours.
     * An empty action posts back to the current screen, as it would on the web.
     */
    function formRoute(form) {
        var action = form.getAttribute('action');
        if (action === null || action === '' || action === '#') {
            var cur = parse(location.hash);
            return { page: cur.page, params: cur.params };
        }
        if (/^[a-z][a-z0-9+.-]*:/i.test(action) || action.indexOf('//') === 0) return null;   // external
        var m = action.match(/^(?:index\.php)?\?(.*)$/);
        if (!m) return null;                          // a raw .php elsewhere: not a screen
        var pm = m[1].match(/(?:^|&)page=([^&#]*)/);
        return {
            page: pm ? decodeURIComponent(pm[1]) : parse(location.hash).page,
            params: routeParams(m[1].replace(/#.*$/, ''))
        };
    }

    var posting = false;

    /**
     * Submit a view's form the way the web does, inside the app.
     *
     * The views are desktop views, so their forms are desktop forms. Left alone, a submit
     * navigates the WebView to index.php?page=… — a file that doesn't exist in the bundle,
     * so every post form on a phone went nowhere. A GET form becomes a route; a POST goes to
     * the same ?page= URL the web posts to, in fragment mode, so the action runs unchanged
     * and the answer is the re-rendered screen with its flash as toasts. A redirect the page
     * answers with (post-redirect-get) is kept in fragment mode by core
     * (mobileAuthFunctions.php), so we may land on a different screen than we posted to.
     *
     * @return {boolean} true if handled here; false to let the form do what it would.
     */
    function submitForm(form, submitter) {
        if (form.hasAttribute('data-no-intercept')) return false;
        var t = form.getAttribute('target');
        if (t && t !== '_self') return false;
        if (form.closest('[data-screen="login"]')) return false;   // the bundled login has its own handler
        var route = formRoute(form);
        if (!route) return false;

        var fd = new FormData(form);
        if (submitter && submitter.name && !submitter.disabled) fd.append(submitter.name, submitter.value || '');

        var method = (form.getAttribute('method') || 'get').toLowerCase();
        if (method !== 'post') {
            var q = [];
            fd.forEach(function (v, k) {
                if (typeof v === 'string') q.push(encodeURIComponent(k) + '=' + encodeURIComponent(v));
            });
            var all = [route.params, q.join('&')].filter(Boolean).join('&');
            location.hash = '#/' + route.page + (all ? '?' + all : '');
            return true;
        }

        if (!Platform.online()) {
            if (window.showToast) showToast('warning', 'You\'re offline. Nothing was sent.');
            return true;
        }
        if (posting) return true;   // a double tap must not send it twice
        posting = true;

        var buttons = form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]');
        buttons.forEach(function (b) { b.disabled = true; });
        var done = function () {
            posting = false;
            buttons.forEach(function (b) { b.disabled = false; });
            hideLoading();
        };
        showLoading();

        var url = window.WN_ENV.APP_BASE + 'index.php?page=' + encodeURIComponent(route.page)
                + (route.params ? '&' + route.params : '')
                + '&reloadView=true&mobile=1';

        fetch(url, {
            method: 'POST',
            body: fd,
            headers: window.WnApi.headers(),
            credentials: window.WN_ENV.BUNDLED ? 'omit' : 'same-origin',
            cache: 'no-store'
        })
            .then(function (r) {
                if (r.status === 401 || r.status === 403) throw new Error('unauthorized');
                var type = r.headers.get('content-type') || '';
                if (type.indexOf('json') === -1) throw new Error('not-a-fragment');
                return r.json().then(function (json) { return { json: json, url: r.url || '' }; });
            })
            .then(function (res) {
                done();
                var json = res.json;
                if (json.markup === undefined) {
                    // An action that answered with the plain API envelope and no view.
                    if (json.error) showAlert('danger', json.error);
                    else if (json.success) showAlert('success', json.success);
                    reload();
                    return;
                }
                // Where we actually landed — a post-redirect-get may have moved us on.
                var page = json.page || route.page;
                var qi = res.url.indexOf('?');
                var params = qi === -1 ? route.params : routeParams(res.url.slice(qi + 1).replace(/#.*$/, ''));
                var hash = '#/' + page + (params ? '?' + params : '');
                if (hash !== location.hash) {
                    // Record the route without a hashchange: the screen is already here.
                    if (page !== current) { stack.push(page); history.pushState(null, '', hash); }
                    else history.replaceState(null, '', hash);
                }
                land(page, params, json, true);
            })
            .catch(function (err) {
                done();
                if (err.message === 'unauthorized') return toLogin();
                if (!Platform.online()) {
                    document.body.classList.add('wn-offline');
                    if (window.showToast) showToast('warning', 'You\'re offline. It may not have been saved.');
                    return;
                }
                if (window.WnReport) WnReport.signal('form-post-fail', route.page);
                if (window.showToast) showToast('danger', 'That didn\'t go through. Please try again.');
            });
        return true;
    }

    /**
     * Route every view form through submitForm. Bubble phase, so a view's own submit
     * handler runs first and a preventDefault there (its own fetch, a declined confirm())
     * is respected. form.submit() skips the submit event entirely, so it is routed too.
     */
    function interceptForms() {
        document.addEventListener('submit', function (e) {
            if (e.defaultPrevented) return;
            var form = e.target;
            if (!form || form.tagName !== 'FORM') return;
            if (submitForm(form, e.submitter || null)) e.preventDefault();
        }, false);

        var nativeSubmit = HTMLFormElement.prototype.submit;
        HTMLFormElement.prototype.submit = function () {
            if (!submitForm(this, null)) nativeSubmit.call(this);
        };
    }

    function reload() { go(location.hash, false, true); }

    /** Draw an empty-state message in a screen without running the screen's code. */
    function renderEmpty(page, msg) { render(page, emptyState(page, msg), true); }

    function emptyState(page, msg) {
        return '<div class="text-center text-muted py-5"><p class="mb-0">' + msg + '</p></div>';
    }

    function toLogin() {
        // No server to navigate to inside the bundle: the login SCREEN is part of
        // the shell (core's vendored m/ screens), so route to it like any other.
        location.hash = '#/login';
    }

    /**
     * Intercept the views' own navigation links.
     *
     * The screens are desktop views, so their links are desktop links —
     * `<a href="index.php?page=circle&id=5">`. In a browser tab those work; in the
     * mobile shell they'd navigate the WebView to a URL that does not exist. Desktop
     * solves this with spa-nav.js; the shell does the same here, rewriting a page link
     * into a hash route so the router handles it. Without this you can tap into nothing —
     * the dashboard's circle links, a circle's dinner links, all dead. It is the single
     * thing that makes navigation past the tab bar work.
     */
    function interceptLinks() {
        document.addEventListener('click', function (e) {
            if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey) return;

            var a = e.target.closest('a[href]');
            if (!a || a.hasAttribute('data-no-route')) return;
            // target="_blank" to a web page: the iOS WebView has no second window, so the tap did
            // nothing ("Your beta page doesn't go anywhere"). In the app,
            // open it in the system browser; on the web the browser opens the new tab itself.
            if (a.getAttribute('target') === '_blank') {
                if (window.WN_ENV && window.WN_ENV.BUNDLED && /^https?:/i.test(a.href || '')) {
                    e.preventDefault();
                    Platform.openExternal(a.href);
                }
                return;
            }

            var href = a.getAttribute('href');
            if (!href) return;

            // A same-page hash link (e.g. dinner.php's <a href="#date-vote">) must
            // scroll — but we CANNOT let the browser write "#date-vote" over our
            // "#/dinner?id=2" route. If it did, the next reload() (vivAct fires one
            // after every write) would boot the router at a bogus "date-vote" page and
            // land on a broken screen — exactly the "clicking vote goes to a broken
            // page" report. So we scroll to the target ourselves and keep the route
            // hash intact. A "#/…" href is a real route; leave that to hashchange.
            if (href.charAt(0) === '#') {
                if (href.length > 1 && href.charAt(1) !== '/') {
                    e.preventDefault();
                    var target = document.getElementById(href.slice(1));
                    if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
                return;
            }

            // A real external link leaves the app (in the WebView, via the system browser).
            if (/^(https?:|mailto:|tel:)/i.test(href)) {
                if (window.WN_ENV.BUNDLED && /^https?:/i.test(href)) {
                    e.preventDefault();
                    Platform.openExternal(href);
                }
                return;
            }

            // Only ?page= links are screens. Anything else (a raw .php, a file) we leave.
            var m = href.match(/[?&]page=([^&#]+)([^#]*)/);
            if (!m) return;

            e.preventDefault();

            var page = decodeURIComponent(m[1]);
            var extra = (m[2] || '').replace(/^&/, '')
                .split('&')
                .filter(function (kv) { return kv && !/^(page|reloadView|mobile)=/.test(kv); })
                .join('&');

            location.hash = '#/' + page + (extra ? '?' + extra : '');
        }, false);
    }

    /**
     * Intercept the notification-bell dropdown (task #991).
     *
     * core's notifications.js (admin/assets/js/notifications.js) binds its own
     * click handler to each bell item that, after marking read, does a hard
     * `window.location.href = <action_url>` — e.g. "index.php?page=dinner&id=5".
     * In a browser tab that navigates fine; the web bundle also has the m/index.php
     * shim to catch it. But on-device (app://localhost, no PHP runtime) that URL
     * resolves to a file that does not exist, so the WebView goes blank — the
     * "clicking a notification in the top menu goes to a blank screen" report.
     *
     * We beat core to it with a CAPTURE-phase listener: it runs before the item's
     * own (bubble-phase) handler, so stopping propagation here keeps core's
     * hard-navigation from ever firing. We then do the two things it would have —
     * mark that notification read, and open the target — but as a hash route the router owns,
     * which works identically on-device and on the web.
     */
    function interceptNotifications() {
        document.addEventListener('click', function (e) {
            if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey) return;

            var item = e.target.closest('[data-notification-id]');
            if (!item) return;
            // Only the bell dropdown's items carry action_url; the full notifications
            // screen (views/notifications.php) routes through interceptLinks as usual.
            if (!item.closest('#notifDropdown, #notifList')) return;

            e.preventDefault();
            e.stopImmediatePropagation(); // keep core's window.location.href handler from running

            // Mirror core: mark only the clicked notification read.
            var notifId = item.getAttribute('data-notification-id');
            if (window.apiPost && notifId) apiPost('markNotificationRead', { notification_id: notifId }, function () {});

            // Close the open dropdown so it isn't left hanging over the new screen.
            var menu = item.closest('.dropdown-menu');
            if (menu) menu.classList.remove('show');

            // Turn the desktop-shaped action_url into a hash route. Empty/unclickable
            // notifications fall back to the notifications screen, same as core.
            var url = item.getAttribute('data-action-url') || '';
            var m = url.match(/[?&]page=([^&#]+)([^#]*)/);
            if (!m) { location.hash = '#/notifications'; return; }

            var page = decodeURIComponent(m[1]);
            var extra = (m[2] || '').replace(/^&/, '')
                .split('&')
                .filter(function (kv) { return kv && !/^(page|reloadView|mobile)=/.test(kv); })
                .join('&');
            location.hash = '#/' + page + (extra ? '?' + extra : '');
        }, true); // capture — must run before core's per-item bubble handler
    }

    return {
        start: function () {
            // template.php's own content area — the same #content-dynamic the desktop
            // app swaps on navigation. The router owns it now instead of spa-nav.
            mount = document.getElementById('content-dynamic') || document.getElementById('wn-screens');
            window.addEventListener('hashchange', function () {
                // Only "#/page" hashes are routes. A plain "#section" anchor (a view links
                // to its own subsection, e.g. dinner.php's <a href="#date-vote">) belongs to
                // the browser — routing it would fetch a non-existent "date-vote" screen.
                if (location.hash && location.hash.indexOf('#/') !== 0) return;
                go(location.hash);
            });
            interceptLinks();
            interceptNotifications();
            interceptForms();

            Platform.onBack(function () {
                if (stack.length > 1) { stack.pop(); location.hash = '#/' + stack[stack.length - 1]; }
                else if (Platform.isDevice && navigator.app) { navigator.app.exitApp(); }
            });

            // Restarted into a new bundle (live-update.js): back to the screen it was on
            var back = null;
            try { back = JSON.parse(localStorage.getItem('wn_lu_resume') || 'null'); localStorage.removeItem('wn_lu_resume'); } catch (e) {}
            if (back && /^#\/./.test(back.hash || '') && Math.abs(Date.now() - back.at) < 120000) history.replaceState(null, '', back.hash);
            go(location.hash || '#/' + home());
        },

        go: go,
        home: home,
        toLogin: toLogin,
        current: function () { return current; },

        /** Re-fetch the current screen. The views call this by name after a write. */
        reload: reload
    };
})();

/**
 * The views' own code calls reloadView() (desktop: spa-nav.js) and, in a few
 * places, window.location.reload(). Give them the name they already use, so the
 * hoisted code needs no edit — it just re-fetches the fragment instead of the page.
 */
window.reloadView = function () { window.WnRouter.reload(); };

/**
 * Same idea for spaNavigate(url), desktop spa-nav.js's "open this screen". Views call it with
 * an "index.php?page=x&id=5" URL. Without it on the device, their `if (window.spaNavigate)`
 * fallback did `location.href = url`, which on app://localhost / https://localhost points at a
 * file the bundle does not have: the WebView goes nowhere, or blank. (pwt TestFlight 11-26: a
 * three-card pull dealt the cards, then sat on the Oracle screen forever.) A URL with no
 * page= (an outside link) still navigates the normal way.
 */
window.spaNavigate = function (url) {
    var m = String(url || '').match(/[?&]page=([^&#]+)([^#]*)/);
    if (!m) { window.location.href = url; return; }
    var extra = (m[2] || '').replace(/^&/, '').split('&')
        .filter(function (kv) { return kv && !/^(page|reloadView|mobile)=/.test(kv); }).join('&');
    location.hash = '#/' + decodeURIComponent(m[1]) + (extra ? '?' + extra : '');
};
