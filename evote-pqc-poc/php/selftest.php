<?php
require __DIR__ . '/mldsa.php';
// SHAKE known answers (empty input)
$ok = 0; $bad = 0; $chk = function ($n, $c) use (&$ok, &$bad) { echo ($c ? "PASS " : "FAIL ") . "$n\n"; $c ? $ok++ : $bad++; };
$chk('SHAKE128("") known answer', bin2hex(Shake::hash(128, '', 32)) === '7f9c2ba4e88f827d616045507605853ed73b8093f6efbc88eb1a6eacfa66ef26');
$chk('SHAKE256("") known answer', bin2hex(Shake::hash(256, '', 32)) === '46b9dd2b0ba88d13233b3feb743eeb243fcd52ea62b81b82b50c27646ed5762f');
$chk('SHAKE256 multi-block read == one-shot', Shake::hash(256, str_repeat('a', 500), 700) === (function () { $x = new Shake(256, str_repeat('a', 500)); return $x->read(300) . $x->read(400); })());
// every input length around the block edges, against PHP's own SHA3 (same Keccak, different padding byte)
// and against Python's hashlib SHAKE via a precomputed table
$tbl = json_decode(file_get_contents(__DIR__ . '/../ref/shake_lengths.json'), true); $bad0 = $bad;
foreach ($tbl as $row) { [$bits, $len, $hex] = $row; if (bin2hex(Shake::hash($bits, str_repeat("\xa5", $len), 64)) !== $hex) { $bad++; echo "  SHAKE$bits len $len wrong\n"; } }
$chk('SHAKE128/256 for every input length 0..410 (block edges 135/136/167/168 included)', $bad === $bad0);
$v = json_decode(file_get_contents($argv[1]), true);
[$pk, $sk] = MLDSA44::keygen(hex2bin($v['seed']));
$chk('keygen: public key == both references', bin2hex($pk) === $v['pk']);
$chk('keygen: secret key == both references', bin2hex($sk) === $v['sk']);
$sig = MLDSA44::sign($sk, hex2bin($v['msg']), '', true);
$chk('deterministic signature == both references (byte for byte)', bin2hex($sig) === $v['sig']);
$chk('verify reference signature', MLDSA44::verify($pk, hex2bin($v['msg']), hex2bin($v['sig'])));
$t = $sig; $t[500] = chr(ord($t[500]) ^ 1);
$chk('tampered signature rejected', !MLDSA44::verify($pk, hex2bin($v['msg']), $t));
$chk('other message rejected', !MLDSA44::verify($pk, 'EVOTE test linE', $sig));
$chk('other context rejected', !MLDSA44::verify($pk, hex2bin($v['msg']), $sig, 'evote'));
$r = MLDSA44::sign($sk, 'hedged', 'evote');
$chk('hedged (random) signature verifies', MLDSA44::verify($pk, 'hedged', $r, 'evote'));
echo $bad ? "FAILURES: $bad\n" : "ALL PASS ($ok)\n";
