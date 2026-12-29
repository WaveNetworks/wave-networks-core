/**
 * notifications.js
 * Bell icon dropdown, badge polling, and Web Push subscription management.
 */

(function() {
    'use strict';
    // wn-i18n.js gives wnT(); an app that doesn't load it gets the English.
    var wnT = window.wnT || function (key, def, params) {
        return String(def).replace(/\{(\w+)\}/g, function (m, n) { return params && params[n] != null ? params[n] : m; });
    };

    var POLL_INTERVAL = 60000; // 60 seconds
    var pollTimer = null;
    var cachedNotifications = [];

    // Guarded apiPost — bs-init.js defines apiPost, but may fail to load or
    // be loaded out of order in some child-app templates. Using typeof avoids
    // a ReferenceError on undeclared globals.
    function safeApiPost(action, params, callback) {
        if (typeof apiPost !== 'function') {
            if (callback) callback({ error: 'apiPost unavailable' });
            return;
        }
        apiPost(action, params, callback);
    }

    // ─── BELL BADGE & DROPDOWN ──────────────────────────────────────────────

    function updateBadge(count) {
        var badge = document.getElementById('notifBadge');
        if (!badge) return;

        count = parseInt(count, 10) || 0;
        if (count > 0) {
            badge.textContent = count > 99 ? '99+' : count;
            badge.classList.remove('d-none');
        } else {
            badge.classList.add('d-none');
        }
    }

    function fetchNotifications(callback) {
        safeApiPost('getNotifications', { limit: 5 }, function(json) {
            if (json.results) {
                cachedNotifications = json.results.notifications || [];
                updateBadge(json.results.unread_count || 0);
            }
            if (callback) callback(json);
        });
    }

    function renderDropdown() {
        var list = document.getElementById('notifList');
        if (!list) return;

        if (cachedNotifications.length === 0) {
            list.innerHTML = '<div class="text-center py-3 text-muted small">' + escapeHtml(wnT('core.bell.none', 'No notifications')) + '</div>';
            return;
        }

        var html = '';
        cachedNotifications.forEach(function(n) {
            var readClass = n.is_read === '1' || n.is_read === 1 ? 'opacity-50' : '';
            var timeAgo = formatTimeAgo(n.created);
            var icon = n.category_icon || 'bi-bell';

            html += '<a href="#" class="dropdown-item px-3 py-2 border-bottom ' + readClass + '" ' +
                    'style="white-space: normal;" ' +
                    'data-notification-id="' + n.notification_id + '" ' +
                    'data-action-url="' + (n.action_url || '') + '">' +
                    '<div class="d-flex align-items-start">' +
                    '<i class="bi ' + icon + ' me-2 mt-1 text-primary"></i>' +
                    '<div class="flex-grow-1">' +
                    '<div class="fw-semibold small">' + escapeHtml(n.title) + '</div>' +
                    '<div class="text-muted small">' + escapeHtml(n.body || '') + '</div>' +
                    '<div class="text-muted" style="font-size: 0.7rem;">' + timeAgo + '</div>' +
                    '</div></div></a>';
        });

        list.innerHTML = html;
        watchSeen(list);

        // Click handlers
        list.querySelectorAll('[data-notification-id]').forEach(function(el) {
            el.addEventListener('click', function(e) {
                e.preventDefault();
                var url = this.getAttribute('data-action-url');
                var notifId = this.getAttribute('data-notification-id');
                var destination = url || ('index.php?page=notifications#notif-' + notifId);

                // Mark ONLY the clicked notification read — "Mark all read" is the
                // separate #markAllReadBtn control.
                safeApiPost('markNotificationRead', { notification_id: notifId }, function() {
                    window.location.href = destination;
                });
            });
        });
    }

    // ─── MARK READ WHEN SEEN ─────────────────────────────────────────────────
    //
    // An unread notification is marked read once the user has actually seen it in
    // the open dropdown: at least 60% of its row inside the dropdown's visible area
    // for SEEN_DWELL ms, while the tab is visible. Only rows that met that bar are
    // marked, one markNotificationRead per id (never mark-all), so the rows below
    // the fold of a scrolled dropdown stay unread until they are scrolled to. The
    // row keeps its unread look for this opening (so the user can tell what was
    // new); the badge drops straight away and the next opening shows it read.
    // The POST is quiet: apiPost would toast "Notification marked as read." for
    // every row the user merely looked at.

    var SEEN_DWELL = 1000;
    var seenObserver = null;
    var seenTimers = {};
    var seenDone = {};

    function markSeenQuietly(notifId) {
        if (seenDone[notifId]) return;
        seenDone[notifId] = true;
        var fd = new FormData();
        fd.append('action', 'markNotificationRead');
        fd.append('notification_id', notifId);
        fetch('../api/index.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(json) {
                if (json && json.error) { seenDone[notifId] = false; return; }
                cachedNotifications.forEach(function(n) {
                    if (String(n.notification_id) === String(notifId)) n.is_read = 1;
                });
                var badge = document.getElementById('notifBadge');
                if (badge && !badge.classList.contains('d-none')) {
                    var left = (parseInt(badge.textContent, 10) || 0) - 1;
                    if (badge.textContent !== '99+') updateBadge(left);
                }
                document.dispatchEvent(new CustomEvent('wn:notification-read', { detail: { notification_id: notifId } }));
            })
            .catch(function() { seenDone[notifId] = false; });
    }

    function stopWatchingSeen() {
        if (seenObserver) { seenObserver.disconnect(); seenObserver = null; }
        Object.keys(seenTimers).forEach(function(id) { clearTimeout(seenTimers[id]); });
        seenTimers = {};
    }

    function watchSeen(list) {
        stopWatchingSeen();
        var menu = document.getElementById('notifDropdown') || list.closest('.dropdown-menu');
        if (!menu || !menu.classList.contains('show') || !('IntersectionObserver' in window)) return;

        seenObserver = new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                var id = entry.target.getAttribute('data-notification-id');
                if (entry.isIntersecting && entry.intersectionRatio >= 0.6) {
                    if (seenTimers[id]) return;
                    seenTimers[id] = setTimeout(function() {
                        delete seenTimers[id];
                        if (!document.hidden && menu.classList.contains('show')) markSeenQuietly(id);
                    }, SEEN_DWELL);
                } else if (seenTimers[id]) {
                    clearTimeout(seenTimers[id]);
                    delete seenTimers[id];
                }
            });
        }, { root: menu, threshold: [0, 0.6, 1] });

        cachedNotifications.forEach(function(n) {
            if (n.is_read === '1' || n.is_read === 1) return;
            var el = list.querySelector('[data-notification-id="' + n.notification_id + '"]');
            if (el) seenObserver.observe(el);
        });
    }

    function formatTimeAgo(dateStr) {
        var date = new Date(dateStr);
        var now = new Date();
        var diff = Math.floor((now - date) / 1000);

        if (diff < 60)   return wnT('core.bell.just_now', 'Just now');
        if (diff < 3600) return wnT('core.bell.minutes_ago', '{n}m ago', { n: Math.floor(diff / 60) });
        if (diff < 86400) return wnT('core.bell.hours_ago', '{n}h ago', { n: Math.floor(diff / 3600) });
        if (diff < 604800) return wnT('core.bell.days_ago', '{n}d ago', { n: Math.floor(diff / 86400) });
        return date.toLocaleDateString();
    }

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = str || '';
        return div.innerHTML;
    }

    // ─── MARK ALL READ ──────────────────────────────────────────────────────

    function initMarkAllRead() {
        var btn = document.getElementById('markAllReadBtn');
        if (!btn) return;

        btn.addEventListener('click', function(e) {
            e.preventDefault();
            safeApiPost('markAllNotificationsRead', {}, function() {
                fetchNotifications(function() {
                    renderDropdown();
                });
            });
        });
    }

    // ─── DROPDOWN OPEN ──────────────────────────────────────────────────────

    function initDropdown() {
        var bell = document.getElementById('notificationBell');
        if (!bell) return;

        var dropdown = bell.querySelector('[data-bs-toggle="dropdown"]');
        if (!dropdown) return;

        dropdown.addEventListener('show.bs.dropdown', function() {
            fetchNotifications(function() {
                renderDropdown();
            });
        });
        // show.bs.dropdown fires before the menu has .show; if the list came back
        // first, start watching once it is actually open.
        dropdown.addEventListener('shown.bs.dropdown', function() {
            var list = document.getElementById('notifList');
            if (list && !seenObserver && list.querySelector('[data-notification-id]')) watchSeen(list);
        });
        dropdown.addEventListener('hide.bs.dropdown', stopWatchingSeen);
    }

    // ─── PUSH SUBSCRIPTION ──────────────────────────────────────────────────

    function isPushSupported() {
        return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    }

    function initPushSubscription() {
        if (!isPushSupported()) return;

        // Register service worker
        var core = document.documentElement.getAttribute('data-wn-core') || '../';
        navigator.serviceWorker.register(core + 'sw.js', { scope: core })
            .then(function(registration) {
                // Check existing subscription
                return registration.pushManager.getSubscription().then(function(subscription) {
                    if (subscription) {
                        // Already subscribed — send to server in case it's new session
                        sendSubscriptionToServer(subscription);
                    }
                    // Store registration for later use
                    window._swRegistration = registration;
                });
            })
            .catch(function(err) {
                console.log('SW registration failed:', err);
            });
    }

    /**
     * Subscribe to push notifications. Call from UI button.
     */
    window.subscribeToPush = function() {
        if (!isPushSupported()) {
            showAlert('warning', 'Push notifications are not supported in this browser.');
            return;
        }

        // First get VAPID public key from server
        safeApiPost('getVapidPublicKey', {}, function(json) {
            var publicKey = json.results ? json.results.vapid_public_key : '';
            if (!publicKey) {
                showAlert('warning', 'Push notifications are not configured on this server.');
                return;
            }

            var reg = window._swRegistration;
            if (!reg) {
                showAlert('danger', 'Service worker not registered. Please reload the page.');
                return;
            }

            // Convert VAPID key
            var applicationServerKey = urlBase64ToUint8Array(publicKey);

            reg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: applicationServerKey
            })
            .then(function(subscription) {
                sendSubscriptionToServer(subscription);
                showAlert('success', 'Push notifications enabled!');
                // Update any UI elements
                updatePushUI('granted');
            })
            .catch(function(err) {
                if (Notification.permission === 'denied') {
                    showAlert('warning', 'Push notifications are blocked. Please enable them in your browser settings.');
                    updatePushUI('denied');
                } else {
                    showAlert('danger', 'Failed to subscribe: ' + err.message);
                }
            });
        });
    };

    /**
     * Unsubscribe from push notifications. Call from UI button.
     */
    window.unsubscribeFromPush = function() {
        if (!window._swRegistration) return;

        window._swRegistration.pushManager.getSubscription().then(function(subscription) {
            if (!subscription) return;

            var endpoint = subscription.endpoint;

            subscription.unsubscribe().then(function() {
                safeApiPost('unregisterPushSubscription', { endpoint: endpoint }, function() {
                    showAlert('success', 'Push notifications disabled.');
                    updatePushUI('default');
                });
            });
        });
    };

    function sendSubscriptionToServer(subscription) {
        var key   = subscription.getKey('p256dh');
        var auth  = subscription.getKey('auth');

        safeApiPost('registerPushSubscription', {
            endpoint: subscription.endpoint,
            p256dh:   key  ? btoa(String.fromCharCode.apply(null, new Uint8Array(key)))  : '',
            auth:     auth ? btoa(String.fromCharCode.apply(null, new Uint8Array(auth))) : ''
        });
    }

    function updatePushUI(permission) {
        var enableBtn  = document.getElementById('enablePushBtn');
        var disableBtn = document.getElementById('disablePushBtn');
        var statusText = document.getElementById('pushStatus');

        if (enableBtn)  enableBtn.classList.toggle('d-none', permission === 'granted' || permission === 'denied');
        if (disableBtn) disableBtn.classList.toggle('d-none', permission !== 'granted');
        if (statusText) {
            if (permission === 'granted')     statusText.textContent = 'Push notifications are enabled';
            else if (permission === 'denied') statusText.textContent = 'Push notifications are blocked in your browser';
            else                              statusText.textContent = 'Push notifications are not enabled';
        }
    }

    function urlBase64ToUint8Array(base64String) {
        var padding = '='.repeat((4 - base64String.length % 4) % 4);
        var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        var rawData = window.atob(base64);
        var outputArray = new Uint8Array(rawData.length);
        for (var i = 0; i < rawData.length; i++) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
    }

    // ─── POLLING ────────────────────────────────────────────────────────────

    function startPolling() {
        fetchNotifications();
        pollTimer = setInterval(function() {
            fetchNotifications();
        }, POLL_INTERVAL);
    }

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    // Pause polling when tab is hidden
    document.addEventListener('visibilitychange', function() {
        if (document.hidden) {
            stopPolling();
        } else {
            startPolling();
        }
    });

    // ─── WHAT'S NEW ─────────────────────────────────────────────────────────
    // The app's published changelog from the control plane (getWhatsNew). A megaphone next to the bell,
    // shown only when there is something published; a dot until the newest entry is seen.

    var WN_SEEN_KEY = 'wn_whats_new_seen';

    function escHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function whatsNewModal(entries) {
        var m = document.getElementById('whatsNewModal');
        if (!m) {
            m = document.createElement('div');
            m.className = 'modal fade';
            m.id = 'whatsNewModal';
            m.tabIndex = -1;
            m.innerHTML = '<div class="modal-dialog modal-dialog-scrollable"><div class="modal-content">' +
                '<div class="modal-header"><h5 class="modal-title"><i class="bi bi-megaphone me-2"></i>What\'s new</h5>' +
                '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>' +
                '<div class="modal-body" id="whatsNewBody"></div></div></div>';
            document.body.appendChild(m);
        }
        var badge = { 'new': 'bg-success', improved: 'bg-primary', fixed: 'bg-secondary' };
        var html = '', week = '';
        entries.forEach(function(e) {
            if (e.week !== week) {
                week = e.week;
                html += '<h6 class="text-muted small text-uppercase mt-3 mb-2">Week of ' + escHtml(e.entry_date) + '</h6>';
            }
            html += '<div class="mb-2"><span class="badge ' + (badge[e.kind] || 'bg-secondary') + ' me-2">' +
                    escHtml(e.kind) + '</span><span class="fw-semibold">' + escHtml(e.title) + '</span>' +
                    (e.body ? '<div class="small text-muted">' + escHtml(e.body) + '</div>' : '') + '</div>';
        });
        document.getElementById('whatsNewBody').innerHTML = html;
        if (window.bootstrap && bootstrap.Modal) bootstrap.Modal.getOrCreateInstance(m).show();
    }

    function initWhatsNew() {
        var bell = document.getElementById('notificationBell');
        if (!bell || document.getElementById('whatsNewBtn')) return;
        safeApiPost('getWhatsNew', {}, function(json) {
            var entries = (json && json.results && json.results.entries) || [];
            if (!entries.length) return;
            var newest = entries[0].entry_date || '';
            var seen = '';
            try { seen = localStorage.getItem(WN_SEEN_KEY) || ''; } catch (e) {}
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.id = 'whatsNewBtn';
            btn.title = 'What\'s new';
            btn.className = 'btn btn-sm btn-outline-light position-relative me-2';
            btn.innerHTML = '<i class="bi bi-megaphone"></i>' + (newest > seen
                ? '<span class="position-absolute top-0 start-100 translate-middle p-1 bg-danger rounded-circle" id="whatsNewDot"></span>' : '');
            btn.addEventListener('click', function() {
                try { localStorage.setItem(WN_SEEN_KEY, newest); } catch (e) {}
                var dot = document.getElementById('whatsNewDot');
                if (dot) dot.remove();
                whatsNewModal(entries);
            });
            bell.parentNode.insertBefore(btn, bell);
        });
    }

    // ─── INIT ───────────────────────────────────────────────────────────────

    document.addEventListener('DOMContentLoaded', function() {
        // Only init if bell icon exists (user is logged in)
        if (!document.getElementById('notificationBell')) return;

        initWhatsNew();
        initDropdown();
        initMarkAllRead();
        startPolling();
        initPushSubscription();

        // Set initial push UI state
        if (isPushSupported()) {
            updatePushUI(Notification.permission);
        }
    });

})();
