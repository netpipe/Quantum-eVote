<?php
/* EVOTE v2 hybrid lines (proof of concept)
 * License: public domain (CC0 1.0 Universal) - written for EVOTE; use, copy and change freely, no conditions.
 *   TYPE|2|address|ts|nonce|fields...|keyB64|edSigB64|pqSigB64
 *   address = "E2" + hex(sha256("EVOTE-ADDR-v2" | ed25519 pk | ML-DSA-44 pk))   (66 chars, short and fixed)
 *   keyB64  = base64(ed25519 pk 32 bytes | ML-DSA-44 pk 1312 bytes)               (needed to check the spend)
 *   both signatures cover the same text "TYPE|2|address|ts|nonce|fields..."; ML-DSA uses context "EVOTE-v2"
 * A line is valid only if the key hashes to the address AND both signatures are valid (hybrid: safe while
 * either algorithm holds). Until an address spends, only its hash is public. */
require_once __DIR__ . '/mldsa.php';

final class EvoteV2 {
    const CTX = 'EVOTE-v2';

    public static function keyFromSeed(string $seed64): array {            // 64 bytes: 32 for Ed25519, 32 for ML-DSA
        $kp = sodium_crypto_sign_seed_keypair(substr($seed64, 0, 32));
        [$pqPk, $pqSk] = MLDSA44::keygen(substr($seed64, 32, 32));
        $edPk = sodium_crypto_sign_publickey($kp);
        return ['edSk' => sodium_crypto_sign_secretkey($kp), 'edPk' => $edPk, 'pqSk' => $pqSk, 'pqPk' => $pqPk,
                'bundle' => $edPk . $pqPk, 'address' => self::address($edPk . $pqPk)];
    }
    public static function address(string $bundle): string { return 'E2' . hash('sha256', 'EVOTE-ADDR-v2' . $bundle); }
    public static function isAddress(string $a): bool { return (bool)preg_match('/^E2[0-9a-f]{64}$/', $a); }

    public static function makeLine(array $key, string $type, array $fields, ?int $ts = null): string {
        $payload = implode('|', array_merge([$type, '2', $key['address'], (string)($ts ?? time()), base64_encode(random_bytes(16))], $fields));
        $ed = sodium_crypto_sign_detached($payload, $key['edSk']);
        $pq = MLDSA44::sign($key['pqSk'], $payload, self::CTX);
        return $payload . '|' . base64_encode($key['bundle']) . '|' . base64_encode($ed) . '|' . base64_encode($pq);
    }

    /** Returns the parsed line (like parse_line) or null. */
    public static function parse(string $line): ?array {
        $line = trim($line);
        $p = explode('|', $line);
        if (count($p) < 9 || $p[1] !== '2' || !self::isAddress($p[2]) || !ctype_digit($p[3])) return null;
        $pq = base64_decode(array_pop($p), true); $ed = base64_decode(array_pop($p), true); $bundle = base64_decode(array_pop($p), true);
        if ($pq === false || $ed === false || $bundle === false) return null;
        if (strlen($bundle) !== 32 + MLDSA44::PK_BYTES || strlen($ed) !== 64 || strlen($pq) !== MLDSA44::SIG_BYTES) return null;
        if (!hash_equals($p[2], self::address($bundle))) return null;                         // key must belong to the address
        $payload = implode('|', $p);
        if (!sodium_crypto_sign_verify_detached($ed, $payload, substr($bundle, 0, 32))) return null;   // cheap check first
        if (!MLDSA44::verify(substr($bundle, 32), $payload, $pq, self::CTX)) return null;
        return ['type' => $p[0], 'pub' => $p[2], 'ts' => (int)$p[3], 'nonce' => $p[4], 'p' => $p, 'line' => $line, 'hash' => hash('sha256', $line)];
    }
}
