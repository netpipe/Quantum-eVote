<?php
/* EVOTE PQC host check - read-only, no network, writes nothing. Upload next to index.php, open it once in the
 * browser, copy the text it shows, then DELETE this file. Shows what this host offers and how fast plain-PHP
 * ML-DSA-44 (FIPS 204) runs here, and checks the result against the official algorithm (known answer). 
 * License: public domain (CC0 1.0 Universal) - written for EVOTE; use, copy and change freely, no conditions.
 */
header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store');
@set_time_limit(60);

/* ML-DSA-44 (FIPS 204) in plain PHP - no extensions needed (64-bit PHP 7.4+/8.x).
 * keygen from a 32-byte seed, sign (hedged or deterministic), verify, with the FIPS 204 context string.
 * Checked byte-for-byte against two independent implementations (noble-post-quantum, dilithium-py).
 * Not constant-time (PHP can't promise that): fine for verifying public data on a server; for signing
 * with long-lived secret keys keep it on a machine you control. */

final class Shake {
    private static $RC = null;
    private const ROT = [0, 1, 62, 28, 27, 36, 44, 6, 55, 20, 3, 10, 43, 25, 39, 41, 45, 15, 21, 8, 18, 2, 61, 56, 14];
    private $s, $rate, $buf = '', $out = '';

    public function __construct(int $bits, string $data) {   // SHAKE128 / SHAKE256: absorb everything up front
        if (self::$RC === null) self::init();
        $this->rate = $bits === 128 ? 168 : 136;
        $this->s = array_fill(0, 25, 0);
        $data .= "\x1f";
        $pad = ($this->rate - (strlen($data) % $this->rate)) % $this->rate;   // 0 when 0x1f filled the block: 0x80 then shares that byte
        $data .= str_repeat("\0", $pad);
        $data[strlen($data) - 1] = chr(ord($data[strlen($data) - 1]) | 0x80);
        for ($o = 0, $n = strlen($data); $o < $n; $o += $this->rate) {
            $w = unpack('P*', substr($data, $o, $this->rate));
            $i = 0; foreach ($w as $lane) $this->s[$i++] ^= $lane;
            $this->permute();
        }
        $this->out = pack('P*', ...array_slice($this->s, 0, $this->rate >> 3));
    }
    public function read(int $n): string {
        while (strlen($this->out) < $n) { $this->buf .= $this->out; $n -= strlen($this->out); $this->permute(); $this->out = pack('P*', ...array_slice($this->s, 0, $this->rate >> 3)); }
        $r = $this->buf . substr($this->out, 0, $n); $this->out = substr($this->out, $n); $this->buf = '';
        return $r;
    }
    public static function hash(int $bits, string $data, int $len): string { return (new Shake($bits, $data))->read($len); }

    private static function init(): void {
        $rc = [[0, 1], [0, 0x8082], [0x80000000, 0x808a], [0x80000000, 0x80008000], [0, 0x808b], [0, 0x80000001], [0x80000000, 0x80008081], [0x80000000, 0x8009],
               [0, 0x8a], [0, 0x88], [0, 0x80008009], [0, 0x8000000a], [0, 0x8000808b], [0x80000000, 0x8b], [0x80000000, 0x8089], [0x80000000, 0x8003],
               [0x80000000, 0x8002], [0x80000000, 0x80], [0, 0x800a], [0x80000000, 0x8000000a], [0x80000000, 0x80008081], [0x80000000, 0x8080], [0, 0x80000001], [0x80000000, 0x80008008]];
        self::$RC = array_map(fn($p) => ($p[0] << 32) | $p[1], $rc);
    }
    private function permute(): void {
        $a = $this->s; $R = self::ROT;
        for ($round = 0; $round < 24; $round++) {
            $c = [$a[0] ^ $a[5] ^ $a[10] ^ $a[15] ^ $a[20], $a[1] ^ $a[6] ^ $a[11] ^ $a[16] ^ $a[21], $a[2] ^ $a[7] ^ $a[12] ^ $a[17] ^ $a[22],
                  $a[3] ^ $a[8] ^ $a[13] ^ $a[18] ^ $a[23], $a[4] ^ $a[9] ^ $a[14] ^ $a[19] ^ $a[24]];
            for ($x = 0; $x < 5; $x++) {
                $v = $c[($x + 1) % 5];
                $d = $c[($x + 4) % 5] ^ (($v << 1) | (($v >> 63) & 1));
                for ($y = 0; $y < 25; $y += 5) $a[$y + $x] ^= $d;
            }
            $b = [];
            for ($i = 0; $i < 25; $i++) {          // rho + pi
                $x = $i % 5; $y = intdiv($i, 5); $r = $R[$i]; $v = $a[$i];
                $b[$y + 5 * ((2 * $x + 3 * $y) % 5)] = $r === 0 ? $v : (($v << $r) | (($v >> (64 - $r)) & ((1 << $r) - 1)));
            }
            for ($y = 0; $y < 25; $y += 5) {        // chi
                $b0 = $b[$y]; $b1 = $b[$y + 1]; $b2 = $b[$y + 2]; $b3 = $b[$y + 3]; $b4 = $b[$y + 4];
                $a[$y] = $b0 ^ (~$b1 & $b2); $a[$y + 1] = $b1 ^ (~$b2 & $b3); $a[$y + 2] = $b2 ^ (~$b3 & $b4);
                $a[$y + 3] = $b3 ^ (~$b4 & $b0); $a[$y + 4] = $b4 ^ (~$b0 & $b1);
            }
            $a[0] ^= self::$RC[$round];             // iota
        }
        $this->s = $a;
    }
}

final class MLDSA44 {
    const Q = 8380417, N = 256, K = 4, L = 4, ETA = 2, TAU = 39, BETA = 78, GAMMA1 = 131072, GAMMA2 = 95232, OMEGA = 80, D = 13, CTILDE = 32;
    const PK_BYTES = 1312, SK_BYTES = 2560, SIG_BYTES = 2420;
    private static $zetas = null;
    private const NINV = 8347681;                    // 256^-1 mod q

    private static function zetas(): array {
        if (self::$zetas !== null) return self::$zetas;
        $z = []; $q = self::Q;
        for ($i = 0; $i < 256; $i++) {
            $br = 0; for ($b = 0; $b < 8; $b++) if ($i & (1 << $b)) $br |= 1 << (7 - $b);
            $r = 1; $base = 1753; $e = $br;
            while ($e > 0) { if ($e & 1) $r = ($r * $base) % $q; $base = ($base * $base) % $q; $e >>= 1; }
            $z[$i] = $r;
        }
        return self::$zetas = $z;
    }
    private static function ntt(array $f): array {
        $z = self::zetas(); $q = self::Q; $k = 0;
        for ($len = 128; $len >= 1; $len >>= 1)
            for ($start = 0; $start < 256; $start += 2 * $len) {
                $zeta = $z[++$k];
                for ($j = $start; $j < $start + $len; $j++) {
                    $t = ($zeta * $f[$j + $len]) % $q;
                    $f[$j + $len] = ($f[$j] - $t + $q) % $q;
                    $f[$j] = ($f[$j] + $t) % $q;
                }
            }
        return $f;
    }
    private static function intt(array $f): array {
        $z = self::zetas(); $q = self::Q; $k = 256;
        for ($len = 1; $len < 256; $len <<= 1)
            for ($start = 0; $start < 256; $start += 2 * $len) {
                $zeta = $q - $z[--$k];
                for ($j = $start; $j < $start + $len; $j++) {
                    $t = $f[$j];
                    $f[$j] = ($t + $f[$j + $len]) % $q;
                    $f[$j + $len] = ($zeta * (($t - $f[$j + $len] + $q) % $q)) % $q;
                }
            }
        for ($j = 0; $j < 256; $j++) $f[$j] = ($f[$j] * self::NINV) % $q;
        return $f;
    }
    private static function pmul(array $a, array $b): array { $q = self::Q; $r = []; for ($i = 0; $i < 256; $i++) $r[$i] = ($a[$i] * $b[$i]) % $q; return $r; }
    private static function padd(array $a, array $b): array { $q = self::Q; $r = []; for ($i = 0; $i < 256; $i++) $r[$i] = ($a[$i] + $b[$i]) % $q; return $r; }
    private static function psub(array $a, array $b): array { $q = self::Q; $r = []; for ($i = 0; $i < 256; $i++) $r[$i] = ($a[$i] - $b[$i] + $q) % $q; return $r; }
    private static function modq(int $x): int { $x %= self::Q; return $x < 0 ? $x + self::Q : $x; }
    private static function centered(int $x): int { $x = self::modq($x); return $x > (self::Q >> 1) ? $x - self::Q : $x; }

    // ------------------------------------------------------------- sampling (FIPS 204 Algorithms 29-34)
    private static function expandA(string $rho): array {
        $A = [];
        for ($i = 0; $i < self::K; $i++) for ($j = 0; $j < self::L; $j++) {
            $x = new Shake(128, $rho . chr($j) . chr($i)); $c = [];
            while (count($c) < 256) {
                $buf = $x->read(504);
                for ($o = 0; $o + 3 <= 504 && count($c) < 256; $o += 3) {
                    $v = (ord($buf[$o]) | (ord($buf[$o + 1]) << 8) | (ord($buf[$o + 2]) << 16)) & 0x7FFFFF;
                    if ($v < self::Q) $c[] = $v;
                }
            }
            $A[$i][$j] = $c;
        }
        return $A;
    }
    private static function boundedPoly(string $rhoP, int $nonce): array {   // eta = 2
        $x = new Shake(256, $rhoP . pack('v', $nonce)); $c = [];
        while (count($c) < 256) {
            $buf = $x->read(136);
            for ($o = 0; $o < 136 && count($c) < 256; $o++) {
                $b = ord($buf[$o]);
                foreach ([$b & 15, $b >> 4] as $h) if ($h < 15 && count($c) < 256) $c[] = self::modq(2 - ($h % 5));
            }
        }
        return $c;
    }
    private static function maskPoly(string $rhoPP, int $nonce): array {   // gamma1 = 2^17, 18 bits each
        $bytes = Shake::hash(256, $rhoPP . pack('v', $nonce), 576);
        return array_map(fn($v) => self::modq(self::GAMMA1 - $v), self::unpackBits($bytes, 18));
    }
    private static function sampleInBall(string $ctilde): array {
        $x = new Shake(256, $ctilde);
        $s = $x->read(8); $signs = []; for ($i = 0; $i < 64; $i++) $signs[$i] = (ord($s[$i >> 3]) >> ($i & 7)) & 1;
        $c = array_fill(0, 256, 0); $si = 0;
        for ($i = 256 - self::TAU; $i < 256; $i++) {
            do { $j = ord($x->read(1)); } while ($j > $i);
            $c[$i] = $c[$j];
            $c[$j] = $signs[$si++] ? self::Q - 1 : 1;
        }
        return $c;
    }

    // ------------------------------------------------------------- bit packing
    private static function packBits(array $vals, int $bits): string {
        $out = ''; $acc = 0; $n = 0;
        foreach ($vals as $v) { $acc |= $v << $n; $n += $bits; while ($n >= 8) { $out .= chr($acc & 0xFF); $acc >>= 8; $n -= 8; } }
        if ($n > 0) $out .= chr($acc & 0xFF);
        return $out;
    }
    private static function unpackBits(string $b, int $bits): array {
        $out = []; $acc = 0; $n = 0; $mask = (1 << $bits) - 1; $len = strlen($b);
        for ($i = 0; $i < $len && count($out) < 256; $i++) { $acc |= ord($b[$i]) << $n; $n += 8; while ($n >= $bits && count($out) < 256) { $out[] = $acc & $mask; $acc >>= $bits; $n -= $bits; } }
        return $out;
    }

    // ------------------------------------------------------------- rounding (Algorithms 35-40)
    private static function power2Round(int $r): array { $r = self::modq($r); $r0 = $r & 8191; if ($r0 > 4096) $r0 -= 8192; return [($r - $r0) >> 13, $r0]; }
    private static function decompose(int $r): array {
        $r = self::modq($r); $a = 2 * self::GAMMA2;
        $r0 = $r % $a; if ($r0 > ($a >> 1)) $r0 -= $a;
        if ($r - $r0 === self::Q - 1) return [0, $r0 - 1];
        return [intdiv($r - $r0, $a), $r0];
    }
    private static function useHint(int $h, int $r): int {
        [$r1, $r0] = self::decompose($r); $m = intdiv(self::Q - 1, 2 * self::GAMMA2);
        if (!$h) return $r1;
        return $r0 > 0 ? ($r1 + 1) % $m : ($r1 - 1 + $m) % $m;
    }
    private static function infNormAtLeast(array $p, int $bound): bool { foreach ($p as $c) if (abs(self::centered($c)) >= $bound) return true; return false; }

    // ------------------------------------------------------------- key generation (Algorithm 6)
    public static function keygen(string $seed): array {
        if (strlen($seed) !== 32) throw new InvalidArgumentException('seed must be 32 bytes');
        $h = Shake::hash(256, $seed . chr(self::K) . chr(self::L), 128);
        $rho = substr($h, 0, 32); $rhoP = substr($h, 32, 64); $Kk = substr($h, 96, 32);
        $A = self::expandA($rho);
        $s1 = []; $s2 = [];
        for ($i = 0; $i < self::L; $i++) $s1[$i] = self::boundedPoly($rhoP, $i);
        for ($i = 0; $i < self::K; $i++) $s2[$i] = self::boundedPoly($rhoP, self::L + $i);
        $s1h = array_map([self::class, 'ntt'], $s1);
        $t1 = []; $t0 = [];
        for ($i = 0; $i < self::K; $i++) {
            $acc = array_fill(0, 256, 0);
            for ($j = 0; $j < self::L; $j++) $acc = self::padd($acc, self::pmul($A[$i][$j], $s1h[$j]));
            $t = self::padd(self::intt($acc), $s2[$i]);
            foreach ($t as $n => $c) { [$hi, $lo] = self::power2Round($c); $t1[$i][$n] = $hi; $t0[$i][$n] = $lo; }
        }
        $pk = $rho; foreach ($t1 as $p) $pk .= self::packBits($p, 10);
        $tr = Shake::hash(256, $pk, 64);
        $sk = $rho . $Kk . $tr;
        foreach ($s1 as $p) $sk .= self::packBits(array_map(fn($c) => self::ETA - self::centered($c), $p), 3);
        foreach ($s2 as $p) $sk .= self::packBits(array_map(fn($c) => self::ETA - self::centered($c), $p), 3);
        foreach ($t0 as $p) $sk .= self::packBits(array_map(fn($c) => 4096 - $c, $p), 13);
        return [$pk, $sk];
    }

    // ------------------------------------------------------------- signing (Algorithms 2 + 7)
    public static function sign(string $sk, string $msg, string $ctx = '', bool $deterministic = false): string {
        if (strlen($sk) !== self::SK_BYTES || strlen($ctx) > 255) throw new InvalidArgumentException('bad secret key or context');
        $rho = substr($sk, 0, 32); $Kk = substr($sk, 32, 32); $tr = substr($sk, 64, 64); $o = 128;
        $s1 = []; $s2 = []; $t0 = [];
        for ($i = 0; $i < self::L; $i++, $o += 96) $s1[$i] = array_map(fn($v) => self::modq(self::ETA - $v), self::unpackBits(substr($sk, $o, 96), 3));
        for ($i = 0; $i < self::K; $i++, $o += 96) $s2[$i] = array_map(fn($v) => self::modq(self::ETA - $v), self::unpackBits(substr($sk, $o, 96), 3));
        for ($i = 0; $i < self::K; $i++, $o += 416) $t0[$i] = array_map(fn($v) => self::modq(4096 - $v), self::unpackBits(substr($sk, $o, 416), 13));
        $s1h = array_map([self::class, 'ntt'], $s1); $s2h = array_map([self::class, 'ntt'], $s2); $t0h = array_map([self::class, 'ntt'], $t0);
        $A = self::expandA($rho);
        $mu = Shake::hash(256, $tr . "\0" . chr(strlen($ctx)) . $ctx . $msg, 64);
        $rnd = $deterministic ? str_repeat("\0", 32) : random_bytes(32);
        $rhoPP = Shake::hash(256, $Kk . $rnd . $mu, 64);
        for ($kappa = 0; ; $kappa += self::L) {
            $y = []; $yh = [];
            for ($j = 0; $j < self::L; $j++) { $y[$j] = self::maskPoly($rhoPP, $kappa + $j); $yh[$j] = self::ntt($y[$j]); }
            $w = []; $w1 = '';
            for ($i = 0; $i < self::K; $i++) {
                $acc = array_fill(0, 256, 0);
                for ($j = 0; $j < self::L; $j++) $acc = self::padd($acc, self::pmul($A[$i][$j], $yh[$j]));
                $w[$i] = self::intt($acc);
                $w1 .= self::packBits(array_map(fn($c) => self::decompose($c)[0], $w[$i]), 6);
            }
            $ctilde = Shake::hash(256, $mu . $w1, self::CTILDE);
            $ch = self::ntt(self::sampleInBall($ctilde));
            $z = []; $bad = false;
            for ($j = 0; $j < self::L && !$bad; $j++) { $z[$j] = self::padd($y[$j], self::intt(self::pmul($ch, $s1h[$j]))); $bad = self::infNormAtLeast($z[$j], self::GAMMA1 - self::BETA); }
            if ($bad) continue;
            $hints = []; $count = 0;
            for ($i = 0; $i < self::K && !$bad; $i++) {
                $cs2 = self::intt(self::pmul($ch, $s2h[$i]));
                $wcs2 = self::psub($w[$i], $cs2);
                foreach ($wcs2 as $c) if (abs(self::decompose($c)[1]) >= self::GAMMA2 - self::BETA) { $bad = true; break; }
                if ($bad) break;
                $ct0 = self::intt(self::pmul($ch, $t0h[$i]));
                if (self::infNormAtLeast($ct0, self::GAMMA2)) { $bad = true; break; }
                $hints[$i] = [];
                for ($n = 0; $n < 256; $n++) {      // MakeHint(-ct0, w - cs2 + ct0)
                    $r = self::modq($wcs2[$n] + $ct0[$n]);
                    if (self::decompose($r)[0] !== self::decompose(self::modq($r - $ct0[$n]))[0]) { $hints[$i][] = $n; $count++; }
                }
                if ($count > self::OMEGA) $bad = true;
            }
            if ($bad) continue;
            $sig = $ctilde;
            foreach ($z as $p) $sig .= self::packBits(array_map(fn($c) => self::GAMMA1 - self::centered($c), $p), 18);
            $hb = array_fill(0, self::OMEGA + self::K, 0); $idx = 0;
            for ($i = 0; $i < self::K; $i++) { foreach ($hints[$i] as $n) $hb[$idx++] = $n; $hb[self::OMEGA + $i] = $idx; }
            return $sig . pack('C*', ...$hb);
        }
    }

    // ------------------------------------------------------------- verification (Algorithms 3 + 8)
    public static function verify(string $pk, string $msg, string $sig, string $ctx = ''): bool {
        if (strlen($pk) !== self::PK_BYTES || strlen($sig) !== self::SIG_BYTES || strlen($ctx) > 255) return false;
        $rho = substr($pk, 0, 32); $t1 = [];
        for ($i = 0; $i < self::K; $i++) $t1[$i] = self::unpackBits(substr($pk, 32 + 320 * $i, 320), 10);
        $ctilde = substr($sig, 0, self::CTILDE); $z = [];
        for ($j = 0; $j < self::L; $j++) {
            $z[$j] = array_map(fn($v) => self::modq(self::GAMMA1 - $v), self::unpackBits(substr($sig, self::CTILDE + 576 * $j, 576), 18));
            if (self::infNormAtLeast($z[$j], self::GAMMA1 - self::BETA)) return false;
        }
        // HintBitUnpack (Algorithm 21) - strict: malformed hints are rejected
        $y = array_values(unpack('C*', substr($sig, self::CTILDE + 576 * self::L)));
        $h = array_fill(0, self::K, array_fill(0, 256, 0)); $index = 0;
        for ($i = 0; $i < self::K; $i++) {
            $end = $y[self::OMEGA + $i];
            if ($end < $index || $end > self::OMEGA) return false;
            $first = $index;
            while ($index < $end) {
                if ($index > $first && $y[$index - 1] >= $y[$index]) return false;
                $h[$i][$y[$index]] = 1; $index++;
            }
        }
        for ($i = $index; $i < self::OMEGA; $i++) if ($y[$i] !== 0) return false;
        $A = self::expandA($rho);
        $tr = Shake::hash(256, $pk, 64);
        $mu = Shake::hash(256, $tr . "\0" . chr(strlen($ctx)) . $ctx . $msg, 64);
        $ch = self::ntt(self::sampleInBall($ctilde));
        $zh = array_map([self::class, 'ntt'], $z);
        $w1 = '';
        for ($i = 0; $i < self::K; $i++) {
            $acc = array_fill(0, 256, 0);
            for ($j = 0; $j < self::L; $j++) $acc = self::padd($acc, self::pmul($A[$i][$j], $zh[$j]));
            $t1h = self::ntt(array_map(fn($c) => ($c << self::D) % self::Q, $t1[$i]));
            $wap = self::intt(self::psub($acc, self::pmul($ch, $t1h)));
            $w1 .= self::packBits(array_map(fn($n) => self::useHint($h[$i][$n], $wap[$n]), range(0, 255)), 6);
        }
        return hash_equals($ctilde, Shake::hash(256, $mu . $w1, self::CTILDE));
    }
}

$out = [];
$out[] = 'EVOTE PQC host check  ' . gmdate('Y-m-d H:i') . ' UTC';
$out[] = 'PHP ' . PHP_VERSION . ' (' . PHP_OS . ', ' . (PHP_INT_SIZE * 8) . '-bit)   SAPI ' . PHP_SAPI;
$out[] = 'sodium ' . (extension_loaded('sodium') ? 'yes ' . (defined('SODIUM_LIBRARY_VERSION') ? SODIUM_LIBRARY_VERSION : '') : 'NO');
$out[] = 'OpenSSL ' . (defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : 'not loaded');
$out[] = 'FFI ' . (extension_loaded('ffi') ? 'loaded, ffi.enable=' . ini_get('ffi.enable') : 'not loaded');
$out[] = 'opcache ' . (function_exists('opcache_get_status') && @opcache_get_status(false) ? 'on' : 'off/unknown') . ', jit=' . (ini_get('opcache.jit') ?: 'off');
$out[] = 'memory_limit ' . ini_get('memory_limit') . ', max_execution_time ' . ini_get('max_execution_time');
if (PHP_INT_SIZE < 8) { $out[] = 'STOP: 64-bit PHP is required for ML-DSA in plain PHP.'; echo implode("\n", $out), "\n"; exit; }
$seed = hex2bin('000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f'); $msg = hex2bin('45564f54452074657374206c696e65');
[$pk, $sk] = MLDSA44::keygen($seed);
$sig = MLDSA44::sign($sk, $msg, '', true);
$kat = hash('sha256', $pk) === '9f107644c1084526af3bc8098680b05499a2325a644e388fb4f970e058d19d46' && hash('sha256', $sig) === '2c2b5662dc718bc4460c801781e2fecdf949d2fffcf523aac1bd48ff74678b82' && MLDSA44::verify($pk, $msg, $sig);
$out[] = 'known-answer test (same key + signature as the reference implementations): ' . ($kat ? 'PASS' : 'FAIL');
$bad = $sig; $bad[100] = chr(ord($bad[100]) ^ 1);
$out[] = 'tampered signature rejected: ' . (!MLDSA44::verify($pk, $msg, $bad) ? 'PASS' : 'FAIL');
$t = microtime(true); for ($i = 0; $i < 3; $i++) [$p2, $s2] = MLDSA44::keygen(random_bytes(32)); $kg = (microtime(true) - $t) / 3 * 1000;
$t = microtime(true); for ($i = 0; $i < 5; $i++) $sg = MLDSA44::sign($s2, "line $i", 'EVOTE-v2'); $sn = (microtime(true) - $t) / 5 * 1000;
$t = microtime(true); for ($i = 0; $i < 10; $i++) MLDSA44::verify($p2, 'line 4', $sg, 'EVOTE-v2'); $vf = (microtime(true) - $t) / 10 * 1000;
$out[] = sprintf('speed on this host: keygen %.1f ms, sign %.1f ms, verify %.1f ms  (about %d verifies per second)', $kg, $sn, $vf, $vf > 0 ? 1000 / $vf : 0);
echo implode("\n", $out), "\n";
