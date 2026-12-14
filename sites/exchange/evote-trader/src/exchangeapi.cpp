#include "exchangeapi.h"
#include <QNetworkReply>
#include <QNetworkRequest>
#include <QJsonDocument>
#include <QTimer>
#include <QUrl>
#include <memory>

static const int API_TIMEOUT_MS = 15000;

ExchangeApi::ExchangeApi(QObject *parent) : QObject(parent) {}

static QNetworkRequest makeRequest(const QString &base, const QString &fn, const QUrlQuery &q, const QString &key) {
    QUrl u(base);
    QUrlQuery all(u.query());
    all.addQueryItem("page", "api");
    all.addQueryItem("fn", fn);
    for (const auto &it : q.queryItems()) all.addQueryItem(it.first, it.second);
    u.setQuery(all);
    QNetworkRequest req(u);
    req.setHeader(QNetworkRequest::UserAgentHeader, "EVOTE-Trader/1.0");
    if (!key.isEmpty()) req.setRawHeader("Authorization", ("Bearer " + key).toUtf8());
    return req;
}

void ExchangeApi::send(QNetworkReply *reply, Cb cb) {
    auto timedOut = std::make_shared<bool>(false);
    QTimer::singleShot(API_TIMEOUT_MS, reply, [reply, timedOut]() { if (reply->isRunning()) { *timedOut = true; reply->abort(); } });
    connect(reply, &QNetworkReply::finished, this, [reply, timedOut, cb]() {
        QJsonObject o;
        const QByteArray body = reply->readAll();
        QJsonParseError pe;
        QJsonDocument doc = QJsonDocument::fromJson(body, &pe);
        if (*timedOut) o = {{"ok", false}, {"err", "request timed out"}};
        else if (pe.error == QJsonParseError::NoError && doc.isObject()) o = doc.object();
        else if (reply->error() != QNetworkReply::NoError) o = {{"ok", false}, {"err", reply->errorString()}};
        else o = {{"ok", false}, {"err", "unexpected reply from the exchange: " + QString::fromUtf8(body.left(120))}};
        if (!o.contains("ok")) o["ok"] = false;
        reply->deleteLater();
        if (cb) cb(o);
    });
}

void ExchangeApi::get(const QString &fn, const QUrlQuery &q, Cb cb) {
    if (m_base.isEmpty()) { if (cb) cb({{"ok", false}, {"err", "no exchange URL"}}); return; }
    send(m_net.get(makeRequest(m_base, fn, q, m_key)), cb);
}

void ExchangeApi::post(const QString &fn, const QJsonObject &body, Cb cb) {
    if (m_base.isEmpty()) { if (cb) cb({{"ok", false}, {"err", "no exchange URL"}}); return; }
    QNetworkRequest req = makeRequest(m_base, fn, {}, m_key);
    req.setHeader(QNetworkRequest::ContentTypeHeader, "application/json");
    send(m_net.post(req, QJsonDocument(body).toJson(QJsonDocument::Compact)), cb);
}

void ExchangeApi::coin(int id, int tf, Cb cb) {
    QUrlQuery q; q.addQueryItem("coin", QString::number(id)); q.addQueryItem("tf", QString::number(tf));
    get("coin", q, cb);
}

void ExchangeApi::myTrades(int limit, Cb cb) {
    QUrlQuery q; q.addQueryItem("limit", QString::number(limit));
    get("mytrades", q, cb);
}

void ExchangeApi::placeOrder(int coinId, const QString &side, double amount, double price, Cb cb) {
    post("order", {{"coin", coinId}, {"side", side}, {"amount", amount}, {"price", price}}, cb);
}

void ExchangeApi::cancel(int orderId, Cb cb) {
    post("cancel", {{"order_id", orderId}}, cb);
}
