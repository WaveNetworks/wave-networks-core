<?php
/**
 * views/settings.php
 * System settings: registration mode, SMTP, reCAPTCHA.
 */
$page_title = 'Settings';

if (!has_role('admin')) {
    $_SESSION['error'] = 'Admin access required.';
    header('Location: index.php?page=dashboard');
    exit;
}

$settings = db_fetch(db_query("SELECT * FROM auth_settings WHERE setting_id = 1"));
$currentMode = $settings['registration_mode'] ?? 'open';
$branding = get_branding();
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h3>Settings</h3>
</div>

<div class="row">
    <div class="col-md-6">
        <div class="card mb-4">
            <div class="card-header"><strong>Registration Mode</strong></div>
            <div class="card-body">
                <form method="post">
                    <input type="hidden" name="action" value="setRegistrationMode">

                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="registration_mode" id="mode_open" value="open" <?= $currentMode === 'open' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="mode_open">
                            <strong>Open</strong> — Anyone can register
                        </label>
                    </div>

                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="registration_mode" id="mode_confirm" value="confirm" <?= $currentMode === 'confirm' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="mode_confirm">
                            <strong>Email Confirmation</strong> — Must verify email
                        </label>
                    </div>

                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="registration_mode" id="mode_invite" value="invite" <?= $currentMode === 'invite' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="mode_invite">
                            <strong>Invite Only</strong> — Requires invite token
                        </label>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="radio" name="registration_mode" id="mode_closed" value="closed" <?= $currentMode === 'closed' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="mode_closed">
                            <strong>Closed</strong> — No new registrations
                        </label>
                    </div>

                    <button type="submit" class="btn btn-primary">Save</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <div class="card mb-4">
            <div class="card-header"><strong>System Info</strong></div>
            <div class="card-body">
                <p><strong>PHP Version:</strong> <?= h(PHP_VERSION) ?></p>
                <p><strong>Admin Version:</strong> <?= h(defined('WN_ADMIN_VERSION') ? WN_ADMIN_VERSION : 'unknown') ?></p>
                <?php foreach (detect_child_app_versions() as $appName => $appVer) { ?>
                <p><strong><?= h($appName) ?>:</strong> <?= h($appVer) ?></p>
                <?php } ?>
                <p><strong>Shards Configured:</strong> <?= count($shardConfigs ?? []) ?></p>
                <p><strong>SMTP:</strong> <?= !empty($smtp_host) ? h($smtp_host) : '<span class="text-muted">Not configured</span>' ?></p>
                <p><strong>reCAPTCHA:</strong> <?= recaptcha_enabled() ? 'Enabled' : '<span class="text-muted">Disabled</span>' ?></p>
                <p><strong>Files Location:</strong> <code><?= h($files_location ?? 'Not set') ?></code></p>
                <hr>
                <p class="mb-0"><a href="index.php?page=onboarding_tours"><i class="bi bi-compass me-1"></i>Manage onboarding tours</a></p>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="card mb-4">
            <div class="card-header"><strong>Branding &amp; Manifest</strong></div>
            <div class="card-body">
                <form method="post" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="saveBranding">

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="site_name" class="form-label">Site Name</label>
                            <input type="text" class="form-control" id="site_name" name="site_name" value="<?= h($branding['site_name']) ?>" maxlength="100">
                            <div class="form-text">Appears in titles, sidebar, and auth pages.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="site_short_name" class="form-label">Short Name</label>
                            <input type="text" class="form-control" id="site_short_name" name="site_short_name" value="<?= h($branding['site_short_name']) ?>" maxlength="30">
                            <div class="form-text">Used in the PWA manifest (max 30 chars).</div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="site_description" class="form-label">Description</label>
                            <input type="text" class="form-control" id="site_description" name="site_description" value="<?= h($branding['site_description']) ?>" maxlength="255">
                            <div class="form-text">PWA manifest description.</div>
                        </div>
                    </div>

                    <hr class="my-3">
                    <h6 class="mb-3">Chrome Colors <small class="text-muted">(browser toolbar &amp; PWA splash screen)</small></h6>
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="theme_color_light" class="form-label"><i class="bi bi-sun"></i> Light Mode Theme Color</label>
                            <div class="input-group">
                                <input type="color" class="form-control form-control-color" id="theme_color_light_picker" value="<?= h($branding['theme_color_light'] ?? '#ffffff') ?>">
                                <input type="text" class="form-control" id="theme_color_light" name="theme_color_light" value="<?= h($branding['theme_color_light'] ?? '#ffffff') ?>" maxlength="7" pattern="#[0-9a-fA-F]{6}">
                            </div>
                            <div class="form-text">Browser toolbar color in light mode.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="theme_color_dark" class="form-label"><i class="bi bi-moon"></i> Dark Mode Theme Color</label>
                            <div class="input-group">
                                <input type="color" class="form-control form-control-color" id="theme_color_dark_picker" value="<?= h($branding['theme_color_dark'] ?? '#212529') ?>">
                                <input type="text" class="form-control" id="theme_color_dark" name="theme_color_dark" value="<?= h($branding['theme_color_dark'] ?? '#212529') ?>" maxlength="7" pattern="#[0-9a-fA-F]{6}">
                            </div>
                            <div class="form-text">Browser toolbar color in dark mode.</div>
                        </div>
                    </div>
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="background_color_light" class="form-label"><i class="bi bi-sun"></i> Light Mode Background Color</label>
                            <div class="input-group">
                                <input type="color" class="form-control form-control-color" id="background_color_light_picker" value="<?= h($branding['background_color_light'] ?? '#ffffff') ?>">
                                <input type="text" class="form-control" id="background_color_light" name="background_color_light" value="<?= h($branding['background_color_light'] ?? '#ffffff') ?>" maxlength="7" pattern="#[0-9a-fA-F]{6}">
                            </div>
                            <div class="form-text">PWA splash screen background in light mode.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="background_color_dark" class="form-label"><i class="bi bi-moon"></i> Dark Mode Background Color</label>
                            <div class="input-group">
                                <input type="color" class="form-control form-control-color" id="background_color_dark_picker" value="<?= h($branding['background_color_dark'] ?? '#212529') ?>">
                                <input type="text" class="form-control" id="background_color_dark" name="background_color_dark" value="<?= h($branding['background_color_dark'] ?? '#212529') ?>" maxlength="7" pattern="#[0-9a-fA-F]{6}">
                            </div>
                            <div class="form-text">PWA splash screen background in dark mode.</div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="logo" class="form-label">Logo</label>
                            <?php if (!empty($branding['logo_path'])) { ?>
                            <div class="mb-2">
                                <img src="../branding/<?= h($branding['logo_path']) ?>" alt="Current logo" style="max-height: 48px;" class="border rounded p-1">
                            </div>
                            <?php } ?>
                            <input type="file" class="form-control" id="logo" name="logo" accept="image/png,image/jpeg,image/svg+xml,image/x-icon,image/webp">
                            <div class="form-text">Shown in sidebar and auth pages. PNG, JPG, SVG, ICO, or WebP. Max 2 MB.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="logo_dark" class="form-label">Logo (Dark Mode)</label>
                            <?php if (!empty($branding['logo_dark_path'])) { ?>
                            <div class="mb-2">
                                <img src="../branding/<?= h($branding['logo_dark_path']) ?>" alt="Current dark logo" style="max-height: 48px;" class="border rounded p-1 bg-dark">
                                <div class="form-check mt-1">
                                    <input class="form-check-input" type="checkbox" id="remove_logo_dark" name="remove_logo_dark" value="1">
                                    <label class="form-check-label small" for="remove_logo_dark">Remove dark logo</label>
                                </div>
                            </div>
                            <?php } ?>
                            <input type="file" class="form-control" id="logo_dark" name="logo_dark" accept="image/png,image/jpeg,image/svg+xml,image/x-icon,image/webp">
                            <div class="form-text">Light-colored variant for dark backgrounds. Falls back to the main logo if not set.</div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="favicon" class="form-label">Favicon</label>
                            <?php if (!empty($branding['favicon_path'])) { ?>
                            <div class="mb-2">
                                <img src="../branding/<?= h($branding['favicon_path']) ?>" alt="Current favicon" style="max-height: 32px;" class="border rounded p-1">
                            </div>
                            <?php } ?>
                            <input type="file" class="form-control" id="favicon" name="favicon" accept="image/png,image/jpeg,image/svg+xml,image/x-icon,image/vnd.microsoft.icon,image/webp">
                            <div class="form-text">Browser tab icon and PWA icon. Max 2 MB.</div>
                        </div>
                    </div>

                    <hr class="my-3">
                    <h6 class="mb-3">PWA Screenshots <small class="text-muted">(optional — enables richer install UI)</small></h6>
                    <div class="row mb-3">
                        <div class="col-md-4">
                            <label for="pwa_screenshot_wide" class="form-label">Desktop Screenshot</label>
                            <?php if (!empty($branding['pwa_screenshot_wide'])) { ?>
                            <div class="mb-2">
                                <img src="../branding/<?= h($branding['pwa_screenshot_wide']) ?>" alt="Desktop screenshot" style="max-height: 80px;" class="border rounded p-1">
                            </div>
                            <?php } ?>
                            <input type="file" class="form-control" id="pwa_screenshot_wide" name="pwa_screenshot_wide" accept="image/png,image/jpeg,image/webp">
                            <div class="form-text">Landscape, 1280×720 or wider. PNG, JPG, or WebP. Max 2 MB.</div>
                        </div>
                        <div class="col-md-4">
                            <label for="pwa_screenshot_tablet" class="form-label">Tablet Screenshot</label>
                            <?php if (!empty($branding['pwa_screenshot_tablet'])) { ?>
                            <div class="mb-2">
                                <img src="../branding/<?= h($branding['pwa_screenshot_tablet']) ?>" alt="Tablet screenshot" style="max-height: 80px;" class="border rounded p-1">
                            </div>
                            <?php } ?>
                            <input type="file" class="form-control" id="pwa_screenshot_tablet" name="pwa_screenshot_tablet" accept="image/png,image/jpeg,image/webp">
                            <div class="form-text">Landscape tablet, ~1024×768. PNG, JPG, or WebP. Max 2 MB.</div>
                        </div>
                        <div class="col-md-4">
                            <label for="pwa_screenshot_mobile" class="form-label">Mobile Screenshot</label>
                            <?php if (!empty($branding['pwa_screenshot_mobile'])) { ?>
                            <div class="mb-2">
                                <img src="../branding/<?= h($branding['pwa_screenshot_mobile']) ?>" alt="Mobile screenshot" style="max-height: 80px;" class="border rounded p-1">
                            </div>
                            <?php } ?>
                            <input type="file" class="form-control" id="pwa_screenshot_mobile" name="pwa_screenshot_mobile" accept="image/png,image/jpeg,image/webp">
                            <div class="form-text">Portrait, ~390×844. PNG, JPG, or WebP. Max 2 MB.</div>
                        </div>
                    </div>

<?php
                    // ── App Store assets ─────────────────────────────────────
                    // Rendered from the shared slot catalogue, so adding a slot in
                    // brandingValidation.php adds it here with no template edit.
                    //
                    // Only shown when the app actually ships a mobile binary. EVERY app
                    // needs the PWA assets above; only some will ever see a store, and
                    // presenting nine empty store slots to a web-only app reads as nine
                    // pieces of missing work that will never be done.
                    $wn_brand_dir   = rtrim($GLOBALS['files_location'] ?? '', '/') . '/branding';
                    $wn_ships_mobile = function_exists('branding_app_ships_mobile')
                        && branding_app_ships_mobile(__DIR__ . '/../..');
                    if ($wn_ships_mobile && function_exists('branding_slot_specs')) {
                        $wn_store_slots = branding_slot_specs('store');
                        // One line of plain English per slot, generated from the spec —
                        // a store rejection is expensive, so the requirement has to be
                        // visible BEFORE the upload, not discovered after.
                        $wn_spec_text = function ($spec) {
                            $bits = [];
                            if (!empty($spec['sizes'])) {
                                $bits[] = implode(' or ', array_map(function ($z) { return $z[0] . '×' . $z[1]; }, $spec['sizes'])) . ' px';
                            } else {
                                if (!empty($spec['min_w'])) $bits[] = 'min ' . $spec['min_w'] . 'px wide';
                                if (!empty($spec['max_w'])) $bits[] = 'max ' . $spec['max_w'] . 'px wide';
                            }
                            if (isset($spec['alpha']) && $spec['alpha'] === false) $bits[] = 'no transparency';
                            if (!empty($spec['formats'])) $bits[] = strtoupper(implode('/', $spec['formats']));
                            if (!empty($spec['min_count'])) $bits[] = 'at least ' . $spec['min_count'];
                            return implode(' · ', $bits);
                        };
                ?>
                    <hr class="my-3">
                    <h6 class="mb-1"><i class="bi bi-google-play me-1"></i><i class="bi bi-apple me-2"></i>App Store Assets</h6>
                    <p class="form-text mt-0 mb-3">
                        Shown because this app ships a mobile build. Each file is checked against the
                        store&rsquo;s rules on upload &mdash; wrong dimensions and stray transparency are
                        rejections, so they are refused here rather than by Apple or Google days later.
                    </p>
                    <div class="row">
                    <?php foreach ($wn_store_slots as $wn_slot => $wn_spec) {
                        $wn_have = function_exists('branding_find_asset') ? branding_find_asset($wn_brand_dir, $wn_slot) : null; ?>
                        <div class="col-md-4 mb-3">
                            <label for="<?= h($wn_slot) ?>" class="form-label"><?= h($wn_spec['label']) ?></label>
                            <?php if ($wn_have) { ?>
                            <div class="mb-2">
                                <img src="../branding/<?= h($wn_have) ?>" alt="" style="max-height:64px;" class="border rounded p-1">
                            </div>
                            <?php } ?>
                            <input type="file" class="form-control form-control-sm" id="<?= h($wn_slot) ?>" name="<?= h($wn_slot) ?>"
                                   accept="image/png,image/jpeg">
                            <div class="form-text"><?= h($wn_spec_text($wn_spec)) ?></div>
                            <?php if (!empty($wn_spec['help'])) { ?>
                            <div class="form-text text-warning-emphasis"><?= h($wn_spec['help']) ?></div>
                            <?php } ?>
                            <?php if (!empty($wn_spec['derived_from'])) { ?>
                            <div class="form-text fst-italic">Derived from the app icon master if left empty.</div>
                            <?php } ?>
                        </div>
                    <?php } ?>
                    </div>
                <?php } ?>

                    <button type="submit" class="btn btn-primary">Save Branding</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Updates -->
<div class="row">
    <div class="col-12">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <strong>Updates</strong>
                <button type="button" class="btn btn-sm btn-outline-primary" id="btnCheckUpdates">
                    <i class="bi bi-arrow-clockwise"></i> Check for Updates
                </button>
            </div>
            <div class="card-body" id="updateCheckResults">
                <?php $detectedApps = detect_child_app_versions(); ?>
                <div class="row">
                    <div class="col-md-<?= $detectedApps ? '6' : '12' ?>">
                        <h6>Admin Core</h6>
                        <p class="mb-1"><strong>Installed:</strong> <?= h(defined('WN_ADMIN_VERSION') ? WN_ADMIN_VERSION : 'unknown') ?></p>
                        <p class="mb-0 text-muted" id="adminLatest">Click "Check for Updates" to see the latest version.</p>
                    </div>
                    <?php if ($detectedApps) { ?>
                    <div class="col-md-6">
                        <h6>Child Apps</h6>
                        <?php foreach ($detectedApps as $appName => $appVer) { ?>
                        <p class="mb-1"><strong><?= h($appName) ?>:</strong> <?= h($appVer) ?>
                            <span class="text-muted" id="childApp_<?= h($appName) ?>"></span>
                        </p>
                        <?php } ?>
                    </div>
                    <?php } ?>
                </div>
                <div id="updateCheckMeta" class="mt-2" style="display:none;">
                    <small class="text-muted">Last checked: <span id="updateCheckTime"></span></small>
                    <span class="mx-2">|</span>
                    <a href="https://subtheme.com/docs/changelog" target="_blank" class="small">
                        View Full Changelog <i class="bi bi-box-arrow-up-right"></i>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<script <?= wn_csp_nonce_attr() ?>>
(function() {
    var colorPairs = [
        ['theme_color_light_picker',      'theme_color_light'],
        ['theme_color_dark_picker',       'theme_color_dark'],
        ['background_color_light_picker', 'background_color_light'],
        ['background_color_dark_picker',  'background_color_dark'],
    ];
    colorPairs.forEach(function(pair) {
        var picker = document.getElementById(pair[0]);
        var text   = document.getElementById(pair[1]);
        if (!picker || !text) return;
        picker.addEventListener('input', function() { text.value = this.value; });
        text.addEventListener('input', function() {
            if (/^#[0-9a-fA-F]{6}$/.test(this.value)) picker.value = this.value;
        });
    });
})();

document.getElementById('btnCheckUpdates')?.addEventListener('click', checkForUpdates);

function checkForUpdates() {
    var btn = document.getElementById('btnCheckUpdates');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Checking...';

    apiPost('checkForUpdates', {}, function(resp) {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-arrow-clockwise"></i> Check for Updates';

        if (resp.results && resp.results.updates) {
            var u = resp.results.updates;
            renderVersionStatus('adminLatest', u.admin);

            // Render each child app
            if (u.child_apps) {
                for (var appName in u.child_apps) {
                    renderVersionStatus('childApp_' + appName, u.child_apps[appName]);
                }
            }

            var meta = document.getElementById('updateCheckMeta');
            meta.style.display = '';
            document.getElementById('updateCheckTime').textContent =
                new Date(u.checked_at).toLocaleString();
        }
    });
}

function renderVersionStatus(elementId, info) {
    var el = document.getElementById(elementId);
    if (!info) { el.textContent = 'Could not check.'; return; }

    if (info.outdated) {
        el.innerHTML = '<strong class="text-warning">Latest: ' + info.latest + '</strong>' +
            (info.date ? ' <small class="text-muted">(' + info.date + ')</small>' : '') +
            (info.migration_required ? ' <span class="badge bg-warning text-dark">migration required</span>' : '') +
            ' <span class="badge bg-info">update available</span>';
    } else {
        el.innerHTML = '<strong class="text-success">Up to date</strong> (' + info.latest + ')';
    }
}
</script>
