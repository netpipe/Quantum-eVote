// EVOTE Trader - desktop trading app for the EVOTE exchange, built on the CoinGecko chart app's
// ChartView (pan / zoom / hover candlesticks), with miniPython trading bots.
#pragma once
#include <QMainWindow>
#include <QMap>
#include <QSet>
#include <QJsonObject>
#include <QJsonArray>
#include <QtCharts/QChart>
#include <QtCharts/QDateTimeAxis>
#include <QtCharts/QValueAxis>
#include "exchangeapi.h"
#include "tradebot.h"

QT_CHARTS_USE_NAMESPACE

class ChartView;
class QLineEdit; class QCheckBox; class QPushButton; class QLabel; class QComboBox; class QTableWidget;
class QPlainTextEdit; class QDoubleSpinBox; class QSpinBox; class QTimer; class QTabWidget; class QHostAddress;
class QNetworkAccessManager;

class MainWindow : public QMainWindow, public BotHost {
    Q_OBJECT
public:
    explicit MainWindow(QWidget *parent = nullptr);
    ~MainWindow() override;

    // BotHost (used by the trading script)
    QStringList botSymbols() override;
    bool botTicker(const QString &sym, QJsonObject &t) override;
    bool botBook(const QString &sym, QJsonObject &book) override;
    double botBalance(const QString &asset) override;
    QJsonArray botOrders(const QString &sym) override;
    void botWatch(const QString &sym) override;
    int botPlace(const QString &sym, const QString &side, double amount, double price, QString &err) override;
    int botCancel(int orderId, QString &err) override;
    int botFetch(const QString &url, const QString &handler, QString &err) override;
    void botLog(const QString &line, bool error) override;

    static bool isLocalAddress(const QHostAddress &a);

private slots:
    void doConnect();
    void refresh();
    void onMarketSelected();
    void placeFromForm();
    void cancelSelected();
    void startBot();
    void stopBot(const QString &why);

private:
    QWidget *buildTop();
    QWidget *buildTradeTab();
    QWidget *buildBotTab();
    void finishRefresh();
    void showCoin(const QJsonObject &d);
    void drawChart(const QJsonArray &candles);
    void fillBook(const QJsonObject &book, double last);
    void fillTrades(const QJsonArray &trades);
    void fillOrders();
    void fillBalancesFrom(const QJsonObject &b);
    void requestRefresh();
    void fillMyTrades();
    void updateTotal();
    void setStatus(const QString &s, bool error = false);
    void botEvents();
    int symbolId(const QString &sym) const;
    QString selectedSymbol() const;

    ExchangeApi api;
    TradeBot *bot = nullptr;
    QTimer *timer = nullptr;
    QNetworkAccessManager *fetchNet = nullptr;

    // top bar
    QLineEdit *urlEdit = nullptr, *keyEdit = nullptr;
    QCheckBox *rememberKey = nullptr;
    QLabel *connLabel = nullptr;
    // markets / chart / book
    QTableWidget *marketTable = nullptr, *bookTable = nullptr, *tradesTable = nullptr;
    QComboBox *tfCombo = nullptr, *typeCombo = nullptr;
    QLabel *tickerLabel = nullptr;
    QChart *chart = nullptr;
    ChartView *chartView = nullptr;
    QDateTimeAxis *axisX = nullptr;
    QValueAxis *axisY = nullptr;
    bool keepView = false;
    QVector<QJsonArray> lastCandles;
    // tabs
    QTabWidget *tabs = nullptr;
    QComboBox *sideCombo = nullptr;
    QLineEdit *priceEdit = nullptr, *amountEdit = nullptr;
    QLabel *totalLabel = nullptr, *availLabel = nullptr;
    QPushButton *placeBtn = nullptr;
    QTableWidget *ordersTable = nullptr, *balTable = nullptr, *myTradesTable = nullptr;
    // bot tab
    QPlainTextEdit *botEditor = nullptr, *botConsole = nullptr;
    QCheckBox *botEnable = nullptr, *botDryRun = nullptr, *botAllowLocal = nullptr;
    QDoubleSpinBox *botMaxOrder = nullptr, *botMaxSpend = nullptr;
    QSpinBox *botPerMin = nullptr;
    QLabel *botStatus = nullptr;

    // data
    QMap<QString, QJsonObject> tickers;          // symbol -> ticker (+ id)
    QMap<QString, QJsonObject> coinData;         // symbol -> last coin payload (book, trades, candles)
    QSet<QString> watched;                       // symbols the bot asked for
    QJsonArray myOrders, myTradesArr;
    QMap<QString, double> balances;
    int selCoin = 0;
    bool connected = false, keyOk = false, canTrade = false;
    int pending = 0;
    bool refreshing = false, refreshAgain = false;

    // bot state
    quint64 botGen = 0;
    int botReq = 0;
    double botSpent = 0;
    QList<qint64> botOrderTimes;
    bool botBaseline = true;
    QMap<QString, int> lastTradeId;              // per symbol: newest public trade id seen
    int lastFillId = 0;
    int fetchSeq = 0, fetchActive = 0;
    QList<qint64> fetchTimes;
};
