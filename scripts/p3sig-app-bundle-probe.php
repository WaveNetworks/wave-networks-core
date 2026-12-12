<?php
/**
 * scripts/p3sig-app-bundle-probe.php — phase B pull (runtimeSecretFunctions.php
 * wn_p3sig_app_bundle_pull, p3sig task #2983): the host pulls its own cache.enc with its app key.
 *
 *   - only an opaque app id pulls ('pull' => false and hand-named apps keep the sealed file);
 *   - the request is a p3sig v2 signature (p3sig/v2|getAppBundle|app|ts|nonce|sha256(body)|host)
 *     that verifies with the app's public key and covers 'have'; another key does not verify;
 *   - a new bundle is written 0600 only when its sha256 matches and it is this app's cache.enc;
 *     wrong sha256 / other app / not a cache.enc / HTTP error / refused all keep the old file;
 *   - 'unchanged' leaves the file alone; a new bundle marks the memory copy stale.
 * With --p3sig=/path/to/p3sig checkout the body hash is also checked against p3sig's own
 * requestSig.php. Usage: php scripts/p3sig-app-bundle-probe.php [--root=…] [--p3sig=…]
 * Exit 0 clean, 1 on a problem. DB-free (sodium).
 */
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z0-9-]+)(?:=(.*))?$/', $a, $m)) $opts[$m[1]] = $m[2] ?? true;
}
$root = rtrim((string) ($opts['root'] ?? dirname(__DIR__)), '/');
$tmp = sys_get_temp_dir() . '/wn-appbundle-' . getmypid();
@mkdir("$tmp/p3sig", 0700, true);
$kp = sodium_crypto_sign_keypair();
file_put_contents("$tmp/p3sig/app.key", base64_encode(sodium_crypto_sign_secretkey($kp)));
$pub = sodium_crypto_sign_publickey($kp);
$app = 'a' . bin2hex(random_bytes(12));
define('WN_P3SIG_CONFIG', "$tmp/p3sig.php");
define('WN_P3SIG_WEBROOT', "$tmp/public_html");
$writeCfg = function (array $extra = []) use ($tmp, $app) {
    file_put_contents("$tmp/p3sig.php", '<?php return ' . var_export($extra + [
        'url' => 'https://P3sig.com/p3sig/api/index.php', 'app_id' => $app, 'key_file' => "$tmp/p3sig/app.key",
        'cache_file' => "$tmp/p3sig/cache.enc", 'keyservers' => [['id' => 'ks1', 'url' => 'https://ks.example/v1/unwrap']],
    ], true) . ';');
    return wn_p3sig_config(true);
};
require $root . '/include/common/runtimeSecretFunctions.php';
ini_set('error_log', "$tmp/php-error.log");

$fail = [];
$ok = function ($c, $m) use (&$fail) { if (!$c) $fail[] = $m; };

$cfg = $writeCfg();
$ok(wn_p3sig_app_bundle_pullable($cfg), 'an opaque app id pulls');
$ok(!wn_p3sig_app_bundle_pullable($writeCfg(['pull' => false])), "'pull' => false turns it off");
$ok(!wn_p3sig_app_bundle_pullable($writeCfg(['app_id' => 'p3sig-pilot'])), 'a hand-named app does not pull');
$cfg = $writeCfg();

// The signed request.
$verify = function (array $f, $pk) {
    $sig = base64_decode($f['signature'], true);
    $msg = 'p3sig/v2|getAppBundle|' . $f['app_id'] . '|' . $f['ts'] . '|' . $f['nonce'] . '|' . wn_p3sig_request_body_hash($f) . '|p3sig.com';
    return $sig !== false && sodium_crypto_sign_verify_detached($sig, $msg, $pk);
};
$sk = sodium_crypto_sign_secretkey($kp);
$f = wn_p3sig_app_bundle_form($cfg, $sk, str_repeat('ab', 32));
$ok($f['sig_v'] === '2' && preg_match('/^[A-Za-z0-9_-]{16,64}$/', $f['nonce']) && $f['have'] === str_repeat('ab', 32), 'form carries sig_v=2, a nonce p3sig accepts and have');
$ok($verify($f, $pub), 'request verifies with the app public key (host lower-cased)');
$ok(!$verify($f, sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())), 'another key does not verify');
$g = $f; $g['have'] = str_repeat('cd', 32);
$ok(!$verify($g, $pub), 'have is under the signature');
$ok(wn_p3sig_app_bundle_form($cfg, $sk, '')['nonce'] !== $f['nonce'] && !isset(wn_p3sig_app_bundle_form($cfg, $sk, '')['have']), 'fresh nonce per call; no have when nothing held');
// Fixed vector: body hash of a known form (same canonical form as p3sig requestSig.php).
$vec = ['action' => 'getAppBundle', 'app_id' => 'a000000000000000000000001', 'ts' => '1765500000', 'sig_v' => '2', 'nonce' => 'nonce-0123456789ab', 'signature' => 'x'];
$want = hash('sha256', '6:action,12:getAppBundle,6:app_id,25:a000000000000000000000001,5:nonce,18:nonce-0123456789ab,5:sig_v,1:2,2:ts,10:1765500000,');
$ok(wn_p3sig_request_body_hash($vec) === $want, 'body hash matches the canonical length-prefixed form');
if (!empty($opts['p3sig']) && is_file($opts['p3sig'] . '/include/common/requestSig.php')) {
    require_once $opts['p3sig'] . '/include/common/requestSig.php';
    $ok(p3sig_request_body_hash($f) === wn_p3sig_request_body_hash($f), "body hash equals p3sig's own p3sig_request_body_hash");
    $ok(p3sig_request_body_hash($vec) === $want, "p3sig's body hash matches the fixed vector");
}

// Pull outcomes.
$bundle = json_encode(['v' => 1, 'wraps' => ['ks1' => base64_encode(random_bytes(40))], 'ct' => 'x']);
$answer = function ($r, $code = 200) { return function ($url, $form) use ($r, $code) { return [$code, json_encode($r)]; }; };
$ok_ans = ['error' => '', 'results' => ['app_id' => $app, 'sha256' => hash('sha256', $bundle), 'unchanged' => false, 'bundle' => $bundle]];
$r = wn_p3sig_app_bundle_pull($cfg, $answer($ok_ans));
$ok($r['ok'] && $r['changed'] && file_get_contents($cfg['cache_file']) === $bundle, 'a matching bundle is written');
$ok((fileperms($cfg['cache_file']) & 0777) === 0600, 'cache.enc is 0600');
$seen = null;
$r = wn_p3sig_app_bundle_pull($cfg, function ($u, $form) use (&$seen, $app, $bundle) {
    $seen = $form;
    return [200, json_encode(['error' => '', 'results' => ['app_id' => $app, 'sha256' => hash('sha256', $bundle), 'unchanged' => true]])];
});
$ok($r['ok'] && !$r['changed'] && ($seen['have'] ?? '') === hash('sha256', $bundle), 'unchanged: sends have = sha256 of the held file, file kept');

$bad = [
    'wrong sha256'   => ['error' => '', 'results' => ['app_id' => $app, 'sha256' => str_repeat('0', 64), 'unchanged' => false, 'bundle' => '{"wraps":{"k":"x"}}']],
    'other app'      => ['error' => '', 'results' => ['app_id' => 'a' . str_repeat('1', 24), 'sha256' => hash('sha256', '{"wraps":{"k":"x"}}'), 'unchanged' => false, 'bundle' => '{"wraps":{"k":"x"}}']],
    'not a cache.enc'=> ['error' => '', 'results' => ['app_id' => $app, 'sha256' => hash('sha256', '{"a":1}'), 'unchanged' => false, 'bundle' => '{"a":1}']],
    'refused'        => ['error' => 'Signature verification failed.', 'results' => []],
    'unchanged lie'  => ['error' => '', 'results' => ['app_id' => $app, 'sha256' => str_repeat('1', 64), 'unchanged' => true]],
];
foreach ($bad as $name => $a) {
    $r = wn_p3sig_app_bundle_pull($cfg, $answer($a));
    $ok(!$r['ok'] && file_get_contents($cfg['cache_file']) === $bundle, "$name: refused, old cache.enc kept");
}
$r = wn_p3sig_app_bundle_pull($cfg, $answer(['error' => 'This address is not one of the app\'s allowed addresses.'], 403));
$ok(!$r['ok'] && strpos($r['error'], 'HTTP 403') !== false && strpos($r['error'], 'allowed addresses') !== false && file_get_contents($cfg['cache_file']) === $bundle, 'HTTP 403: reason shown, old cache.enc kept');
$r = wn_p3sig_app_bundle_pull($cfg, function () { return [0, false]; });
$ok(!$r['ok'] && file_get_contents($cfg['cache_file']) === $bundle, 'unreachable: old cache.enc kept');

// A new bundle marks the memory copy stale (values kept as the fallback).
if (function_exists('shmop_open')) {
    $key = wn_p3sig_shm_key($cfg);
    wn_p3sig_shm_write($key, ['vals' => ['X' => 'y'], 'refresh_after' => time() + 3600]);
    $b2 = json_encode(['v' => 1, 'wraps' => ['ks1' => 'new'], 'ct' => 'y']);
    $r = wn_p3sig_app_bundle_pull($cfg, $answer(['error' => '', 'results' => ['app_id' => $app, 'sha256' => hash('sha256', $b2), 'unchanged' => false, 'bundle' => $b2]]));
    $st = wn_p3sig_shm_read($key);
    $ok($r['changed'] && $st && $st['vals'] === ['X' => 'y'] && (int) $st['refresh_after'] === 0, 'new bundle: memory values kept, marked stale');
    @shmop_delete(shmop_open(wn_p3sig_shm_id($key), 'w', 0, 0));
}

shell_exec('rm -rf ' . escapeshellarg($tmp));
if ($fail) { fwrite(STDERR, "p3sig-app-bundle-probe: FAIL\n  - " . implode("\n  - ", $fail) . "\n"); exit(1); }
echo "p3sig-app-bundle-probe: OK\n";
exit(0);
