<?php
/**
 * scripts/p3sig-app-cutover.php — move a key-server host off a hand-named app id (p3sig.com's
 * "p3sig-pilot") onto an opaque app id from the p3sig Apps page, ON the host, without the values
 * ever leaving it (p3sig docs/machine-identity-and-secret-delivery.md phase C, nokemo task #2983).
 * Run by the app's deploy workflow on a manual dispatch, so the owner never runs it by hand.
 *
 *   php admin/scripts/p3sig-app-cutover.php keygen [--config <p3sig.php>]
 *       Makes the NEW app key (app-next.key, 0600, next to the current key_file) once and prints
 *       its public key, for "App public key" on the Apps page. Run again = same key printed.
 *   php admin/scripts/p3sig-app-cutover.php prepare --to <a + 24 hex> --pub <b64 keyserver.pub> [--pub …]
 *       WHILE the key server still unlocks for the old app id (its allowlist = the pilot alone: an
 *       unbound wrap only opens while one app is allowlisted): gets the current bundle key from the
 *       key server, checks it opens cache.enc, and writes cache-<app>.enc with the SAME ct/nonce and
 *       every wrap BOUND to the new app id + key server id ("P3KSB1" ‖ u8 len ‖ app ‖ server id(16)
 *       ‖ key). p3sig.php is not touched; the site keeps running as before.
 *   php admin/scripts/p3sig-app-cutover.php move --to <a + 24 hex> [--pub … (only if not prepared)] [--pull]
 *       AFTER the key server applied a signed allowlist naming the new app: keeps p3sig.php as
 *       p3sig.php.pre-cutover-<time>, writes the new one (app id, app-<app>.key from keygen,
 *       cache-<app>.enc), then asks the key server to unlock as the new app. If it does not, the old
 *       p3sig.php is put back and it exits 1: the site never runs on a config that did not unlock.
 *       --pull lets core's cron replace cache.enc with what the Apps page publishes (phase B);
 *       without it 'pull' => false, because these host-sealed values may not be in the owner's vault.
 *   php admin/scripts/p3sig-app-cutover.php undo [--config <p3sig.php>]
 *       Puts the newest p3sig.php.pre-cutover-* back (old key and cache.enc were never touched).
 *
 * Prints counts and ids, never a value or a secret name.
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../include/common/runtimeSecretFunctions.php';
require_once __DIR__ . '/../include/common/xwingFunctions.php';

function cut_fail($msg) { fwrite(STDERR, "error: $msg\n"); exit(1); }

/** The WN_P3SIG_CONFIG literal in admin's or one app's config.php (same rule as p3sig-keyserver-seal.php). */
function cut_find_config() {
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

/** ksBind (p3sig-keyserver pq_keyserver.go, p3sig assets/js/p3sig-appbundle.js bind()). */
function cut_bind($appId, $sid, $key) {
    if (strlen($appId) < 1 || strlen($appId) > 255 || strlen($sid) !== 16 || strlen($key) !== 32) { cut_fail('bad bind input'); }
    return 'P3KSB1' . chr(strlen($appId)) . $appId . $sid . $key;
}

/** wrap.go scheme 1 to a P-256 point (same as p3sig-keyserver-seal.php seal_wrap_ecdh). */
function cut_wrap_ecdh($secret, $point) {
    if (strlen($point) !== 65 || $point[0] !== "\x04") { cut_fail('a --pub is not a 65-byte uncompressed P-256 point'); }
    $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
    $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n");
    if ($peer === false) { cut_fail('a --pub is not on P-256'); }
    $eph = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $d   = openssl_pkey_get_details($eph)['ec'];
    $ephPub = "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
    $shared = openssl_pkey_derive($peer, $eph, 32);
    if ($shared === false || strlen($shared) !== 32) { cut_fail('ECDH failed'); }
    $key   = hash_hkdf('sha256', $shared, 32, 'p3sig/device-wrap/v1/ecdh-p256-aesgcm', '');
    $nonce = random_bytes(12);
    $aad   = "\x01\x01" . $ephPub . $nonce;
    $tag   = '';
    $ct    = openssl_encrypt($secret, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
    sodium_memzero($shared);
    sodium_memzero($key);
    return $aad . $ct . $tag;
}

/** Bound wraps of $bundleKey for $appId, one per keyserver.pub: [server id => b64 wrap]. */
function cut_bound_wraps($bundleKey, $appId, array $pubs) {
    $wraps = [];
    foreach ($pubs as $b64) {
        $raw = base64_decode(trim($b64), true);
        if ($raw === false) { cut_fail('a --pub is not base64'); }
        $point = strlen($raw) === 1249 ? substr($raw, 1184) : $raw;
        $sid = substr(rtrim(strtr(base64_encode(hash('sha256', $point, true)), '+/', '-_'), '='), 0, 16);
        $plain = cut_bind($appId, $sid, $bundleKey);
        if (strlen($raw) === 1249) {
            if (!wn_mlkem768_ek_ok(substr($raw, 0, 1184))) { cut_fail('a --pub has an invalid ML-KEM-768 key'); }
            try { $w = wn_p3sig_device_wrap_v2($plain, $point, substr($raw, 0, 1184)); }
            catch (Throwable $e) { cut_fail('a --pub: ' . $e->getMessage()); }
        } else {
            $w = cut_wrap_ecdh($plain, $point);
        }
        sodium_memzero($plain);
        $wraps[$sid] = base64_encode($w);
    }
    return $wraps;
}

/** The p3sig.php array as written (raw include, no derived fields). */
function cut_read_raw($file) {
    $c = (function () use ($file) { return include $file; })();
    if (!is_array($c) || empty($c['keyservers']) || empty($c['key_file']) || empty($c['app_id'])) {
        cut_fail("$file is not a key-server p3sig.php (app_id, key_file, keyservers)");
    }
    return $c;
}

function cut_write_atomic($file, $data) {
    $tmp = $file . '.tmp' . getmypid();
    if (@file_put_contents($tmp, $data) === false || !@chmod($tmp, 0600) || !@rename($tmp, $file)) {
        @unlink($tmp);
        cut_fail("could not write $file");
    }
}

/** Public key (b64) of an Ed25519 secret key file, or null. */
function cut_pub_of($file) {
    $sk = base64_decode(trim((string) @file_get_contents($file)), true);
    if ($sk === false || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) { return null; }
    $pk = sodium_crypto_sign_publickey_from_secretkey($sk);
    sodium_memzero($sk);
    return base64_encode($pk);
}

if (!function_exists('cut_main')) {
function cut_main(array $argv) {
    $cmd = $argv[1] ?? '';
    $to = null; $pubs = []; $pull = false; $cfgPath = null;
    for ($i = 2; $i < count($argv); $i++) {
        switch ($argv[$i]) {
            case '--to':     $to = $argv[++$i] ?? ''; break;
            case '--pub':    $pubs[] = $argv[++$i] ?? ''; break;
            case '--pull':   $pull = true; break;
            case '--config': $cfgPath = $argv[++$i] ?? ''; break;
            default: cut_fail("unknown argument {$argv[$i]}");
        }
    }
    if (!in_array($cmd, ['keygen', 'prepare', 'move', 'undo'], true)) { cut_fail('usage: p3sig-app-cutover.php keygen|prepare|move|undo (see the header)'); }
    $cfgPath = $cfgPath ?: cut_find_config();
    if (!$cfgPath || !is_file($cfgPath)) { cut_fail('no p3sig.php found (WN_P3SIG_CONFIG in config.php); pass --config'); }

    if ($cmd === 'undo') {
        $baks = glob($cfgPath . '.pre-cutover-*') ?: [];
        if (!$baks) { cut_fail("no $cfgPath.pre-cutover-* to put back"); }
        rsort($baks);
        $raw = (string) file_get_contents($baks[0]);
        cut_write_atomic($cfgPath, $raw);
        $c = cut_read_raw($cfgPath);
        echo "restored $cfgPath from " . basename($baks[0]) . " (app id {$c['app_id']})\n";
        return 0;
    }

    $raw = cut_read_raw($cfgPath);
    $dir = dirname($raw['key_file']);
    $next = $dir . '/app-next.key';

    if ($cmd === 'keygen') {
        if (!is_file($next)) {
            $kp = sodium_crypto_sign_keypair();
            cut_write_atomic($next, base64_encode(sodium_crypto_sign_secretkey($kp)));
            sodium_memzero($kp);
            echo "made $next\n";
        }
        $pub = cut_pub_of($next);
        if ($pub === null) { cut_fail("$next is not an Ed25519 key"); }
        echo "App public key (paste on the Apps page): $pub\n";
        return 0;
    }

    // prepare + move
    if (!preg_match('/^a[0-9a-f]{24}$/', (string) $to)) { cut_fail('--to must be the opaque app id from the Apps page (a + 24 hex)'); }
    if ($raw['app_id'] === $to) { cut_fail("already on $to"); }
    if (!defined('WN_P3SIG_CONFIG')) { define('WN_P3SIG_CONFIG', $cfgPath); }
    $old = wn_p3sig_config(true);
    if (!$old || !$old['keyserver_mode']) { cut_fail("$cfgPath is not in key-server mode"); }
    $bundle = is_file($old['cache_file']) ? json_decode((string) file_get_contents($old['cache_file']), true) : null;
    if (!is_array($bundle) || ($bundle['v'] ?? null) !== 1 || empty($bundle['ct']) || empty($bundle['nonce'])) { cut_fail("{$old['cache_file']} is not a v1 bundle"); }
    $newCache = $dir . '/cache-' . $to . '.enc';
    $newKey = $dir . '/app-' . $to . '.key';

    if ($cmd === 'prepare' || !is_file($newCache)) {
        if (!$pubs) { cut_fail('give --pub for every key server (its /etc/p3sig/keyserver.pub)'); }
        $sk = wn_p3sig_machine_key($old);
        if ($sk === null) { cut_fail('the current app key is unusable'); }
        $bundleKey = null;
        foreach ($old['keyservers'] as $ks) {
            try { $bundleKey = wn_p3sig_ks_bundle_key($old, $ks, $bundle, $sk, 'cutover-cli'); break; }
            catch (Throwable $e) { fwrite(STDERR, 'key server: ' . $e->getMessage() . "\n"); }
        }
        sodium_memzero($sk);
        if ($bundleKey === null) { cut_fail('no key server returned the current bundle key (prepare runs while the key server still unlocks for ' . $raw['app_id'] . ')'); }
        $chk = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(base64_decode($bundle['ct']), 'p3sig-bundle-v1', base64_decode($bundle['nonce']), $bundleKey);
        if ($chk === false) { sodium_memzero($bundleKey); cut_fail('the key server\'s key does not open the current bundle'); }
        sodium_memzero($chk);
        $wraps = cut_bound_wraps($bundleKey, $to, $pubs);
        sodium_memzero($bundleKey);
        $missing = array_diff(array_column($old['keyservers'], 'id'), array_keys($wraps));
        if ($missing) { cut_fail('every key server in p3sig.php needs a --pub (missing: ' . implode(', ', $missing) . ')'); }
        cut_write_atomic($newCache, json_encode(['v' => 1, 'wraps' => $wraps, 'nonce' => $bundle['nonce'], 'ct' => $bundle['ct']], JSON_PRETTY_PRINT) . "\n");
        echo "prepared $newCache: same values, " . count($wraps) . " wrap(s) bound to $to\n";
        if ($cmd === 'prepare') { return 0; }
    }

    // move: switch p3sig.php, then prove the key server unlocks as the new app; else put it back.
    $nb = json_decode((string) file_get_contents($newCache), true);
    if (!is_array($nb) || ($nb['ct'] ?? null) !== $bundle['ct'] || ($nb['nonce'] ?? null) !== $bundle['nonce']) {
        cut_fail("$newCache does not carry the current bundle's values; run prepare again");
    }
    if (!is_file($newKey)) {
        if (!is_file($next)) { cut_fail("no new app key: run keygen first (makes $next)"); }
        if (!@copy($next, $newKey) || !@chmod($newKey, 0600)) { cut_fail("could not place $newKey"); }
    }
    if (cut_pub_of($newKey) === null) { cut_fail("$newKey is not an Ed25519 key"); }
    $new = $raw;
    $new['app_id'] = $to;
    $new['key_file'] = $newKey;
    $new['cache_file'] = $newCache;
    $new['pull'] = $pull;
    $bak = $cfgPath . '.pre-cutover-' . gmdate('YmdHis');
    if (!@copy($cfgPath, $bak) || !@chmod($bak, 0600)) { cut_fail("could not keep a copy at $bak"); }
    cut_write_atomic($cfgPath, "<?php\n// Written by admin/scripts/p3sig-app-cutover.php " . gmdate('c') . "; previous: " . basename($bak) . "\nreturn " . var_export($new, true) . ";\n");

    $cfg = wn_p3sig_config(true);
    $nsk = $cfg ? wn_p3sig_machine_key($cfg) : null;
    $got = null; $why = 'new config did not load';
    foreach ($nsk !== null ? $cfg['keyservers'] : [] as $ks) {
        try { $got = wn_p3sig_ks_unlock($cfg, $ks, $nb, $nsk, 'cutover-cli'); break; }
        catch (Throwable $e) { $why = $e->getMessage(); }
    }
    if ($nsk !== null) { sodium_memzero($nsk); }
    $count = is_array($got) ? count($got) : 0;
    $got = null;
    if (!$count) {
        cut_write_atomic($cfgPath, (string) file_get_contents($bak));
        @unlink($bak);
        cut_fail("the key server did not unlock as $to ($why); p3sig.php put back. Sign + apply the key server's allowlist naming this app first.");
    }
    echo "moved to $to: $count value(s) unlock through " . count($nb['wraps']) . " key server(s) with bound wraps; pull " . ($pull ? 'on' : 'off')
        . "; old config kept as " . basename($bak) . " (undo puts it back)\n";
    return 0;
}
}

exit(cut_main($argv));
