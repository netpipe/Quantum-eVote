<?php
// PoC endpoint: make or verify an EVOTE v2 hybrid line (test copy only - not part of the live site)
require __DIR__ . '/../php/evote_v2.php';
header('Content-Type: application/json'); header('Cache-Control: no-store');
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$a = $_GET['a'] ?? '';
if ($a === 'make') {
    $k = EvoteV2::keyFromSeed(random_bytes(64)); $to = EvoteV2::keyFromSeed(random_bytes(64));
    $t = microtime(true); $line = EvoteV2::makeLine($k, 'SIGNED_TRANSFER', [hash('sha256', random_bytes(8)), $to['address'], '5', (string)(time() + 3600)]);
    echo json_encode(['ok' => true, 'line' => $line, 'ms' => round((microtime(true) - $t) * 1000, 1)]); exit;
}
if ($a === 'verify') {
    $t = microtime(true); $v = EvoteV2::parse((string)($in['line'] ?? ''));
    echo json_encode(['ok' => true, 'valid' => $v !== null, 'address' => $v['pub'] ?? null, 'ms' => round((microtime(true) - $t) * 1000, 1)]); exit;
}
echo json_encode(['ok' => false, 'err' => 'a=make|verify']);
