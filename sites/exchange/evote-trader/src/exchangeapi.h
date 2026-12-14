// ExchangeApi: async client for the EVOTE exchange API (?page=api&fn=...).
// Every call ends in the callback with the JSON reply; failures arrive as {"ok": false, "err": "..."}.
#pragma once
#include <QObject>
#include <QNetworkAccessManager>
#include <QJsonObject>
#include <QUrlQuery>
#include <functional>

class ExchangeApi : public QObject {
    Q_OBJECT
public:
    using Cb = std::function<void(const QJsonObject &)>;
    explicit ExchangeApi(QObject *parent = nullptr);
    void setServer(const QString &url) { m_base = url.trimmed(); }
    void setKey(const QString &key) { m_key = key.trimmed(); }
    QString server() const { return m_base; }
    bool hasKey() const { return !m_key.isEmpty(); }

    void get(const QString &fn, const QUrlQuery &q, Cb cb);
    void post(const QString &fn, const QJsonObject &body, Cb cb);

    void market(Cb cb) { get("market", {}, cb); }
    void coin(int id, int tf, Cb cb);
    void me(Cb cb) { get("me", {}, cb); }
    void balances(Cb cb) { get("balances", {}, cb); }
    void orders(Cb cb) { get("orders", {}, cb); }
    void myTrades(int limit, Cb cb);
    void placeOrder(int coinId, const QString &side, double amount, double price, Cb cb);
    void cancel(int orderId, Cb cb);

private:
    void send(class QNetworkReply *reply, Cb cb);
    QNetworkAccessManager m_net;
    QString m_base, m_key;
};
