#include "mldsa.h"
#include <openssl/evp.h>
#include <openssl/rand.h>
#include <openssl/crypto.h>
#include <array>
#include <cstdint>
#include <cstdlib>
#include <vector>

namespace evote {
namespace mldsa {

typedef std::array<int64_t, 256> Poly;
static const int64_t Q = 8380417;
static const int K = 4, L = 4, ETA = 2, TAU = 39, BETA = 78, OMEGA = 80, D = 13, CTILDE = 32;
static const int64_t GAMMA1 = 131072, GAMMA2 = 95232, NINV = 8347681;

QByteArray shake(int bits, const QByteArray &data, int len) {
    QByteArray out(len, 0);
    EVP_MD_CTX *c = EVP_MD_CTX_new();
    EVP_DigestInit_ex(c, bits == 128 ? EVP_shake128() : EVP_shake256(), nullptr);
    EVP_DigestUpdate(c, data.constData(), size_t(data.size()));
    EVP_DigestFinalXOF(c, reinterpret_cast<unsigned char *>(out.data()), size_t(len));
    EVP_MD_CTX_free(c);
    return out;
}
// A sampler that may need more output: an XOF of length n is the first n bytes of any longer one.
struct Xof {
    int bits; QByteArray seed, buf; int pos = 0;
    Xof(int b, const QByteArray &s, int first) : bits(b), seed(s), buf(shake(b, s, first)) {}
    int byte() { if (pos >= buf.size()) buf = shake(bits, seed, buf.size() * 2); return quint8(buf[pos++]); }
};

static int64_t modq(int64_t x) { x %= Q; return x < 0 ? x + Q : x; }
static int64_t centered(int64_t x) { x = modq(x); return x > (Q >> 1) ? x - Q : x; }
static const std::array<int64_t, 256> &zetas() {
    static std::array<int64_t, 256> z{};
    static bool done = false;
    if (!done) {
        for (int i = 0; i < 256; i++) {
            int br = 0; for (int b = 0; b < 8; b++) if (i & (1 << b)) br |= 1 << (7 - b);
            int64_t r = 1, base = 1753; int e = br;
            while (e > 0) { if (e & 1) r = (r * base) % Q; base = (base * base) % Q; e >>= 1; }
            z[size_t(i)] = r;
        }
        done = true;
    }
    return z;
}
static Poly ntt(Poly f) {
    const auto &z = zetas(); int k = 0;
    for (int len = 128; len >= 1; len >>= 1)
        for (int start = 0; start < 256; start += 2 * len) {
            const int64_t zeta = z[size_t(++k)];
            for (int j = start; j < start + len; j++) {
                const int64_t t = (zeta * f[size_t(j + len)]) % Q;
                f[size_t(j + len)] = (f[size_t(j)] - t + Q) % Q;
                f[size_t(j)] = (f[size_t(j)] + t) % Q;
            }
        }
    return f;
}
static Poly intt(Poly f) {
    const auto &z = zetas(); int k = 256;
    for (int len = 1; len < 256; len <<= 1)
        for (int start = 0; start < 256; start += 2 * len) {
            const int64_t zeta = Q - z[size_t(--k)];
            for (int j = start; j < start + len; j++) {
                const int64_t t = f[size_t(j)];
                f[size_t(j)] = (t + f[size_t(j + len)]) % Q;
                f[size_t(j + len)] = (zeta * ((t - f[size_t(j + len)] + Q) % Q)) % Q;
            }
        }
    for (auto &c : f) c = (c * NINV) % Q;
    return f;
}
static Poly pmul(const Poly &a, const Poly &b) { Poly r; for (size_t i = 0; i < 256; i++) r[i] = (a[i] * b[i]) % Q; return r; }
static Poly padd(const Poly &a, const Poly &b) { Poly r; for (size_t i = 0; i < 256; i++) r[i] = (a[i] + b[i]) % Q; return r; }
static Poly psub(const Poly &a, const Poly &b) { Poly r; for (size_t i = 0; i < 256; i++) r[i] = (a[i] - b[i] + Q) % Q; return r; }
static Poly zero() { Poly p; p.fill(0); return p; }

static QByteArray packBits(const Poly &vals, int bits) {
    QByteArray out; uint64_t acc = 0; int n = 0;
    for (int64_t v : vals) { acc |= uint64_t(v) << n; n += bits; while (n >= 8) { out.append(char(acc & 0xFF)); acc >>= 8; n -= 8; } }
    if (n > 0) out.append(char(acc & 0xFF));
    return out;
}
static Poly unpackBits(const QByteArray &b, int bits) {
    Poly out; size_t cnt = 0; uint64_t acc = 0; int n = 0; const uint64_t mask = (uint64_t(1) << bits) - 1;
    for (int i = 0; i < b.size() && cnt < 256; i++) { acc |= uint64_t(quint8(b[i])) << n; n += 8; while (n >= bits && cnt < 256) { out[cnt++] = int64_t(acc & mask); acc >>= bits; n -= bits; } }
    return out;
}
static QByteArray le16(int v) { QByteArray b(2, 0); b[0] = char(v & 0xFF); b[1] = char((v >> 8) & 0xFF); return b; }

typedef std::array<std::array<Poly, L>, K> Matrix;
static Matrix expandA(const QByteArray &rho) {
    Matrix A;
    for (int i = 0; i < K; i++) for (int j = 0; j < L; j++) {
        QByteArray seed = rho; seed.append(char(j)); seed.append(char(i));
        Xof x(128, seed, 840); size_t cnt = 0; Poly &c = A[size_t(i)][size_t(j)];
        while (cnt < 256) {
            const int64_t v = (x.byte() | (x.byte() << 8) | (x.byte() << 16)) & 0x7FFFFF;
            if (v < Q) c[cnt++] = v;
        }
    }
    return A;
}
static Poly boundedPoly(const QByteArray &rhoP, int nonce) {
    Xof x(256, rhoP + le16(nonce), 272); Poly c; size_t cnt = 0;
    while (cnt < 256) {
        const int b = x.byte();
        for (int h : {b & 15, b >> 4}) if (h < 15 && cnt < 256) c[cnt++] = modq(2 - (h % 5));
    }
    return c;
}
static Poly maskPoly(const QByteArray &rhoPP, int nonce) {
    Poly v = unpackBits(shake(256, rhoPP + le16(nonce), 576), 18);
    for (auto &c : v) c = modq(GAMMA1 - c);
    return v;
}
static Poly sampleInBall(const QByteArray &ctilde) {
    Xof x(256, ctilde, 136);
    uint64_t signs = 0; for (int i = 0; i < 8; i++) signs |= uint64_t(x.byte()) << (8 * i);
    Poly c = zero();
    for (int i = 256 - TAU; i < 256; i++) {
        int j; do { j = x.byte(); } while (j > i);
        c[size_t(i)] = c[size_t(j)];
        c[size_t(j)] = (signs & 1) ? Q - 1 : 1; signs >>= 1;
    }
    return c;
}
static void decompose(int64_t r, int64_t &r1, int64_t &r0) {
    r = modq(r); const int64_t a = 2 * GAMMA2;
    r0 = r % a; if (r0 > (a >> 1)) r0 -= a;
    if (r - r0 == Q - 1) { r1 = 0; r0 -= 1; return; }
    r1 = (r - r0) / a;
}
static int64_t highBits(int64_t r) { int64_t r1, r0; decompose(r, r1, r0); return r1; }
static int64_t useHint(int h, int64_t r) {
    int64_t r1, r0; decompose(r, r1, r0); const int64_t m = (Q - 1) / (2 * GAMMA2);
    if (!h) return r1;
    return r0 > 0 ? (r1 + 1) % m : (r1 - 1 + m) % m;
}
static bool normAtLeast(const Poly &p, int64_t bound) { for (int64_t c : p) if (std::llabs(centered(c)) >= bound) return true; return false; }

bool keygen(const QByteArray &seed, QByteArray &pk, QByteArray &sk) {
    if (seed.size() != 32) return false;
    QByteArray in = seed; in.append(char(K)); in.append(char(L));
    const QByteArray h = shake(256, in, 128);
    const QByteArray rho = h.left(32), rhoP = h.mid(32, 64), Kk = h.mid(96, 32);
    const Matrix A = expandA(rho);
    std::array<Poly, L> s1, s1h; std::array<Poly, K> s2, t1, t0;
    for (int i = 0; i < L; i++) { s1[size_t(i)] = boundedPoly(rhoP, i); s1h[size_t(i)] = ntt(s1[size_t(i)]); }
    for (int i = 0; i < K; i++) s2[size_t(i)] = boundedPoly(rhoP, L + i);
    for (int i = 0; i < K; i++) {
        Poly acc = zero();
        for (int j = 0; j < L; j++) acc = padd(acc, pmul(A[size_t(i)][size_t(j)], s1h[size_t(j)]));
        const Poly t = padd(intt(acc), s2[size_t(i)]);
        for (size_t n = 0; n < 256; n++) { const int64_t r = modq(t[n]); int64_t r0 = r & 8191; if (r0 > 4096) r0 -= 8192; t1[size_t(i)][n] = (r - r0) >> 13; t0[size_t(i)][n] = r0; }
    }
    pk = rho; for (const Poly &p : t1) pk += packBits(p, 10);
    const QByteArray tr = shake(256, pk, 64);
    sk = rho + Kk + tr;
    for (const Poly &p : s1) { Poly v; for (size_t n = 0; n < 256; n++) v[n] = ETA - centered(p[n]); sk += packBits(v, 3); }
    for (const Poly &p : s2) { Poly v; for (size_t n = 0; n < 256; n++) v[n] = ETA - centered(p[n]); sk += packBits(v, 3); }
    for (const Poly &p : t0) { Poly v; for (size_t n = 0; n < 256; n++) v[n] = 4096 - p[n]; sk += packBits(v, 13); }
    return true;
}

static QByteArray muOf(const QByteArray &tr, const QByteArray &msg, const QByteArray &ctx) {
    QByteArray m = tr; m.append(char(0)); m.append(char(ctx.size())); m += ctx; m += msg;
    return shake(256, m, 64);
}

QByteArray sign(const QByteArray &sk, const QByteArray &msg, const QByteArray &ctx, bool deterministic) {
    if (sk.size() != SK_BYTES || ctx.size() > 255) return QByteArray();
    const QByteArray rho = sk.left(32), Kk = sk.mid(32, 32), tr = sk.mid(64, 64); int o = 128;
    std::array<Poly, L> s1h; std::array<Poly, K> s2h, t0h;
    for (int i = 0; i < L; i++, o += 96) { Poly v = unpackBits(sk.mid(o, 96), 3); for (auto &c : v) c = modq(ETA - c); s1h[size_t(i)] = ntt(v); }
    for (int i = 0; i < K; i++, o += 96) { Poly v = unpackBits(sk.mid(o, 96), 3); for (auto &c : v) c = modq(ETA - c); s2h[size_t(i)] = ntt(v); }
    for (int i = 0; i < K; i++, o += 416) { Poly v = unpackBits(sk.mid(o, 416), 13); for (auto &c : v) c = modq(4096 - c); t0h[size_t(i)] = ntt(v); }
    const Matrix A = expandA(rho);
    const QByteArray mu = muOf(tr, msg, ctx);
    QByteArray rnd(32, 0);
    if (!deterministic) RAND_bytes(reinterpret_cast<unsigned char *>(rnd.data()), 32);
    const QByteArray rhoPP = shake(256, Kk + rnd + mu, 64);
    for (int kappa = 0;; kappa += L) {
        std::array<Poly, L> y, yh; std::array<Poly, K> w; QByteArray w1;
        for (int j = 0; j < L; j++) { y[size_t(j)] = maskPoly(rhoPP, kappa + j); yh[size_t(j)] = ntt(y[size_t(j)]); }
        for (int i = 0; i < K; i++) {
            Poly acc = zero();
            for (int j = 0; j < L; j++) acc = padd(acc, pmul(A[size_t(i)][size_t(j)], yh[size_t(j)]));
            w[size_t(i)] = intt(acc);
            Poly hb; for (size_t n = 0; n < 256; n++) hb[n] = highBits(w[size_t(i)][n]);
            w1 += packBits(hb, 6);
        }
        const QByteArray ctilde = shake(256, mu + w1, CTILDE);
        const Poly ch = ntt(sampleInBall(ctilde));
        std::array<Poly, L> z; bool bad = false;
        for (int j = 0; j < L && !bad; j++) { z[size_t(j)] = padd(y[size_t(j)], intt(pmul(ch, s1h[size_t(j)]))); bad = normAtLeast(z[size_t(j)], GAMMA1 - BETA); }
        if (bad) continue;
        std::vector<std::vector<int>> hints(K); int count = 0;
        for (int i = 0; i < K && !bad; i++) {
            const Poly wcs2 = psub(w[size_t(i)], intt(pmul(ch, s2h[size_t(i)])));
            for (int64_t c : wcs2) { int64_t r1, r0; decompose(c, r1, r0); if (std::llabs(r0) >= GAMMA2 - BETA) { bad = true; break; } }
            if (bad) break;
            const Poly ct0 = intt(pmul(ch, t0h[size_t(i)]));
            if (normAtLeast(ct0, GAMMA2)) { bad = true; break; }
            for (int n = 0; n < 256; n++) {
                const int64_t r = modq(wcs2[size_t(n)] + ct0[size_t(n)]);
                if (highBits(r) != highBits(modq(r - ct0[size_t(n)]))) { hints[size_t(i)].push_back(n); count++; }
            }
            if (count > OMEGA) bad = true;
        }
        if (bad) continue;
        QByteArray sig = ctilde;
        for (const Poly &p : z) { Poly v; for (size_t n = 0; n < 256; n++) v[n] = GAMMA1 - centered(p[n]); sig += packBits(v, 18); }
        QByteArray hb(OMEGA + K, 0); int idx = 0;
        for (int i = 0; i < K; i++) { for (int n : hints[size_t(i)]) hb[idx++] = char(n); hb[OMEGA + i] = char(idx); }
        return sig + hb;
    }
}

bool verify(const QByteArray &pk, const QByteArray &msg, const QByteArray &sig, const QByteArray &ctx) {
    if (pk.size() != PK_BYTES || sig.size() != SIG_BYTES || ctx.size() > 255) return false;
    const QByteArray rho = pk.left(32), ctilde = sig.left(CTILDE);
    std::array<Poly, L> z;
    for (int j = 0; j < L; j++) {
        Poly v = unpackBits(sig.mid(CTILDE + 576 * j, 576), 18); for (auto &c : v) c = modq(GAMMA1 - c);
        if (normAtLeast(v, GAMMA1 - BETA)) return false;
        z[size_t(j)] = ntt(v);
    }
    // HintBitUnpack (Algorithm 21), strict
    const QByteArray y = sig.mid(CTILDE + 576 * L);
    std::array<std::array<int, 256>, K> h{}; int index = 0;
    for (int i = 0; i < K; i++) {
        const int end = quint8(y[OMEGA + i]);
        if (end < index || end > OMEGA) return false;
        const int first = index;
        while (index < end) {
            if (index > first && quint8(y[index - 1]) >= quint8(y[index])) return false;
            h[size_t(i)][quint8(y[index])] = 1; index++;
        }
    }
    for (int i = index; i < OMEGA; i++) if (y[i] != 0) return false;
    const Matrix A = expandA(rho);
    const QByteArray mu = muOf(shake(256, pk, 64), msg, ctx);
    const Poly ch = ntt(sampleInBall(ctilde));
    QByteArray w1;
    for (int i = 0; i < K; i++) {
        Poly acc = zero();
        for (int j = 0; j < L; j++) acc = padd(acc, pmul(A[size_t(i)][size_t(j)], z[size_t(j)]));
        Poly t1 = unpackBits(pk.mid(32 + 320 * i, 320), 10); for (auto &c : t1) c = (c << D) % Q;
        const Poly wap = intt(psub(acc, pmul(ch, ntt(t1))));
        Poly u; for (size_t n = 0; n < 256; n++) u[n] = useHint(h[size_t(i)][n], wap[n]);
        w1 += packBits(u, 6);
    }
    const QByteArray want = shake(256, mu + w1, CTILDE);
    return CRYPTO_memcmp(want.constData(), ctilde.constData(), size_t(CTILDE)) == 0;
}

} // namespace mldsa
} // namespace evote
