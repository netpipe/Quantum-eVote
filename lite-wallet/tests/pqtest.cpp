// ML-DSA-44 C++ port vs the same vectors the PHP was checked with (noble-post-quantum + dilithium-py agree).
// usage: pqtest <ref dir with vectors.json, noble_vec.json, shake_lengths.json> <out: cpp_sigs.json>
#include "../src/mldsa.h"
#include <QCoreApplication>
#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QElapsedTimer>
#include <cstdio>
using namespace evote;
static int ok = 0, bad = 0;
static void check(const QString &n, bool c) { printf("%s %s\n", c ? "PASS" : "FAIL", qPrintable(n)); (c ? ok : bad)++; }
static QJsonDocument rd(const QString &f) { QFile x(f); x.open(QIODevice::ReadOnly); return QJsonDocument::fromJson(x.readAll()); }
static QByteArray hx(const QJsonValue &v) { return QByteArray::fromHex(v.toString().toLatin1()); }
int main(int argc, char **argv) {
    QCoreApplication app(argc, argv); const QString ref = argv[1];
    int wrong = 0;
    for (const QJsonValue &r : rd(ref + "/shake_lengths.json").array()) {
        const QJsonArray a = r.toArray();
        if (mldsa::shake(a[0].toInt(), QByteArray(a[1].toInt(), char(0xa5)), 64).toHex() != a[2].toString().toLatin1()) wrong++;
    }
    check(QString("SHAKE128/256 for every length 0..410 (%1 wrong)").arg(wrong), wrong == 0);
    const QJsonObject V = rd(ref + "/vectors.json").object();
    int keys = 0, det = 0, hed = 0; QJsonArray mine;
    for (const QJsonValue &kv : V["keys"].toArray()) {
        const QJsonObject v = kv.toObject(); QByteArray pk, sk;
        mldsa::keygen(hx(v["seed"]), pk, sk);
        if (pk.toHex() == v["pk"].toString().toLatin1() && sk.toHex() == v["sk"].toString().toLatin1()) keys++;
        if (mldsa::sign(sk, hx(v["msg"]), hx(v["ctx"]), true).toHex() == v["det"].toString().toLatin1()) det++;
        if (mldsa::verify(pk, hx(v["msg"]), hx(v["hed"]), hx(v["ctx"]))) hed++;
        mine.append(QString::fromLatin1(mldsa::sign(sk, hx(v["msg"]), hx(v["ctx"])).toHex()));
    }
    check(QString("keys identical to the references: %1/40").arg(keys), keys == 40);
    check(QString("deterministic signatures identical: %1/40").arg(det), det == 40);
    check(QString("reference (hedged) signatures verify: %1/40").arg(hed), hed == 40);
    int agree = 0; const QJsonArray keysArr = V["keys"].toArray();
    for (const QJsonValue &tv : V["tampered"].toArray()) {
        const QJsonObject t = tv.toObject(); const QJsonObject v = keysArr[t["i"].toInt()].toObject();
        if (mldsa::verify(hx(v["pk"]), hx(v["msg"]), hx(t["sig"]), hx(v["ctx"])) == t["noble"].toBool()) agree++;
    }
    check(QString("tampered signatures: same verdict as the reference %1/300").arg(agree), agree == 300);
    QFile o(argv[2]); o.open(QIODevice::WriteOnly); o.write(QJsonDocument(mine).toJson(QJsonDocument::Compact)); o.close();
    QByteArray pk, sk; mldsa::keygen(QByteArray(32, 7), pk, sk); QElapsedTimer t; t.start();
    QByteArray s; for (int i = 0; i < 20; i++) s = mldsa::sign(sk, QByteArray::number(i), "EVOTE-v2"); const double sg = t.nsecsElapsed() / 20e6; t.restart();
    for (int i = 0; i < 50; i++) mldsa::verify(pk, "19", s, "EVOTE-v2"); const double vf = t.nsecsElapsed() / 50e6;
    printf("speed C++: sign %.2f ms, verify %.2f ms\n", sg, vf);
    printf("%s\n", bad ? qPrintable(QString("FAILURES: %1").arg(bad)) : qPrintable(QString("ALL PASS (%1)").arg(ok)));
    return bad ? 1 : 0;
}
