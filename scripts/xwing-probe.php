<?php
/**
 * scripts/xwing-probe.php — the pure-PHP X-Wing / seal v2 opener (include/common/xwingFunctions.php)
 * against p3sig's frozen Go vectors and libsodium.js seals (scripts/fixtures/xwing-vectors.json):
 * public key from seed, decapsulated shared secret, seal v2 opens to the plaintext; a seal to
 * another key, a flipped byte anywhere (ML-KEM ct, X25519 ct, nonce, body, header) and a
 * truncated seal are refused. Also a fresh wn_xwing_keypair() round trip via libsodium-free
 * X25519 only (the encapsulation side is in the fixture).
 *
 * Usage: php scripts/xwing-probe.php [--root=/path/to/admin]   Exit 0 clean, 1 on a problem.
 */
$root = dirname(__DIR__);
foreach (array_slice($argv, 1) as $a) { if (strpos($a, '--root=') === 0) { $root = rtrim(substr($a, 7), '/'); } }
require $root . '/include/common/xwingFunctions.php';
// The mock key server below re-requires this file for xw_probe_seal() only (top-level functions
// are bound at compile time, so they exist after this early return).
if (getenv('XWING_PROBE_MOCK')) { return; }
$fx = json_decode((string) file_get_contents($root . '/scripts/fixtures/xwing-vectors.json'), true);
$fail = 0; $n = 0;
$ok = function ($what, $cond) use (&$fail, &$n) { $n++; if (!$cond) { $fail++; echo "FAIL $what\n"; } };
$all = array_merge(array_map(fn($v) => $v + ['src' => 'go'], $fx['frozen']), array_map(fn($v) => $v + ['src' => 'sodium'], $fx['vectors']));
$t = microtime(true);
foreach ($all as $i => $v) {
    $seed = hex2bin($v['seed']); $seal = hex2bin($v['seal']); $tag = "{$v['src']}#$i";
    $ok("$tag public key", wn_xwing_public_key($seed) === hex2bin($v['pk']));
    $ok("$tag shared secret", wn_xwing_decaps($seed, hex2bin($v['ct'])) === hex2bin($v['ss']));
    $ok("$tag opens", wn_seal_v2_open($seal, $seed) === hex2bin($v['plaintext']));
}
$open = count($all);
// refusals on the first few vectors (each open is ~100 ms)
foreach (array_slice($all, 0, 4) as $i => $v) {
    $seed = hex2bin($v['seed']); $seal = hex2bin($v['seal']);
    $other = hex2bin($all[count($all) - 1 - $i]['seed']);   // a different recipient (the frozen three share one)
    if ($other === $seed) { $other = random_bytes(32); }
    $ok("#$i other key refused", wn_seal_v2_open($seal, $other) === false);
    foreach (['version' => 0, 'kem' => 1, 'mlkem ct' => 500, 'x25519 ct' => 2 + 1100, 'nonce' => 2 + 1120 + 3, 'body' => strlen($seal) - 1] as $what => $pos) {
        $bad = $seal; $bad[$pos] = chr(ord($bad[$pos]) ^ 0x01);
        $ok("#$i flipped $what refused", wn_seal_v2_open($bad, $seed) === false);
    }
    $ok("#$i truncated refused", wn_seal_v2_open(substr($seal, 0, 1130), $seed) === false);
    // ML-KEM implicit rejection: a corrupted ct_M decapsulates to a different secret, never an error
    $ct = hex2bin($v['ct']); $ct[10] = chr(ord($ct[10]) ^ 0x80);
    $ok("#$i implicit rejection", wn_xwing_decaps($seed, $ct) !== hex2bin($v['ss']));
}
// Encapsulation (test side only; the app never seals): deterministic eseed = m(32) ‖ X25519 eph(32).
function xw_probe_encaps(string $pk, string $eseed): array {
    $ek = substr($pk, 0, 1184); $pkX = substr($pk, 1184, 32);
    $m = substr($eseed, 0, 32); $ekX = substr($eseed, 32, 32);
    $g = hash('sha3-512', $m . hash('sha3-256', $ek, true), true);
    $ctM = wn_xw_pke_encrypt($ek, $m, substr($g, 32, 32));
    $ctX = sodium_crypto_scalarmult_base($ekX);
    $ss = hash('sha3-256', substr($g, 0, 32) . sodium_crypto_scalarmult($ekX, $pkX) . $ctX . $pkX . "\x5c\x2e\x2f\x2f\x5e\x5c", true);
    return [$ctM . $ctX, $ss];
}
function xw_probe_seal(string $pk, string $msg): string {
    [$ct, $ss] = xw_probe_encaps($pk, random_bytes(64));
    $nonce = random_bytes(24); $head = "\x02\x01" . $ct . $nonce;
    return $head . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($msg, $head, $nonce, sodium_crypto_generichash("p3sig/seal/v2\x01", $ss, 32));
}
$pv = json_decode((string) @file_get_contents($root . '/scripts/fixtures/xwing-vectors.json'), true)['frozen_eseeds'] ?? [];
foreach ($pv as $i => $e) {
    [$ct, $ss] = xw_probe_encaps(hex2bin($fx['frozen'][$i]['pk']), hex2bin($e));
    $ok("frozen #$i encaps = Go", $ct === hex2bin($fx['frozen'][$i]['ct']) && $ss === hex2bin($fx['frozen'][$i]['ss']));
}

// ── Key-server unlock end to end (runtimeSecretFunctions.php wn_p3sig_ks_unlock) against a mock
//    /v1/unwrap: "pq" answers an X-Wing reply key with seal v2; "old" is a pre-PQ binary that
//    answers 400 to a 1216-byte reply and crypto_box_seal to a 32-byte one.
require_once $root . '/include/common/runtimeSecretFunctions.php';
$dir = sys_get_temp_dir() . '/xwing-probe-' . getmypid(); @mkdir($dir, 0700);
$appKp = sodium_crypto_sign_keypair();
$bundleKey = random_bytes(32); $bn = random_bytes(24);
$bundle = ['wraps' => ['ks1' => base64_encode('opaque-wrap')], 'nonce' => base64_encode($bn),
    'ct' => base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_encrypt('{"STRIPE_SECRET_KEY":"sk_test_xw"}', 'p3sig-bundle-v1', $bn, $bundleKey))];
file_put_contents("$dir/router.php", '<?php
putenv("XWING_PROBE_MOCK=1"); $argv = []; require ' . var_export($root . '/scripts/xwing-probe.php', true) . ';
$q = json_decode(file_get_contents("php://input"), true); $reply = base64_decode($q["reply"]);
$msg = "p3sig-ks-v1|" . $q["app"] . "|" . $q["ts"] . "|" . hash("sha256", base64_decode($q["wrap"])) . "|" . $q["reply"];
file_put_contents(' . var_export("$dir/log", true) . ', strlen($reply) . "\n", FILE_APPEND);
if (!sodium_crypto_sign_verify_detached(base64_decode($q["sig"]), $msg, base64_decode(' . var_export(base64_encode(sodium_crypto_sign_publickey($appKp)), true) . '))) { http_response_code(403); exit; }
$key = base64_decode(' . var_export(base64_encode($bundleKey), true) . ');
$old = strpos($_SERVER["REQUEST_URI"], "/old/") === 0;
if (strlen($reply) === 1216 && !$old) { echo json_encode(["sealed" => base64_encode(xw_probe_seal($reply, $key))]); exit; }
if (strlen($reply) === 32) { echo json_encode(["sealed" => base64_encode(sodium_crypto_box_seal($key, $reply))]); exit; }
http_response_code(400);');
$port = 18000 + getmypid() % 1000;
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$dir/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(400000);
$cfg = ['app_id' => 'probe'];
foreach (['pq' => '1216', 'old' => "1216\n32"] as $mode => $want) {
    @unlink("$dir/log");
    try {
        $vals = wn_p3sig_ks_unlock($cfg, ['id' => 'ks1', 'url' => "http://127.0.0.1:$port/$mode/v1/unwrap"], $bundle, sodium_crypto_sign_secretkey($appKp), 'probe');
    } catch (Throwable $e) { $vals = ['error' => $e->getMessage()]; }
    $ok("unlock via $mode key server", ($vals['STRIPE_SECRET_KEY'] ?? null) === 'sk_test_xw');
    $ok("$mode reply keys sent ($want)", trim((string) @file_get_contents("$dir/log")) === $want);
}
proc_terminate($srv); proc_close($srv);
array_map('unlink', glob("$dir/*")); @rmdir($dir);

[$s, $pk] = wn_xwing_keypair();
$ok('fresh keypair sizes', strlen($s) === 32 && strlen($pk) === WN_XWING_PK_BYTES && wn_xwing_public_key($s) === $pk);
printf("xwing-probe: %d/%d checks, %d seals (%.0f ms per open)%s\n", $n - $fail, $n, $open,
    (microtime(true) - $t) * 1000 / max(1, $n), $fail ? ' FAILED' : '');
exit($fail ? 1 : 0);
