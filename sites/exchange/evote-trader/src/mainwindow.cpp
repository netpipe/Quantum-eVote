#include "mainwindow.h"
#include "chartview.h"
#include <QApplication>
#include <QVBoxLayout>
#include <QHBoxLayout>
#include <QFormLayout>
#include <QGridLayout>
#include <QSplitter>
#include <QLineEdit>
#include <QCheckBox>
#include <QPushButton>
#include <QLabel>
#include <QComboBox>
#include <QTableWidget>
#include <QHeaderView>
#include <QPlainTextEdit>
#include <QDoubleSpinBox>
#include <QSpinBox>
#include <QTabWidget>
#include <QTimer>
#include <QSettings>
#include <QDateTime>
#include <QFile>
#include <QFileDialog>
#include <QFileInfo>
#include <QToolTip>
#include <QStatusBar>
#include <QJsonValue>
#include <QNetworkAccessManager>
#include <QNetworkReply>
#include <QNetworkRequest>
#include <QHostInfo>
#include <QHostAddress>
#include <QUrl>
#include <QtCharts/QCandlestickSeries>
#include <QtCharts/QCandlestickSet>
#include <QtCharts/QLineSeries>
#include <QPen>
#include <cmath>
#include <memory>

static QString fmtNum(double v, int maxDec = 8) {
    QString s = QString::number(v, 'f', maxDec);
    if (s.contains('.')) { while (s.endsWith('0')) s.chop(1); if (s.endsWith('.')) s.chop(1); }
    return s == "-0" ? "0" : s;
}
static QTableWidgetItem *cell(const QString &t, const QColor &c = QColor(), Qt::Alignment a = Qt::AlignRight | Qt::AlignVCenter) {
    auto *it = new QTableWidgetItem(t);
    it->setTextAlignment(a);
    if (c.isValid()) it->setForeground(c);
    it->setFlags(it->flags() & ~Qt::ItemIsEditable);
    return it;
}
static QTableWidget *table(const QStringList &headers) {
    auto *t = new QTableWidget(0, headers.size());
    t->setHorizontalHeaderLabels(headers);
    t->verticalHeader()->hide();
    t->setSelectionBehavior(QAbstractItemView::SelectRows);
    t->setEditTriggers(QAbstractItemView::NoEditTriggers);
    t->horizontalHeader()->setSectionResizeMode(QHeaderView::Stretch);
    t->setShowGrid(false);
    return t;
}
static const QColor UP("#16c784"), DOWN("#ea3943"), MUT("#8b97b4");

MainWindow::MainWindow(QWidget *parent) : QMainWindow(parent), api(this) {
    setWindowTitle("EVOTE Trader");
    bot = new TradeBot(this, this);
    fetchNet = new QNetworkAccessManager(this);

    chart = new QChart();
    chart->setAnimationOptions(QChart::NoAnimation);
    chart->legend()->hide();
    chart->setTheme(QChart::ChartThemeDark);
    chartView = new ChartView(chart);
    chartView->setObjectName("chartView");

    // ---- left: markets
    marketTable = table({"Market", "Last", "24h"});
    marketTable->setObjectName("marketTable");
    marketTable->setMinimumWidth(240);
    marketTable->horizontalHeader()->setSectionResizeMode(0, QHeaderView::ResizeToContents);
    connect(marketTable, &QTableWidget::itemSelectionChanged, this, &MainWindow::onMarketSelected);

    // ---- center: chart
    tfCombo = new QComboBox; tfCombo->setObjectName("tfCombo");
    for (auto p : QList<QPair<QString, int>>{{"1m", 60}, {"5m", 300}, {"15m", 900}, {"1h", 3600}, {"4h", 14400}, {"1d", 86400}}) tfCombo->addItem(p.first, p.second);
    typeCombo = new QComboBox; typeCombo->setObjectName("typeCombo");
    typeCombo->addItem("Candlestick", "candle"); typeCombo->addItem("Line", "line");
    auto *zin = new QPushButton("+"), *zout = new QPushButton("-"), *zreset = new QPushButton("Reset Zoom");
    zin->setFixedWidth(36); zout->setFixedWidth(36);
    tickerLabel = new QLabel; tickerLabel->setObjectName("tickerLabel");
    auto *chartBox = new QWidget; auto *cv = new QVBoxLayout(chartBox); cv->setContentsMargins(0, 0, 0, 0);
    auto *ctl = new QHBoxLayout;
    ctl->addWidget(tickerLabel, 1); ctl->addWidget(new QLabel("Time frame")); ctl->addWidget(tfCombo);
    ctl->addWidget(new QLabel("Chart")); ctl->addWidget(typeCombo); ctl->addWidget(zin); ctl->addWidget(zout); ctl->addWidget(zreset);
    cv->addLayout(ctl); cv->addWidget(chartView, 1);
    connect(zin, &QPushButton::clicked, this, [this]() { chart->zoom(1.2); keepView = true; });
    connect(zout, &QPushButton::clicked, this, [this]() { chart->zoom(1 / 1.2); keepView = true; });
    connect(zreset, &QPushButton::clicked, this, [this]() { keepView = false; if (!lastCandles.isEmpty()) drawChart(lastCandles.first()); });
    connect(chartView, &ChartView::resetZoomRequested, zreset, &QPushButton::click);
    connect(chartView, &ChartView::viewMovedByUser, this, [this]() { keepView = true; });
    connect(tfCombo, QOverload<int>::of(&QComboBox::currentIndexChanged), this, [this]() { keepView = false; QSettings().setValue("tf", tfCombo->currentIndex()); refresh(); });
    connect(typeCombo, QOverload<int>::of(&QComboBox::currentIndexChanged), this, [this]() { keepView = false; QSettings().setValue("chartType", typeCombo->currentIndex()); if (!lastCandles.isEmpty()) drawChart(lastCandles.first()); });
    connect(chartView, &ChartView::hoverMoved, this, [this](const QPointF &v, const QPoint &g) {
        if (lastCandles.isEmpty()) return;
        const QJsonArray C = lastCandles.first(); int best = -1; double bd = 1e300;
        for (int i = 0; i < C.size(); ++i) { double d = std::fabs(C[i].toArray()[0].toDouble() * 1000 - v.x()); if (d < bd) { bd = d; best = i; } }
        if (best < 0) return;
        const QJsonArray c = C[best].toArray();
        QString t = QDateTime::fromSecsSinceEpoch((qint64)c[0].toDouble()).toString("yyyy-MM-dd hh:mm");
        QString tip = QString("<b>%1</b><br>Open: %2<br>High: %3<br>Low: %4<br>Close: %5<br>Volume: %6")
            .arg(t, fmtNum(c[1].toDouble()), fmtNum(c[2].toDouble()), fmtNum(c[3].toDouble()), fmtNum(c[4].toDouble()), fmtNum(c[5].toDouble(), 2));
        QToolTip::showText(g, tip, this);
        statusBar()->showMessage(QString("%1 | O:%2 H:%3 L:%4 C:%5 V:%6").arg(t, fmtNum(c[1].toDouble()), fmtNum(c[2].toDouble()), fmtNum(c[3].toDouble()), fmtNum(c[4].toDouble()), fmtNum(c[5].toDouble(), 2)));
    });

    // ---- right: order book + trades
    bookTable = table({"Price", "Amount", "Total"}); bookTable->setObjectName("bookTable");
    tradesTable = table({"Price", "Amount", "Time"}); tradesTable->setObjectName("tradesTable");
    connect(bookTable, &QTableWidget::cellClicked, this, [this](int r, int) {
        auto *it = bookTable->item(r, 0); if (it && !it->text().isEmpty() && it->data(Qt::UserRole).isValid()) { priceEdit->setText(it->text()); updateTotal(); }
    });
    auto *right = new QWidget; auto *rv = new QVBoxLayout(right); rv->setContentsMargins(0, 0, 0, 0);
    rv->addWidget(new QLabel("<b>Order book</b>")); rv->addWidget(bookTable, 3);
    rv->addWidget(new QLabel("<b>Recent trades</b>")); rv->addWidget(tradesTable, 2);
    right->setMinimumWidth(260);

    auto *split = new QSplitter(Qt::Horizontal);
    split->addWidget(marketTable); split->addWidget(chartBox); split->addWidget(right);
    split->setStretchFactor(1, 1);
    split->setSizes({230, 760, 300});

    // ---- bottom tabs
    tabs = new QTabWidget; tabs->setObjectName("tabs");
    tabs->addTab(buildTradeTab(), "Trade");
    ordersTable = table({"ID", "Market", "Side", "Price", "Amount", "Filled", "Status"}); ordersTable->setObjectName("ordersTable");
    auto *ow = new QWidget; auto *ol = new QVBoxLayout(ow);
    auto *cancelBtn = new QPushButton("Cancel selected order"); cancelBtn->setObjectName("cancelBtn");
    connect(cancelBtn, &QPushButton::clicked, this, &MainWindow::cancelSelected);
    ol->addWidget(ordersTable); ol->addWidget(cancelBtn, 0, Qt::AlignLeft);
    tabs->addTab(ow, "Open orders");
    balTable = table({"Asset", "Available", "Reserved"}); balTable->setObjectName("balTable");
    tabs->addTab(balTable, "Balances");
    myTradesTable = table({"Time", "Market", "Side", "Price", "Amount", "Total (EVOTE)"}); myTradesTable->setObjectName("myTradesTable");
    tabs->addTab(myTradesTable, "My trades");
    tabs->addTab(buildBotTab(), "Bot");

    auto *vsplit = new QSplitter(Qt::Vertical);
    vsplit->addWidget(split); vsplit->addWidget(tabs);
    vsplit->setStretchFactor(0, 3); vsplit->setStretchFactor(1, 2);

    auto *central = new QWidget; auto *root = new QVBoxLayout(central);
    root->addWidget(buildTop()); root->addWidget(vsplit, 1);
    setCentralWidget(central);
    statusBar()->showMessage("Enter the exchange URL (and an API key to trade), then Connect.");

    QSettings s;
    tfCombo->setCurrentIndex(s.value("tf", 1).toInt());
    typeCombo->setCurrentIndex(s.value("chartType", 0).toInt());
    timer = new QTimer(this);
    timer->setInterval(5000);
    connect(timer, &QTimer::timeout, this, &MainWindow::refresh);
    resize(1360, 860);
}

MainWindow::~MainWindow() { ++botGen; bot->stop(); }

QWidget *MainWindow::buildTop() {
    QSettings s;
    auto *w = new QWidget; auto *h = new QHBoxLayout(w); h->setContentsMargins(0, 0, 0, 0);
    urlEdit = new QLineEdit(s.value("url").toString()); urlEdit->setObjectName("urlEdit");
    urlEdit->setPlaceholderText("https://your-site/exchange/index.php");
    keyEdit = new QLineEdit(s.value("key").toString()); keyEdit->setObjectName("keyEdit");
    keyEdit->setEchoMode(QLineEdit::Password); keyEdit->setPlaceholderText("API key (Wallet page) - empty = market data only");
    rememberKey = new QCheckBox("Remember key"); rememberKey->setChecked(!s.value("key").toString().isEmpty());
    rememberKey->setToolTip("Saves the API key in this computer's settings. Leave off on shared computers.");
    auto *btn = new QPushButton("Connect"); btn->setObjectName("connectBtn");
    connLabel = new QLabel("Not connected"); connLabel->setObjectName("connLabel");
    h->addWidget(new QLabel("Exchange")); h->addWidget(urlEdit, 3); h->addWidget(new QLabel("API key")); h->addWidget(keyEdit, 2);
    h->addWidget(rememberKey); h->addWidget(btn); h->addWidget(connLabel, 2);
    connect(btn, &QPushButton::clicked, this, &MainWindow::doConnect);
    connect(keyEdit, &QLineEdit::returnPressed, this, &MainWindow::doConnect);
    return w;
}

QWidget *MainWindow::buildTradeTab() {
    auto *w = new QWidget; auto *g = new QGridLayout(w);
    sideCombo = new QComboBox; sideCombo->setObjectName("sideCombo"); sideCombo->addItem("Buy", "buy"); sideCombo->addItem("Sell", "sell");
    priceEdit = new QLineEdit; priceEdit->setObjectName("priceEdit"); priceEdit->setPlaceholderText("price in EVOTE");
    amountEdit = new QLineEdit; amountEdit->setObjectName("amountEdit"); amountEdit->setPlaceholderText("amount of coins");
    totalLabel = new QLabel("Total: 0 EVOTE"); availLabel = new QLabel; availLabel->setObjectName("availLabel");
    placeBtn = new QPushButton("Place order"); placeBtn->setObjectName("placeBtn");
    g->addWidget(new QLabel("Side"), 0, 0); g->addWidget(sideCombo, 0, 1);
    g->addWidget(new QLabel("Price (EVOTE)"), 1, 0); g->addWidget(priceEdit, 1, 1);
    g->addWidget(new QLabel("Amount"), 2, 0); g->addWidget(amountEdit, 2, 1);
    auto *pcts = new QHBoxLayout;
    for (int p : {25, 50, 75, 100}) {
        auto *b = new QPushButton(p == 100 ? "Max" : QString::number(p) + "%"); b->setObjectName(QString("pct%1").arg(p));
        connect(b, &QPushButton::clicked, this, [this, p]() {
            const double price = priceEdit->text().toDouble(); const QString sym = selectedSymbol();
            double amt = sideCombo->currentData() == "buy" ? (price > 0 ? balances.value("EVOTE") * p / 100.0 / price : 0) : balances.value(sym) * p / 100.0;
            amountEdit->setText(fmtNum(std::floor(amt * 1e8) / 1e8)); updateTotal();
        });
        pcts->addWidget(b);
    }
    g->addLayout(pcts, 3, 1);
    g->addWidget(totalLabel, 4, 1); g->addWidget(availLabel, 5, 1); g->addWidget(placeBtn, 6, 1);
    g->setColumnStretch(2, 1);
    connect(priceEdit, &QLineEdit::textChanged, this, &MainWindow::updateTotal);
    connect(amountEdit, &QLineEdit::textChanged, this, &MainWindow::updateTotal);
    connect(sideCombo, QOverload<int>::of(&QComboBox::currentIndexChanged), this, &MainWindow::updateTotal);
    connect(placeBtn, &QPushButton::clicked, this, &MainWindow::placeFromForm);
    return w;
}

QWidget *MainWindow::buildBotTab() {
    QSettings s;
    auto *w = new QWidget; auto *v = new QVBoxLayout(w);
    auto *row = new QHBoxLayout;
    botEnable = new QCheckBox("Enable bot"); botEnable->setObjectName("botEnable");
    botDryRun = new QCheckBox("Dry run (log orders, don't send)"); botDryRun->setObjectName("botDryRun"); botDryRun->setChecked(s.value("botDryRun", true).toBool());
    botMaxOrder = new QDoubleSpinBox; botMaxOrder->setObjectName("botMaxOrder"); botMaxOrder->setRange(0, 1e9); botMaxOrder->setDecimals(3); botMaxOrder->setValue(s.value("botMaxOrder", 10.0).toDouble());
    botMaxSpend = new QDoubleSpinBox; botMaxSpend->setObjectName("botMaxSpend"); botMaxSpend->setRange(0, 1e9); botMaxSpend->setDecimals(3); botMaxSpend->setValue(s.value("botMaxSpend", 50.0).toDouble());
    botPerMin = new QSpinBox; botPerMin->setObjectName("botPerMin"); botPerMin->setRange(1, 120); botPerMin->setValue(s.value("botPerMin", 10).toInt());
    botAllowLocal = new QCheckBox("Allow local network"); botAllowLocal->setObjectName("botAllowLocal"); botAllowLocal->setChecked(s.value("botAllowLocal", false).toBool());
    botAllowLocal->setToolTip("Let fetch() reach this computer / your local network. Off by default.");
    row->addWidget(botEnable); row->addWidget(botDryRun);
    row->addWidget(new QLabel("Max per order (EVOTE)")); row->addWidget(botMaxOrder);
    row->addWidget(new QLabel("Max total buys (EVOTE)")); row->addWidget(botMaxSpend);
    row->addWidget(new QLabel("Orders / min")); row->addWidget(botPerMin);
    row->addWidget(botAllowLocal); row->addStretch();
    auto *row2 = new QHBoxLayout;
    auto *reload = new QPushButton("Reload"); reload->setObjectName("botReload");
    auto *example = new QPushButton("Example"), *open = new QPushButton("Open..."), *save = new QPushButton("Save as...");
    botStatus = new QLabel("Stopped"); botStatus->setObjectName("botStatus");
    row2->addWidget(reload); row2->addWidget(example); row2->addWidget(open); row2->addWidget(save); row2->addWidget(botStatus, 1);
    botEditor = new QPlainTextEdit; botEditor->setObjectName("botEditor");
    QFont mono("Monospace"); mono.setStyleHint(QFont::TypeWriter); botEditor->setFont(mono);
    botEditor->setLineWrapMode(QPlainTextEdit::NoWrap);
    botConsole = new QPlainTextEdit; botConsole->setObjectName("botConsole"); botConsole->setReadOnly(true); botConsole->setFont(mono);
    botConsole->setMaximumBlockCount(1000);
    auto *sp = new QSplitter(Qt::Horizontal); sp->addWidget(botEditor); sp->addWidget(botConsole); sp->setSizes({700, 500});
    v->addLayout(row); v->addLayout(row2); v->addWidget(sp, 1);

    QString script = s.value("botScript").toString();
    if (script.trimmed().isEmpty()) { QFile f(":/bots/example_trader.py"); if (f.open(QFile::ReadOnly)) script = QString::fromUtf8(f.readAll()); }
    botEditor->setPlainText(script);
    connect(botEditor, &QPlainTextEdit::textChanged, this, [this]() { QSettings().setValue("botScript", botEditor->toPlainText()); });
    connect(botEnable, &QCheckBox::toggled, this, [this](bool on) { if (on) startBot(); else stopBot("Bot stopped."); });
    connect(reload, &QPushButton::clicked, this, [this]() { if (botEnable->isChecked()) startBot(); else botLog("Saved. Tick \"Enable bot\" to run it.", false); });
    connect(example, &QPushButton::clicked, this, [this]() {
        QFile f(":/bots/example_trader.py"); if (!f.open(QFile::ReadOnly)) return;
        QTextCursor c(botEditor->document()); c.select(QTextCursor::Document); c.insertText(QString::fromUtf8(f.readAll()));
        botLog("Example bot loaded into the editor (Ctrl+Z undoes). Press Reload to run it.", false);
    });
    connect(open, &QPushButton::clicked, this, [this]() {
        QString fn = QFileDialog::getOpenFileName(this, "Open bot script", QString(), "Python scripts (*.py);;All files (*)");
        if (fn.isEmpty()) return;
        QFile f(fn);
        if (!f.open(QFile::ReadOnly)) return;
        QTextCursor c(botEditor->document()); c.select(QTextCursor::Document); c.insertText(QString::fromUtf8(f.readAll()));
    });
    connect(save, &QPushButton::clicked, this, [this]() {
        QString fn = QFileDialog::getSaveFileName(this, "Save bot script", QString(), "Python scripts (*.py)");
        if (fn.isEmpty()) return;
        if (!fn.endsWith(".py")) fn += ".py";
        QFile f(fn); if (f.open(QFile::WriteOnly | QFile::Truncate)) { f.write(botEditor->toPlainText().toUtf8()); botLog("Saved " + fn, false); }
    });
    auto save1 = [this]() { QSettings s; s.setValue("botDryRun", botDryRun->isChecked()); s.setValue("botMaxOrder", botMaxOrder->value());
                            s.setValue("botMaxSpend", botMaxSpend->value()); s.setValue("botPerMin", botPerMin->value()); s.setValue("botAllowLocal", botAllowLocal->isChecked()); };
    connect(botDryRun, &QCheckBox::toggled, this, save1); connect(botAllowLocal, &QCheckBox::toggled, this, save1);
    connect(botMaxOrder, QOverload<double>::of(&QDoubleSpinBox::valueChanged), this, save1);
    connect(botMaxSpend, QOverload<double>::of(&QDoubleSpinBox::valueChanged), this, save1);
    connect(botPerMin, QOverload<int>::of(&QSpinBox::valueChanged), this, save1);
    return w;
}

void MainWindow::setStatus(const QString &s, bool error) {
    statusBar()->showMessage(s);
    if (error) statusBar()->setStyleSheet("color:#ea3943"); else statusBar()->setStyleSheet("");
}

// ---------------------------------------------------------------- connect + refresh

void MainWindow::doConnect() {
    api.setServer(urlEdit->text());
    api.setKey(keyEdit->text());
    QSettings s; s.setValue("url", urlEdit->text().trimmed());
    if (rememberKey->isChecked()) s.setValue("key", keyEdit->text().trimmed()); else s.remove("key");
    connected = true; keyOk = false; canTrade = false;
    tickers.clear(); coinData.clear(); myOrders = QJsonArray(); myTradesArr = QJsonArray(); balances.clear();
    lastTradeId.clear(); lastFillId = 0; botBaseline = true;
    connLabel->setText("Connecting...");
    auto after = [this]() { refresh(); timer->start(); };
    if (!api.hasKey()) { connLabel->setText("Market data only (no API key)"); after(); return; }
    api.me([this, after](const QJsonObject &r) {
        if (!r.value("ok").toBool()) { connLabel->setText("<span style='color:#ea3943'>Key problem: " + r.value("err").toString().toHtmlEscaped() + "</span>"); api.setKey(QString()); after(); return; }
        keyOk = true; canTrade = r.value("perms").toString() == "trade";
        connLabel->setText(QString("Connected as <b>%1</b> (%2 key)").arg(r.value("email").toString().toHtmlEscaped(), r.value("perms").toString()));
        after();
    });
}

int MainWindow::symbolId(const QString &sym) const { return tickers.contains(sym) ? tickers.value(sym).value("id").toInt() : 0; }
QString MainWindow::selectedSymbol() const {
    for (auto it = tickers.begin(); it != tickers.end(); ++it) if (it.value().value("id").toInt() == selCoin) return it.key();
    return QString();
}

void MainWindow::refresh() {
    if (!connected || refreshing) return;
    refreshing = true; pending = 1;
    const quint64 gen = botGen;
    api.market([this, gen](const QJsonObject &r) {
        if (r.value("ok").toBool()) {
            tickers.clear();
            for (const QJsonValue &v : r.value("coins").toArray()) { QJsonObject o = v.toObject(); tickers[o.value("symbol").toString()] = o; }
            // markets table (keep the selection)
            marketTable->blockSignals(true);
            marketTable->setRowCount(tickers.size());
            int row = 0, selRow = -1;
            for (auto it = tickers.begin(); it != tickers.end(); ++it, ++row) {
                const QJsonObject t = it.value(); const double ch = t.value("change_pct").toDouble();
                auto *name = cell(it.key() + " / EVOTE", QColor(), Qt::AlignLeft | Qt::AlignVCenter); name->setData(Qt::UserRole, t.value("id").toInt());
                marketTable->setItem(row, 0, name);
                marketTable->setItem(row, 1, cell(fmtNum(t.value("last").toDouble())));
                marketTable->setItem(row, 2, cell((ch >= 0 ? "+" : "") + QString::number(ch, 'f', 2) + "%", ch >= 0 ? UP : DOWN));
                if (t.value("id").toInt() == selCoin) selRow = row;
            }
            if (selRow < 0 && marketTable->rowCount()) {
                QString want = QSettings().value("symbol").toString(); selRow = 0;
                for (int i = 0; i < marketTable->rowCount(); ++i) if (marketTable->item(i, 0)->text().startsWith(want + " ")) selRow = i;
                selCoin = marketTable->item(selRow, 0)->data(Qt::UserRole).toInt();
            }
            if (selRow >= 0) marketTable->selectRow(selRow);
            marketTable->blockSignals(false);
            // selected coin + coins the bot watches
            QSet<QString> want = watched; QString sel = selectedSymbol(); if (!sel.isEmpty()) want.insert(sel);
            for (const QString &sym : want) {
                const int id = symbolId(sym); if (!id) continue;
                ++pending;
                api.coin(id, sym == sel ? tfCombo->currentData().toInt() : 300, [this, sym, sel, gen](const QJsonObject &d) {
                    if (d.value("ok").toBool()) { coinData[sym] = d; if (sym == selectedSymbol()) showCoin(d); }
                    if (--pending == 0) finishRefresh();
                });
            }
        } else setStatus("Exchange: " + r.value("err").toString(), true);
        if (keyOk) {
            pending += 3;
            api.balances([this](const QJsonObject &b) {
                if (b.value("ok").toBool()) { balances.clear(); for (const QJsonValue &v : b.value("balances").toArray()) balances[v.toObject().value("asset").toString()] = v.toObject().value("available").toDouble(); fillBalancesFrom(b); }
                if (--pending == 0) finishRefresh();
            });
            api.orders([this](const QJsonObject &o) { if (o.value("ok").toBool()) { myOrders = o.value("orders").toArray(); fillOrders(); } if (--pending == 0) finishRefresh(); });
            api.myTrades(100, [this](const QJsonObject &t) { if (t.value("ok").toBool()) { myTradesArr = t.value("trades").toArray(); fillMyTrades(); } if (--pending == 0) finishRefresh(); });
        }
        if (--pending == 0) finishRefresh();
    });
}

void MainWindow::requestRefresh() {
    if (refreshing) refreshAgain = true;       // one refresh at a time; run another right after
    else refresh();
}

void MainWindow::finishRefresh() {
    refreshing = false;
    if (refreshAgain) { refreshAgain = false; QTimer::singleShot(0, this, &MainWindow::refresh); }
    updateTotal();
    if (bot->running()) botEvents();
}

void MainWindow::onMarketSelected() {
    auto items = marketTable->selectedItems();
    if (items.isEmpty()) return;
    const int id = marketTable->item(items.first()->row(), 0)->data(Qt::UserRole).toInt();
    if (id == selCoin) return;
    selCoin = id; keepView = false;
    QSettings().setValue("symbol", selectedSymbol());
    priceEdit->clear(); amountEdit->clear();
    requestRefresh();
}

void MainWindow::showCoin(const QJsonObject &d) {
    const QJsonObject t = d.value("ticker").toObject();
    const double ch = t.value("change_pct").toDouble();
    tickerLabel->setText(QString("<b style='font-size:15px'>%1 / EVOTE</b> &nbsp; <b style='font-size:15px;color:%2'>%3</b> &nbsp; <span style='color:%2'>%4%5%</span> &nbsp; "
                                 "<span style='color:#8b97b4'>24h high</span> %6 <span style='color:#8b97b4'>low</span> %7 <span style='color:#8b97b4'>vol</span> %8")
        .arg(selectedSymbol(), ch >= 0 ? "#16c784" : "#ea3943", fmtNum(t.value("last").toDouble()), ch >= 0 ? "+" : "", QString::number(ch, 'f', 2),
             fmtNum(t.value("high").toDouble()), fmtNum(t.value("low").toDouble()), fmtNum(t.value("volume").toDouble(), 2)));
    lastCandles = {d.value("candles").toArray()};
    drawChart(d.value("candles").toArray());
    fillBook(d.value("book").toObject(), t.value("last").toDouble());
    fillTrades(d.value("trades").toArray());
    if (priceEdit->text().isEmpty()) priceEdit->setText(fmtNum(t.value("last").toDouble()));
}

void MainWindow::drawChart(const QJsonArray &C) {
    // keep the user's zoom / pan across the 5-second refresh
    QDateTime kx0, kx1; double ky0 = 0, ky1 = 0;
    const bool keep = keepView && axisX && axisY && !chart->series().isEmpty();
    if (keep) { kx0 = axisX->min(); kx1 = axisX->max(); ky0 = axisY->min(); ky1 = axisY->max(); }
    for (QAbstractSeries *s : chart->series()) { chart->removeSeries(s); s->deleteLater(); }
    // the two axes are created once and reused: removing / re-adding axes on every refresh leaves
    // the old axis labels painted underneath the new ones in Qt Charts 5.12
    if (!axisX) {
        axisX = new QDateTimeAxis; axisY = new QValueAxis;
        chart->addAxis(axisX, Qt::AlignBottom); chart->addAxis(axisY, Qt::AlignRight);
    }
    if (C.isEmpty()) return;
    double lo = 1e300, hi = -1e300; qint64 t0 = 0, t1 = 0;
    QAbstractSeries *series;
    if (typeCombo->currentData() == "line") {
        auto *ls = new QLineSeries; ls->setColor(QColor("#22d3ee"));
        for (const QJsonValue &v : C) { const QJsonArray c = v.toArray(); ls->append(c[0].toDouble() * 1000, c[4].toDouble()); lo = qMin(lo, c[4].toDouble()); hi = qMax(hi, c[4].toDouble()); }
        series = ls;
    } else {
        auto *cs = new QCandlestickSeries; cs->setIncreasingColor(UP); cs->setDecreasingColor(DOWN);
        cs->setBodyOutlineVisible(true); cs->setMinimumColumnWidth(1);
        for (const QJsonValue &v : C) {
            const QJsonArray c = v.toArray();
            auto *set = new QCandlestickSet(c[1].toDouble(), c[2].toDouble(), c[3].toDouble(), c[4].toDouble(), c[0].toDouble() * 1000);
            const QColor col = c[4].toDouble() >= c[1].toDouble() ? UP : DOWN;    // per-candle pen: wicks + outline in the candle's colour,
            set->setPen(QPen(col, 1)); set->setBrush(col);                       // so flat candles (no trades) still show as a dash
            cs->append(set);
            lo = qMin(lo, c[3].toDouble()); hi = qMax(hi, c[2].toDouble());
        }
        series = cs;
    }
    t0 = (qint64)(C.first().toArray()[0].toDouble() * 1000); t1 = (qint64)(C.last().toArray()[0].toDouble() * 1000);
    chart->addSeries(series);
    const int tf = tfCombo->currentData().toInt();
    axisX->setFormat(tf >= 86400 ? "MMM dd" : (tf >= 3600 ? "MMM dd hh:mm" : "hh:mm"));
    axisY->setLabelFormat(hi < 0.001 ? "%.8f" : (hi < 1 ? "%.6f" : "%.2f"));
    series->attachAxis(axisX); series->attachAxis(axisY);
    if (keep) { axisX->setRange(kx0, kx1); axisY->setRange(ky0, ky1); return; }
    const qint64 pad = qMax<qint64>(1, (t1 - t0) / 40);
    double span = hi - lo, py = span > 0 ? span * 0.08 : qMax(1e-6, std::fabs(hi) * 0.02);
    axisX->setRange(QDateTime::fromMSecsSinceEpoch(t0 - pad), QDateTime::fromMSecsSinceEpoch(t1 + pad));
    axisY->setRange(lo - py, hi + py);
}

void MainWindow::fillBook(const QJsonObject &book, double last) {
    const QJsonArray asks = book.value("asks").toArray(), bids = book.value("bids").toArray();
    bookTable->setRowCount(asks.size() + 1 + bids.size());
    int r = 0; double cum = 0;
    QVector<QJsonArray> a; for (const QJsonValue &v : asks) a.prepend(v.toArray());     // highest ask on top
    QVector<double> cumA(asks.size()); for (int i = 0; i < asks.size(); ++i) { cum += asks[i].toArray()[1].toDouble(); cumA[i] = cum; }
    for (int i = 0; i < a.size(); ++i, ++r) {
        auto *p = cell(fmtNum(a[i][0].toDouble()), DOWN); p->setData(Qt::UserRole, a[i][0].toDouble());
        bookTable->setItem(r, 0, p); bookTable->setItem(r, 1, cell(fmtNum(a[i][1].toDouble(), 4))); bookTable->setItem(r, 2, cell(fmtNum(cumA[asks.size() - 1 - i], 4), MUT));
    }
    auto *mid = cell("— " + fmtNum(last) + " —", QColor(), Qt::AlignCenter);     // default text colour (works in light and dark) QFont f = mid->font(); f.setBold(true); mid->setFont(f);
    bookTable->clearSpans();
    bookTable->setItem(r, 0, mid); bookTable->setSpan(r, 0, 1, 3); ++r;     // last price across the whole row
    cum = 0;
    for (const QJsonValue &v : bids) {
        const QJsonArray b = v.toArray(); cum += b[1].toDouble();
        auto *p = cell(fmtNum(b[0].toDouble()), UP); p->setData(Qt::UserRole, b[0].toDouble());
        bookTable->setItem(r, 0, p); bookTable->setItem(r, 1, cell(fmtNum(b[1].toDouble(), 4))); bookTable->setItem(r, 2, cell(fmtNum(cum, 4), MUT)); ++r;
    }
}

void MainWindow::fillTrades(const QJsonArray &T) {
    tradesTable->setRowCount(T.size());
    for (int i = 0; i < T.size(); ++i) {
        const QJsonObject t = T[i].toObject();
        tradesTable->setItem(i, 0, cell(fmtNum(t.value("price").toDouble()), t.value("side").toString() == "buy" ? UP : DOWN));
        tradesTable->setItem(i, 1, cell(fmtNum(t.value("amount").toDouble(), 4)));
        tradesTable->setItem(i, 2, cell(QDateTime::fromSecsSinceEpoch((qint64)t.value("ts").toDouble()).toString("hh:mm:ss"), MUT));
    }
}

void MainWindow::fillOrders() {
    ordersTable->setRowCount(myOrders.size());
    for (int i = 0; i < myOrders.size(); ++i) {
        const QJsonObject o = myOrders[i].toObject();
        auto *id = cell(QString::number(o.value("id").toInt())); id->setData(Qt::UserRole, o.value("id").toInt());
        ordersTable->setItem(i, 0, id);
        ordersTable->setItem(i, 1, cell(o.value("symbol").toString(), QColor(), Qt::AlignLeft | Qt::AlignVCenter));
        ordersTable->setItem(i, 2, cell(o.value("side").toString(), o.value("side").toString() == "buy" ? UP : DOWN));
        ordersTable->setItem(i, 3, cell(fmtNum(o.value("price").toDouble())));
        ordersTable->setItem(i, 4, cell(fmtNum(o.value("amount").toDouble())));
        ordersTable->setItem(i, 5, cell(fmtNum(o.value("filled").toDouble())));
        ordersTable->setItem(i, 6, cell(o.value("status").toString(), MUT));
    }
}

void MainWindow::fillBalancesFrom(const QJsonObject &b) {
    const QJsonArray B = b.value("balances").toArray();
    balTable->setRowCount(B.size());
    for (int i = 0; i < B.size(); ++i) {
        const QJsonObject o = B[i].toObject();
        balTable->setItem(i, 0, cell(o.value("asset").toString(), QColor(), Qt::AlignLeft | Qt::AlignVCenter));
        balTable->setItem(i, 1, cell(fmtNum(o.value("available").toDouble())));
        balTable->setItem(i, 2, cell(fmtNum(o.value("reserved").toDouble()), MUT));
    }
}

void MainWindow::fillMyTrades() {
    myTradesTable->setRowCount(myTradesArr.size());
    for (int i = 0; i < myTradesArr.size(); ++i) {
        const QJsonObject t = myTradesArr[i].toObject();
        myTradesTable->setItem(i, 0, cell(QDateTime::fromSecsSinceEpoch((qint64)t.value("ts").toDouble()).toString("yyyy-MM-dd hh:mm:ss"), MUT, Qt::AlignLeft | Qt::AlignVCenter));
        myTradesTable->setItem(i, 1, cell(t.value("symbol").toString(), QColor(), Qt::AlignLeft | Qt::AlignVCenter));
        myTradesTable->setItem(i, 2, cell(t.value("side").toString(), t.value("side").toString() == "buy" ? UP : DOWN));
        myTradesTable->setItem(i, 3, cell(fmtNum(t.value("price").toDouble())));
        myTradesTable->setItem(i, 4, cell(fmtNum(t.value("amount").toDouble())));
        myTradesTable->setItem(i, 5, cell(fmtNum(t.value("total").toDouble(), 6)));
    }
}

void MainWindow::updateTotal() {
    const double p = priceEdit->text().toDouble(), a = amountEdit->text().toDouble();
    totalLabel->setText("Total: <b>" + fmtNum(p * a, 6) + "</b> EVOTE");
    const QString sym = selectedSymbol();
    availLabel->setText(!keyOk ? "Connect with an API key to trade." :
                        sideCombo->currentData() == "buy" ? "Available: " + fmtNum(balances.value("EVOTE"), 6) + " EVOTE"
                                                          : "Available: " + fmtNum(balances.value(sym), 4) + " " + sym);
    placeBtn->setText((sideCombo->currentData() == "buy" ? "Buy " : "Sell ") + (sym.isEmpty() ? QString("coin") : sym));
    placeBtn->setStyleSheet(!canTrade ? "font-weight:bold;padding:6px" :
                            sideCombo->currentData() == "buy" ? "background:#16c784;color:#04150d;font-weight:bold;padding:6px"
                                                              : "background:#ea3943;color:#fff;font-weight:bold;padding:6px");
    placeBtn->setEnabled(canTrade);
}

void MainWindow::placeFromForm() {
    if (!canTrade) { setStatus("This needs an API key with trade permission.", true); return; }
    const double p = priceEdit->text().toDouble(), a = amountEdit->text().toDouble();
    if (!(p > 0) || !(a > 0)) { setStatus("Enter a price and an amount.", true); return; }
    placeBtn->setEnabled(false);
    const QString side = sideCombo->currentData().toString();
    api.placeOrder(selCoin, side, a, p, [this, side, a, p](const QJsonObject &r) {
        placeBtn->setEnabled(canTrade);
        if (!r.value("ok").toBool()) { setStatus("Order refused: " + r.value("err").toString(), true); return; }
        const QJsonObject o = r.value("order").toObject();
        setStatus(QString("Order #%1: %2 %3 @ %4 - %5").arg(o.value("id").toInt()).arg(side, fmtNum(a), fmtNum(p), o.value("status").toString()));
        amountEdit->clear(); requestRefresh();
    });
}

void MainWindow::cancelSelected() {
    auto items = ordersTable->selectedItems();
    if (items.isEmpty()) { setStatus("Select an order first.", true); return; }
    const int id = ordersTable->item(items.first()->row(), 0)->data(Qt::UserRole).toInt();
    api.cancel(id, [this, id](const QJsonObject &r) {
        setStatus(r.value("ok").toBool() ? QString("Order #%1 cancelled.").arg(id) : "Cancel failed: " + r.value("err").toString(), !r.value("ok").toBool());
        requestRefresh();
    });
}

// ---------------------------------------------------------------- bot

void MainWindow::botLog(const QString &line, bool error) {
    const QString t = QDateTime::currentDateTime().toString("hh:mm:ss");
    botConsole->appendHtml(QString("<span style='color:%1'>[%2] %3</span>").arg(error ? "#ea3943" : "#8b97b4", t, line.toHtmlEscaped()));
}

void MainWindow::startBot() {
    ++botGen; bot->stop();
    botSpent = 0; botOrderTimes.clear(); botBaseline = true; watched.clear();
    if (!bot->start(botEditor->toPlainText())) {
        botEnable->blockSignals(true); botEnable->setChecked(false); botEnable->blockSignals(false);
        botStatus->setText("<span style='color:#ea3943'>Error - see the console</span>");
        return;
    }
    botStatus->setText(QString("Running%1 - %2").arg(botDryRun->isChecked() ? " (DRY RUN)" : "",
        bot->has("on_tick") ? "on_tick every 5 s" : "no on_tick() defined"));
    botLog(QString("Bot started%1.").arg(botDryRun->isChecked() ? " in DRY RUN mode (orders are only logged)" : ""), false);
    if (!keyOk) botLog("Not connected with an API key yet - data hooks run once you connect; orders need a trade key.", false);
}

void MainWindow::stopBot(const QString &why) {
    ++botGen; bot->stop(); watched.clear();
    botStatus->setText("Stopped");
    if (!why.isEmpty()) botLog(why, false);
}

// New public trades (watched / selected coins) -> on_trade, new own fills -> on_fill, then on_tick.
// Right after the bot starts, the current state is only recorded (no hooks for old events).
void MainWindow::botEvents() {
    const quint64 gen = botGen;
    for (auto it = coinData.begin(); it != coinData.end(); ++it) {
        const QJsonArray T = it.value().value("trades").toArray();
        const int prev = lastTradeId.value(it.key(), -1);
        int newest = prev;
        for (int i = T.size() - 1; i >= 0; --i) {                 // oldest first
            const QJsonObject t = T[i].toObject(); const int id = t.value("id").toInt();
            if (id <= prev) continue;
            newest = qMax(newest, id);
            if (!botBaseline && prev >= 0 && bot->has("on_trade") && gen == botGen)
                bot->call("on_trade", {it.key(), t.value("side").toString(), t.value("price").toDouble(), t.value("amount").toDouble()});
        }
        lastTradeId[it.key()] = qMax(newest, 0);
    }
    int newestFill = lastFillId;
    for (int i = myTradesArr.size() - 1; i >= 0; --i) {
        const QJsonObject t = myTradesArr[i].toObject(); const int id = t.value("id").toInt();
        if (id <= lastFillId) continue;
        newestFill = qMax(newestFill, id);
        if (!botBaseline && bot->has("on_fill") && gen == botGen)
            bot->call("on_fill", {t.value("symbol").toString(), t.value("side").toString(), t.value("price").toDouble(), t.value("amount").toDouble()});
    }
    lastFillId = newestFill;
    botBaseline = false;
    if (bot->has("on_tick") && gen == botGen) bot->call("on_tick", {});
}

QStringList MainWindow::botSymbols() { return tickers.keys(); }
bool MainWindow::botTicker(const QString &sym, QJsonObject &t) { if (!tickers.contains(sym)) return false; t = tickers.value(sym); return true; }
bool MainWindow::botBook(const QString &sym, QJsonObject &book) {
    if (!coinData.contains(sym)) return false;
    book = coinData.value(sym).value("book").toObject(); return true;
}
double MainWindow::botBalance(const QString &asset) { return balances.value(asset); }
QJsonArray MainWindow::botOrders(const QString &sym) {
    QJsonArray out;
    for (const QJsonValue &v : myOrders) if (sym.isEmpty() || v.toObject().value("symbol").toString() == sym) out.append(v);
    return out;
}
void MainWindow::botWatch(const QString &sym) { if (!sym.isEmpty()) watched.insert(sym); }

int MainWindow::botPlace(const QString &sym, const QString &side, double amount, double price, QString &err) {
    if (!bot->running()) { err = "bot not running"; return 0; }
    if (!tickers.contains(sym)) { err = "unknown market " + sym; return 0; }
    if (!(amount > 0) || !(price > 0) || !std::isfinite(amount) || !std::isfinite(price)) { err = "amount and price must be > 0"; return 0; }
    const double value = amount * price;
    if (value > botMaxOrder->value() + 1e-12) { err = QString("order value %1 EVOTE is over the max per order (%2)").arg(fmtNum(value, 6), fmtNum(botMaxOrder->value(), 6)); return 0; }
    if (side == "buy" && botSpent + value > botMaxSpend->value() + 1e-12) {
        err = QString("would take total buys to %1 EVOTE, over the max (%2) - raise it or Reload to reset").arg(fmtNum(botSpent + value, 6), fmtNum(botMaxSpend->value(), 6)); return 0;
    }
    const qint64 now = QDateTime::currentMSecsSinceEpoch();
    while (!botOrderTimes.isEmpty() && botOrderTimes.first() < now - 60000) botOrderTimes.removeFirst();
    if (botOrderTimes.size() >= botPerMin->value()) { err = QString("limit of %1 orders per minute reached").arg(botPerMin->value()); return 0; }
    if (!botDryRun->isChecked() && !canTrade) { err = "needs an API key with trade permission (or tick Dry run)"; return 0; }
    botOrderTimes.append(now);
    const int req = ++botReq; const quint64 gen = botGen;
    const QString what = QString("%1 %2 %3 @ %4 (%5 EVOTE)").arg(side, fmtNum(amount), sym, fmtNum(price), fmtNum(value, 6));
    if (botDryRun->isChecked()) {
        botLog("DRY RUN #" + QString::number(req) + ": " + what, false);
        QTimer::singleShot(0, this, [this, req, gen]() { if (gen == botGen) bot->call("on_order", {req, 1, QString("dry run")}); });
        return req;
    }
    if (side == "buy") botSpent += value;          // counted when sent (conservative: not given back on cancel)
    botLog("order #" + QString::number(req) + ": " + what, false);
    api.placeOrder(symbolId(sym), side, amount, price, [this, req, gen, what](const QJsonObject &r) {
        const bool ok = r.value("ok").toBool();
        const QString info = ok ? QString("%1 (order id %2)").arg(r.value("order").toObject().value("status").toString()).arg(r.value("order").toObject().value("id").toInt())
                                : r.value("err").toString();
        botLog(QString("order #%1 %2: %3").arg(req).arg(ok ? "placed" : "FAILED", info), !ok);
        if (gen == botGen) bot->call("on_order", {req, ok ? 1 : 0, info});
        requestRefresh();
    });
    botStatus->setText(QString("Running - bought %1 / %2 EVOTE so far").arg(fmtNum(botSpent, 6), fmtNum(botMaxSpend->value(), 6)));
    return req;
}

int MainWindow::botCancel(int orderId, QString &err) {
    if (!bot->running()) { err = "bot not running"; return 0; }
    bool mine = false; for (const QJsonValue &v : myOrders) if (v.toObject().value("id").toInt() == orderId) mine = true;
    if (!mine) { err = QString("order %1 is not one of your open orders").arg(orderId); return 0; }
    if (botDryRun->isChecked()) { botLog(QString("DRY RUN: cancel order %1").arg(orderId), false); return 1; }
    api.cancel(orderId, [this, orderId](const QJsonObject &r) {
        botLog(QString("cancel %1: %2").arg(orderId).arg(r.value("ok").toBool() ? "done" : r.value("err").toString()), !r.value("ok").toBool());
        requestRefresh();
    });
    return 1;
}

// ---- fetch(url, "handler") - same rules as the chat bot -----------------------------------------
static const int FETCH_TIMEOUT_MS = 10000;
static const int FETCH_MAX_BYTES = 256 * 1024;

bool MainWindow::isLocalAddress(const QHostAddress &in) {
    QHostAddress a = in; bool ok = false;
    quint32 v4 = a.toIPv4Address(&ok);
    if (ok) a = QHostAddress(v4);
    if (a.isLoopback() || a.isNull()) return true;
    static const char *nets[] = { "0.0.0.0/8", "10.0.0.0/8", "100.64.0.0/10", "127.0.0.0/8", "169.254.0.0/16", "172.16.0.0/12",
                                  "192.168.0.0/16", "224.0.0.0/4", "255.255.255.255/32", "::/128", "::1/128", "fc00::/7", "fe80::/10", "ff00::/8" };
    for (const char *n : nets) {
        QPair<QHostAddress, int> net = QHostAddress::parseSubnet(QString::fromLatin1(n));
        if (a.protocol() == net.first.protocol() && a.isInSubnet(net)) return true;
    }
    return false;
}

int MainWindow::botFetch(const QString &url, const QString &handler, QString &err) {
    QUrl u(url.trimmed());
    if (!u.isValid() || (u.scheme() != "http" && u.scheme() != "https") || u.host().isEmpty()) { err = "fetch(): only http:// or https:// addresses"; return 0; }
    if (fetchActive >= 4) { err = "fetch(): 4 downloads are already running - wait for them"; return 0; }
    const qint64 now = QDateTime::currentMSecsSinceEpoch();
    while (!fetchTimes.isEmpty() && fetchTimes.first() < now - 60000) fetchTimes.removeFirst();
    if (fetchTimes.size() >= 30) { err = "fetch(): limit is 30 downloads per minute"; return 0; }
    fetchTimes.append(now);
    const int id = ++fetchSeq; const quint64 gen = botGen; const bool allowLocal = botAllowLocal->isChecked();
    ++fetchActive;
    botLog(QString("fetch #%1 %2").arg(id).arg(u.toDisplayString()), false);
    auto finish = [this, id, gen, handler, u](int status, const QString &text) {
        --fetchActive;
        botLog(QString("fetch #%1 -> %2").arg(id).arg(status ? QString::number(status) : "failed: " + text), status == 0);
        if (gen == botGen) bot->call(handler.toUtf8().constData(), {u.toString(), status, text});
    };
    QTimer::singleShot(0, this, [this, u, allowLocal, finish]() {
        QHostInfo::lookupHost(u.host(), this, [this, u, allowLocal, finish](const QHostInfo &hi) {
            if (hi.error() != QHostInfo::NoError || hi.addresses().isEmpty()) { finish(0, "could not resolve " + u.host()); return; }
            if (!allowLocal) for (const QHostAddress &a : hi.addresses())
                if (isLocalAddress(a)) { finish(0, "blocked: " + u.host() + " is on this machine or the local network (tick \"Allow local network\" in the Bot tab)"); return; }
            QNetworkRequest req(u);
            req.setHeader(QNetworkRequest::UserAgentHeader, "EVOTE-Trader-Bot");
            req.setAttribute(QNetworkRequest::RedirectPolicyAttribute, QNetworkRequest::ManualRedirectPolicy);
            QNetworkReply *reply = fetchNet->get(req);
            auto body = std::make_shared<QByteArray>(); auto tooBig = std::make_shared<bool>(false), timedOut = std::make_shared<bool>(false);
            connect(reply, &QNetworkReply::readyRead, reply, [reply, body, tooBig]() { body->append(reply->readAll()); if (body->size() > FETCH_MAX_BYTES) { *tooBig = true; reply->abort(); } });
            QTimer::singleShot(FETCH_TIMEOUT_MS, reply, [reply, timedOut]() { if (reply->isRunning()) { *timedOut = true; reply->abort(); } });
            connect(reply, &QNetworkReply::finished, this, [reply, body, tooBig, timedOut, finish]() {
                if (!*tooBig && reply->bytesAvailable()) body->append(reply->readAll());
                const int status = reply->attribute(QNetworkRequest::HttpStatusCodeAttribute).toInt();
                if (*tooBig) finish(0, QString("too large (over %1 KB)").arg(FETCH_MAX_BYTES / 1024));
                else if (*timedOut) finish(0, "timed out");
                else if (status == 0) finish(0, reply->errorString());
                else finish(status, QString::fromUtf8(*body));
                reply->deleteLater();
            });
        });
    });
    return id;
}
