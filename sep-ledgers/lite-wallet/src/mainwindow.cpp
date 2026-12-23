#include "mainwindow.h"
#include <QApplication>
#include <QButtonGroup>
#include <QCheckBox>
#include <QClipboard>
#include <QComboBox>
#include <QDateTime>
#include <QFileDialog>
#include <QFormLayout>
#include <QGroupBox>
#include <QHBoxLayout>
#include <QHeaderView>
#include <QInputDialog>
#include <QJsonDocument>
#include <QLabel>
#include <QLineEdit>
#include <QMessageBox>
#include <QPlainTextEdit>
#include <QProgressBar>
#include <QPushButton>
#include <QRadioButton>
#include <QSettings>
#include <QSpinBox>
#include <QTabWidget>
#include <QTableWidget>
#include <QVBoxLayout>
#include <stdexcept>

using namespace evote;

static QLabel *note(const QString &t) { auto *l = new QLabel(t); l->setWordWrap(true); l->setStyleSheet("color:#666"); return l; }

MainWindow::MainWindow(const QString &dir, QWidget *parent) : QMainWindow(parent), dataDir(dir) {
    setWindowTitle("EVOTE Lite Wallet");
    resize(980, 680);
    ledger.reset(new OfflineLedger(dataDir + "/offline-ledger.sqlite"));
    tabs = new QTabWidget;
    tabs->addTab(buildWalletTab(), "Wallet");
    tabs->addTab(buildCoinsTab(), "Coins && Send");
    tabs->addTab(buildTokensTab(), "Tokens");
    tabs->addTab(buildBallotTab(), "Ballot");
    tabs->addTab(buildLedgerTab(), "Offline ledger && Verify");
    tabs->addTab(buildQrTab(), "QR codes");
    setCentralWidget(tabs);
    updateLedgerLabel();
}
MainWindow::~MainWindow() = default;

// ---------------------------------------------------------------- wallet tab
QWidget *MainWindow::buildWalletTab() {
    auto *w = new QWidget; auto *v = new QVBoxLayout(w);
    auto *srv = new QGroupBox("Server"); auto *sf = new QFormLayout(srv);
    serverEdit = new QLineEdit(QSettings().value("server", "http://localhost/php-new3-3/index.php").toString());
    connect(serverEdit, &QLineEdit::editingFinished, this, [this] { QSettings().setValue("server", serverEdit->text().trimmed()); });
    sf->addRow("EVOTE index.php URL", serverEdit);
    v->addWidget(srv);
    auto *wal = new QGroupBox("Wallet"); auto *wf = new QVBoxLayout(wal);
    auto *row = new QHBoxLayout;
    passEdit = new QLineEdit; passEdit->setEchoMode(QLineEdit::Password); passEdit->setPlaceholderText("passphrase");
    auto *openBtn = new QPushButton("Open wallet file..."), *newBtn = new QPushButton("Create new wallet...");
    connect(openBtn, &QPushButton::clicked, this, &MainWindow::onOpenWallet);
    connect(newBtn, &QPushButton::clicked, this, &MainWindow::onCreateWallet);
    row->addWidget(passEdit, 1); row->addWidget(openBtn); row->addWidget(newBtn);
    wf->addLayout(row);
    auto *ar = new QHBoxLayout; addrEdit = new QLineEdit; addrEdit->setReadOnly(true); addrEdit->setPlaceholderText("no wallet open");
    auto *copyBtn = new QPushButton("Copy address");
    connect(copyBtn, &QPushButton::clicked, this, [this] { QApplication::clipboard()->setText(key.id); walletStatus->setText("Address copied."); });
    ar->addWidget(new QLabel("Address")); ar->addWidget(addrEdit, 1); ar->addWidget(copyBtn);
    wf->addLayout(ar);
    e2Row = new QWidget; auto *er = new QHBoxLayout(e2Row); er->setContentsMargins(0, 0, 0, 0);
    e2Edit = new QLineEdit; e2Edit->setReadOnly(true); e2Edit->setObjectName("e2Edit");
    auto *copyE2 = new QPushButton("Copy E2 address"); copyE2->setObjectName("copyE2");
    connect(copyE2, &QPushButton::clicked, this, [this] { QApplication::clipboard()->setText(addr2); walletStatus->setText("E2 address copied."); });
    er->addWidget(new QLabel("E2 address")); er->addWidget(e2Edit, 1); er->addWidget(copyE2);
    e2Row->setToolTip("Post-quantum address (Ed25519 + ML-DSA-44). Coins sent here can only be moved with a hybrid signature.");
    e2Row->hide(); wf->addWidget(e2Row);
    walletStatus = new QLabel("Open an evote-wallet.json (v2, v3 and v4 post-quantum files all work) or create a new one.");
    walletStatus->setWordWrap(true); wf->addWidget(walletStatus);
    wf->addWidget(note("Your key never leaves this app: transfers and votes are signed here and only the signed lines are sent."));
    v->addWidget(wal); v->addStretch();
    return w;
}
QString MainWindow::serverUrl() const { return serverEdit->text().trimmed(); }
void MainWindow::setServerUrl(const QString &url) { serverEdit->setText(url); QSettings().setValue("server", url); }

bool MainWindow::openWalletJson(const QByteArray &json, const QString &pass) {
    try {
        const WalletInfo w = walletDecrypt(QJsonDocument::fromJson(json).object(), pass);
        walletFile = QJsonDocument::fromJson(json).toJson(QJsonDocument::Compact);
        key = w.key; label = w.label; addrEdit->setText(key.id); addrEdit->setCursorPosition(0); addrEdit->setToolTip(shortAddr(key.id));
        addr2 = w.addr2; e2Edit->setText(addr2); e2Edit->setCursorPosition(0); e2Row->setVisible(!addr2.isEmpty());
        walletStatus->setText(QString("Unlocked \"%1\" (wallet file v%2).%3").arg(label).arg(w.version)
            .arg(w.version == 2 ? " This is an old v2 file: use \"Create new wallet\" style saving below to re-save it as v3."
                 : w.version == 4 ? QString(" It also has an E2 (post-quantum) address (shown above) - you can receive at it;"
                                            " sending from it is done on the website for now.") : QString()));
        coins.clear(); showCoins("");
        return true;
    } catch (const std::exception &e) { walletStatus->setText(QString("Could not open the wallet: ") + e.what()); return false; }
}
QByteArray MainWindow::createWallet(const QString &lbl, const QString &pass) {
    const Key k = generateKey();
    const QByteArray file = QJsonDocument(walletEncrypt(k, pass, lbl)).toJson();
    walletFile = QJsonDocument::fromJson(file).toJson(QJsonDocument::Compact);
    key = k; label = lbl; addrEdit->setText(key.id); addrEdit->setCursorPosition(0); addr2.clear(); e2Edit->clear(); e2Row->hide();
    walletStatus->setText(QString("New wallet \"%1\" created and saved (v3). Keep a backup of the file - there is no other copy of the key.").arg(lbl));
    coins.clear(); showCoins("");
    return file;
}
void MainWindow::onOpenWallet() {
    const QString f = QFileDialog::getOpenFileName(this, "Open wallet", QString(), "EVOTE wallet (*.json)");
    if (f.isEmpty()) return;
    QFile x(f); x.open(QIODevice::ReadOnly);
    const QByteArray json = x.readAll();
    if (openWalletJson(json, passEdit->text()) && QJsonDocument::fromJson(json).object().value("version").toInt(2) < 3 &&
        QMessageBox::question(this, "Old wallet file", "This is an old v2 wallet file, which leaves half of the key unencrypted. Save a fixed v3 copy now?") == QMessageBox::Yes) {
        const QString out = QFileDialog::getSaveFileName(this, "Save v3 wallet", "evote-wallet-v3.json", "EVOTE wallet (*.json)");
        if (!out.isEmpty()) { QFile o(out); o.open(QIODevice::WriteOnly); o.write(QJsonDocument(walletEncrypt(key, passEdit->text(), label)).toJson());
            walletStatus->setText("Saved a v3 copy. Delete the old file and any copies of it."); }
    }
    passEdit->clear();
}
void MainWindow::onCreateWallet() {
    bool ok = false;
    const QString lbl = QInputDialog::getText(this, "New wallet", "Label", QLineEdit::Normal, "my wallet", &ok); if (!ok) return;
    const QString p1 = QInputDialog::getText(this, "New wallet", "Passphrase (8+ characters)", QLineEdit::Password, "", &ok); if (!ok) return;
    const QString p2 = QInputDialog::getText(this, "New wallet", "Repeat passphrase", QLineEdit::Password, "", &ok); if (!ok) return;
    if (p1.size() < 8 || p1 != p2) { walletStatus->setText("Passphrases must match and be at least 8 characters."); return; }
    const QString out = QFileDialog::getSaveFileName(this, "Save wallet", "evote-wallet.json", "EVOTE wallet (*.json)"); if (out.isEmpty()) return;
    QFile o(out); o.open(QIODevice::WriteOnly); o.write(createWallet(lbl, p1));
}

// ---------------------------------------------------------------- coins tab
QWidget *MainWindow::buildCoinsTab() {
    auto *w = new QWidget; auto *v = new QVBoxLayout(w);
    auto *src = new QHBoxLayout;
    auto *b1 = new QPushButton("Refresh from server"), *b2 = new QPushButton("Load \"Export coins\" file..."), *b3 = new QPushButton("Use offline ledger");
    connect(b1, &QPushButton::clicked, this, [this] { refreshCoinsFromServer(); });
    connect(b2, &QPushButton::clicked, this, &MainWindow::onLoadBundle);
    connect(b3, &QPushButton::clicked, this, [this] { useOfflineLedgerCoins(); });
    src->addWidget(b1); src->addWidget(b2); src->addWidget(b3); src->addStretch();
    v->addLayout(src);
    coinTable = new QTableWidget(0, 3); coinTable->setHorizontalHeaderLabels({"", "Coin", "Weight"});
    coinTable->horizontalHeader()->setSectionResizeMode(1, QHeaderView::Stretch); coinTable->verticalHeader()->hide();
    coinTable->setEditTriggers(QAbstractItemView::NoEditTriggers);
    v->addWidget(coinTable, 1);
    coinsStatus = new QLabel("Open a wallet, then load your coins."); v->addWidget(coinsStatus);
    auto *pick = new QHBoxLayout; weightSpin = new QSpinBox; weightSpin->setRange(1, 1000000000);
    auto *pickBtn = new QPushButton("Pick coins for this weight");
    connect(pickBtn, &QPushButton::clicked, this, [this] { pickWeight(weightSpin->value()); });
    pick->addWidget(new QLabel("Send weight")); pick->addWidget(weightSpin); pick->addWidget(pickBtn); pick->addStretch();
    v->addLayout(pick);
    auto *dest = new QFormLayout; toEdit = new QLineEdit; toEdit->setPlaceholderText("recipient address (base64 PEM public key id)");
    hoursSpin = new QSpinBox; hoursSpin->setRange(1, 720); hoursSpin->setValue(24); hoursSpin->setSuffix(" h");
    dest->addRow("To", toEdit); dest->addRow("Expires in", hoursSpin);
    v->addLayout(dest);
    auto *acts = new QHBoxLayout;
    auto *sendBtn = new QPushButton("Send to server"), *vBtn = new QPushButton("Save voucher..."), *lBtn = new QPushButton("Copy #rawtx link");
    connect(sendBtn, &QPushButton::clicked, this, [this] { sendToServer(); });
    connect(vBtn, &QPushButton::clicked, this, &MainWindow::onSaveVoucher);
    connect(lBtn, &QPushButton::clicked, this, &MainWindow::onCopyLink);
    acts->addWidget(sendBtn); acts->addWidget(vBtn); acts->addWidget(lBtn); acts->addStretch();
    v->addLayout(acts);
    sendLog = new QPlainTextEdit; sendLog->setReadOnly(true); sendLog->setMaximumHeight(140);
    v->addWidget(sendLog);
    return w;
}
bool MainWindow::needKey(QPlainTextEdit *log) { if (key.valid()) return true; log->appendPlainText("Open a wallet first (Wallet tab)."); return false; }
void MainWindow::showCoins(const QString &source) {
    coinTable->setRowCount(coins.size());
    qint64 total = 0;
    for (int i = 0; i < coins.size(); i++) {
        auto *c = new QTableWidgetItem; c->setFlags(Qt::ItemIsUserCheckable | Qt::ItemIsEnabled); c->setCheckState(Qt::Unchecked);
        coinTable->setItem(i, 0, c);
        coinTable->setItem(i, 1, new QTableWidgetItem(shortId(coins[i].hash, 12)));
        coinTable->setItem(i, 2, new QTableWidgetItem(QString::number(coins[i].amount)));
        total += coins[i].amount;
    }
    coinTable->resizeColumnToContents(0);
    if (!source.isEmpty()) coinsStatus->setText(QString("%1 unspent coin(s), %2 weight - from %3.").arg(coins.size()).arg(total).arg(source));
}
bool MainWindow::refreshCoinsFromServer() {
    if (!needKey(sendLog)) return false;
    Api api(serverUrl()); QJsonObject r;
    if (!api.call("balance", QJsonObject{{"pub", key.id}}, r)) { coinsStatus->setText("Server: " + api.lastError + " (offline? use the offline ledger)"); return false; }
    coins.clear();
    for (const QJsonValue &v : r.value("coins").toArray()) { Coin c; c.hash = v.toObject().value("hash").toString(); c.amount = qint64(v.toObject().value("amount").toDouble()); c.owner = key.id; coins << c; }
    showCoins("the server");
    return true;
}
bool MainWindow::loadCoinsBundle(const QByteArray &json) {
    if (!needKey(sendLog)) return false;
    const QJsonObject j = QJsonDocument::fromJson(json).object();
    if (j.value("format") != "evote-coins") { coinsStatus->setText("Not an \"Export coins\" file."); return false; }
    coins.clear();
    for (const QJsonValue &v : j.value("coins").toArray()) {
        const QJsonObject o = v.toObject();
        if (o.value("spent").toBool() || o.value("owner").toString() != key.id) continue;
        Coin c; c.hash = o.value("token_hash").toString(); c.amount = qint64(o.value("amount").toDouble()); c.owner = key.id;
        for (const QJsonValue &l : o.value("lines").toArray()) c.lines << l.toString();
        coins << c;
    }
    showCoins("the export file (may be out of date - the server has the final say)");
    return true;
}
bool MainWindow::useOfflineLedgerCoins() {
    if (!needKey(sendLog)) return false;
    if (!ledger->syncedAt().isValid()) { coinsStatus->setText("No offline ledger yet - download it on the last tab while online."); return false; }
    coins = ledger->coinsOf(key.id);
    for (Coin &c : coins) c.lines = ledger->historyOf(c.hash);
    showCoins("the offline ledger (" + ledger->syncedAt().toString("yyyy-MM-dd HH:mm") + ")");
    return true;
}
void MainWindow::tickCoins(int n) { for (int i = 0; i < coinTable->rowCount(); i++) coinTable->item(i, 0)->setCheckState(i < n ? Qt::Checked : Qt::Unchecked); }
QVector<Coin> MainWindow::checkedCoins() const {
    QVector<Coin> out; for (int i = 0; i < coinTable->rowCount() && i < coins.size(); i++) if (coinTable->item(i, 0)->checkState() == Qt::Checked) out << coins[i];
    return out;
}
bool MainWindow::pickWeight(qint64 w) {
    QVector<qint64> a; for (const Coin &c : coins) a << c.amount;
    qint64 lo = 0, hi = 0; const QVector<int> pick = pickByWeight(a, w, &lo, &hi);
    for (int i = 0; i < coinTable->rowCount(); i++) coinTable->item(i, 0)->setCheckState(Qt::Unchecked);
    if (pick.isEmpty()) { coinsStatus->setText(QString("No exact set of coins adds up to %1 (coins can't be split). Closest: %2%3").arg(w)
        .arg(lo ? QString::number(lo) : "-").arg(hi ? QString(" or %1").arg(hi) : "")); return false; }
    for (int i : pick) coinTable->item(i, 0)->setCheckState(Qt::Checked);
    coinsStatus->setText(QString("Picked %1 coin(s) = exactly %2 weight.").arg(pick.size()).arg(w));
    return true;
}
void MainWindow::setRecipient(const QString &to) { toEdit->setText(to); }
QStringList MainWindow::signTransfers() {
    lastSpends.clear();
    if (!needKey(sendLog)) return {};
    const QString to = toEdit->text().trimmed();
    if (!isAddress(to)) { sendLog->appendPlainText("Recipient is not a valid EVOTE address (key id or E2 address)."); return {}; }
    if (to == key.id) { sendLog->appendPlainText("That is your own address."); return {}; }
    const QVector<Coin> cs = checkedCoins();
    if (cs.isEmpty()) { sendLog->appendPlainText("Tick at least one coin (or use \"Pick coins\")."); return {}; }
    for (const Coin &c : cs) lastSpends << makeTransfer(key, c.hash, to, c.amount, hoursSpin->value());
    return lastSpends;
}
void MainWindow::renderRedeem(const QJsonObject &r, QPlainTextEdit *log) {
    for (const QJsonValue &v : r.value("items").toArray()) {
        const QJsonObject o = v.toObject();
        log->appendPlainText(QString("%1  %2  %3%4").arg(o.value("status").toString().toUpper(), -16).arg(shortId(o.value("coin").toString(), 8))
            .arg(o.value("type").toString()).arg(o.value("err").toString().isEmpty() ? "" : "  - " + o.value("err").toString()));
    }
}
bool MainWindow::sendToServer() {
    const QStringList lines = signTransfers(); if (lines.isEmpty()) return false;
    Api api(serverUrl()); QJsonObject r;
    if (!api.call("redeem", QJsonObject{{"lines", QJsonArray::fromStringList(lines)}, {"to", toEdit->text().trimmed()}}, r)) {
        sendLog->appendPlainText("Server: " + api.lastError + " - nothing was sent. You can save a voucher instead."); return false; }
    sendLog->appendPlainText(QString("Sent: %1 weight deposited to %2").arg(qint64(r.value("to").toObject().value("weight").toDouble())).arg(shortAddr(toEdit->text().trimmed())));
    renderRedeem(r, sendLog);
    refreshCoinsFromServer();
    return qint64(r.value("to").toObject().value("weight").toDouble()) > 0;
}
QStringList MainWindow::provenanceFor(const QVector<Coin> &cs) {
    QStringList prov, need;
    for (const Coin &c : cs) need << c.hash;
    Api api(serverUrl()); QJsonObject r;
    if (api.call("history", QJsonObject{{"tokens", QJsonArray::fromStringList(need)}}, r)) {
        for (const QJsonValue &v : r.value("lines").toArray()) prov << v.toString();
        return prov;
    }
    for (const Coin &c : cs) prov += c.lines.isEmpty() ? ledger->historyOf(c.hash) : c.lines;   // offline fallback
    return prov;
}
QByteArray MainWindow::voucherJson(const QString &kind) {
    const QStringList spends = kind == "vote" ? signVotes() : signTransfers();
    if (spends.isEmpty()) return {};
    QVector<Coin> cs = checkedCoins();
    return QJsonDocument(makeVoucher(kind, key.id, kind == "vote" ? QString() : toEdit->text().trimmed(), provenanceFor(cs), spends)).toJson();
}
void MainWindow::onSaveVoucher() {
    const QByteArray v = voucherJson("transfer"); if (v.isEmpty()) return;
    const QString out = QFileDialog::getSaveFileName(this, "Save voucher", "evote-voucher.json", "EVOTE voucher (*.json)"); if (out.isEmpty()) return;
    QFile o(out); o.open(QIODevice::WriteOnly); o.write(v);
    sendLog->appendPlainText("Voucher saved (not broadcast). Deliver it once - until it is redeemed you could still sign a conflicting spend.");
}
QString MainWindow::rawtxLinkText() { const QStringList l = signTransfers(); return l.isEmpty() ? QString() : rawtxLink(serverUrl(), l); }
void MainWindow::onCopyLink() {
    const QString link = rawtxLinkText(); if (link.isEmpty()) return;
    QApplication::clipboard()->setText(link);
    sendLog->appendPlainText("#rawtx link copied - opening it on the site (or the dice site / change machine) fills the redeem box.");
}
void MainWindow::onLoadBundle() {
    const QString f = QFileDialog::getOpenFileName(this, "Export coins file", QString(), "EVOTE coins (*.json)"); if (f.isEmpty()) return;
    QFile x(f); x.open(QIODevice::ReadOnly); loadCoinsBundle(x.readAll());
}

// ---------------------------------------------------------------- ballot tab
QWidget *MainWindow::buildBallotTab() {
    auto *w = new QWidget; auto *v = new QVBoxLayout(w);
    auto *load = new QPushButton("Load ballot"); connect(load, &QPushButton::clicked, this, [this] { loadBallot(); });
    v->addWidget(load, 0, Qt::AlignLeft);
    ballotQuestion = new QLabel("No ballot loaded."); ballotQuestion->setWordWrap(true); ballotQuestion->setStyleSheet("font-size:15px;font-weight:600");
    v->addWidget(ballotQuestion);
    auto *box = new QGroupBox("Options"); optionBox = new QVBoxLayout(box); optionGroup = new QButtonGroup(this);
    v->addWidget(box);
    v->addWidget(note("Each coin ticked on the \"Coins & Send\" tab casts one ballot line with its weight. A coin used for a vote is spent permanently."));
    auto *acts = new QHBoxLayout;
    auto *sub = new QPushButton("Sign && submit votes"), *vv = new QPushButton("Save vote voucher...");
    connect(sub, &QPushButton::clicked, this, [this] { submitVotes(); });
    connect(vv, &QPushButton::clicked, this, &MainWindow::onSaveVoteVoucher);
    acts->addWidget(sub); acts->addWidget(vv); acts->addStretch(); v->addLayout(acts);
    ballotLog = new QPlainTextEdit; ballotLog->setReadOnly(true); v->addWidget(ballotLog, 1);
    auto *rb = new QGroupBox("Ballot rounds - votes that don't spend your coins"); auto *rv = new QVBoxLayout(rb);
    auto *rr = new QHBoxLayout; auto *rl = new QPushButton("Load rounds"); roundCombo = new QComboBox; roundCombo->setMinimumWidth(380);
    connect(rl, &QPushButton::clicked, this, [this] { loadRounds(); });
    connect(roundCombo, QOverload<int>::of(&QComboBox::currentIndexChanged), this, [this](int i) { chooseRound(i); });
    rr->addWidget(rl); rr->addWidget(roundCombo, 1); rv->addLayout(rr);
    roundInfo = new QLabel("Load the rounds from the server."); roundInfo->setWordWrap(true); rv->addWidget(roundInfo);
    auto *ro = new QHBoxLayout; roundOpt = new QComboBox; auto *go = new QPushButton("Vote with all my eligible coins");
    connect(go, &QPushButton::clicked, this, [this] { voteRound(roundOpt->currentText()); });
    ro->addWidget(new QLabel("Answer")); ro->addWidget(roundOpt, 1); ro->addWidget(go); rv->addLayout(ro);
    rv->addWidget(note("Every coin counts once per round and stays yours - a new round lets the same coins vote again. EVOTE rounds take EVOTE coins; a token's rounds take only that token's coins."));
    roundLog = new QPlainTextEdit; roundLog->setReadOnly(true); roundLog->setMaximumHeight(90); rv->addWidget(roundLog);
    v->addWidget(rb);
    return w;
}
bool MainWindow::loadRounds() {
    Api api(serverUrl()); QJsonObject r;
    if (!api.call("ballots", key.valid() ? QJsonObject{{"pub", key.id}} : QJsonObject{}, r)) { roundInfo->setText("Could not load the rounds: " + api.lastError); return false; }
    rounds.clear(); for (const QJsonValue &b : r.value("ballots").toArray()) rounds << b.toObject();
    const QSignalBlocker blk(roundCombo); roundCombo->clear();
    for (const QJsonObject &b : rounds) roundCombo->addItem(QString("[%1] %2 - %3").arg(b.value("closed").toBool() ? "closed" : "open", b.value("symbol").toString(), b.value("question").toString()));
    if (rounds.isEmpty()) { roundInfo->setText("No ballot rounds on this server yet."); roundOpt->clear(); return true; }
    chooseRound(0); return true;
}
static QVector<QPair<QString, qint64>> roundEligible(const QString &url, const QString &me, const QJsonObject &b) {   // (coin, weight) of mine that can still vote
    QVector<QPair<QString, qint64>> out; Api api(url); QJsonObject r;
    if (!api.call("balance", QJsonObject{{"pub", me}}, r)) return out;
    QSet<QString> done; for (const QJsonValue &c : b.value("my_coins").toArray()) done << c.toString();
    QJsonArray coins;
    if (b.value("asset").isNull() || b.value("asset").toString().isEmpty()) coins = r.value("coins").toArray();
    else for (const QJsonValue &t : r.value("tokens").toArray()) if (t.toObject().value("id").toString() == b.value("asset").toString()) coins = t.toObject().value("coins").toArray();
    for (const QJsonValue &c : coins) { const QString h = c.toObject().value("hash").toString(); if (!done.contains(h)) out << qMakePair(h, qint64(c.toObject().value("amount").toDouble())); }
    return out;
}
void MainWindow::chooseRound(int i) {
    if (i < 0 || i >= rounds.size()) return;
    const QJsonObject b = rounds[i]; const QJsonObject tally = b.value("tally").toObject();
    QStringList lines; for (const QJsonValue &o : b.value("options").toArray()) lines << QString("%1: %2").arg(o.toString()).arg(qint64(tally.value(o.toString()).toDouble()));
    const auto mine = key.valid() ? roundEligible(serverUrl(), key.id, b) : QVector<QPair<QString, qint64>>();
    qint64 w = 0; for (const auto &c : mine) w += c.second;
    roundInfo->setText(b.value("question").toString() + "\n" + lines.join("  |  ") + QString("\n%1 voter(s), %2 %3 counted. ").arg(b.value("voters").toInt()).arg(qint64(b.value("weight").toDouble())).arg(b.value("symbol").toString())
        + (b.value("closed").toBool() ? "This round is closed." : !key.valid() ? "Open your wallet to vote." : mine.isEmpty() ? "None of your coins can vote here (already voted, or no " + b.value("symbol").toString() + " coins)." : QString("%1 of your coin(s) can vote: %2 weight.").arg(mine.size()).arg(w)));
    roundOpt->clear(); for (const QJsonValue &o : b.value("options").toArray()) roundOpt->addItem(o.toString());
}
int MainWindow::voteRound(const QString &option) {
    const int i = roundCombo->currentIndex(); if (i < 0 || i >= rounds.size()) return 0;
    if (!needKey(roundLog)) return 0;
    const QJsonObject b = rounds[i];
    if (b.value("closed").toBool()) { roundLog->appendPlainText("This round is closed."); return 0; }
    const auto mine = roundEligible(serverUrl(), key.id, b);
    if (mine.isEmpty()) { roundLog->appendPlainText("None of your coins can vote in this round."); return 0; }
    QJsonArray lines; for (const auto &c : mine) lines << makeLine(key, "SIGNED_BVOTE", {b.value("id").toString(), QString::fromLatin1(option.toUtf8().toBase64()), c.first});
    Api api(serverUrl()); QJsonObject r;
    if (!api.call("push", QJsonObject{{"lines", lines}}, r)) { roundLog->appendPlainText("Server: " + api.lastError); return 0; }
    const int ok = r.value("accepted").toArray().size(); const QJsonArray rej = r.value("rejected").toArray();
    roundLog->appendPlainText(QString("%1 vote(s) for \"%2\" counted%3. Your coins are not spent.").arg(ok).arg(option).arg(rej.isEmpty() ? QString() : " - refused: " + rej.first().toObject().value("err").toString()));
    const QString id = b.value("id").toString(); loadRounds();
    for (int k = 0; k < rounds.size(); k++) if (rounds[k].value("id").toString() == id) { roundCombo->setCurrentIndex(k); chooseRound(k); }
    return ok;
}
bool MainWindow::loadBallot() {
    Api api(serverUrl()); QJsonObject r; QString from = "the server";
    if (api.call("boot", {}, r)) ballot = r.value("ballot").toObject();
    else if (ledger->syncedAt().isValid()) { ballot = ledger->ballot(); from = "the offline ledger"; }
    else { ballotQuestion->setText("Server unreachable and no offline ledger: " + api.lastError); return false; }
    ballotQuestion->setText(ballot.value("question").toString() + (ballot.value("closed").toBool() ? "  (CLOSED)" : "") + "\n(from " + from + ")");
    for (QAbstractButton *b : optionGroup->buttons()) { optionGroup->removeButton(b); delete b; }
    for (const QJsonValue &o : ballot.value("options").toArray()) {
        auto *rb = new QRadioButton(o.toString()); optionGroup->addButton(rb); optionBox->addWidget(rb);
        connect(rb, &QRadioButton::toggled, this, [this, rb](bool on) { if (on) option = rb->text(); });
    }
    option.clear();
    return true;
}
void MainWindow::chooseOption(const QString &o) { for (QAbstractButton *b : optionGroup->buttons()) if (b->text() == o) b->setChecked(true); option = o; }
QStringList MainWindow::signVotes() {
    lastSpends.clear();
    if (!needKey(ballotLog)) return {};
    if (ballot.value("closed").toBool()) { ballotLog->appendPlainText("The ballot is closed."); return {}; }
    if (option.isEmpty()) { ballotLog->appendPlainText("Pick an option."); return {}; }
    const QVector<Coin> cs = checkedCoins();
    if (cs.isEmpty()) { ballotLog->appendPlainText("Tick the coins to vote with on the \"Coins & Send\" tab."); return {}; }
    for (const Coin &c : cs) lastSpends << makeVote(key, c.hash, option);
    return lastSpends;
}
bool MainWindow::submitVotes() {
    const QStringList lines = signVotes(); if (lines.isEmpty()) return false;
    Api api(serverUrl()); QJsonObject r;
    if (!api.call("redeem", QJsonObject{{"lines", QJsonArray::fromStringList(lines)}}, r)) { ballotLog->appendPlainText("Server: " + api.lastError + " - nothing was sent."); return false; }
    int voted = 0; for (const QJsonValue &v : r.value("items").toArray()) voted += v.toObject().value("status").toString() == "voted";
    ballotLog->appendPlainText(QString("%1 of %2 vote line(s) counted for \"%3\".").arg(voted).arg(lines.size()).arg(option));
    renderRedeem(r, ballotLog);
    refreshCoinsFromServer();
    return voted == lines.size();
}
void MainWindow::onSaveVoteVoucher() {
    const QByteArray v = voucherJson("vote"); if (v.isEmpty()) return;
    const QString out = QFileDialog::getSaveFileName(this, "Save vote voucher", "evote-vote-voucher.json", "EVOTE voucher (*.json)"); if (out.isEmpty()) return;
    QFile o(out); o.open(QIODevice::WriteOnly); o.write(v); ballotLog->appendPlainText("Vote voucher saved (not submitted).");
}

// ---------------------------------------------------------------- offline ledger tab
QWidget *MainWindow::buildLedgerTab() {
    auto *w = new QWidget; auto *v = new QVBoxLayout(w);
    auto *g = new QGroupBox("Offline ledger (optional)"); auto *gv = new QVBoxLayout(g);
    ledgerAge = new QLabel; ledgerAge->setWordWrap(true); gv->addWidget(ledgerAge);
    auto *row = new QHBoxLayout; syncBtn = new QPushButton("Download / update ledger"); cancelBtn = new QPushButton("Cancel"); cancelBtn->setEnabled(false);
    auto *resetBtn = new QPushButton("Reset");
    syncBar = new QProgressBar; syncBar->setRange(0, 100); syncBar->setValue(0);
    connect(syncBtn, &QPushButton::clicked, this, [this] { syncLedger(); });
    connect(cancelBtn, &QPushButton::clicked, this, [this] { cancelSync = true; });
    connect(resetBtn, &QPushButton::clicked, this, [this] {
        if (QMessageBox::question(this, "Reset", "Forget the offline ledger and the meet list?") == QMessageBox::Yes) { ledger->reset(); updateLedgerLabel(); } });
    row->addWidget(syncBtn); row->addWidget(cancelBtn); row->addWidget(syncBar, 1); row->addWidget(resetBtn);
    gv->addLayout(row);
    gv->addWidget(note("Starts from the server's signed checkpoint and then fetches newer lines in chunks; every signature is checked. Cancel any time - the next press continues where it stopped."));
    v->addWidget(g);
    auto *vg = new QGroupBox("Verify a voucher (works offline)"); auto *vv = new QVBoxLayout(vg);
    voucherInput = new QPlainTextEdit; voucherInput->setPlaceholderText("Paste a voucher, signed lines or a #rawtx link - or load the file"); voucherInput->setMaximumHeight(90);
    vv->addWidget(voucherInput);
    auto *vr = new QHBoxLayout; auto *lf = new QPushButton("Load file..."), *vb = new QPushButton("Verify voucher");
    rememberBox = new QCheckBox("Remember for this meet (flags the same coin shown twice)"); rememberBox->setChecked(true);
    auto *clr = new QPushButton("Clear meet list");
    connect(lf, &QPushButton::clicked, this, &MainWindow::onLoadVoucherFile);
    connect(vb, &QPushButton::clicked, this, [this] { verifyText(voucherInput->toPlainText()); });
    connect(clr, &QPushButton::clicked, this, &MainWindow::clearMeet);
    vr->addWidget(lf); vr->addWidget(vb); vr->addWidget(rememberBox); vr->addStretch(); vr->addWidget(clr);
    vv->addLayout(vr);
    verifyTable = new QTableWidget(0, 5); verifyTable->setHorizontalHeaderLabels({"Result", "Kind", "Coin", "Weight", "Details"});
    verifyTable->horizontalHeader()->setSectionResizeMode(4, QHeaderView::Stretch); verifyTable->verticalHeader()->hide();
    verifyTable->setEditTriggers(QAbstractItemView::NoEditTriggers); verifyTable->setWordWrap(true);
    vv->addWidget(verifyTable, 1);
    verifySummary = new QLabel; verifySummary->setWordWrap(true); vv->addWidget(verifySummary);
    v->addWidget(vg, 1);
    return w;
}
void MainWindow::updateLedgerLabel() {
    ledgerAge->setText(ledger->ageText() + QString("  Meet list: %1 coin(s) checked.").arg(ledger->seenCount()));
}
bool MainWindow::syncLedger() {
    Api api(serverUrl()); QString msg; cancelSync = false;
    syncBtn->setEnabled(false); cancelBtn->setEnabled(true);
    const bool ok = ledger->sync(api, [this](qint64 done, qint64 total) {
        syncBar->setValue(total > 0 ? int(qMin<qint64>(100, done * 100 / total)) : 0);
        syncBar->setFormat(QString("%1 / %2 lines").arg(done).arg(total));
        QApplication::processEvents();
        return !cancelSync;
    }, msg);
    syncBtn->setEnabled(true); cancelBtn->setEnabled(false);
    updateLedgerLabel();
    ledgerAge->setText(msg + "\n" + ledgerAge->text());
    return ok;
}
void MainWindow::verifyText(const QString &text) {
    QStringList all, spends; QString err;
    verifyTable->setRowCount(0);
    if (!readTransactions(text, all, spends, err)) { verifySummary->setText("Could not read it: " + err); return; }
    if (spends.isEmpty()) { verifySummary->setText("No transfer or vote lines found."); return; }
    const VerifyReport rep = ledger->verify(all, spends, rememberBox->isChecked());
    verifyTable->setRowCount(rep.items.size());
    for (int i = 0; i < rep.items.size(); i++) {
        const VerifyItem &it = rep.items[i];
        const char *word = it.state == VerifyItem::Valid ? "VALID" : it.state == VerifyItem::ValidByHistory ? "VALID*" : it.state == VerifyItem::Warning ? "SEEN" : "REJECT";
        auto *r = new QTableWidgetItem(word);
        r->setBackground(it.state == VerifyItem::Valid ? QColor("#c8f7c5") : it.state == VerifyItem::ValidByHistory ? QColor("#fff1b8") : it.state == VerifyItem::Warning ? QColor("#ffe0b2") : QColor("#ffcdd2"));
        verifyTable->setItem(i, 0, r);
        verifyTable->setItem(i, 1, new QTableWidgetItem(it.kind == "vote" ? "vote: " + it.option : "to " + shortAddr(it.to)));
        verifyTable->setItem(i, 2, new QTableWidgetItem(shortId(it.coin, 8)));
        verifyTable->setItem(i, 3, new QTableWidgetItem(it.amount ? QString::number(it.amount) + (it.symbol.isEmpty() ? QString() : " " + it.symbol) : "-"));
        auto *d = new QTableWidgetItem(it.message); d->setToolTip(it.message);
        verifyTable->setItem(i, 4, d);
    }
    for (int c = 0; c < 4; c++) verifyTable->resizeColumnToContents(c);
    verifyTable->horizontalHeader()->setSectionResizeMode(4, QHeaderView::Stretch);
    verifyTable->resizeRowsToContents();
    QStringList sum;
    for (auto it = rep.validWeightTo.constBegin(); it != rep.validWeightTo.constEnd(); ++it)
        sum << QString("%1 weight %2").arg(it.value()).arg(it.key().startsWith("vote:") ? "for " + it.key().mid(6) : "to " + shortAddr(it.key()));
    for (auto it = rep.validTokensTo.constBegin(); it != rep.validTokensTo.constEnd(); ++it)     // token units, never EVOTE weight
        sum << QString("%1 %2 to %3").arg(it.value()).arg(it.key().section('|', 0, 0)).arg(shortAddr(it.key().section('|', 1)));
    verifySummary->setText((sum.isEmpty() ? QString("Nothing in this voucher checks out.") : "Checks out: " + sum.join(", ") + ".") + "\n" + rep.ledgerAge);
    updateLedgerLabel();
}
void MainWindow::clearMeet() { ledger->clearSeen(); updateLedgerLabel(); }
void MainWindow::onLoadVoucherFile() {
    const QString f = QFileDialog::getOpenFileName(this, "Voucher", QString(), "Vouchers (*.json *.txt)"); if (f.isEmpty()) return;
    QFile x(f); x.open(QIODevice::ReadOnly); voucherInput->setPlainText(QString::fromUtf8(x.readAll()));
}

// ---------------------------------------------------------------- user tokens
static evote::Asset assetFromJson(const QJsonObject &o) {
    evote::Asset a; a.id = o.value("id").toString(); a.symbol = o.value("symbol").toString(); a.name = o.value("name").toString();
    a.creator = o.value("creator").toString(); a.cap = qint64(o.value("cap").toDouble()); a.minted = qint64(o.value("minted").toDouble());
    a.feeMode = o.value("fee_mode").toString(); a.frozen = o.value("frozen").toBool(); a.ts = qint64(o.value("ts").toDouble());
    return a;
}
QWidget *MainWindow::buildTokensTab() {
    auto *w = new QWidget; auto *v = new QVBoxLayout(w);
    auto *src = new QHBoxLayout;
    auto *b1 = new QPushButton("Refresh from server"), *b2 = new QPushButton("Use offline ledger");
    connect(b1, &QPushButton::clicked, this, [this] { refreshTokens(); });
    connect(b2, &QPushButton::clicked, this, [this] { useOfflineLedgerTokens(); });
    src->addWidget(b1); src->addWidget(b2); src->addStretch(); v->addLayout(src);
    v->addWidget(new QLabel("<b>My tokens</b> - user tokens on the shared ledger. They move with this wallet but are never EVOTE weight and can't vote."));
    tokenTable = new QTableWidget(0, 4); tokenTable->setObjectName("tokenTable");
    tokenTable->setHorizontalHeaderLabels({"Token", "Name", "Balance", "Coins"});
    tokenTable->horizontalHeader()->setSectionResizeMode(1, QHeaderView::Stretch); tokenTable->verticalHeader()->hide();
    tokenTable->setEditTriggers(QAbstractItemView::NoEditTriggers); tokenTable->setSelectionBehavior(QAbstractItemView::SelectRows);
    tokenTable->setSelectionMode(QAbstractItemView::SingleSelection);
    v->addWidget(tokenTable, 1);
    tokensStatus = new QLabel("Open a wallet, then refresh."); tokensStatus->setWordWrap(true); v->addWidget(tokensStatus);
    auto *send = new QFormLayout; tokTo = new QLineEdit; tokTo->setPlaceholderText("recipient address"); tokAmount = new QSpinBox; tokAmount->setRange(1, 1000000000);
    send->addRow("Send selected token to", tokTo); send->addRow("Amount", tokAmount); v->addLayout(send);
    auto *sb = new QPushButton("Send (picks whole coins that add up exactly)");
    connect(sb, &QPushButton::clicked, this, [this] {
        const int row = tokenTable->currentRow();
        if (row < 0 || row >= myTokens.size()) { tokenLog->appendPlainText("Select one of your tokens in the table first."); return; }
        sendTokens(myTokens[row].id, tokAmount->value(), tokTo->text().trimmed());
    });
    v->addWidget(sb);
    auto *carryBox = new QGroupBox("Tokens this wallet carries in its offline ledger");
    auto *cv = new QVBoxLayout(carryBox);
    carryAllRb = new QRadioButton("All tokens"); carrySomeRb = new QRadioButton("Only the ticked tokens (smaller download - EVOTE is always included)");
    cv->addWidget(carryAllRb); cv->addWidget(carrySomeRb);
    carryTable = new QTableWidget(0, 3); carryTable->setObjectName("carryTable"); carryTable->setHorizontalHeaderLabels({"", "Token", "Supply"});
    carryTable->horizontalHeader()->setSectionResizeMode(1, QHeaderView::Stretch); carryTable->verticalHeader()->hide();
    carryTable->setEditTriggers(QAbstractItemView::NoEditTriggers); carryTable->setMaximumHeight(150);
    cv->addWidget(carryTable);
    auto *ab = new QPushButton("Apply (the offline ledger rebuilds on the next download)");
    connect(ab, &QPushButton::clicked, this, [this] {
        QStringList ids; for (int i = 0; i < carryTable->rowCount() && i < tokenList.size(); i++) if (carryTable->item(i, 0)->checkState() == Qt::Checked) ids << tokenList[i].id;
        applyCarry(carryAllRb->isChecked(), ids);
    });
    cv->addWidget(ab);
    v->addWidget(carryBox);
    tokenLog = new QPlainTextEdit; tokenLog->setReadOnly(true); tokenLog->setMaximumHeight(110); v->addWidget(tokenLog);
    (ledger->carryAll() ? carryAllRb : carrySomeRb)->setChecked(true);
    return w;
}
void MainWindow::showTokens(const QString &source) {
    const int n = myTokens.size() + e2Tokens.size();
    tokenTable->setRowCount(n);
    for (int i = 0; i < n; i++) {
        const bool e2 = i >= myTokens.size(); const evote::TokenBalance &b = e2 ? e2Tokens[i - myTokens.size()] : myTokens[i];
        tokenTable->setItem(i, 0, new QTableWidgetItem(b.symbol + (b.frozen ? " (frozen)" : "")));
        tokenTable->setItem(i, 1, new QTableWidgetItem(b.name + (e2 ? "  - at your E2 address (move it with the website)" : "")));
        tokenTable->setItem(i, 2, new QTableWidgetItem(QString::number(b.amount)));
        tokenTable->setItem(i, 3, new QTableWidgetItem(QString::number(b.coins.size())));
    }
    if (!myTokens.isEmpty() && tokenTable->currentRow() < 0) tokenTable->selectRow(0);
    tokensStatus->setText(QString("%1 token(s) at your address%2 - from %3.").arg(myTokens.size())
        .arg(e2Tokens.isEmpty() ? QString() : QString(", %1 at your E2 address").arg(e2Tokens.size())).arg(source));
    showCarryList();
}
void MainWindow::showCarryList() {
    const QStringList carried = ledger->carried();
    carryTable->setRowCount(tokenList.size());
    for (int i = 0; i < tokenList.size(); i++) {
        auto *c = new QTableWidgetItem; c->setFlags(Qt::ItemIsUserCheckable | Qt::ItemIsEnabled);
        c->setCheckState(carried.contains(tokenList[i].id) ? Qt::Checked : Qt::Unchecked); carryTable->setItem(i, 0, c);
        carryTable->setItem(i, 1, new QTableWidgetItem(tokenList[i].symbol + " - " + tokenList[i].name));
        carryTable->setItem(i, 2, new QTableWidgetItem(QString("%1 / %2").arg(tokenList[i].minted).arg(tokenList[i].cap)));
    }
    carryTable->resizeColumnToContents(0); carryTable->resizeColumnToContents(2);
}
static QVector<evote::TokenBalance> tokensFromBalance(const QJsonObject &r, const QString &owner, const QVector<evote::Asset> &list) {
    QVector<evote::TokenBalance> out;
    for (const QJsonValue &tv : r.value("tokens").toArray()) {
        const QJsonObject t = tv.toObject(); evote::TokenBalance b;
        b.id = t.value("id").toString(); b.symbol = t.value("symbol").toString(); b.amount = qint64(t.value("amount").toDouble());
        for (const evote::Asset &a : list) if (a.id == b.id) { b.name = a.name; b.frozen = a.frozen; }
        for (const QJsonValue &cv : t.value("coins").toArray()) { evote::Coin c; c.hash = cv.toObject().value("hash").toString(); c.amount = qint64(cv.toObject().value("amount").toDouble()); c.owner = owner; b.coins << c; }
        out << b;
    }
    return out;
}
bool MainWindow::refreshTokens() {
    if (!needKey(tokenLog)) return false;
    Api api(serverUrl()); QJsonObject reg, r;
    if (!api.call("assets", {}, reg)) { tokensStatus->setText("Server: " + api.lastError + " (offline? use the offline ledger)"); return false; }
    tokenList.clear(); for (const QJsonValue &v : reg.value("tokens").toArray()) tokenList << assetFromJson(v.toObject());
    std::sort(tokenList.begin(), tokenList.end(), [](const evote::Asset &a, const evote::Asset &b) { return a.symbol < b.symbol; });
    if (!api.call("balance", QJsonObject{{"pub", key.id}}, r)) { tokensStatus->setText("Server: " + api.lastError); return false; }
    myTokens = tokensFromBalance(r, key.id, tokenList);
    e2Tokens.clear();
    if (!addr2.isEmpty()) { QJsonObject r2; if (api.call("balance", QJsonObject{{"pub", addr2}}, r2)) e2Tokens = tokensFromBalance(r2, addr2, tokenList); }
    showTokens("the server");
    return true;
}
bool MainWindow::useOfflineLedgerTokens() {
    if (!needKey(tokenLog)) return false;
    if (!ledger->syncedAt().isValid()) { tokensStatus->setText("No offline ledger yet - download it on the last tab while online."); return false; }
    tokenList = ledger->assets(); myTokens = ledger->tokensOf(key.id);
    e2Tokens = addr2.isEmpty() ? QVector<evote::TokenBalance>() : ledger->tokensOf(addr2);
    showTokens("the offline ledger (" + ledger->syncedAt().toString("yyyy-MM-dd HH:mm") + (ledger->carryAll() ? QString() : ", carried tokens only") + ")");
    return true;
}
QStringList MainWindow::sendTokens(const QString &tokenId, qint64 amount, const QString &to) {
    if (!needKey(tokenLog)) return {};
    const evote::TokenBalance *b = nullptr; for (const evote::TokenBalance &x : myTokens) if (x.id == tokenId) b = &x;
    if (!b) { tokenLog->appendPlainText("You hold none of that token at your address."); return {}; }
    if (b->frozen) { tokenLog->appendPlainText(b->symbol + " is frozen by the admin - it can't be sent right now."); return {}; }
    if (!isAddress(to)) { tokenLog->appendPlainText("Recipient is not a valid EVOTE address (key id or E2 address)."); return {}; }
    if (to == key.id) { tokenLog->appendPlainText("That is your own address."); return {}; }
    QVector<qint64> a; for (const evote::Coin &c : b->coins) a << c.amount;
    qint64 lo = 0, hi = 0; const QVector<int> pick = pickByWeight(a, amount, &lo, &hi);
    if (pick.isEmpty()) { tokenLog->appendPlainText(QString("No set of your %1 coins adds up to exactly %2 (coins can't be split). Closest: %3%4")
        .arg(b->symbol).arg(amount).arg(lo ? QString::number(lo) : "-").arg(hi ? QString(" or %1").arg(hi) : "")); return {}; }
    QStringList lines; for (int i : pick) lines << makeTransfer(key, b->coins[i].hash, to, b->coins[i].amount, 24);
    Api api(serverUrl()); QJsonObject r;
    if (!api.call("push", QJsonObject{{"lines", QJsonArray::fromStringList(lines)}}, r)) { tokenLog->appendPlainText("Server: " + api.lastError + " - nothing was sent."); return lines; }
    QSet<QString> acc; for (const QJsonValue &v : r.value("accepted").toArray()) acc << v.toString();
    int ok = 0; for (const QString &l : lines) if (acc.contains(sha256Hex(l.toUtf8()))) ok++;
    QString why; for (const QJsonValue &v : r.value("rejected").toArray()) why = v.toObject().value("err").toString();
    tokenLog->appendPlainText(ok == lines.size() ? QString("Sent %1 %2 (%3 coin(s)) to %4.").arg(amount).arg(b->symbol).arg(ok).arg(shortAddr(to))
                                                 : QString("Only %1 of %2 coin(s) were accepted: %3").arg(ok).arg(lines.size()).arg(why));
    refreshTokens();
    return lines;
}
void MainWindow::applyCarry(bool all, const QStringList &ids) {
    ledger->setCarry(all, ids);
    (all ? carryAllRb : carrySomeRb)->setChecked(true);
    showCarryList(); updateLedgerLabel();
    tokenLog->appendPlainText(all ? QString("The offline ledger carries all tokens.") : QString("The offline ledger carries EVOTE + %1 token(s). Press \"Download / update ledger\" to rebuild it.").arg(ids.size()));
}
