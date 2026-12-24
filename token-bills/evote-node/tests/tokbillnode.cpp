// tokbillnode: TOKEN paper bills in the node's "Paper bills" box (real NodeWindow), against a part14 website with separate token
// ledgers, website DOWN after the first sync.   usage: tokbillnode <manifest.json from tokbillprep.py> <work dir> <base port>
#include "../src/identity.h"
#include "../src/nodewindow.h"
#include <QApplication>
#include <QDir>
#include <QElapsedTimer>
#include <QFile>
#include <QJsonDocument>
#include <QJsonObject>
#include <QLabel>
#include <QLineEdit>
#include <QPushButton>
#include <QTabWidget>
#include <cstdio>
#include <functional>
using namespace evote;
static bool waitFor(std::function<bool()> p, int ms) { QElapsedTimer t; t.start(); while (t.elapsed() < ms) { if (p()) return true; QApplication::processEvents(QEventLoop::AllEvents, 50); } return p(); }
int main(int argc, char **argv) {
    QApplication app(argc, argv);
    QFile mf(argv[1]); mf.open(QIODevice::ReadOnly); const QJsonObject m = QJsonDocument::fromJson(mf.readAll()).object();
    const QString work = argv[2]; const int base = atoi(argv[3]);
    QDir(work).removeRecursively(); QDir().mkpath(work + "/A");
    Node A(work + "/A", loadOrCreateIdentity(work + "/A", "pass-A-123").key, base); QString err; A.start(err);
    NodeWindow w(&A); w.resize(1150, 860); w.show();
    int ok = 0, total = 0; auto check = [&](const char *n, bool c, const QString &info = QString()) { total++; ok += c; printf("%s %s%s\n", c ? "PASS" : "FAIL", n, c || info.isEmpty() ? "" : qPrintable("  [" + info + "]")); fflush(stdout); };
#define CHECK(n, c, ...) do { const bool c_ = (c); check(n, c_, ##__VA_ARGS__); } while (0)
    const QString ev = m.value("ev").toString(), aid = m.value("aid").toString();
    auto tok = [&](const QString &addr) { qint64 s = 0; for (const Token &k : A.ledger().tokenCoinsOf(addr)) if (k.asset == aid) s += k.amount; return s; };
    A.setBridge(ev, true);
    CHECK("node synced EVOTE + the ALC token ledger from the website", waitFor([&] { return !A.bridgeBusy() && A.bridgeStatus().contains("in sync") && tok(m.value("bill_addr").toString()) == 50; }, 40000), A.bridgeStatus());
    A.setBridge("http://127.0.0.1:9/down/index.php", true);               // the website is gone from here on
    for (int i = 0; i < 2; i++) { A.bridgeTick(); waitFor([&] { return !A.bridgeBusy(); }, 10000); }
    CHECK("website now unreachable for the node", !A.bridgeStatus().contains("in sync"), A.bridgeStatus());
    w.tabs->setCurrentIndex(2);
    CHECK("open my wallet (one printed ALC bill, open code)", w.openWalletJson(m.value("mine_json").toString().toUtf8(), m.value("mine_code").toString()));
    const qint64 before = tok(m.value("mine_addr").toString());
    CHECK("read the other ALC cold bill: '50 ALC in 1 coin' from the node's own ledger copy", w.readBill(m.value("bill_json").toString()) && w.billKind == "cold" && w.billInfo->text().contains("50 ALC in 1 coin") && w.billGo->isEnabled(), w.billInfo->text());
    CHECK("... sweep with its code while the website is down: 1 coin moved, the message says ALC", w.sweepBill(m.value("bill_code").toString()) == 1 && w.billInfo->text().contains("Swept 50 ALC"), w.billInfo->text());
    CHECK("... my wallet now holds 50 more ALC, the bill none", tok(m.value("mine_addr").toString()) == before + 50 && tok(m.value("bill_addr").toString()) == 0,
          QString("%1 -> %2, bill %3").arg(before).arg(tok(m.value("mine_addr").toString())).arg(tok(m.value("bill_addr").toString())));
    CHECK("reading that bill again: EMPTY", w.readBill(m.value("bill_json").toString()) && w.billInfo->text().contains("EMPTY") && !w.billGo->isEnabled(), w.billInfo->text());
    CHECK("a token voucher made out to the bills site: genuine, '1 coin(s) = 30 ALC', redeem it there", w.readBill(m.value("tvoucher").toString()) && w.billKind == "voucher"
          && w.billInfo->text().contains("1 coin(s) = 30 ALC") && w.billInfo->text().contains("redeem it there") && !w.billGo->isEnabled(), w.billInfo->text());
    CHECK("a voucher mixing EVOTE and ALC: told it holds one kind of coin", w.readBill(m.value("mixed").toString()) && w.billInfo->text().contains("one kind of coin"), w.billInfo->text());
    w.grab().save(work + "/node-token-bills.png");
    A.setBridge(ev, true);
    for (int i = 0; i < 5; i++) { A.bridgeTick(); waitFor([&] { return !A.bridgeBusy(); }, 15000); }
    CHECK("website back: node in sync again, the offline sweep passed on", A.bridgeStatus().contains("in sync") && A.ledger().unconfirmedLines().isEmpty(), A.bridgeStatus());
    printf("%s (%d/%d)\n", ok == total ? "ALL PASS" : "FAILURES", ok, total);
    return ok == total ? 0 : 1;
}
