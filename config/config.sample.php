<?php
// Copy to admin/config/config.php
// Fill in real values. NEVER commit config.php

$dbHostSpec  = 'your_main_db_host';
$dbInstance  = 'wncore_main';
$dbUserName  = 'your_main_db_user';
$dbPassword  = 'your_main_db_password';

$shardConfigs = [
    'shard1' => [
        'host' => 'your_shard1_db_host',
        'name' => 'wncore_shard_1',
        'user' => 'your_shard1_db_user',
        'pass' => 'your_shard1_db_password',
    ],
    'shard2' => [
        'host' => 'your_shard2_db_host',
        'name' => 'wncore_shard_2',
        'user' => 'your_shard2_db_user',
        'pass' => 'your_shard2_db_password',
    ],
];

$hiddenhash     = 'your_random_secret';   // salts all passwords
$app_secret     = 'your_64_char_secret';  // signs JWTs

$files_location = __DIR__ . '/../../../files/'; // one level above public_html

$smtp_host      = 'smtp.yourdomain.com';
$smtp_port      = 587;
$smtp_user      = '';
$smtp_pass      = '';
$mail_from      = 'noreply@yourdomain.com';
$mail_from_name = 'Admin';

$google_client_id     = '';
$google_client_secret = '';
$github_client_id     = '';
$github_client_secret = '';
$facebook_app_id      = '';
$facebook_app_secret  = '';

$grecaptcha_key    = '';
$grecaptcha_secret = '';

$stripe_secret_key = 'sk_live_xxxx';
$stripe_public_key = 'pk_live_xxxx';

// Web Push (VAPID) — generate keys: php vendor/bin/minishlink-web-push generate-keys
$vapid_subject     = 'mailto:admin@yourdomain.com';
$vapid_public_key  = '';
$vapid_private_key = '';

// Encrypted backups (include/common/backupFunctions.php) — off until a public key is set.
// The PRIVATE key never goes on a host: generate with `php scripts/wn-backup.php keygen --out FILE`
// on your own machine and keep the secret in your vault + offline. Alternatively put the same
// base64 line in <backup dir>/backup.pub.
// $backup_public_key = '';          // base64 X25519 public key
// $backup_hour_utc   = 10;          // daily run hour (UTC)
// $backup_keep_local = 3;           // backups kept on the host
// $backup_dir        = '';          // default: backups/ beside files/ (above public_html)

// ─── Behind a reverse proxy (include/common/proxyFunctions.php) ─────────────
// The proxy's address as this server sees it. Only then are its X-Forwarded-Proto/Host/For
// believed (real https, hostname and visitor IP). Leave unset when there is no proxy.
// $trusted_proxies = ['10.159.250.0/24'];
//
// Sign-in done BY the proxy (e.g. a Shibboleth SP on it). Header names as the proxy sets them
// ('RequestHeader set EduPersonPrincipalName "%{eppn}e"'), or the env var name when the SP
// runs on this server ('eppn'). Users are matched by email.
// $proxy_auth_user_header       = 'EduPersonPrincipalName';
// $proxy_auth_email_header      = '';     // default: the user header, when it is an email
// $proxy_auth_first_name_header = '';     // e.g. 'givenName'
// $proxy_auth_last_name_header  = '';     // e.g. 'sn'
// $proxy_auth_logout_url        = '/Shibboleth.sso/Logout';
// $proxy_auth_autocreate        = false;  // create unknown users (still obeys registration_mode)
// $proxy_auth_required          = true;   // false = the password form stays as a second door

// ─── Optional: monitoring and testing hooks ────────────────────────────────
// All unset by default; the app works without them.
// The account automated tests sign in as (is_test_account = 1).
// $test_account_email = 'test@temporarydemo.com';
// Canonical public origin for emailed links (reset, confirm, sign-in code, approve QR).
// Set it: without it the request Host header is used, which a forged request controls (#2979).
// $canonical_base_url = 'https://example.com';
// $allowed_hosts = ['example.com', 'www.example.com'];
// Where the in-app "What's new" entries come from (an API that answers changelogPublicFeed).
// $whats_new_feed_url = 'https://your-control-plane.example.com/api/index.php';
// Extra error-log URL patterns cron auto-resolves as noise (SQL LIKE patterns).
// $noise_url_patterns = ['%/some/other/app/api%'];
// A script the Use cases page's Refresh button runs (only shown when set).
// $use_case_refresh_script = '/path/to/refresh_use_cases.sh';
