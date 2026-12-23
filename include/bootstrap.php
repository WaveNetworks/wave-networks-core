<?php
/**
 * bootstrap.php — the shared bootstrap for every entry point.
 *
 * common.php, common_auth.php and common_api.php each carried their own copy of this:
 * autoload, config, credentials, shard config, PDO connect, helper globs, migrations.
 * 73 lines of executable code, byte-identical in all three once comments were stripped,
 * and holding all 36 getenv() calls — DB password, APP_SECRET, SMTP, the OAuth client
 * secrets, Stripe, VAPID. Every credential in the platform was written out three times,
 * kept consistent only by nobody editing one copy in isolation.
 *
 * Eventually somebody did. $db_version drifted to 4.7 / 4.3 / 4.6, and because
 * run_pending_migrations() stops at `if ($ver > $db_version) break;` a stale copy
 * silently declined to apply migrations — so whether a schema upgrade landed depended on
 * which bootstrap the request came through. common_auth.php had also lost the mobile
 * engine glob, which is what took a child app's mobile Home and Gallery screens dark.
 * Both were invisible until something broke downstream.
 *
 * What legitimately differs between the three is only the auth posture, and that stays
 * in each file: guard, no guard, or Bearer API auth.
 *
 * Included at top level, so every variable it defines ($db, $shardConfigs,
 * $files_location, the credentials) lands in the including scope exactly as before.
 */

// 0. Private unless said otherwise. A host's edge cache (20i "global edge caching", turned on for playwithtarot.com
// 2026-12-23) stores any answer that doesn't forbid it, keyed by its URL alone. A request with a session gets PHP's own
// no-store, but a phone calling with its device token runs without a session (common_api.php), so its answers (a
// person's own data) went out with no Cache-Control at all and the edge could hand them to someone else. An endpoint
// that is meant to be shared sets its own Cache-Control after this, which replaces it.
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('Cache-Control: private, no-store, max-age=0');
}

// 1. Composer autoload
require_once __DIR__ . '/../vendor/autoload.php';

// 2. Load config (config.php or env fallback for Docker)
$configFile = __DIR__ . '/../config/config.php';
if (file_exists($configFile)) {
    include($configFile);
} else {
    // Docker / CI: read from container environment
    $dbHostSpec     = getenv('DB_HOST_MAIN')       ?: 'localhost';
    $dbInstance     = getenv('DB_NAME_MAIN')       ?: 'wncore_main';
    $dbUserName     = getenv('DB_USER')            ?: 'root';
    $dbPassword     = getenv('DB_PASSWORD')        ?: '';
    $hiddenhash     = getenv('HIDDEN_HASH')        ?: 'dev_hash';
    $app_secret     = getenv('APP_SECRET')         ?: 'dev_secret';
    $files_location = getenv('FILES_LOCATION')     ?: '/var/files/';
    $smtp_host      = getenv('SMTP_HOST')          ?: 'mailhog';
    $smtp_port      = getenv('SMTP_PORT')          ?: 1025;
    $smtp_user      = getenv('SMTP_USER')          ?: '';
    $smtp_pass      = getenv('SMTP_PASS')          ?: '';
    $mail_from      = getenv('MAIL_FROM')          ?: 'noreply@localhost';
    $mail_from_name = getenv('MAIL_FROM_NAME')     ?: 'Admin';

    $google_client_id     = getenv('GOOGLE_CLIENT_ID')     ?: '';
    $google_client_secret = getenv('GOOGLE_CLIENT_SECRET') ?: '';
    $github_client_id     = getenv('GITHUB_CLIENT_ID')     ?: '';
    $github_client_secret = getenv('GITHUB_CLIENT_SECRET') ?: '';
    $facebook_app_id      = getenv('FACEBOOK_APP_ID')      ?: '';
    $facebook_app_secret  = getenv('FACEBOOK_APP_SECRET')  ?: '';

    $grecaptcha_key    = getenv('RECAPTCHA_SITE_KEY')    ?: '';
    $grecaptcha_secret = getenv('RECAPTCHA_SECRET_KEY')  ?: '';

    $stripe_secret_key = getenv('STRIPE_SECRET_KEY') ?: '';
    $stripe_public_key = getenv('STRIPE_PUBLIC_KEY') ?: '';

    $vapid_subject     = getenv('VAPID_SUBJECT')     ?: '';
    $vapid_public_key  = getenv('VAPID_PUBLIC_KEY')   ?: '';
    $vapid_private_key = getenv('VAPID_PRIVATE_KEY')  ?: '';

    $shardConfigs = [];
    if (getenv('DB_HOST_SHARD')) {
        $shardConfigs['shard1'] = [
            'host' => getenv('DB_HOST_SHARD'),
            'name' => getenv('DB_NAME_SHARD') ?: 'wncore_shard_1',
            'user' => getenv('DB_USER') ?: 'root',
            'pass' => getenv('DB_PASSWORD') ?: '',
        ];
    }
    if (getenv('DB_HOST_SHARD2')) {
        $shardConfigs['shard2'] = [
            'host' => getenv('DB_HOST_SHARD2'),
            'name' => getenv('DB_NAME_SHARD2') ?: 'wncore_shard_2',
            'user' => getenv('DB_USER') ?: 'root',
            'pass' => getenv('DB_PASSWORD') ?: '',
        ];
    }
}

// 2a. Notifications config partial — written by the admin UI (Push Setup).
// Loaded AFTER the main config / env block so it wins on those globals,
// and so the env-var fallback for Docker still applies when the partial
// is absent. Gitignored — see config/notifications_config.sample.php.
$notificationsConfigFile = __DIR__ . '/../config/notifications_config.php';
if (file_exists($notificationsConfigFile)) {
    include($notificationsConfigFile);
}

// 2b. Ensure files directory exists
if (!empty($files_location)) {
    if (!is_dir($files_location)) { @mkdir($files_location, 0755, true); }
    if (!is_dir($files_location . 'home/')) { @mkdir($files_location . 'home/', 0755, true); }
    if (!is_dir($files_location . 'branding/')) { @mkdir($files_location . 'branding/', 0755, true); }
}

// 2c. THE CLOCK: UTC, on this side and on every connection below. PHP defaulted to UTC
// while MySQL used the server's local zone, so every SQL-written timestamp sat an hour
// ahead of every PHP-written one in the same table (include/common/clockFunctions.php says
// what changed and what it broke). Set here, before anything can log a time; the helper
// file is globbed later, so this line does not call it.
date_default_timezone_set('UTC');

// 2d. Service keys from outside config.php: the environment (WN_SECRETS_FROM_ENV=1, e.g.
// `p3sig run -- php-fpm`) or the p3sig sealed cache (config/p3sig.php). Both opt-in; a host
// with neither is unchanged. After 2a so they also win over notifications_config.php.
// No DB, no other helper (include/common/runtimeSecretFunctions.php; globbed again below,
// include_once makes that a no-op).
include_once __DIR__ . '/common/runtimeSecretFunctions.php';
wn_apply_runtime_secrets();

// 2e. Key rings for $app_secret and $hiddenhash (include/common/keyRingFunctions.php):
// refuses to run on the dev defaults when there is neither a config.php nor env secrets,
// and points $app_secret / $hiddenhash at the current keys. No DB, no other helper.
include_once __DIR__ . '/common/keyRingFunctions.php';
wn_key_ring_init(file_exists($configFile));

// 2f. Behind a reverse proxy (include/common/proxyFunctions.php): a trusted proxy's
// X-Forwarded-* become the real scheme, host and visitor IP before anything reads $_SERVER.
// No-op unless $trusted_proxies / TRUSTED_PROXIES is set.
include_once __DIR__ . '/common/proxyFunctions.php';
wn_proxy_normalize_request();

// 3. PDO connection. Persistent so PHP-FPM workers reuse the socket across
// requests instead of opening a fresh one per AJAX call. Especially matters
// for child apps (each one opens its own $child_db on top of this $db).
$db = new PDO(
    "mysql:host=$dbHostSpec;dbname=$dbInstance;charset=utf8mb4",
    $dbUserName, $dbPassword,
    [
        PDO::ATTR_PERSISTENT => true,
        PDO::ATTR_ERRMODE    => PDO::ERRMODE_EXCEPTION,
        // One clock for the whole stack: UTC on both sides (include/common/clockFunctions.php).
        // sanitize() is addslashes: it is only safe while NO_BACKSLASH_ESCAPES is off, so every connection strips it (2026-12-11 audit).
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00', sql_mode = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', @@SESSION.sql_mode, ','), ',NO_BACKSLASH_ESCAPES,', ','))",
    ]
);

// 4. Glob-include all helpers
foreach (glob(__DIR__ . '/common/*.php') as $f) { include_once($f); }
foreach (glob(__DIR__ . '/common/*.inc.php') as $f) { include_once($f); }
// Mobile engine (child-app spec 05): the fragment splitter + build-time helpers, so the
// ?page=&mobile=1 fragment endpoint in every child app can call wn_split_view().
foreach (glob(__DIR__ . '/mobile/*.php') as $f) { include_once($f); }

// 5. Migrations
$db_version    = $db_version ?? 7.4;
$shard_version = $shard_version ?? 1.6;
check_and_migrate_main_db();

// 5b. Shard registry. Shards live in the shard_config table, not in a literal
// array hand-edited into config.php on every host — see shardConfigFunctions.php.
// config.php stays the SEED; rows add to it and override it by shard_id, so an
// absent or empty table means the platform behaves exactly as it did before.
//
// Ordering matters: after check_and_migrate_main_db() so shard_config exists on
// the very first request after migration 4.8 lands, and before
// check_and_migrate_all_shards() so newly registered shards are migrated too.
$shardConfigs = shard_config_merge($shardConfigs ?? [], 'admin', '');

check_and_migrate_all_shards();

