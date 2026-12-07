<?php
require __DIR__ . '/evote_v2.php';
$ok = 0; $bad = 0; $chk = function ($n, $c) use (&$ok, &$bad) { echo ($c ? "PASS " : "FAIL ") . "$n\n"; $c ? $ok++ : $bad++; };
$alice = EvoteV2::keyFromSeed(random_bytes(64)); $bob = EvoteV2::keyFromSeed(random_bytes(64)); $mallory = EvoteV2::keyFromSeed(random_bytes(64));
$coin = hash('sha256', random_bytes(32));
$line = EvoteV2::makeLine($alice, 'SIGNED_TRANSFER', [$coin, $bob['address'], '5', (string)(time() + 3600)]);
$v = EvoteV2::parse($line);
$chk('v2 transfer line parses + both signatures verify', $v !== null && $v['pub'] === $alice['address']);
$chk('address is short and fixed: ' . strlen($alice['address']) . ' chars', strlen($alice['address']) === 66);
// attacks
$p = explode('|', $line); $p[7] = '6'; $chk('changed amount rejected', EvoteV2::parse(implode('|', $p)) === null);
$p = explode('|', $line); $p[count($p) - 3] = base64_encode($mallory['bundle']); $chk('someone else\'s key for this address rejected', EvoteV2::parse(implode('|', $p)) === null);
$p = explode('|', $line); $p[2] = $mallory['address']; $p[count($p) - 3] = base64_encode($mallory['bundle']); $chk('address swapped to the attacker (signatures no longer match) rejected', EvoteV2::parse(implode('|', $p)) === null);
// hybrid: one signature valid, the other broken -> rejected (either algorithm alone is not enough)
$p = explode('|', $line); $ed = base64_decode($p[count($p) - 2]); $ed[5] = chr(ord($ed[5]) ^ 1); $p[count($p) - 2] = base64_encode($ed); $chk('valid ML-DSA + broken Ed25519 rejected', EvoteV2::parse(implode('|', $p)) === null);
$p = explode('|', $line); $pq = base64_decode($p[count($p) - 1]); $pq[900] = chr(ord($pq[900]) ^ 1); $p[count($p) - 1] = base64_encode($pq); $chk('valid Ed25519 + broken ML-DSA rejected', EvoteV2::parse(implode('|', $p)) === null);
// forging with only the Ed25519 key (what a quantum attacker could get from a public key) fails
$forge = $alice; $forge['pqSk'] = $mallory['pqSk'];
$chk('signing with the right Ed25519 key but a wrong ML-DSA key is rejected', EvoteV2::parse(EvoteV2::makeLine($forge, 'SIGNED_TRANSFER', [$coin, $mallory['address'], '5', (string)(time() + 3600)])) === null);
// sizes + speed
$v1 = 'SIGNED_TRANSFER|1|' . str_repeat('L', 120) . '|' . time() . '|' . base64_encode(random_bytes(16)) . "|$coin|" . str_repeat('L', 120) . '|5|' . (time() + 3600) . '|' . base64_encode(random_bytes(64));
$t = microtime(true); for ($i = 0; $i < 10; $i++) $l = EvoteV2::makeLine($alice, 'SIGNED_TRANSFER', [$coin, $bob['address'], '5', (string)(time() + 3600)]); $mk = (microtime(true) - $t) / 10 * 1000;
$t = microtime(true); for ($i = 0; $i < 20; $i++) EvoteV2::parse($l); $vf = (microtime(true) - $t) / 20 * 1000;
$kp = sodium_crypto_sign_keypair(); $sig = sodium_crypto_sign_detached('x', sodium_crypto_sign_secretkey($kp));
$t = microtime(true); for ($i = 0; $i < 2000; $i++) sodium_crypto_sign_verify_detached($sig, 'x', sodium_crypto_sign_publickey($kp)); $ed = (microtime(true) - $t) / 2000 * 1000;
printf("SIZES  v1 transfer line ~%d bytes | v2 transfer line %d bytes (key bundle %d + ML-DSA sig %d in base64)\n", strlen($v1), strlen($l), strlen(base64_encode($alice['bundle'])), strlen(base64_encode(str_repeat('x', 2420))));
printf("SPEED  v2 line: make %.1f ms, verify %.1f ms (PHP %s, JIT %s) | v1 Ed25519 verify %.3f ms\n", $mk, $vf, PHP_VERSION, ini_get('opcache.jit') ?: 'off', $ed);
file_put_contents($argv[1] ?? '/dev/null', json_encode(['line' => $l, 'address' => $alice['address']]));
echo $bad ? "FAILURES: $bad\n" : "ALL PASS ($ok)\n";
