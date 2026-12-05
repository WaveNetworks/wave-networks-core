<?php
/**
 * scripts/xwing-probe.php — the pure-PHP X-Wing / seal v2 opener (include/common/xwingFunctions.php)
 * against p3sig's frozen Go vectors and libsodium.js seals (scripts/fixtures/xwing-vectors.json):
 * public key from seed, decapsulated shared secret, seal v2 opens to the plaintext; a seal to
 * another key, a flipped byte anywhere (ML-KEM ct, X25519 ct, nonce, body, header) and a
 * truncated seal are refused. Also a fresh wn_xwing_keypair() round trip via libsodium-free
 * X25519 only (the encapsulation side is in the fixture). Device wrap v2 (scheme 0x03): PHP
 * ML-KEM-768 encaps + wrap = the frozen Go vector byte for byte, random wraps open, tampering /
 * another ML-KEM key refused, and p3sig-keyserver-seal.php end to end (hybrid --pub → 0x03).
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
// seal script --rewrap: an existing bundle (classical wrap, config.php already stripped) gets a 0x03
// wrap for the key server's hybrid keyserver.pub; the bundle key comes from the (mock) key server, the
// ct/nonce stay byte for byte, a backup copy is kept, and a key server answering a WRONG key is refused.
$rw = "$dir/rw"; @mkdir("$rw/admin/scripts", 0700, true); @mkdir("$rw/admin/config", 0700, true); @mkdir("$rw/admin/include", 0700, true); @mkdir("$dir/rwout", 0700);
symlink("$root/include/common", "$rw/admin/include/common");
copy("$root/scripts/p3sig-keyserver-seal.php", "$rw/admin/scripts/seal.php");
file_put_contents("$rw/admin/config/config.php", "<?php\n");   // stripped: no DB password
[$rwEk, $rwDk] = wn_mlkem768_keygen(random_bytes(32), random_bytes(32));
$rwChip = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$rd = openssl_pkey_get_details($rwChip)['ec'];
$rwPoint = "\x04" . str_pad($rd['x'], 32, "\0", STR_PAD_LEFT) . str_pad($rd['y'], 32, "\0", STR_PAD_LEFT);
$rwId = substr(rtrim(strtr(base64_encode(hash('sha256', $rwPoint, true)), '+/', '-_'), '='), 0, 16);
$rwBundle = ['v' => 1, 'wraps' => [$rwId => base64_encode("\x01\x01old-classical-wrap"), 'other' => 'kept-wrap'], 'nonce' => $bundle['nonce'], 'ct' => $bundle['ct']];
file_put_contents("$dir/rwout/cache.enc", json_encode($rwBundle));
file_put_contents("$dir/rwout/app.key", base64_encode(sodium_crypto_sign_secretkey($appKp)));
$rwRun = function ($mode) use ($rw, $dir, $port, $rwId, $rwEk, $rwPoint) {
    file_put_contents("$rw/admin/config/p3sig.php", '<?php return ' . var_export(['app_id' => 'probe', 'key_file' => "$dir/rwout/app.key",
        'cache_file' => "$dir/rwout/cache.enc", 'keyservers' => [['id' => $rwId, 'url' => "http://127.0.0.1:$port/$mode/v1/unwrap"]]], true) . ';');
    $res = proc_open([PHP_BINARY, "$rw/admin/scripts/seal.php", '--rewrap', '--pub', base64_encode($rwEk . $rwPoint)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
    $so = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
    return [proc_close($res), $so];
};
[$rc, $so] = $rwRun('pq');
$after = json_decode((string) @file_get_contents("$dir/rwout/cache.enc"), true) ?: [];
$w3 = base64_decode($after['wraps'][$rwId] ?? '');
$bk = xw_probe_unwrap_v2($w3, $rwChip, $rwDk);
$ok("rewrap exit 0 ($so)", $rc === 0 && strpos($so, 'post-quantum (0x03)') !== false);
$ok('rewrap: wrap is 0x03 and opens to the same bundle key', $bk === $bundleKey);
$ok('rewrap: ct + nonce byte for byte, other wrap kept', ($after['ct'] ?? '') === $bundle['ct'] && ($after['nonce'] ?? '') === $bundle['nonce'] && ($after['wraps']['other'] ?? '') === 'kept-wrap');
$ok('rewrap: values never printed', strpos($so, 'sk_test_xw') === false);
$ok('rewrap: backup copy kept', count(glob("$dir/rwout/cache.enc.pre-rewrap-*")) === 1);
$mtime = md5_file("$dir/rwout/cache.enc");
file_put_contents("$dir/rwout/cache.enc", json_encode(['v' => 1, 'wraps' => [$rwId => 'x'], 'nonce' => $bundle['nonce'], 'ct' => base64_encode(random_bytes(60))]));
$before = md5_file("$dir/rwout/cache.enc");
[$rc] = $rwRun('pq');
$ok('rewrap: a key that does not open the bundle is refused, file untouched', $rc !== 0 && md5_file("$dir/rwout/cache.enc") === $before);
unlink("$rw/admin/include/common");
exec('rm -rf ' . escapeshellarg($rw) . ' ' . escapeshellarg("$dir/rwout"));

proc_terminate($srv); proc_close($srv);
array_map('unlink', glob("$dir/*")); @rmdir($dir);


// ---- device wrap v2 (scheme 0x03) + the key-server seal script ----
function xw_probe_p256_priv(string $scalar, string $pub) {
    $der = "\x30\x77\x02\x01\x01\x04\x20" . $scalar . "\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\xa1\x44\x03\x42\x00" . $pub;
    return openssl_pkey_get_private("-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n");
}
function xw_probe_unwrap_v2(string $w, $chip, string $dk) {
    if (strlen($w) < 1167 + 16 || substr($w, 0, 2) !== "\x02\x03") { return false; }
    $ctE = substr($w, 2, 65); $ctM = substr($w, 67, 1088); $nonce = substr($w, 1155, 12);
    $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $ctE;
    $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n");
    if ($peer === false) { return false; }
    $ssE = openssl_pkey_derive($peer, $chip, 32);
    $key = sodium_crypto_generichash('p3sig/device-wrap/v2' . $ssE . wn_mlkem768_decaps($dk, $ctM) . $ctE . $ctM, '', 32);
    return openssl_decrypt(substr($w, 1167, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr($w, -16), substr($w, 0, 1167));
}
foreach ($fx['device_wrap_v2'] ?? [] as $i => $v) {
    $dz = hex2bin($v['mlkem_dz']); [$ek, $dk] = wn_mlkem768_keygen(substr($dz, 0, 32), substr($dz, 32));
    $ok("wrap#$i ML-KEM ek = Go", $ek === hex2bin($v['mlkem_ek']));
    $chipPub = hex2bin($v['chip_pub']);
    $eph = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    // the eph public point is not in the vector: recover it from the wrap header
    $ephKey = xw_probe_p256_priv(hex2bin($v['eph_p256_scalar']), substr(hex2bin($v['wrap']), 2, 65));
    $w = wn_p3sig_device_wrap_v2(hex2bin($v['secret']), $chipPub, $ek, $ephKey, hex2bin($v['m']), hex2bin($v['nonce']));
    $ok("wrap#$i PHP wrap = frozen Go wrap byte for byte", $w === hex2bin($v['wrap']));
    $ok("wrap#$i ML-KEM encaps = Go ct", wn_mlkem768_encaps($ek, hex2bin($v['m']))[1] === substr(hex2bin($v['wrap']), 67, 1088));
    $chip = xw_probe_p256_priv(hex2bin($v['chip_p256_scalar']), $chipPub);
    $ok("wrap#$i frozen wrap opens", xw_probe_unwrap_v2(hex2bin($v['wrap']), $chip, $dk) === hex2bin($v['secret']));
    $r = wn_p3sig_device_wrap_v2('random-secret-32-bytes-long-ok!!', $chipPub, $ek);
    $ok("wrap#$i random wrap opens", xw_probe_unwrap_v2($r, $chip, $dk) === 'random-secret-32-bytes-long-ok!!');
    foreach (['eph' => 10, 'mlkem ct' => 600, 'nonce' => 1160, 'body' => strlen($r) - 1] as $what => $pos) {
        $bad = $r; $bad[$pos] = chr(ord($bad[$pos]) ^ 0x01);
        $ok("wrap#$i flipped $what refused", xw_probe_unwrap_v2($bad, $chip, $dk) !== 'random-secret-32-bytes-long-ok!!');
    }
    [$ek2, $dk2] = wn_mlkem768_keygen(random_bytes(32), random_bytes(32));
    $ok("wrap#$i other ML-KEM key refused", xw_probe_unwrap_v2($r, $chip, $dk2) === false);
    $badEk = $ek; $badEk[0] = "\xff"; $badEk[1] = "\xff";
    $ok("wrap#$i unreduced ek refused", !wn_mlkem768_ek_ok($badEk));

    // the seal script end to end: a hybrid --pub (ek ‖ point) gets 0x03, a bare point scheme 1
    $tmp = sys_get_temp_dir() . '/xwseal' . getmypid();
    @mkdir("$tmp/admin/scripts", 0700, true); @mkdir("$tmp/admin/config", 0700, true); $outd = $tmp . 'o'; @mkdir($outd, 0700, true); @mkdir("$tmp/admin/include", 0700, true);
    symlink("$root/include/common", "$tmp/admin/include/common");
    copy("$root/scripts/p3sig-keyserver-seal.php", "$tmp/admin/scripts/seal.php");
    file_put_contents("$tmp/admin/config/config.php", '<?php $dbPassword = "xw-probe-db";' . "\n");
    $classic = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $cd = openssl_pkey_get_details($classic)['ec'];
    $cPub = "\x04" . str_pad($cd['x'], 32, "\0", STR_PAD_LEFT) . str_pad($cd['y'], 32, "\0", STR_PAD_LEFT);
    $res = proc_open([PHP_BINARY, "$tmp/admin/scripts/seal.php", '--pub', base64_encode($ek . $chipPub), '--pub', base64_encode($cPub), '--out', "$outd/cache.enc"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
    $so = stream_get_contents($pp[1]) . stream_get_contents($pp[2]); $rc = proc_close($res);
    $ok("seal script exit 0 ($so)", $rc === 0);
    $b = json_decode((string) @file_get_contents("$outd/cache.enc"), true) ?: [];
    $idOf = fn($p) => substr(rtrim(strtr(base64_encode(hash('sha256', $p, true)), '+/', '-_'), '='), 0, 16);
    $w3 = base64_decode($b['wraps'][$idOf($chipPub)] ?? '');
    $ok('seal script: hybrid --pub wrapped 0x03 under sha256(point)', substr($w3, 0, 2) === "\x02\x03");
    $ok('seal script: bare point wrapped scheme 1', substr(base64_decode($b['wraps'][$idOf($cPub)] ?? ''), 0, 2) === "\x01\x01");
    $bk = xw_probe_unwrap_v2($w3, $chip, $dk);
    $plain = $bk ? sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(base64_decode($b['ct']), 'p3sig-bundle-v1', base64_decode($b['nonce']), $bk) : false;
    $ok('seal script: 0x03 wrap opens the bundle', is_string($plain) && strpos($plain, 'xw-probe-db') !== false);
    $ok('seal script: output says post-quantum', strpos($so, 'post-quantum (0x03)') !== false);
    unlink("$tmp/admin/include/common");
    exec('rm -rf ' . escapeshellarg($tmp) . ' ' . escapeshellarg($outd));
}

[$s, $pk] = wn_xwing_keypair();
$ok('fresh keypair sizes', strlen($s) === 32 && strlen($pk) === WN_XWING_PK_BYTES && wn_xwing_public_key($s) === $pk);
printf("xwing-probe: %d/%d checks, %d seals (%.0f ms per open)%s\n", $n - $fail, $n, $open,
    (microtime(true) - $t) * 1000 / max(1, $n), $fail ? ' FAILED' : '');
exit($fail ? 1 : 0);
