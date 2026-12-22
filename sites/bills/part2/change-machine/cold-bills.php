<?php
declare(strict_types=1);
/**
 * cold-bills.php - printable cold wallet bills (shared by the EVOTE change machine).
 * Each bill = a fresh Ed25519 key holding real coins at its own address. The key goes onto the back of the
 * bill as a standard EVOTE wallet file (v3, the format the Lite Wallet and the website wallet open), locked
 * with a 10-character code printed under a cover. Nothing that can spend the coins is ever stored.
 * Needs qrcode.php (QR encoder) in the same folder, PHP sodium + gd.
 */
require_once __DIR__ . '/qrcode.php';
const CB_LAYOUTS = ['large' => ['cols' => 1, 'rows' => 4, 'w' => 442.0, 'h' => 188.0]];
const CB_PAGE_W = 612.0;
const CB_PAGE_H = 792.0;
const CB_B32 = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
function cb_new_serial(): string {
    $bits = ''; foreach (str_split(random_bytes(10)) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $s = ''; for ($i = 0; $i < 80; $i += 5) $s .= CB_B32[bindec(substr($bits, $i, 5))];
    return $s;
}
function cb_fmt_serial(string $s): string { return implode('-', str_split($s, 4)); }
function cb_new_code(): string { $s = ''; for ($i = 0; $i < 10; $i++) $s .= CB_B32[random_int(0, 31)]; return $s; }
function cb_wallet_file(string $seed, string $pub, string $code): string {
    $salt = random_bytes(16); $nonce = random_bytes(16); $iter = 20000;      // the code is random (~50 bits), so fewer rounds are fine
    $dk = hash_pbkdf2('sha256', $code, $salt, $iter, 64, true); $kE = substr($dk, 0, 32); $kM = substr($dk, 32);
    $plain = json_encode(['seed' => bin2hex($seed), 'pub' => $pub, 'label' => 'EVOTE bill', 'created' => time()], JSON_UNESCAPED_SLASHES);
    $ct = ''; for ($i = 0, $n = 0; $i < strlen($plain); $i += 32, $n++) $ct .= substr($plain, $i, 32) ^ substr(hash_hmac('sha256', 'ks3' . $nonce . pack('N', $n), $kE, true), 0, min(32, strlen($plain) - $i));
    $tag = hash_hmac('sha256', 'evote-wallet-v3' . $salt . $nonce . $ct, $kM, true);
    return json_encode(['format' => 'evote-wallet', 'version' => 3, 'pub' => $pub, 'kdf' => ['alg' => 'pbkdf2-hmac-sha256', 'salt' => base64_encode($salt), 'iter' => $iter],
                        'nonce' => base64_encode($nonce), 'ct' => base64_encode($ct), 'tag' => base64_encode($tag)], JSON_UNESCAPED_SLASHES);
}
function cb_design_jpeg(string $side): string {
    $W = 1400; $H = 596; $im = imagecreatetruecolor($W, $H); imageantialias($im, true);
    $paper = imagecolorallocate($im, 243, 239, 226); $teal = imagecolorallocate($im, 18, 88, 84);
    $band = imagecolorallocate($im, 205, 226, 218); $gold = imagecolorallocate($im, 176, 140, 60); $lite = imagecolorallocate($im, 196, 216, 208);
    imagefill($im, 0, 0, $paper);
    $b = 34;                                                           // border band
    imagefilledrectangle($im, 0, 0, $W - 1, $b, $band); imagefilledrectangle($im, 0, $H - 1 - $b, $W - 1, $H - 1, $band);
    imagefilledrectangle($im, 0, 0, $b, $H - 1, $band); imagefilledrectangle($im, $W - 1 - $b, 0, $W - 1, $H - 1, $band);
    for ($k = 0; $k < 5; $k++) {                                       // interlaced waves in the band
        $ph = $k * 1.26; $px = null; $pyT = $pyB = null;
        for ($x = 0; $x <= $W; $x += 3) {
            $yT = (int)round($b / 2 + 12 * sin($x / 17 + $ph)); $yB = $H - 1 - $yT;
            if ($px !== null) { imageline($im, $px, $pyT, $x, $yT, $teal); imageline($im, $px, $pyB, $x, $yB, $teal); }
            $px = $x; $pyT = $yT; $pyB = $yB;
        }
        $py = null; $pxL = $pxR = null;
        for ($y = 0; $y <= $H; $y += 3) {
            $xL = (int)round($b / 2 + 12 * sin($y / 17 + $ph)); $xR = $W - 1 - $xL;
            if ($py !== null) { imageline($im, $pxL, $py, $xL, $y, $teal); imageline($im, $pxR, $py, $xR, $y, $teal); }
            $py = $y; $pxL = $xL; $pxR = $xR;
        }
    }
    imagesetthickness($im, 4); imagerectangle($im, $b + 8, $b + 8, $W - $b - 9, $H - $b - 9, $teal);
    imagesetthickness($im, 1); imagerectangle($im, $b + 15, $b + 15, $W - $b - 16, $H - $b - 16, $gold);
    $rose = function (int $cx, int $cy, int $R) use ($im, $lite) {     // rose curves, rotated copies
        for ($i = 0; $i < 18; $i++) {
            $rot = $i * M_PI / 18; $pxr = null; $pyr = null;
            for ($t = 0; $t <= 360; $t += 2) {
                $th = deg2rad($t); $r = $R * (0.55 + 0.45 * cos(5 * $th));
                $x = (int)round($cx + $r * cos($th + $rot)); $y = (int)round($cy + $r * sin($th + $rot) * 0.82);
                if ($pxr !== null) imageline($im, $pxr, $pyr, $x, $y, $lite);
                $pxr = $x; $pyr = $y;
            }
        }
    };
    if ($side === 'front') $rose(330, (int)($H / 2), 200); else $rose((int)($W / 2), (int)($H / 2), 230);
    ob_start(); imagejpeg($im, null, 88); $j = (string)ob_get_clean(); imagedestroy($im);
    return $j;
}
final class CbPDF {
    private string $buf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    private array $off = []; private int $n = 0; private array $kids = []; private array $fonts = [];
    private int $pagesId; private int $catalogId;
    public function __construct() {
        $this->catalogId = ++$this->n; $this->pagesId = ++$this->n;
        foreach (['F1' => 'Helvetica', 'F2' => 'Helvetica-Bold', 'F3' => 'Courier-Bold'] as $k => $f)
            $this->fonts[$k] = $this->add("<< /Type /Font /Subtype /Type1 /BaseFont /$f /Encoding /WinAnsiEncoding >>");
    }
    private function put(int $id, string $c): void { $this->off[$id] = strlen($this->buf); $this->buf .= "$id 0 obj\n$c\nendobj\n"; }
    public function add(string $c): int { $id = ++$this->n; $this->put($id, $c); return $id; }
    public function image(string $jpeg): int {
        $im = imagecreatefromstring($jpeg); $w = imagesx($im); $h = imagesy($im); imagedestroy($im);
        return $this->add("<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($jpeg) . " >>\nstream\n$jpeg\nendstream");
    }
    public function page(string $content, array $xobj): void {
        $s = $this->add('<< /Length ' . strlen($content) . " >>\nstream\n$content\nendstream");
        $x = ''; foreach ($xobj as $k => $id) $x .= "/$k $id 0 R ";
        $f = ''; foreach ($this->fonts as $k => $id) $f .= "/$k $id 0 R ";
        $this->kids[] = $this->add("<< /Type /Page /Parent {$this->pagesId} 0 R /MediaBox [0 0 " . CB_PAGE_W . ' ' . CB_PAGE_H . "] /Resources << /Font << $f>> /XObject << $x>> >> /Contents $s 0 R >>");
    }
    public function output(): string {
        $this->put($this->pagesId, '<< /Type /Pages /Kids [' . implode(' ', array_map(fn($k) => "$k 0 R", $this->kids)) . '] /Count ' . count($this->kids) . ' >>');
        $this->put($this->catalogId, "<< /Type /Catalog /Pages {$this->pagesId} 0 R >>");
        $xref = strlen($this->buf);
        $out = $this->buf . "xref\n0 " . ($this->n + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $this->n; $i++) $out .= sprintf("%010d 00000 n \n", $this->off[$i] ?? 0);
        return $out . "trailer\n<< /Size " . ($this->n + 1) . " /Root {$this->catalogId} 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
function cb_pn(float $v): string { return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0'; }
function cb_pdf_str(string $s): string {
    $s = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $s) ?: $s;
    return '(' . str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ''], $s) . ')';
}
function cb_pdf_w(string $s, float $size, string $font): float {   // approximate width (Helvetica metrics), for centering
    if ($font === 'F3') return strlen($s) * 0.6 * $size;
    $w = 0.0;
    foreach (str_split($s) as $ch) {
        if (ctype_digit($ch)) $w += 0.556; elseif ($ch === '.' || $ch === ',' || $ch === ' ') $w += 0.278;
        elseif (ctype_upper($ch)) $w += $font === 'F2' ? 0.72 : 0.67; elseif ($ch === '-' || $ch === ':') $w += 0.333; else $w += 0.53;
    }
    return $w * $size;
}
function cb_pdf_text(string $font, float $size, float $x, float $y, string $s, string $rgb = '0 0 0', bool $center = false): string {
    if ($center) $x -= cb_pdf_w($s, $size, $font) / 2;
    return "BT $rgb rg /$font " . cb_pn($size) . ' Tf ' . cb_pn($x) . ' ' . cb_pn($y) . ' Td ' . cb_pdf_str($s) . " Tj ET\n";
}
function cb_pdf_qr(string $text, float $x, float $y, float $size, string $ecc = 'Q'): string {
    $m = QRCode::encode($text, $ecc)->getMatrix(); $n = count($m); $q = 4; $mod = $size / ($n + 2 * $q);
    $ops = 'q 1 1 1 rg ' . cb_pn($x) . ' ' . cb_pn($y) . ' ' . cb_pn($size) . ' ' . cb_pn($size) . " re f 0 0 0 rg\n";
    for ($r = 0; $r < $n; $r++) {
        for ($c = 0; $c < $n; ) {
            if (!$m[$r][$c]) { $c++; continue; }
            $s = $c; while ($c < $n && $m[$r][$c]) $c++;
            $ops .= sprintf("%.3F %.3F %.3F %.3F re\n", $x + ($q + $s) * $mod, $y + $size - ($q + $r + 1) * $mod - 0.01, ($c - $s) * $mod, $mod + 0.02);
        }
    }
    return $ops . "f Q\n";
}
function cb_bills_pdf(array $batch, array $items): string {
    $L = CB_LAYOUTS['large']; $w = $L['w']; $h = $L['h']; $rows = $L['rows'];
    $gx = (CB_PAGE_W - $w) / 2; $gy = (CB_PAGE_H - $rows * $h) / ($rows + 1);
    $pdf = new CbPDF();
    $fj = cb_design_jpeg('front'); $fBuilt = true; $fid = $pdf->image($fj);
    $amountAll = (string)($batch['amount'] ?? ''); $host = (string)(parse_url($batch['base_url'], PHP_URL_HOST) ?: '');
    $teal = '0.07 0.345 0.33'; $red = '0.6 0.1 0.1';
    foreach (array_chunk($items, $rows) as $sheet) {
        foreach (['front', 'back'] as $side) {
            $ops = '';
            foreach ($sheet as $i => $b) {
                $x = $gx; $y = CB_PAGE_H - ($i + 1) * ($h + $gy);
                $serial = cb_fmt_serial($b['serial']); $amount = (string)($b['amount'] ?? $amountAll);
                if ($side === 'front') {
                    $ops .= 'q ' . cb_pn($w) . ' 0 0 ' . cb_pn($h) . ' ' . cb_pn($x) . ' ' . cb_pn($y) . " cm /TF Do Q\n";
                    $pw = $w * 0.31; $px = $x + $w - $pw - $w * 0.045; $py = $y + $h * 0.1; $ph = $h * 0.8;
                    $ops .= '1 1 1 rg ' . $teal . ' RG 0.8 w ' . cb_pn($px) . ' ' . cb_pn($py) . ' ' . cb_pn($pw) . ' ' . cb_pn($ph) . " re B\n";
                    $qs = min($pw * 0.9, $ph * 0.74); $qx = $px + ($pw - $qs) / 2; $qy = $py + $ph - $qs - ($pw - $qs) / 2;
                    $ops .= cb_pdf_qr($batch['base_url'] . '?wb=' . $b['serial'], $qx, $qy, $qs);
                    $ops .= cb_pdf_text('F2', $h * 0.062, $px + $pw / 2, $py + $ph * 0.12, $amount . ' EVOTE', $teal, true);
                    $ops .= cb_pdf_text('F3', $h * 0.042, $px + $pw / 2, $py + $ph * 0.03, $serial, '0 0 0', true);
                    if ($fBuilt) {
                        $tx = $x + $w * 0.075;
                        $ops .= cb_pdf_text('F2', $h * 0.13, $tx, $y + $h * 0.70, 'EVOTE', $teal);
                        $ops .= cb_pdf_text('F2', $h * 0.30, $tx, $y + $h * 0.36, $amount, $teal);
                        $ops .= cb_pdf_text('F1', $h * 0.05, $tx, $y + $h * 0.24, ($batch['title'] ?? 'COLD WALLET BILL') . ' - REAL COINS ON THE BILL', $red);
                        $ops .= cb_pdf_text('F1', $h * 0.045, $tx, $y + $h * 0.155, 'Issued ' . gmdate('Y-m-d', (int)$b['issued']) . ($host !== '' ? ' - check: ' . $host : ''), '0.25 0.25 0.25');
                    }
                } else {
                    // back (one column: mirroring is the same cell): wallet QR + the code to cover + how to use it
                    $ops .= '1 1 1 rg ' . cb_pn($x) . ' ' . cb_pn($y) . ' ' . cb_pn($w) . ' ' . cb_pn($h) . " re f\n";
                    $qs = $h * 0.9; $ops .= cb_pdf_qr($b['wallet'], $x + $w * 0.02, $y + ($h - $qs) / 2, $qs, 'M');
                    $tx = $x + $w * 0.02 + $qs + $w * 0.02;
                    $ops .= cb_pdf_text('F2', $h * 0.065, $tx, $y + $h * 0.84, 'COLD WALLET - ' . $amount . ' EVOTE', $teal);
                    $ops .= cb_pdf_text('F1', $h * 0.043, $tx, $y + $h * 0.75, 'The QR on the left holds the key, locked', '0.2 0.2 0.2');
                    $ops .= cb_pdf_text('F1', $h * 0.043, $tx, $y + $h * 0.69, 'with this code (cover it - sticker or fold):', '0.2 0.2 0.2');
                    $cw = $w - ($tx - $x) - $w * 0.04;
                    $ops .= '0.95 0.92 0.85 rg ' . $red . ' RG 1.2 w ' . cb_pn($tx) . ' ' . cb_pn($y + $h * 0.47) . ' ' . cb_pn($cw) . ' ' . cb_pn($h * 0.17) . " re B\n";
                    $ops .= cb_pdf_text('F3', $h * 0.09, $tx + $cw / 2, $y + $h * 0.515, $b['code'], '0 0 0', true);
                    $ops .= cb_pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.37, 'To take the coins: EVOTE Lite Wallet > QR codes >', '0.2 0.2 0.2');
                    $ops .= cb_pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.315, 'read this QR, type the code above (works offline),', '0.2 0.2 0.2');
                    $ops .= cb_pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.26, 'or the bills site: "Sweep a cold wallet bill".', '0.2 0.2 0.2');
                    $ops .= cb_pdf_text('F1', $h * 0.04, $tx, $y + $h * 0.175, 'Anyone with this side AND the code can take them.', $red);
                    $ops .= cb_pdf_text('F3', $h * 0.04, $tx, $y + $h * 0.09, $serial, '0.3 0.3 0.3');
                }
                $ops .= '0.6 0.6 0.6 RG 0.4 w ' . cb_pn($x) . ' ' . cb_pn($y) . ' ' . cb_pn($w) . ' ' . cb_pn($h) . " re S\n";
            }
            $pdf->page($ops, $side === 'front' ? ['TF' => $fid] : []);
        }
    }
    return $pdf->output();
}
