<?php
/**
 * scripts/p3sig-keyserver-seal.php — move this deployment's secrets into a key-server
 * bundle, ON the host, so the values never leave it (p3sig doc §4.4, migration step 1).
 *
 *   php admin/scripts/p3sig-keyserver-seal.php --pub <b64 keyserver.pub> [--pub …]
 *       --out ~/p3sig-ks/cache.enc [--child public_html/<app>/config/config.php …] [--dry-run]
 *       [--replace]   (overwrite an existing cache.enc; refused when config.php has no DB password)
 *   php admin/scripts/p3sig-keyserver-seal.php --rewrap --pub <b64 keyserver.pub> [--pub …]
 *       [--out <cache.enc>]   (default: config/p3sig.php cache_file)
 *       [--config <p3sig.php>] (default: the WN_P3SIG_CONFIG define in admin's or an app's config.php)
 *       Re-wraps an EXISTING bundle's key to the given key servers (e.g. a key server that went
 *       post-quantum: its 1249-byte keyserver.pub → scheme 0x03, same wrap id). The bundle key is
 *       fetched from the key servers in config/p3sig.php (signed request, one-time X-Wing reply);
 *       ct/nonce are kept byte for byte, so the values are never decrypted and config.php may
 *       already be stripped. Wraps for key servers not named by a --pub are kept. The new file
 *       is checked (its new wraps open to the same key, ct still authenticates) before it
 *       atomically replaces the old one; the old one stays as <cache.enc>.pre-rewrap-<time>.
 *
 * Reads admin/config/config.php (and notifications_config.php) and each --child config,
 * collects every non-empty service key (WN_RUNTIME_SECRET_GLOBALS), the roots
 * (WN_ROOT_SECRET_GLOBALS, the key rings, seed-shard passwords) and the child roots, and
 * writes cache.enc: values under a random bundle key (XChaCha20-Poly1305), the bundle key
 * wrapped to each key server: a post-quantum key server's keyserver.pub (1249 bytes, ML-KEM-768
 * ek ‖ P-256 point, what `p3sig keyserver init` prints) gets device wrap v2 scheme 0x03
 * hybrid-chip-mlkem; a classical 65-byte point gets wrap.go scheme 1 (P-256 ECDH → HKDF-SHA256 →
 * AES-256-GCM). The wrap id is sha256 of the P-256 point either way. Prints names only, never values. Leaves config.php untouched: removing
 * the values from it is a separate, later step, after the app runs from the bundle.
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../include/common/runtimeSecretFunctions.php';
require_once __DIR__ . '/../include/common/xwingFunctions.php';

function seal_fail($msg) { fwrite(STDERR, "error: $msg\n"); exit(1); }

$pubs = []; $children = []; $out = null; $dry = false; $replace = false; $rewrap = false; $cfgPath = null;
for ($i = 1; $i < $argc; $i++) {
    switch ($argv[$i]) {
        case '--pub':     $pubs[] = $argv[++$i] ?? ''; break;
        case '--child':   $children[] = $argv[++$i] ?? ''; break;
        case '--out':     $out = $argv[++$i] ?? null; break;
        case '--dry-run': $dry = true; break;
        case '--names':   break;
        case '--replace': $replace = true; break;
        case '--rewrap':  $rewrap = true; break;
        case '--config':  $cfgPath = $argv[++$i] ?? ''; break;
        default: seal_fail("unknown argument {$argv[$i]}");
    }
}
if (!$pubs && (!$dry || $rewrap)) { seal_fail('give at least one --pub (the key server\'s /etc/p3sig/keyserver.pub)'); }
if (!$out && !$dry && !$rewrap) { seal_fail('give --out (outside public_html)'); }

/** Variables a config file defines, read in an isolated scope. */
function seal_read_config($file) {
    if (!is_file($file)) { seal_fail("no config at $file"); }
    return (function () use ($file) {
        include $file;
        $n = dirname($file) . '/notifications_config.php';
        if (is_file($n)) { include $n; }
        unset($file, $n);
        return get_defined_vars();
    })();
}

/** The WN_P3SIG_CONFIG path defined (as a string literal) in admin's or one app's config.php; null if none or ambiguous. */
function seal_find_p3sig_config() {
    $files = array_merge([__DIR__ . '/../config/config.php'], glob(__DIR__ . '/../../*/config/config.php') ?: []);
    $found = [];
    foreach (array_unique($files) as $f) {
        $src = is_file($f) ? (string) @file_get_contents($f) : '';
        if (preg_match('/define\(\s*[\'"]WN_P3SIG_CONFIG[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*\)/', $src, $m) && is_file($m[1])) {
            $found[$m[1]] = true;
        }
    }
    return count($found) === 1 ? array_key_first($found) : null;
}

function seal_name_suffix($k) { return strtoupper(preg_replace('/[^A-Za-z0-9]/', '_', (string) $k)); }

$vals = [];
$add = function ($name, $v) use (&$vals) {
    if (is_int($v)) { $v = (string) $v; }
    if (is_string($v) && $v !== '') { $vals[$name] = $v; }
};

if ($rewrap) {
    // The live app points at its p3sig config with define('WN_P3SIG_CONFIG', …) in a
    // config.php (outside the deployed tree, task #2925 run 27). Read that literal without
    // including config.php; --config overrides; config/p3sig.php is the last resort.
    if (!defined('WN_P3SIG_CONFIG')) {
        if ($cfgPath === null) { $cfgPath = seal_find_p3sig_config(); }
        define('WN_P3SIG_CONFIG', $cfgPath ?: __DIR__ . '/../config/p3sig.php');
    }
    $cfg = wn_p3sig_config();
    if (!$cfg || !$cfg['keyserver_mode']) { seal_fail('--rewrap needs config/p3sig.php in key-server mode (app_id, key_file, keyservers)'); }
    $file = $out ?: $cfg['cache_file'];
    $old = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($old) || ($old['v'] ?? null) !== 1 || !is_array($old['wraps'] ?? null) || empty($old['ct']) || empty($old['nonce'])) {
        seal_fail("$file is not a v1 bundle");
    }
    $sk = wn_p3sig_machine_key($cfg);
    if ($sk === null) { seal_fail('app key in config/p3sig.php is unusable'); }
    $bundleKey = null;
    foreach ($cfg['keyservers'] as $ks) {
        try { $bundleKey = wn_p3sig_ks_bundle_key($cfg, $ks, $old, $sk, 'rewrap-cli'); break; }
        catch (Throwable $e) { fwrite(STDERR, 'key server: ' . $e->getMessage() . "\n"); }
    }
    sodium_memzero($sk);
    if ($bundleKey === null) { seal_fail('no key server returned the bundle key'); }
    // The key must be THIS bundle's key: the ct has to authenticate under it (plaintext discarded unread).
    $chk = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(base64_decode($old['ct']), 'p3sig-bundle-v1', base64_decode($old['nonce']), $bundleKey);
    if ($chk === false) { sodium_memzero($bundleKey); seal_fail('the key server\'s key does not open this bundle'); }
    sodium_memzero($chk);
    [$wraps, $schemes] = seal_make_wraps($bundleKey, $pubs);
    $new = $old;
    foreach ($wraps as $id => $w) { $new['wraps'][$id] = $w; }
    // Self-check every new 0x03 wrap: header shape + same id set as asked.
    foreach ($wraps as $id => $w) {
        $raw = base64_decode($w);
        if ($schemes[$id] === 'post-quantum (0x03)' && substr($raw, 0, 2) !== "\x02\x03") { sodium_memzero($bundleKey); seal_fail("wrap $id is not 0x03"); }
    }
    sodium_memzero($bundleKey);
    $json = json_encode($new, JSON_PRETTY_PRINT) . "\n";
    $bak  = $file . '.pre-rewrap-' . gmdate('YmdHis');
    $tmp  = $file . '.tmp' . getmypid();
    if (!@copy($file, $bak) || !@chmod($bak, 0600)) { seal_fail("could not keep a copy at $bak"); }
    if (@file_put_contents($tmp, $json) === false || !@chmod($tmp, 0600) || !@rename($tmp, $file)) {
        @unlink($tmp);
        seal_fail("could not write $file");
    }
    $kept = array_diff(array_keys($old['wraps']), array_keys($wraps));
    echo "rewrapped $file (values untouched; old copy $bak): " . implode(', ', array_map(fn($id) => "$id " . $schemes[$id], array_keys($wraps)))
        . ($kept ? '; kept ' . implode(', ', $kept) : '') . "\n";
    exit(0);
}

$admin = seal_read_config(__DIR__ . '/../config/config.php');
foreach (WN_RUNTIME_SECRET_GLOBALS as $var => $name) { $add($name, $admin[$var] ?? null); }
foreach (WN_ROOT_SECRET_GLOBALS as $var => $name) { $add($name, $admin[$var] ?? null); }
foreach (WN_ROOT_SECRET_RINGS as $var => $name) {
    if (!empty($admin[$var]) && is_array($admin[$var])) { $vals[$name] = json_encode($admin[$var]); }
}
foreach (($admin['shardConfigs'] ?? []) as $k => $sc) {
    $add(WN_ROOT_SHARD_PREFIX . seal_name_suffix($k), $sc['pass'] ?? null);
}
foreach ($children as $file) {
    $c = seal_read_config($file);
    $add('CHILD_DB_USER', $c['child_db_user'] ?? null);
    $add('CHILD_DB_PASS', $c['child_db_pass'] ?? null);
    foreach (($c['childShardConfigs'] ?? []) as $k => $sc) {
        $add('CHILD_' . WN_ROOT_SHARD_PREFIX . seal_name_suffix($k), $sc['pass'] ?? null);
    }
}
ksort($vals);
echo count($vals) . " secret(s)" . (in_array("--names", $argv, true) ? ": " . implode(", ", array_keys($vals)) : "") . "\n";
if ($dry) { exit(0); }

// After migration step 3 config.php is empty, so sealing it again would replace a working
// bundle with an empty one and take the app down. Replacing needs saying so.
if (is_file($out) && !$replace) { seal_fail("$out already exists; pass --replace to overwrite it (after strip, config.php no longer holds the values)"); }
if ($replace && !array_intersect(array_keys($vals), ['DB_PASSWORD', 'CHILD_DB_PASS'])) { seal_fail('refusing to --replace with a bundle that has no DB password: is config.php already stripped?'); }

$webroot = realpath(__DIR__ . '/../..');
$outDir  = realpath(dirname($out));
if ($outDir === false) { seal_fail('the --out directory does not exist'); }
if ($webroot && strpos($outDir . '/', rtrim($webroot, '/') . '/') === 0) { seal_fail("refusing to write inside the web root ($webroot)"); }

/** wrap.go scheme 1 to a P-256 point (65-byte uncompressed SEC1). */
function seal_wrap_ecdh($secret, $point) {
    if (strlen($point) !== 65 || $point[0] !== "\x04") { seal_fail('a --pub is not a 65-byte uncompressed P-256 point'); }
    $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
    $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n");
    if ($peer === false) { seal_fail('a --pub is not on P-256'); }
    $eph = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $d   = openssl_pkey_get_details($eph)['ec'];
    $ephPub = "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
    $shared = openssl_pkey_derive($peer, $eph, 32);
    if ($shared === false || strlen($shared) !== 32) { seal_fail('ECDH failed'); }
    $key   = hash_hkdf('sha256', $shared, 32, 'p3sig/device-wrap/v1/ecdh-p256-aesgcm', '');
    $nonce = random_bytes(12);
    $aad   = "\x01\x01" . $ephPub . $nonce;
    $tag   = '';
    $ct    = openssl_encrypt($secret, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
    sodium_memzero($shared);
    sodium_memzero($key);
    return $aad . $ct . $tag;
}

/** One wrap of $bundleKey per --pub: [id => b64 wrap], [id => scheme label]. Wrap id = sha256(P-256 point). */
function seal_make_wraps($bundleKey, array $pubs) {
    $wraps = []; $schemes = [];
    foreach ($pubs as $b64) {
        $raw = base64_decode(trim($b64), true);
        if ($raw === false) { seal_fail('a --pub is not base64'); }
        $point = strlen($raw) === 1249 ? substr($raw, 1184) : $raw;
        $id = substr(rtrim(strtr(base64_encode(hash('sha256', $point, true)), '+/', '-_'), '='), 0, 16);
        if (strlen($raw) === 1249) {
            if (!wn_mlkem768_ek_ok(substr($raw, 0, 1184))) { seal_fail('a --pub has an invalid ML-KEM-768 key'); }
            try { $w = wn_p3sig_device_wrap_v2($bundleKey, $point, substr($raw, 0, 1184)); }
            catch (Throwable $e) { seal_fail('a --pub: ' . $e->getMessage()); }
            $wraps[$id] = base64_encode($w);
            $schemes[$id] = 'post-quantum (0x03)';
        } else {
            $wraps[$id] = base64_encode(seal_wrap_ecdh($bundleKey, $point));
            $schemes[$id] = 'classical (scheme 1)';
        }
    }
    return [$wraps, $schemes];
}

$bundleKey = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
[$wraps, $schemes] = seal_make_wraps($bundleKey, $pubs);
$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
$ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(json_encode($vals), 'p3sig-bundle-v1', $nonce, $bundleKey);
sodium_memzero($bundleKey);
foreach ($vals as $k => $v) { sodium_memzero($vals[$k]); }

$json = json_encode(['v' => 1, 'wraps' => $wraps, 'nonce' => base64_encode($nonce), 'ct' => base64_encode($ct)], JSON_PRETTY_PRINT) . "\n";
$tmp  = $out . '.tmp' . getmypid();
if (@file_put_contents($tmp, $json) === false || !@chmod($tmp, 0600) || !@rename($tmp, $out)) {
    @unlink($tmp);
    seal_fail("could not write $out");
}
echo "wrote $out for key server(s): " . implode(', ', array_map(fn($id) => "$id " . $schemes[$id], array_keys($wraps))) . "\n";
