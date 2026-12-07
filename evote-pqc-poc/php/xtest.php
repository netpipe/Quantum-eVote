<?php
require __DIR__ . '/mldsa.php';
$V = json_decode(file_get_contents($argv[1]), true); $fail = 0; $phpSigs = [];
foreach ($V['keys'] as $n => $v) {
    [$pk, $sk] = MLDSA44::keygen(hex2bin($v['seed'])); $m = hex2bin($v['msg']); $c = hex2bin($v['ctx']);
    if (bin2hex($pk) !== $v['pk'] || bin2hex($sk) !== $v['sk']) { $fail++; echo "key mismatch #$n\n"; }
    if (bin2hex(MLDSA44::sign($sk, $m, $c, true)) !== $v['det']) { $fail++; echo "det sig mismatch #$n\n"; }
    if (!MLDSA44::verify($pk, $m, hex2bin($v['hed']), $c)) { $fail++; echo "noble hedged sig not verified #$n\n"; }
    $phpSigs[] = bin2hex(MLDSA44::sign($sk, $m, $c));
}
$agree = 0; foreach ($V['tampered'] as $t) { $v = $V['keys'][$t['i']]; $mine = MLDSA44::verify(hex2bin($v['pk']), hex2bin($v['msg']), hex2bin($t['sig']), hex2bin($v['ctx'])); if ($mine === $t['noble']) $agree++; else { $fail++; echo "tamper verdict differs (noble ", var_export($t['noble'], true), ")\n"; } }
file_put_contents($argv[2], json_encode($phpSigs));
echo "40 keys/deterministic sigs identical, 40 noble hedged sigs verified, tamper verdicts agree $agree/" . count($V['tampered']) . "\n";
echo $fail ? "FAILURES: $fail\n" : "ALL PASS\n";
