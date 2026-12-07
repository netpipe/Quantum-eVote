// Lite Wallet + post-quantum v2 lines against a v2-capable website (phase A slice 1 index.php).
// usage: v2wallet <index.php url> <admin token> <pqc dir> <work dir>
#include "../src/core.h"
#include "../src/ledger.h"
#include <QCoreApplication>
#include <QDateTime>
#include <QDir>
#include <QFile>
#include <QJsonDocument>
#include <QProcess>
#include <QJsonArray>
#include <cstdio>
using namespace evote;
static int ok = 0, bad = 0;
static void check(const QString &n, bool c) { printf("%s %s\n", c ? "PASS" : "FAIL", qPrintable(n)); fflush(stdout); (c ? ok : bad)++; }
static QString pqcDir;
static QString run(const QString &prog, const QStringList &args, const QString &cwd = QString()) {
    QProcess p; if (!cwd.isEmpty()) p.setWorkingDirectory(cwd); p.start(prog, args); p.waitForFinished(60000); return QString::fromUtf8(p.readAllStandardOutput()).trimmed();
}
static QString php(const QStringList &a) { return run("php", QStringList{pqcDir + "/php/v2tool.php"} + a); }
static QString noble(const QStringList &a) { return run("node", QStringList{"v2line.mjs"} + a, pqcDir + "/ref"); }
int main(int argc, char **argv) {
    QCoreApplication app(argc, argv);
    const QString url = argv[1], token = argv[2], work = argv[4]; pqcDir = argv[3];
    QDir().mkpath(work);
    Api api(url), admin(url); admin.headers.insert("X-Admin-Token", token.toUtf8()); QJsonObject r;
    auto push = [&](const QString &l) { QJsonObject o; api.call("push", QJsonObject{{"lines", QJsonArray{l}}}, o);
        return o.value("accepted").toArray().size() ? QString("accepted") : o.value("rejected").toArray().size() ? o.value("rejected").toArray()[0].toObject().value("err").toString() : QString("silent"); };
    auto weight = [&](const QString &a) { QJsonObject o; api.call("balance", QJsonObject{{"pub", a}}, o); return qint64(o.value("weight").toDouble()); };
    const QString exp = QString::number(QDateTime::currentSecsSinceEpoch() + 3600);
    const Key A = generateKey();
    const QJsonObject B = QJsonDocument::fromJson(php({"new"}).toUtf8()).object(), D = QJsonDocument::fromJson(php({"new"}).toUtf8()).object();
    const QString Bs = B["seed"].toString(), Ba = B["address"].toString(), Ds = D["seed"].toString(), Da = D["address"].toString();
    const QString Cs = QJsonDocument::fromJson(php({"new"}).toUtf8()).object()["seed"].toString(), Ca = noble({Cs, "address"});
    check("isAddress: E2 and key ids yes, junk no", isAddress(Ba) && isAddress(A.id) && !isAddress("E2xyz") && !isAddress("hello"));
    // --- line parsing (PHP-made and noble-made)
    const QString coinX = sha256Hex("x");
    Line l;
    const QString pl = php({"line", Bs, "SIGNED_TRANSFER", coinX, Da, "5", exp});
    check("PHP-made v2 line verifies in C++", parseLine(pl, l) && l.v2 && l.sigOk && l.pub == Ba && l.coin() == coinX && l.p.size() == 9);
    check("noble-made v2 line verifies in C++", parseLine(noble({Cs, "SIGNED_TRANSFER", coinX, Da, "5", exp}), l) && l.sigOk && l.pub == Ca);
    QStringList t = pl.split('|'); t[7] = "6"; check("changed amount: signature fails", parseLine(t.join('|'), l) && !l.sigOk);
    t = pl.split('|'); { QByteArray pq = QByteArray::fromBase64(t.last().toLatin1()); pq[900] = char(pq[900] ^ 1); t.last() = QString::fromLatin1(pq.toBase64()); }
    check("broken ML-DSA only: fails", parseLine(t.join('|'), l) && !l.sigOk);
    t = pl.split('|'); { QStringList o = php({"line", Ds, "SIGNED_TRANSFER", coinX, Da, "5", exp}).split('|'); t[t.size() - 3] = o[o.size() - 3]; }
    check("someone else's key for the address: fails", parseLine(t.join('|'), l) && !l.sigOk);
    // --- real activity on the server
    admin.call("admin", QJsonObject{{"op", "issue"}, {"to", A.id}, {"count", 3}, {"amount", 5}}, r);
    QStringList aCoins; for (const QJsonValue &v : r["lines"].toArray()) { Line x; parseLine(v.toString(), x); aCoins << x.coin(); }
    admin.call("admin", QJsonObject{{"op", "issue"}, {"to", Ba}, {"count", 2}, {"amount", 7}}, r);
    QStringList bCoins; for (const QJsonValue &v : r["lines"].toArray()) { Line x; parseLine(v.toString(), x); bCoins << x.coin(); }
    check("v1 wallet (this app) sends a coin to an E2 address", push(makeTransfer(A, aCoins[0], Ba, 5, 24)) == "accepted" && weight(Ba) == 19);
    check("v2 transfer B -> C accepted", push(php({"line", Bs, "SIGNED_TRANSFER", aCoins[0], Ca, "5", exp})) == "accepted");
    check("noble v2 transfer C -> A accepted", push(noble({Cs, "SIGNED_TRANSFER", aCoins[0], A.id, "5", exp})) == "accepted");
    check("v2 vote by B counted", push(php({"line", Bs, "SIGNED_VOTE", "QQ==", bCoins[0]})) == "accepted");
    // --- offline ledger copy
    QFile::remove(work + "/v2ledger.sqlite");
    OfflineLedger led(work + "/v2ledger.sqlite"); QString msg;
    led.sync(api, [](qint64, qint64) { return true; }, msg);
    auto offW = [&](const QString &a) { qint64 w = 0; for (const Coin &c : led.coinsOf(a)) w += c.amount; return w; };
    check(QString("offline ledger: balances equal the server (A %1/%2, B %3/%4, C %5/%6) [%7]").arg(offW(A.id)).arg(weight(A.id)).arg(offW(Ba)).arg(weight(Ba)).arg(offW(Ca)).arg(weight(Ca)).arg(msg),
          offW(A.id) == weight(A.id) && offW(Ba) == weight(Ba) && offW(Ca) == weight(Ca) && offW(A.id) == 15 && offW(Ba) == 7 && !msg.contains("skipped"));
    // --- offline voucher checks on v2 spends
    const QString v1 = php({"line", Bs, "SIGNED_TRANSFER", bCoins[1], Da, "7", exp});
    VerifyReport rep = led.verify({v1}, {v1}, true);
    check("v2 voucher: VALID, 7 to D (" + rep.items[0].message + ")", rep.items[0].state == VerifyItem::Valid && rep.validWeightTo.value(Da) == 7);
    const QString v1b = php({"line", Bs, "SIGNED_TRANSFER", bCoins[1], Ca, "7", exp});
    rep = led.verify({v1b}, {v1b}, true);
    check("same coin to someone else: DOUBLE PRESENTATION", rep.items[0].message.startsWith("DOUBLE PRESENTATION"));
    t = v1.split('|'); t[7] = "8"; rep = led.verify({t.join('|')}, {t.join('|')}, false);
    check("tampered v2 voucher: INVALID SIGNATURE", rep.items[0].message.startsWith("INVALID SIGNATURE"));
    const QString notMine = php({"line", Ds, "SIGNED_TRANSFER", bCoins[1], Da, "7", exp});
    rep = led.verify({notMine}, {notMine}, false);
    check("v2 spend by a non-owner: NOT THE OWNER", rep.items[0].message.startsWith("NOT THE OWNER"));
    const QString voted = php({"line", Bs, "SIGNED_TRANSFER", bCoins[0], Da, "7", exp});
    rep = led.verify({voted}, {voted}, false);
    check("coin already used for a vote: ALREADY SPENT", rep.items[0].message.startsWith("ALREADY SPENT"));
    printf("%s\n", bad ? qPrintable(QString("FAILURES: %1").arg(bad)) : qPrintable(QString("ALL PASS (%1)").arg(ok)));
    return bad ? 1 : 0;
}
