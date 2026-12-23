// Offline ledger: a verified local copy of the server's ledger, built from the signed checkpoint
// plus the lines after it, downloaded in chunks and resumable. Used to list coins and to verify
// vouchers with no internet (e.g. at an offline meet).
#pragma once
#include "core.h"
#include <QDateTime>
#include <QSqlDatabase>
#include <functional>

namespace evote {

struct VerifyItem {
    enum State { Valid, ValidByHistory, Invalid, Warning };
    State state = Invalid;
    QString kind;          // transfer / vote
    QString coin, from, to, option;
    QString asset, symbol; // a user-token coin: its token (empty = EVOTE)
    qint64 amount = 0;
    QString message;       // human readable result
};
struct VerifyReport {
    QVector<VerifyItem> items;
    QMap<QString, qint64> validWeightTo;   // recipient -> EVOTE weight that checks out (token coins never count here)
    QMap<QString, qint64> validTokensTo;   // "SYMBOL|recipient" -> token units that check out
    QString ledgerAge;                      // "Ledger as of ..."
};

/* A user token (SIGNED_ASSET). Since server part 14 every token has its own ledger; this copy keeps EVOTE's
   and the carried tokens' ledgers, each with its own line numbers, cursor and signed checkpoint. Token coins move with the same wallet as EVOTE but
   never count as EVOTE weight and can't vote. */
struct Asset { QString id, creator, symbol, name, feeMode; qint64 cap = 0, minted = 0, ts = 0, delisted = 0; bool frozen = false; };
struct TokenBalance { QString id, symbol, name; qint64 amount = 0; QVector<Coin> coins; bool frozen = false; };

class OfflineLedger {
public:
    explicit OfflineLedger(const QString &file);
    ~OfflineLedger();
    bool ok() const { return db.isOpen(); }

    // Download / update in chunks. progress(done, total) returns false to cancel. Resumable.
    bool sync(Api &api, const std::function<bool(qint64, qint64)> &progress, QString &msg);
    void reset();                                   // forget everything (new server)

    QString meta(const QString &k, const QString &def = QString()) const;
    qint64 lineCount() const;                       // lines covered (checkpoint + newer)
    QDateTime syncedAt() const;
    QString ageText() const;
    QJsonObject ballot() const;
    QVector<Coin> coinsOf(const QString &owner) const;          // EVOTE coins only
    QVector<TokenBalance> tokensOf(const QString &owner) const; // user-token coins, per token (carried tokens only)
    QVector<Asset> assets() const;                              // tokens known to this copy
    Asset asset(const QString &id) const;
    // Which tokens this copy downloads: all, or only the listed ones (EVOTE lines always). A change
    // rebuilds the copy from the signed checkpoint on the next sync.
    bool carryAll() const { return meta("carry", "all") == "all"; }
    QStringList carried() const;
    void setCarry(bool all, const QStringList &ids);
    bool isCarried(const QString &id) const { return carryAll() || carried().contains(id); }
    QStringList historyOf(const QString &coin) const;   // lines held locally for a coin

    VerifyReport verify(const QStringList &all, const QStringList &spends, bool remember);
    int seenCount() const;
    void clearSeen();

private:
    QSqlDatabase db;
    QString conn;
    void setMeta(const QString &k, const QString &v);
    bool applyLine(const Line &l, qint64 id, QString &why, const QString &ledger = QString());
    bool loadSnapshot(Api &api, const QJsonObject &boot, QString &msg, const QString &ledger = QString());
    bool syncToken(Api &api, const QJsonObject &boot, const QString &id, qint64 &done, qint64 &added, qint64 &skipped, QString &msg);
    void dropToken(const QString &id);
};

} // namespace evote
