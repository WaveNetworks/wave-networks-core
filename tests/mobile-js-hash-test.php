<?php
/**
 * Task #3107: a change to ONLY a view's <script src> dep must change the screen hash the
 * device compares (scheme 2), or a stale bundle runs new markup with old handlers.
 * Scheme 1 must stay exactly as it was, so devices built before keep comparing it.
 *
 *   php tests/mobile-js-hash-test.php
 */
require __DIR__ . '/../include/mobile/split_view.php';

$d = sys_get_temp_dir() . '/wn-jshash-' . getmypid();
@mkdir("$d/views", 0777, true);
@mkdir("$d/assets/js", 0777, true);
$view = "$d/views/x.php";
$dep  = "$d/assets/js/x.js";

$fail = 0;
$check = function ($ok, $what) use (&$fail) { echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n"; if (!$ok) $fail++; };

file_put_contents($view, '<button onclick="go()">x</button><script src="../assets/js/x.js?v=<?= time() ?>"></script>');
file_put_contents($dep, 'function go(){}');
$v1a = wn_screen_js_hash($view);
$v2a = wn_screen_js_hash2($view);

$check($v1a === '', 'scheme 1 unchanged: a dep-only view still has no inline behavior');
$check($v2a !== '', 'scheme 2 counts the dep');

file_put_contents($dep, 'function go(){ spin(); }');
$check(wn_screen_js_hash($view) === $v1a, 'scheme 1 still blind to the dep (back-compat)');
$check(wn_screen_js_hash2($view) !== $v2a, 'scheme 2 changes when only the dep changes');

$v2b = wn_screen_js_hash2($view);
file_put_contents($view, '<button onclick="go()">y</button><script src="../assets/js/x.js?v=2"></script>');
$check(wn_screen_js_hash2($view) === $v2b, 'markup and cache-buster changes do not count as behavior');

file_put_contents($view, '<p>plain</p>');
$check(wn_screen_js_hash2($view) === '', 'no inline JS and no deps = no behavior');

array_map('unlink', [$view, $dep]);
@rmdir("$d/views"); @rmdir("$d/assets/js"); @rmdir("$d/assets"); @rmdir($d);
exit($fail ? 1 : 0);
