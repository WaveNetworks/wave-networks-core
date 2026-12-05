<?php
/**
 * Pure-PHP X-Wing KEM (X25519 + ML-KEM-768, draft-connolly-cfrg-xwing-kem) and p3sig seal v2 open.
 *
 * Why it is here: an app in p3sig key-server mode asks the key server for its bundle key and the
 * reply is sealed to a one-time key (runtimeSecretFunctions.php wn_p3sig_ks_unlock). p3sig's
 * post-quantum refactor (WaveNetworks/p3sig docs/post-quantum.md §4.1, task #2925) makes that
 * reply seal v2 kem 0x01 = X-Wing, and PHP has no ML-KEM, so this file is ML-KEM-768 (FIPS 203)
 * key generation + decapsulation on its own 64-bit Keccak. Decrypt side only: the app never seals.
 *
 *   wn_xwing_keypair()                   → [seed(32), pk(1216)]   seed = the X-Wing secret key
 *   wn_xwing_public_key($seed)           → pk
 *   wn_xwing_decaps($seed, $ct)          → shared secret (32)
 *   wn_seal_v2_open($sealed, $seed)      → plaintext or false
 *
 * Tested by scripts/xwing-probe.php (deploy): p3sig's frozen seal_v2_xwing vectors plus seals made
 * by libsodium.js crypto_kem_xwing_* (scripts/fixtures/xwing-vectors.json), corruptions refused.
 * Names are wn_xw_* so they never collide with p3sig's own p3sig_keccak_* (both load in p3sig).
 */

const WN_XW_Q = 3329;
const WN_XWING_PK_BYTES = 1216;
const WN_XWING_CT_BYTES = 1120;

/* ---------- Keccak-f[1600] / SHAKE (64-bit PHP) ---------- */

function wn_xw_keccak_f(array $a): array {
    static $rc = null, $rot, $piDst, $masks;
    if ($rc === null) {
        $rc = [];
        foreach (['0000000000000001','0000000000008082','800000000000808A','8000000080008000',
            '000000000000808B','0000000080000001','8000000080008081','8000000000008009',
            '000000000000008A','0000000000000088','0000000080008009','000000008000000A',
            '000000008000808B','800000000000008B','8000000000008089','8000000000008003',
            '8000000000008002','8000000000000080','000000000000800A','800000008000000A',
            '8000000080008081','8000000000008080','0000000080000001','8000000080008008'] as $h) {
            $rc[] = (hexdec(substr($h, 0, 8)) << 32) | hexdec(substr($h, 8, 8));
        }
        $rot = [0,1,62,28,27, 36,44,6,55,20, 3,10,43,25,39, 41,45,15,21,8, 18,2,61,56,14];
        $piDst = [];
        for ($x = 0; $x < 5; $x++) {
            for ($y = 0; $y < 5; $y++) { $piDst[$x + 5 * $y] = $y + 5 * ((2 * $x + 3 * $y) % 5); }
        }
        $masks = [0 => 0];
        for ($n = 1; $n < 64; $n++) { $masks[$n] = (1 << $n) - 1; }
    }
    $b = array_fill(0, 25, 0);
    for ($round = 0; $round < 24; $round++) {
        $c = [];
        for ($x = 0; $x < 5; $x++) { $c[$x] = $a[$x] ^ $a[$x + 5] ^ $a[$x + 10] ^ $a[$x + 15] ^ $a[$x + 20]; }
        $d = [];
        for ($x = 0; $x < 5; $x++) {
            $n = $c[($x + 1) % 5];
            $d[$x] = $c[($x + 4) % 5] ^ (($n << 1) | (($n >> 63) & 1));
        }
        for ($i = 0; $i < 25; $i++) {
            $v = $a[$i] ^ $d[$i % 5];
            $r = $rot[$i];
            if ($r !== 0) { $v = ($v << $r) | (($v >> (64 - $r)) & $masks[$r]); }
            $b[$piDst[$i]] = $v;
        }
        for ($y = 0; $y < 25; $y += 5) {
            $b0 = $b[$y]; $b1 = $b[$y + 1]; $b2 = $b[$y + 2]; $b3 = $b[$y + 3]; $b4 = $b[$y + 4];
            $a[$y]     = $b0 ^ (~$b1 & $b2);
            $a[$y + 1] = $b1 ^ (~$b2 & $b3);
            $a[$y + 2] = $b2 ^ (~$b3 & $b4);
            $a[$y + 3] = $b3 ^ (~$b4 & $b0);
            $a[$y + 4] = $b4 ^ (~$b0 & $b1);
        }
        $a[0] ^= $rc[$round];
    }
    return $a;
}

/** SHAKE (rate 168 = SHAKE128, 136 = SHAKE256): absorb all input, squeeze in pieces. */
final class WnXwShake {
    private array $s;
    private int $rate;
    private string $buf;

    public function __construct(int $rate, string $in) {
        if (PHP_INT_SIZE !== 8) { throw new RuntimeException('X-Wing needs 64-bit PHP'); }
        $this->rate = $rate;
        $s = array_fill(0, 25, 0);
        $in .= "\x1F";
        $in .= str_repeat("\0", ($rate - strlen($in) % $rate) % $rate);
        $in[strlen($in) - 1] = chr(ord($in[strlen($in) - 1]) | 0x80);
        $lanes = $rate >> 3;
        foreach (str_split($in, $rate) as $block) {
            $w = array_values(unpack('P' . $lanes, $block));
            for ($i = 0; $i < $lanes; $i++) { $s[$i] ^= $w[$i]; }
            $s = wn_xw_keccak_f($s);
        }
        $this->s = $s;
        $this->buf = pack('P*', ...array_slice($s, 0, $lanes));
    }

    public function squeeze(int $n): string {
        while (strlen($this->buf) < $n) {
            $this->s = wn_xw_keccak_f($this->s);
            $this->buf .= pack('P*', ...array_slice($this->s, 0, $this->rate >> 3));
        }
        $out = substr($this->buf, 0, $n);
        $this->buf = substr($this->buf, $n);
        return $out;
    }
}

/* ---------- ML-KEM-768 (FIPS 203) ---------- */

function wn_xw_zetas(): array {
    static $z = null;
    if ($z === null) {
        $z = [];
        for ($i = 0; $i < 128; $i++) {
            $br = 0;
            for ($b = 0; $b < 7; $b++) { $br |= (($i >> $b) & 1) << (6 - $b); }
            $v = 1;
            for ($e = 0; $e < $br; $e++) { $v = ($v * 17) % WN_XW_Q; }
            $z[$i] = $v;
        }
    }
    return $z;
}

/** gamma_i = 17^(2·BitRev7(i)+1) for the NTT-domain base-case multiply. */
function wn_xw_gammas(): array {
    static $g = null;
    if ($g === null) {
        $z = wn_xw_zetas();
        $g = [];
        for ($i = 0; $i < 128; $i++) { $g[$i] = ($z[$i] * $z[$i] % WN_XW_Q) * 17 % WN_XW_Q; }
    }
    return $g;
}

function wn_xw_ntt(array $f): array {
    $z = wn_xw_zetas();
    $k = 1;
    for ($len = 128; $len >= 2; $len >>= 1) {
        for ($start = 0; $start < 256; $start += 2 * $len) {
            $zeta = $z[$k++];
            for ($j = $start; $j < $start + $len; $j++) {
                $t = $zeta * $f[$j + $len] % WN_XW_Q;
                $f[$j + $len] = ($f[$j] - $t + WN_XW_Q) % WN_XW_Q;
                $f[$j] = ($f[$j] + $t) % WN_XW_Q;
            }
        }
    }
    return $f;
}

function wn_xw_ntt_inv(array $f): array {
    $z = wn_xw_zetas();
    $k = 127;
    for ($len = 2; $len <= 128; $len <<= 1) {
        for ($start = 0; $start < 256; $start += 2 * $len) {
            $zeta = $z[$k--];
            for ($j = $start; $j < $start + $len; $j++) {
                $t = $f[$j];
                $f[$j] = ($t + $f[$j + $len]) % WN_XW_Q;
                $f[$j + $len] = $zeta * (($f[$j + $len] - $t + WN_XW_Q) % WN_XW_Q) % WN_XW_Q;
            }
        }
    }
    for ($j = 0; $j < 256; $j++) { $f[$j] = $f[$j] * 3303 % WN_XW_Q; }
    return $f;
}

function wn_xw_mul(array $a, array $b): array {
    $g = wn_xw_gammas();
    $c = [];
    for ($i = 0; $i < 128; $i++) {
        $a0 = $a[2 * $i]; $a1 = $a[2 * $i + 1]; $b0 = $b[2 * $i]; $b1 = $b[2 * $i + 1];
        $c[2 * $i]     = ($a0 * $b0 + ($a1 * $b1 % WN_XW_Q) * $g[$i]) % WN_XW_Q;
        $c[2 * $i + 1] = ($a0 * $b1 + $a1 * $b0) % WN_XW_Q;
    }
    return $c;
}

function wn_xw_add(array $a, array $b): array {
    for ($i = 0; $i < 256; $i++) { $a[$i] = ($a[$i] + $b[$i]) % WN_XW_Q; }
    return $a;
}

/** ByteEncode_d: 256 d-bit little-endian coefficients. */
function wn_xw_encode(array $f, int $d): string {
    $out = ''; $acc = 0; $bits = 0;
    foreach ($f as $v) {
        $acc |= $v << $bits; $bits += $d;
        while ($bits >= 8) { $out .= chr($acc & 0xFF); $acc >>= 8; $bits -= 8; }
    }
    return $out;
}

/** ByteDecode_d (d = 12 reduces mod q, as FIPS 203 says). */
function wn_xw_decode(string $s, int $d): array {
    $f = []; $acc = 0; $bits = 0; $mask = (1 << $d) - 1; $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $acc |= ord($s[$i]) << $bits; $bits += 8;
        while ($bits >= $d) { $f[] = $acc & $mask; $acc >>= $d; $bits -= $d; }
    }
    if ($d === 12) { foreach ($f as $i => $v) { $f[$i] = $v % WN_XW_Q; } }
    return $f;
}

function wn_xw_compress(array $f, int $d): array {
    $m = (1 << $d) - 1;
    foreach ($f as $i => $v) { $f[$i] = intdiv(($v << $d) + 1664, WN_XW_Q) & $m; }
    return $f;
}

function wn_xw_decompress(array $f, int $d): array {
    foreach ($f as $i => $v) { $f[$i] = (WN_XW_Q * $v + (1 << ($d - 1))) >> $d; }
    return $f;
}

/** SampleNTT: rejection-sample a uniform NTT-domain polynomial from SHAKE128(rho‖j‖i). */
function wn_xw_sample_ntt(string $seed): array {
    $x = new WnXwShake(168, $seed);
    $f = [];
    while (true) {
        $b = $x->squeeze(168);
        for ($p = 0; $p < 168; $p += 3) {
            $c0 = ord($b[$p]); $c1 = ord($b[$p + 1]); $c2 = ord($b[$p + 2]);
            $d1 = $c0 | (($c1 & 0x0F) << 8);
            $d2 = ($c1 >> 4) | ($c2 << 4);
            if ($d1 < WN_XW_Q) { $f[] = $d1; if (count($f) === 256) { return $f; } }
            if ($d2 < WN_XW_Q) { $f[] = $d2; if (count($f) === 256) { return $f; } }
        }
    }
}

/** SamplePolyCBD_2 over PRF_2(s, N) = SHAKE256(s‖N, 128). */
function wn_xw_cbd2(string $s, int $n): array {
    $b = (new WnXwShake(136, $s . chr($n)))->squeeze(128);
    $f = [];
    for ($i = 0; $i < 128; $i++) {
        $byte = ord($b[$i]);
        for ($h = 0; $h < 8; $h += 4) {
            $x = (($byte >> $h) & 1) + (($byte >> ($h + 1)) & 1);
            $y = (($byte >> ($h + 2)) & 1) + (($byte >> ($h + 3)) & 1);
            $f[] = ($x - $y + WN_XW_Q) % WN_XW_Q;
        }
    }
    return $f;
}

/** Â[i][j] = SampleNTT(rho‖j‖i). */
function wn_xw_matrix(string $rho): array {
    $a = [];
    for ($i = 0; $i < 3; $i++) {
        for ($j = 0; $j < 3; $j++) { $a[$i][$j] = wn_xw_sample_ntt($rho . chr($j) . chr($i)); }
    }
    return $a;
}

/** ML-KEM-768 KeyGen_internal(d, z) → [ek(1184), dk(2400)]. */
function wn_mlkem768_keygen(string $d, string $z): array {
    $g = hash('sha3-512', $d . chr(3), true);
    $rho = substr($g, 0, 32); $sigma = substr($g, 32, 32);
    $a = wn_xw_matrix($rho);
    $s = []; $e = [];
    for ($i = 0; $i < 3; $i++) { $s[$i] = wn_xw_ntt(wn_xw_cbd2($sigma, $i)); }
    for ($i = 0; $i < 3; $i++) { $e[$i] = wn_xw_ntt(wn_xw_cbd2($sigma, 3 + $i)); }
    $ek = ''; $dkp = '';
    for ($i = 0; $i < 3; $i++) {
        $t = $e[$i];
        for ($j = 0; $j < 3; $j++) { $t = wn_xw_add($t, wn_xw_mul($a[$i][$j], $s[$j])); }
        $ek .= wn_xw_encode($t, 12);
        $dkp .= wn_xw_encode($s[$i], 12);
    }
    $ek .= $rho;
    return [$ek, $dkp . $ek . hash('sha3-256', $ek, true) . $z];
}

/** K-PKE.Encrypt(ek, m, r) for the decapsulation re-encryption check. */
function wn_xw_pke_encrypt(string $ek, string $m, string $r): string {
    $t = [];
    for ($i = 0; $i < 3; $i++) { $t[$i] = wn_xw_decode(substr($ek, 384 * $i, 384), 12); }
    $a = wn_xw_matrix(substr($ek, 1152, 32));
    $y = [];
    for ($i = 0; $i < 3; $i++) { $y[$i] = wn_xw_ntt(wn_xw_cbd2($r, $i)); }
    $c1 = '';
    for ($i = 0; $i < 3; $i++) {
        $u = array_fill(0, 256, 0);
        for ($j = 0; $j < 3; $j++) { $u = wn_xw_add($u, wn_xw_mul($a[$j][$i], $y[$j])); }
        $u = wn_xw_add(wn_xw_ntt_inv($u), wn_xw_cbd2($r, 3 + $i));
        $c1 .= wn_xw_encode(wn_xw_compress($u, 10), 10);
    }
    $v = array_fill(0, 256, 0);
    for ($j = 0; $j < 3; $j++) { $v = wn_xw_add($v, wn_xw_mul($t[$j], $y[$j])); }
    $v = wn_xw_add(wn_xw_add(wn_xw_ntt_inv($v), wn_xw_cbd2($r, 6)), wn_xw_decompress(wn_xw_decode($m, 1), 1));
    return $c1 . wn_xw_encode(wn_xw_compress($v, 4), 4);
}

/** ML-KEM-768 Decaps_internal(dk, c) → K (implicit rejection on a bad ciphertext). */
function wn_mlkem768_decaps(string $dk, string $c): string {
    if (strlen($c) !== 1088 || strlen($dk) !== 2400) { throw new InvalidArgumentException('ML-KEM-768: bad length'); }
    $ek = substr($dk, 1152, 1184); $h = substr($dk, 2336, 32); $z = substr($dk, 2368, 32);
    $w = array_fill(0, 256, 0);
    for ($i = 0; $i < 3; $i++) {
        $u = wn_xw_ntt(wn_xw_decompress(wn_xw_decode(substr($c, 320 * $i, 320), 10), 10));
        $w = wn_xw_add($w, wn_xw_mul(wn_xw_decode(substr($dk, 384 * $i, 384), 12), $u));
    }
    $v = wn_xw_decompress(wn_xw_decode(substr($c, 960, 128), 4), 4);
    $w = wn_xw_ntt_inv($w);
    for ($i = 0; $i < 256; $i++) { $w[$i] = ($v[$i] - $w[$i] + WN_XW_Q) % WN_XW_Q; }
    $m = wn_xw_encode(wn_xw_compress($w, 1), 1);
    $g = hash('sha3-512', $m . $h, true);
    $k = substr($g, 0, 32);
    $bad = (new WnXwShake(136, $z . $c))->squeeze(32);
    return hash_equals(wn_xw_pke_encrypt($ek, $m, substr($g, 32, 32)), $c) ? $k : $bad;
}

/* ---------- X-Wing ---------- */

/** expandDecapsulationKey: [ML-KEM dk, ML-KEM ek, X25519 sk, X25519 pk]. */
function wn_xwing_expand(string $seed): array {
    if (strlen($seed) !== 32) { throw new InvalidArgumentException('X-Wing seed must be 32 bytes'); }
    $x = (new WnXwShake(136, $seed))->squeeze(96);
    [$ek, $dk] = wn_mlkem768_keygen(substr($x, 0, 32), substr($x, 32, 32));
    $skX = substr($x, 64, 32);
    return [$dk, $ek, $skX, sodium_crypto_scalarmult_base($skX)];
}

function wn_xwing_public_key(string $seed): string {
    [, $ek, , $pkX] = wn_xwing_expand($seed);
    return $ek . $pkX;
}

/** A fresh one-time X-Wing key: [seed(32), public key(1216)]. */
function wn_xwing_keypair(): array {
    $seed = random_bytes(32);
    return [$seed, wn_xwing_public_key($seed)];
}

function wn_xwing_decaps(string $seed, string $ct): string {
    if (strlen($ct) !== WN_XWING_CT_BYTES) { throw new InvalidArgumentException('X-Wing ciphertext must be 1120 bytes'); }
    [$dk, , $skX, $pkX] = wn_xwing_expand($seed);
    $ctX = substr($ct, 1088, 32);
    $ssM = wn_mlkem768_decaps($dk, substr($ct, 0, 1088));
    $ssX = sodium_crypto_scalarmult($skX, $ctX);
    return hash('sha3-256', $ssM . $ssX . $ctX . $pkX . "\x5c\x2e\x2f\x2f\x5e\x5c", true);
}

/**
 * Open p3sig seal v2 kem 0x01: 0x02 ‖ 0x01 ‖ X-Wing ct(1120) ‖ nonce(24) ‖ XChaCha20-Poly1305 ct‖tag,
 * AAD = every byte before the ciphertext, key = BLAKE2b-256(key = ss, "p3sig/seal/v2" ‖ 0x01).
 * Returns the plaintext or false (wrong key, corrupted, not seal v2 X-Wing).
 */
function wn_seal_v2_open(string $sealed, string $seed) {
    $head = 2 + WN_XWING_CT_BYTES + 24;
    if (strlen($sealed) < $head + 16 || $sealed[0] !== "\x02" || $sealed[1] !== "\x01") { return false; }
    try {
        $ss = wn_xwing_decaps($seed, substr($sealed, 2, WN_XWING_CT_BYTES));
    } catch (Throwable $e) {
        return false;
    }
    $key = sodium_crypto_generichash("p3sig/seal/v2\x01", $ss, 32);
    $out = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
        substr($sealed, $head), substr($sealed, 0, $head), substr($sealed, 2 + WN_XWING_CT_BYTES, 24), $key);
    sodium_memzero($key);
    sodium_memzero($ss);
    return $out;
}

/* ---------- ML-KEM-768 encapsulation + p3sig device wrap v2 (scheme 0x03) ---------- */

/** FIPS 203 encapsulation-key check: 1184 bytes and every coefficient already reduced mod q. */
function wn_mlkem768_ek_ok(string $ek): bool {
    if (strlen($ek) !== 1184) { return false; }
    for ($i = 0; $i < 3; $i++) {
        $s = substr($ek, 384 * $i, 384);
        if (wn_xw_encode(wn_xw_decode($s, 12), 12) !== $s) { return false; }
    }
    return true;
}

/**
 * ML-KEM-768 Encaps(ek) → [K, c] (FIPS 203 Encaps_internal with m = 32 random bytes, or the
 * given $m for test vectors).
 */
function wn_mlkem768_encaps(string $ek, ?string $m = null): array {
    if (!wn_mlkem768_ek_ok($ek)) { throw new InvalidArgumentException('ML-KEM-768: bad encapsulation key'); }
    $m = $m ?? random_bytes(32);
    if (strlen($m) !== 32) { throw new InvalidArgumentException('ML-KEM-768: m must be 32 bytes'); }
    $g = hash('sha3-512', $m . hash('sha3-256', $ek, true), true);
    return [substr($g, 0, 32), wn_xw_pke_encrypt($ek, $m, substr($g, 32, 32))];
}

/**
 * p3sig device wrap v2, scheme 0x03 hybrid-chip-mlkem (p3sig docs/pq-vectors/README.md):
 *   0x02 ‖ 0x03 ‖ eph SEC1(65) ‖ ML-KEM-768 ct(1088) ‖ nonce(12) ‖ AES-256-GCM ct‖tag, AAD = the
 *   first 1167 bytes, key = BLAKE2b-256("p3sig/device-wrap/v2" ‖ ss_ecdh ‖ ss_mlkem ‖ eph ‖ ct).
 * $point = the chip's 65-byte uncompressed P-256 point, $ek = its ML-KEM-768 key. $eph / $m / $nonce
 * are for test vectors only (an OpenSSL P-256 private key, 32 bytes, 12 bytes).
 */
function wn_p3sig_device_wrap_v2(string $secret, string $point, string $ek, $eph = null, ?string $m = null, ?string $nonce = null): string {
    if (strlen($point) !== 65 || $point[0] !== "\x04") { throw new InvalidArgumentException('not a 65-byte uncompressed P-256 point'); }
    $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
    $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n");
    if ($peer === false) { throw new InvalidArgumentException('point is not on P-256'); }
    [$ssM, $ctM] = wn_mlkem768_encaps($ek, $m);
    $eph = $eph ?? openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $d   = openssl_pkey_get_details($eph)['ec'];
    $ctE = "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
    $ssE = openssl_pkey_derive($peer, $eph, 32);
    if ($ssE === false || strlen($ssE) !== 32) { throw new RuntimeException('ECDH failed'); }
    $key   = sodium_crypto_generichash('p3sig/device-wrap/v2' . $ssE . $ssM . $ctE . $ctM, '', 32);
    $nonce = $nonce ?? random_bytes(12);
    $aad   = "\x02\x03" . $ctE . $ctM . $nonce;
    $tag   = '';
    $ct    = openssl_encrypt($secret, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
    sodium_memzero($ssE); sodium_memzero($ssM); sodium_memzero($key);
    if ($ct === false) { throw new RuntimeException('AES-256-GCM failed'); }
    return $aad . $ct . $tag;
}
