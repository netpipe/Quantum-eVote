// TradeBot: runs a miniPython trading script inside the app.
// The script reads market data and places orders through BotHost (MainWindow), which enforces the
// limits (dry run, max order value, max total spend, orders per minute) - the script itself never
// talks to the network directly.
#pragma once
#include <QObject>
#include <QJsonObject>
#include <QJsonArray>
#include <QStringList>
#include <QVariantList>

class BotHost {
public:
    virtual ~BotHost() = default;
    virtual QStringList botSymbols() = 0;
    virtual bool botTicker(const QString &sym, QJsonObject &t) = 0;
    virtual bool botBook(const QString &sym, QJsonObject &book) = 0;          // {"bids": [[price, amount], ...], "asks": [...]}
    virtual double botBalance(const QString &asset) = 0;
    virtual QJsonArray botOrders(const QString &sym) = 0;                     // open orders ("" = all)
    virtual void botWatch(const QString &sym) = 0;
    virtual int botPlace(const QString &sym, const QString &side, double amount, double price, QString &err) = 0;   // request id, 0 = refused
    virtual int botCancel(int orderId, QString &err) = 0;
    virtual int botFetch(const QString &url, const QString &handler, QString &err) = 0;
    virtual void botLog(const QString &line, bool error) = 0;
};

class TradeBot : public QObject {
    Q_OBJECT
public:
    explicit TradeBot(BotHost *host, QObject *parent = nullptr);
    ~TradeBot() override;
    bool start(const QString &script);          // false = load error (logged)
    void stop();
    bool running() const { return m_running; }
    bool has(const char *fn) const;
    // Call a script function with (string / int / double) arguments; errors are logged, never thrown.
    void call(const char *fn, const QVariantList &args);

private:
    BotHost *m_host;
    bool m_running = false;
    friend struct TradeBotAccess;
};
