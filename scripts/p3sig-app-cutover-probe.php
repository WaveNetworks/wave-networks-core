<?php
/**
 * scripts/p3sig-app-cutover-probe.php — tests scripts/p3sig-app-cutover.php (p3sig phase C,
 * nokemo task #2983) against a mock key server (php -S) that, like p3sig keyserver serve:
 * checks the request signature with the allowlisted app key, refuses an app not on its
 * allowlist, and opens a BOUND wrap only for the app + server id named inside it (an unbound
 * wrap only while one app is allowlisted). DB-free. Exit 0 = all pass.
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
$fails = 0; $n = 0;
$ok = function ($cond, $msg) use (&$fails, &$n) { $n++; if (!$cond) { $fails++; echo "FAIL: $msg\n"; } };

$tmp = sys_get_temp_dir() . '/p3cut-' . bin2hex(random_bytes(4));
mkdir("$tmp/ks", 0700, true);
$script = __DIR__ . '/p3sig-app-cutover.php';

// Key server P-256 key + id (sha256(point) base64url, 16 chars).
$ksKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_pkey_export($ksKey, $ksPem);
$d = openssl_pkey_get_details($ksKey)['ec'];
$point = "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
$sid = substr(rtrim(strtr(base64_encode(hash('sha256', $point, true)), '+/', '-_'), '='), 0, 16);
$pubB64 = base64_encode($point);

// Old (pilot) app key + an unbound scheme-1 wrap of the bundle key, as p3sig-keyserver-seal.php wrote it.
$oldKp = sodium_crypto_sign_keypair();
file_put_contents("$tmp/ks/app.key", base64_encode(sodium_crypto_sign_secretkey($oldKp)));
chmod("$tmp/ks/app.key", 0600);
$wrap1 = function ($secret) use ($point) {
    $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
    $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n");
    $eph = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $e = openssl_pkey_get_details($eph)['ec'];
    $ephPub = "\x04" . str_pad($e['x'], 32, "\0", STR_PAD_LEFT) . str_pad($e['y'], 32, "\0", STR_PAD_LEFT);
    $key = hash_hkdf('sha256', openssl_pkey_derive($peer, $eph, 32), 32, 'p3sig/device-wrap/v1/ecdh-p256-aesgcm', '');
    $nonce = random_bytes(12); $aad = "\x01\x01" . $ephPub . $nonce; $tag = '';
    $ct = openssl_encrypt($secret, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
    return base64_encode($aad . $ct . $tag);
};
// Values long and unlikely enough that a base64 key or temp path in the output cannot contain one by chance ('cp' and 'sk-x' did, a flaky FAIL).
$vals = ['DB_PASSWORD' => 'pw-' . bin2hex(random_bytes(8)), 'STRIPE_SECRET_KEY' => 'sk-test-' . bin2hex(random_bytes(8)), 'CHILD_DB_PASS' => 'cp-' . bin2hex(random_bytes(8))];
$bk = random_bytes(32); $bn = random_bytes(24);
$oldBundle = ['v' => 1, 'wraps' => [$sid => $wrap1($bk)], 'nonce' => base64_encode($bn),
    'ct' => base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(json_encode($vals), 'p3sig-bundle-v1', $bn, $bk))];
file_put_contents("$tmp/ks/cache.enc", json_encode($oldBundle));
chmod("$tmp/ks/cache.enc", 0600);

// Mock key server. allow.json = {app id: b64 Ed25519 pub}.
file_put_contents("$tmp/allow.json", json_encode(['p3sig-pilot' => base64_encode(sodium_crypto_sign_publickey($oldKp))]));
file_put_contents("$tmp/mock.php", '<?php
$allow = json_decode(file_get_contents(' . var_export("$tmp/allow.json", true) . '), true);
$sid = ' . var_export($sid, true) . ';
$priv = openssl_pkey_get_private(' . var_export($ksPem, true) . ');
$r = json_decode(file_get_contents("php://input"), true);
$deny = function ($c) { http_response_code($c); exit; };
if (!is_array($r) || !isset($allow[$r["app"] ?? ""])) { $deny(403); }
$wrap = base64_decode($r["wrap"]);
$msg = "p3sig-ks-v1|" . $r["app"] . "|" . $r["ts"] . "|" . hash("sha256", $wrap) . "|" . $r["reply"];
if (!sodium_crypto_sign_verify_detached(base64_decode($r["sig"]), $msg, base64_decode($allow[$r["app"]]))) { $deny(401); }
$reply = base64_decode($r["reply"]);
if (strlen($reply) !== 32) { $deny(400); }   // classical-reply key server: X25519 only
$ephPub = substr($wrap, 2, 65); $nonce = substr($wrap, 67, 12); $aad = substr($wrap, 0, 79);
$spki = hex2bin("3059301306072a8648ce3d020106082a8648ce3d030107034200") . $ephPub;
$peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n");
$k = hash_hkdf("sha256", openssl_pkey_derive($peer, $priv, 32), 32, "p3sig/device-wrap/v1/ecdh-p256-aesgcm", "");
$body = substr($wrap, 79);
$plain = openssl_decrypt(substr($body, 0, -16), "aes-256-gcm", $k, OPENSSL_RAW_DATA, $nonce, substr($body, -16), $aad);
if ($plain === false) { $deny(422); }
if (strlen($plain) === 32) {
    if (count($allow) !== 1) { $deny(409); }   // unbound only while exactly one app
    $key = $plain;
} else {
    $n = ord($plain[6] ?? "\0");
    if (substr($plain, 0, 6) !== "P3KSB1" || substr($plain, 7, $n) !== $r["app"] || substr($plain, 7 + $n, 16) !== $sid) { $deny(403); }
    $key = substr($plain, 7 + $n + 16);
}
header("Content-Type: application/json");
echo json_encode(["sealed" => base64_encode(sodium_crypto_box_seal($key, $reply))]);');
$port = 0;
for ($try = 0; $try < 5 && !$port; $try++) {
    $p = random_int(20000, 60000);
    $srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$p", "$tmp/mock.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    for ($i = 0; $i < 30; $i++) { if (@fsockopen('127.0.0.1', $p)) { $port = $p; break; } usleep(100000); }
    if (!$port) { proc_terminate($srv); }
}
$ok($port > 0, 'could not start the mock key server');

$cfgFile = "$tmp/ks/p3sig.php";
file_put_contents($cfgFile, "<?php\nreturn " . var_export([
    'app_id' => 'p3sig-pilot', 'key_file' => "$tmp/ks/app.key", 'cache_file' => "$tmp/ks/cache.enc",
    'keyservers' => [['id' => $sid, 'url' => "http://127.0.0.1:$port/v1/unwrap"]], 'refresh_after' => 3600,
], true) . ";\n");
$origCfg = file_get_contents($cfgFile);
$origCache = file_get_contents("$tmp/ks/cache.enc");
$run = function (array $args) use ($script, $cfgFile) {
    $cmd = array_merge([PHP_BINARY, $script], $args, ['--config', $cfgFile]);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
    $out = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
    return [proc_close($p), $out];
};
$secretLeak = function ($out) use ($vals) { foreach ($vals as $k => $v) { if (strpos($out, $v) !== false || strpos($out, $k) !== false) { return true; } } return false; };

if ($port) {
    $app = 'a' . bin2hex(random_bytes(12));

    [$c, $o] = $run(['keygen']);
    $ok($c === 0 && preg_match('/App public key \(paste on the Apps page\): ([A-Za-z0-9+\/=]{44})/', $o, $m), "keygen prints the public key: $o");
    $newPub = $m[1] ?? '';
    $ok((fileperms("$tmp/ks/app-next.key") & 0777) === 0600, 'app-next.key is 0600');
    [$c, $o2] = $run(['keygen']);
    $ok($c === 0 && strpos($o2, $newPub) !== false && strpos($o2, 'made') === false, 'keygen again prints the same key, makes none');

    [$c, $o] = $run(['move', '--to', 'p3sig-pilot2', '--pub', $pubB64]);
    $ok($c === 1 && strpos($o, 'opaque app id') !== false, 'a non-opaque --to is refused');
    [$c, $o] = $run(['move', '--to', $app]);
    $ok($c === 1 && strpos($o, '--pub') !== false, 'move without --pub is refused');

    // move with nothing prepared needs --pub (it would have to prepare).
    [$c, $o] = $run(['move', '--to', $app]);
    $ok($c === 1 && strpos($o, '--pub') !== false, 'move with nothing prepared and no --pub is refused');

    // Owner session order. 1) prepare while the key server allowlists the pilot alone.
    [$c, $o] = $run(['prepare', '--to', $app, '--pub', $pubB64]);
    $ok($c === 0 && strpos($o, "bound to $app") !== false, "prepare writes the bound bundle: $o");
    $ok(file_get_contents($cfgFile) === $origCfg && file_get_contents("$tmp/ks/cache.enc") === $origCache, 'prepare touches neither p3sig.php nor cache.enc');

    // 2) move before the key server knows the new app: refused, config back byte for byte, no backup left.
    [$c, $o] = $run(['move', '--to', $app]);
    $ok($c === 1 && strpos($o, 'put back') !== false, "move before the allowlist names the app fails: $o");
    $ok(file_get_contents($cfgFile) === $origCfg && !glob("$cfgFile.pre-cutover-*"), 'refused move leaves p3sig.php as it was, no backup');

    // 3) signed allowlist applied: the new app only (the hand-added pilot is gone once pinned).
    file_put_contents("$tmp/allow.json", json_encode([$app => $newPub]));
    [$c, $o] = $run(['prepare', '--to', $app, '--pub', $pubB64]);
    $ok($c === 1 && strpos($o, 'still unlocks') !== false, 'prepare after the pilot left the allowlist is refused (and the prepared file stays)');
    [$c, $o] = $run(['move', '--to', $app]);
    $ok($c === 0 && strpos($o, "moved to $app: 3 value(s)") !== false && strpos($o, 'pull off') !== false, "move succeeds once the key server allows the new app: $o");
    $ok(!$secretLeak($o . $o2), 'no value or secret name is printed');
    $cfg = (function () use ($cfgFile) { return include $cfgFile; })();
    $ok($cfg['app_id'] === $app && $cfg['key_file'] === "$tmp/ks/app-$app.key" && $cfg['cache_file'] === "$tmp/ks/cache-$app.enc" && $cfg['pull'] === false,
        'new p3sig.php names the opaque app, its key, its cache, pull off');
    $ok($cfg['keyservers'][0]['id'] === $sid && $cfg['refresh_after'] === 3600, 'key servers and refresh_after carried over');
    $ok(file_get_contents("$tmp/ks/cache.enc") === $origCache, 'old cache.enc kept for undo');
    $nb = json_decode(file_get_contents("$tmp/ks/cache-$app.enc"), true);
    $ok($nb['ct'] === $oldBundle['ct'] && $nb['nonce'] === $oldBundle['nonce'] && array_keys($nb['wraps']) === [$sid], 'same ct/nonce, one wrap per key server');
    $ok((fileperms("$tmp/ks/cache-$app.enc") & 0777) === 0600 && (fileperms($cfgFile) & 0777) === 0600, 'new files are 0600');

    // The new wrap is bound: the pilot (another app) cannot use it.
    $bak = glob("$cfgFile.pre-cutover-*");
    $ok(count($bak) === 1 && file_get_contents($bak[0]) === $origCfg, 'the old p3sig.php is kept as .pre-cutover-<time>');
    define('WN_P3SIG_CONFIG', $bak[0]);
    require_once __DIR__ . '/../include/common/runtimeSecretFunctions.php';
    require_once __DIR__ . '/../include/common/xwingFunctions.php';
    file_put_contents("$tmp/allow.json", json_encode(['p3sig-pilot' => base64_encode(sodium_crypto_sign_publickey($oldKp)), $app => $newPub]));
    $pc = wn_p3sig_config(true);
    $psk = wn_p3sig_machine_key($pc);
    $stolen = null;
    try { $stolen = wn_p3sig_ks_unlock($pc, $pc['keyservers'][0], $nb, $psk, 'probe'); } catch (Throwable $e) { }
    $ok($stolen === null, 'a bound wrap is refused when another app (the pilot) presents it');

    [$c, $o] = $run(['move', '--to', $app, '--pub', $pubB64]);
    $ok($c === 1 && strpos($o, 'already on') !== false, 'a second move to the same app is refused');

    [$c, $o] = $run(['undo']);
    $ok($c === 0 && strpos($o, 'p3sig-pilot') !== false && file_get_contents($cfgFile) === $origCfg, "undo puts the pilot config back: $o");
    proc_terminate($srv);
}
exec('rm -rf ' . escapeshellarg($tmp));
echo ($fails ? "$fails of $n checks FAILED\n" : "p3sig-app-cutover-probe: $n/$n passed\n");
exit($fails ? 1 : 0);
