// ML-DSA-44 (FIPS 204) - C++ port of the EVOTE PHP implementation (same test vectors).
// SHAKE comes from OpenSSL (1.1.1 or 3.x). Public domain (CC0).
#pragma once
#include <QByteArray>

namespace evote {
namespace mldsa {

static const int PK_BYTES = 1312, SK_BYTES = 2560, SIG_BYTES = 2420;

QByteArray shake(int bits, const QByteArray &data, int len);          // SHAKE128 / SHAKE256
bool keygen(const QByteArray &seed32, QByteArray &pk, QByteArray &sk);
QByteArray sign(const QByteArray &sk, const QByteArray &msg, const QByteArray &ctx = QByteArray(), bool deterministic = false);
bool verify(const QByteArray &pk, const QByteArray &msg, const QByteArray &sig, const QByteArray &ctx = QByteArray());

} // namespace mldsa
} // namespace evote
