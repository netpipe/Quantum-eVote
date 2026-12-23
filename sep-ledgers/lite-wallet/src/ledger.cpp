#include "ledger.h"
#include <QDateTime>
#include <QJsonDocument>
#include <QSqlError>
#include <QSqlQuery>
#include <QSet>
#include <QJsonArray>
#include <QRegularExpression>
#include <QUuid>
#include <QVariant>

namespace evote {

static const qint64 MAX_EXPIRY_SEC = 30 * 86400;

OfflineLedger::OfflineLedger(const QString &file) {
    conn = "ledger-" + QUuid::createUuid().toString();
    db = QSqlDatabase::addDatabase("QSQLITE", conn);
    db.setDatabaseName(file);
    if (!db.open()) return;
    QSqlQuery q(db);
    q.exec("PRAGMA journal_mode=WAL");
    q.exec("CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)");
    q.exec("CREATE TABLE IF NOT EXISTS coins (hash TEXT PRIMARY KEY, owner TEXT NOT NULL, amount INTEGER NOT NULL, spent INTEGER NOT NULL,"
           " issuer TEXT NOT NULL, updated INTEGER NOT NULL, last TEXT NOT NULL DEFAULT '')");
    q.exec("CREATE INDEX IF NOT EXISTS idx_coins_owner ON coins(owner)");
    // line numbers are per ledger ('' = EVOTE, a token id = that token's own ledger)
    bool oldLines = false; { QSqlQuery c(db); c.exec("PRAGMA table_info(lines)"); bool any = false, led = false;
                             while (c.next()) { any = true; if (c.value(1).toString() == "ledger") led = true; } oldLines = any && !led; }
    if (oldLines) {                                       // a copy made before separate ledgers: rebuilt on the next sync
        q.exec("DROP TABLE lines");
        for (const char *t : {"DELETE FROM coins", "DELETE FROM assets", "DELETE FROM meta WHERE k IN ('cursor','checkpoint','total_lines','synced_at')"}) { QSqlQuery d(db); d.exec(t); }
    }
    q.exec("CREATE TABLE IF NOT EXISTS lines (ledger TEXT NOT NULL DEFAULT '', id INTEGER NOT NULL, hash TEXT UNIQUE NOT NULL, coin TEXT, line TEXT NOT NULL, PRIMARY KEY(ledger, id))");
    q.exec("CREATE INDEX IF NOT EXISTS idx_lines_coin ON lines(coin)");
    q.exec("CREATE TABLE IF NOT EXISTS seen (coin TEXT NOT NULL, line_hash TEXT NOT NULL, recipient TEXT NOT NULL, ts INTEGER NOT NULL, PRIMARY KEY(coin, line_hash))");
    q.exec("CREATE TABLE IF NOT EXISTS assets (id TEXT PRIMARY KEY, creator TEXT NOT NULL, symbol TEXT NOT NULL, name TEXT NOT NULL, cap INTEGER NOT NULL,"
           " minted INTEGER NOT NULL, fee_mode TEXT NOT NULL, frozen INTEGER NOT NULL DEFAULT 0, ts INTEGER NOT NULL)");
    bool hasAsset = false;                                  // copies made before user tokens: add the column once
    { QSqlQuery c(db); c.exec("PRAGMA table_info(coins)"); while (c.next()) if (c.value(1).toString() == "asset") hasAsset = true; }
    if (!hasAsset) q.exec("ALTER TABLE coins ADD COLUMN asset TEXT NOT NULL DEFAULT ''");
    bool hasDel = false;
    { QSqlQuery c(db); c.exec("PRAGMA table_info(assets)"); while (c.next()) if (c.value(1).toString() == "delisted") hasDel = true; }
    if (!hasDel) q.exec("ALTER TABLE assets ADD COLUMN delisted INTEGER NOT NULL DEFAULT 0");
}
OfflineLedger::~OfflineLedger() { db.close(); db = QSqlDatabase(); QSqlDatabase::removeDatabase(conn); }

QString OfflineLedger::meta(const QString &k, const QString &def) const {
    QSqlQuery q(db); q.prepare("SELECT v FROM meta WHERE k=?"); q.addBindValue(k);
    return q.exec() && q.next() ? q.value(0).toString() : def;
}
void OfflineLedger::setMeta(const QString &k, const QString &v) {
    QSqlQuery q(db); q.prepare("INSERT OR REPLACE INTO meta(k,v) VALUES(?,?)"); q.addBindValue(k); q.addBindValue(v); q.exec();
}
void OfflineLedger::reset() {
    QSqlQuery q(db);
    for (const char *t : {"DELETE FROM meta", "DELETE FROM coins", "DELETE FROM lines", "DELETE FROM seen", "DELETE FROM assets"}) q.exec(t);
}
qint64 OfflineLedger::lineCount() const { return meta("total_lines", "0").toLongLong(); }
QDateTime OfflineLedger::syncedAt() const {
    const qint64 t = meta("synced_at", "0").toLongLong();
    return t ? QDateTime::fromSecsSinceEpoch(t) : QDateTime();
}
QString OfflineLedger::ageText() const {
    const QDateTime t = syncedAt();
    if (!t.isValid()) return "No offline ledger yet - press \"Download / update ledger\" while online.";
    const qint64 mins = t.secsTo(QDateTime::currentDateTime()) / 60;
    const QString ago = mins < 60 ? QString("%1 min ago").arg(mins) : mins < 2880 ? QString("%1 h ago").arg(mins / 60) : QString("%1 days ago").arg(mins / 1440);
    return QString("Ledger as of %1 (%2), %3 lines. Spends made after that can't be seen offline.")
        .arg(t.toString("yyyy-MM-dd HH:mm"), ago).arg(lineCount());
}
QJsonObject OfflineLedger::ballot() const { return QJsonDocument::fromJson(meta("ballot", "{}").toUtf8()).object(); }

QVector<Coin> OfflineLedger::coinsOf(const QString &owner) const {
    QVector<Coin> out; QSqlQuery q(db);
    q.prepare("SELECT hash, amount FROM coins WHERE owner=? AND spent=0 AND asset='' ORDER BY updated"); q.addBindValue(owner); q.exec();
    while (q.next()) { Coin c; c.hash = q.value(0).toString(); c.amount = q.value(1).toLongLong(); c.owner = owner; out << c; }
    return out;
}
QVector<TokenBalance> OfflineLedger::tokensOf(const QString &owner) const {
    QVector<TokenBalance> out; QMap<QString, int> at; QSqlQuery q(db);
    q.prepare("SELECT c.hash, c.amount, c.asset, a.symbol, a.name, a.frozen FROM coins c JOIN assets a ON a.id=c.asset"
              " WHERE c.owner=? AND c.spent=0 AND c.asset<>'' ORDER BY a.symbol, c.updated");
    q.addBindValue(owner); q.exec();
    while (q.next()) {
        const QString id = q.value(2).toString();
        if (!isCarried(id)) continue;                   // not downloaded: its coins here may be out of date
        if (!at.contains(id)) { TokenBalance b; b.id = id; b.symbol = q.value(3).toString(); b.name = q.value(4).toString(); b.frozen = q.value(5).toInt(); at[id] = out.size(); out << b; }
        Coin c; c.hash = q.value(0).toString(); c.amount = q.value(1).toLongLong(); c.owner = owner;
        TokenBalance &b = out[at[id]]; b.amount += c.amount; b.coins << c;
    }
    return out;
}
QVector<Asset> OfflineLedger::assets() const {
    QVector<Asset> out; QSqlQuery q(db);
    q.exec("SELECT id, creator, symbol, name, cap, minted, fee_mode, frozen, ts, delisted FROM assets ORDER BY symbol");
    while (q.next()) { Asset a; a.id = q.value(0).toString(); a.creator = q.value(1).toString(); a.symbol = q.value(2).toString(); a.name = q.value(3).toString();
                       a.cap = q.value(4).toLongLong(); a.minted = q.value(5).toLongLong(); a.feeMode = q.value(6).toString(); a.frozen = q.value(7).toInt(); a.ts = q.value(8).toLongLong();
                       a.delisted = q.value(9).toLongLong(); out << a; }
    return out;
}
Asset OfflineLedger::asset(const QString &id) const {
    for (const Asset &a : assets()) if (a.id == id) return a;
    return Asset();
}
QStringList OfflineLedger::carried() const {
    QStringList out; for (const QJsonValue &v : QJsonDocument::fromJson(meta("carry_ids", "[]").toUtf8()).array()) out << v.toString();
    return out;
}
void OfflineLedger::setCarry(bool all, const QStringList &ids) {
    QStringList sorted = ids; sorted.sort(); sorted.removeDuplicates();
    if (all == carryAll() && (all || sorted == carried())) return;
    setMeta("carry", all ? "all" : "some");
    setMeta("carry_ids", QString::fromUtf8(QJsonDocument(QJsonArray::fromStringList(sorted)).toJson(QJsonDocument::Compact)));
    QSqlQuery q(db);                                    // rebuild from the signed checkpoint on the next sync
    for (const char *t : {"DELETE FROM coins", "DELETE FROM lines", "DELETE FROM assets", "DELETE FROM meta WHERE k IN ('cursor','checkpoint','total_lines','synced_at')",
                          "DELETE FROM meta WHERE k LIKE 'cursor:%' OR k LIKE 'checkpoint:%' OR k LIKE 'checkpoint_count:%'"}) q.exec(t);
}
QStringList OfflineLedger::historyOf(const QString &coin) const {
    QStringList out; QSqlQuery q(db);
    q.prepare("SELECT line FROM lines WHERE coin=? ORDER BY id"); q.addBindValue(coin); q.exec();
    while (q.next()) out << q.value(0).toString();
    return out;
}
int OfflineLedger::seenCount() const { QSqlQuery q(db); q.exec("SELECT COUNT(*) FROM seen"); return q.next() ? q.value(0).toInt() : 0; }
void OfflineLedger::clearSeen() { QSqlQuery q(db); q.exec("DELETE FROM seen"); }

// Lines come from the server in its own accepted order, so applying them in id order rebuilds
// exactly the server's state. Signatures are still checked here, never trusted blindly.
bool OfflineLedger::applyLine(const Line &l, qint64 id, QString &why, const QString &ledger) {
    QSqlQuery q(db);
    const QSet<QString> issuers = [&] { QSet<QString> s; for (const QJsonValue &v : QJsonDocument::fromJson(meta("issuers", "[]").toUtf8()).array()) s << v.toString(); return s; }();
    bool applied = false;
    if (!l.sigOk) why = "bad signature";
    else if (l.type == "SIGNED_ISSUE" && l.p.size() == 8) {
        if (!issuers.contains(l.pub)) why = "issuer not on the server's issuer list";
        else {
            q.prepare("INSERT OR IGNORE INTO coins(hash,owner,amount,spent,issuer,updated,last,asset) VALUES(?,?,?,0,?,?,?,'')");
            for (const QVariant &v : {QVariant(l.p[5]), QVariant(l.p[6]), QVariant(l.p[7].toLongLong()), QVariant(l.pub), QVariant(l.ts), QVariant(l.hash)}) q.addBindValue(v);
            applied = q.exec();
        }
    } else if ((l.type == "SIGNED_TRANSFER" && l.p.size() == 9) || (l.type == "SIGNED_VOTE" && l.p.size() == 7)) {
        q.prepare("SELECT owner, spent, amount, asset FROM coins WHERE hash=?"); q.addBindValue(l.coin()); q.exec();
        if (!q.next()) why = "unknown coin";
        else if (q.value(0).toString() != l.pub) why = "signer is not the owner";
        else if (q.value(1).toInt()) why = "coin already spent";
        else if (l.type == "SIGNED_TRANSFER" && q.value(2).toLongLong() != l.p[7].toLongLong()) why = "amount mismatch";
        else if (l.type == "SIGNED_VOTE" && !q.value(3).toString().isEmpty()) why = "only EVOTE coins can vote";
        else if (l.type == "SIGNED_TRANSFER" && !q.value(3).toString().isEmpty() && asset(q.value(3).toString()).frozen) why = "token frozen";
        else {
            QSqlQuery u(db);
            if (l.type == "SIGNED_TRANSFER") { u.prepare("UPDATE coins SET owner=?, updated=?, last=? WHERE hash=?"); u.addBindValue(l.p[6]); }
            else u.prepare("UPDATE coins SET spent=1, updated=?, last=? WHERE hash=?");
            u.addBindValue(l.ts); u.addBindValue(l.hash); u.addBindValue(l.coin());
            applied = u.exec();
        }
    } else if (l.type == "SIGNED_ASSET" && l.p.size() == 11 && !ledger.isEmpty() && ledger == l.p[5] && !asset(l.p[5]).id.isEmpty()) {
        applied = true;          // a token ledger's first line = a copy of its creation line, already applied from the EVOTE ledger
    } else if (l.type == "SIGNED_ASSET" && l.p.size() == 11) {          // a user token is created
        static const QRegularExpression hex64("^[0-9a-f]{64}$"), symRe("^[A-Z0-9]{2,10}$");
        const QString aid = l.p[5], sym = QString::fromUtf8(QByteArray::fromBase64(l.p[6].toLatin1())), name = QString::fromUtf8(QByteArray::fromBase64(l.p[7].toLatin1()));
        bool okc = false; const qint64 cap = l.p[8].toLongLong(&okc);
        QSqlQuery t(db); t.prepare("SELECT 1 FROM assets WHERE id=? OR symbol=?"); t.addBindValue(aid); t.addBindValue(sym); t.exec();
        if (!hex64.match(aid).hasMatch() || !symRe.match(sym).hasMatch() || sym == "EVOTE" || !okc || cap < 1 || cap > 1000000000) why = "token values";
        else if (t.next()) why = "token id or symbol already exists";
        else {
            qint64 minted = 0;
            if (l.p[9] == "pct") {                       // the treasury's share: one coin every replica makes the same way
                const qint64 fee = (cap * l.p[10].toLongLong() + 99) / 100;
                if (fee > 0) {
                    QSqlQuery c(db); c.prepare("INSERT OR IGNORE INTO coins(hash,owner,amount,spent,issuer,updated,last,asset) VALUES(?,?,?,0,?,?,?,?)");
                    for (const QVariant &v : {QVariant(l.coin()), QVariant(meta("server_pub")), QVariant(fee), QVariant(l.pub), QVariant(l.ts), QVariant(l.hash), QVariant(aid)}) c.addBindValue(v);
                    c.exec(); minted = fee;
                }
            }
            q.prepare("INSERT INTO assets(id,creator,symbol,name,cap,minted,fee_mode,frozen,ts) VALUES(?,?,?,?,?,?,?,0,?)");
            for (const QVariant &v : {QVariant(aid), QVariant(l.pub), QVariant(sym), QVariant(name), QVariant(cap), QVariant(minted), QVariant(l.p[9]), QVariant(l.ts)}) q.addBindValue(v);
            applied = q.exec();
        }
    } else if (l.type == "SIGNED_ASSET_ISSUE" && l.p.size() == 9) {   // the creator mints, up to the cap
        const Asset a = asset(l.p[5]); bool oka = false; const qint64 amt = l.p[8].toLongLong(&oka);
        QSqlQuery t(db); t.prepare("SELECT 1 FROM coins WHERE hash=?"); t.addBindValue(l.p[6]); t.exec();
        if (a.id.isEmpty()) why = "unknown token";
        else if (a.creator != l.pub) why = "only the token creator can mint it";
        else if (a.frozen) why = "token frozen";
        else if (!oka || amt < 1 || !isAddress(l.p[7])) why = "token issue values";
        else if (t.next()) why = "coin id already exists";
        else if (a.minted + amt > a.cap) why = "over the supply cap";
        else {
            q.prepare("INSERT INTO coins(hash,owner,amount,spent,issuer,updated,last,asset) VALUES(?,?,?,0,?,?,?,?)");
            for (const QVariant &v : {QVariant(l.p[6]), QVariant(l.p[7]), QVariant(amt), QVariant(l.pub), QVariant(l.ts), QVariant(l.hash), QVariant(a.id)}) q.addBindValue(v);
            applied = q.exec();
            QSqlQuery u(db); u.prepare("UPDATE assets SET minted=minted+? WHERE id=?"); u.addBindValue(amt); u.addBindValue(a.id); u.exec();
        }
    } else if (l.type == "SIGNED_ASSET_FREEZE" && l.p.size() == 7) {  // the treasury freezes / unfreezes a token
        if (!issuers.contains(l.pub)) why = "issuer not on the server's issuer list";
        else if (asset(l.p[5]).id.isEmpty()) why = "unknown token";
        else if (l.p[6] != "0" && l.p[6] != "1") why = "freeze values";
        else { q.prepare("UPDATE assets SET frozen=? WHERE id=?"); q.addBindValue(l.p[6].toInt()); q.addBindValue(l.p[5]); applied = q.exec(); }
    } else if (l.type == "SIGNED_ASSET_DELIST" && l.p.size() == 7) {  // the treasury delists a token (1) or takes it back in the grace period (0)
        if (!issuers.contains(l.pub)) why = "issuer not on the server's issuer list";
        else if (asset(l.p[5]).id.isEmpty()) why = "unknown token";
        else if (l.p[6] != "0" && l.p[6] != "1") why = "delist values";
        else { q.prepare("UPDATE assets SET delisted=? WHERE id=?"); q.addBindValue(l.p[6] == "1" ? l.ts : qint64(0)); q.addBindValue(l.p[5]); applied = q.exec(); }
    } else if ((l.type == "SIGNED_BALLOT" && l.p.size() == 10) || (l.type == "SIGNED_BALLOT_CLOSE" && l.p.size() == 6) || (l.type == "SIGNED_BVOTE" && l.p.size() == 8)) {
        applied = true;          // ballot rounds (signature checked above): recorded; the Ballot tab reads the rounds live from the server
    } else why = "unknown line type";
    QSqlQuery ins(db);
    ins.prepare("INSERT OR IGNORE INTO lines(ledger,id,hash,coin,line) VALUES(?,?,?,?,?)");
    ins.addBindValue(ledger.isNull() ? QStringLiteral("") : ledger);   // never NULL: the column is NOT NULL and OR IGNORE would drop the row
    ins.addBindValue(id); ins.addBindValue(l.hash); ins.addBindValue(l.coin()); ins.addBindValue(l.raw);
    ins.exec();
    return applied;
}

bool OfflineLedger::loadSnapshot(Api &api, const QJsonObject &boot, QString &msg, const QString &ledger) {
    QJsonObject r;
    if (!api.call("snapshot", ledger.isEmpty() ? QJsonObject() : QJsonObject{{"ledger", ledger}}, r)) { msg = "snapshot: " + api.lastError; return false; }
    const QJsonObject c = r.value("checkpoint").toObject();
    const QString sfx = ledger.isEmpty() ? QString() : ":" + ledger;      // per-ledger meta keys
    if (c.isEmpty()) { if (!ledger.isEmpty()) setMeta("cursor" + sfx, "0"); return true; }   // no checkpoint yet: pull everything
    if (!ledger.isEmpty() && c.value("ledger").toString() != ledger) { msg = "the server sent another ledger's checkpoint - refused"; return false; }
    const QString data = r.value("data").toString();
    QStringList parts{"EVOTE-CHECKPOINT", ledger.isEmpty() ? "1" : "2"};
    if (!ledger.isEmpty()) parts << ledger;                  // a token's checkpoint names its ledger in what is signed
    parts << QString::number(qint64(c.value("line_id").toDouble())) << QString::number(qint64(c.value("count").toDouble()))
          << c.value("head").toString() << c.value("state_hash").toString() << QString::number(qint64(c.value("created").toDouble()));
    const QString m = parts.join('|');
    if (!ledger.isEmpty() && qint64(c.value("count").toDouble()) < meta("checkpoint_count" + sfx, "0").toLongLong()) { msg = "the server offers an older checkpoint for a token than one already verified - refused"; return false; }
    if (!evote::verify(rawFromPubId(boot.value("serverPub").toString()), m.toUtf8(), QByteArray::fromBase64(c.value("sig").toString().toLatin1()))) {
        msg = "checkpoint signature is not valid for this server - refused"; return false;
    }
    if (sha256Hex(data.toUtf8()) != c.value("state_hash").toString()) { msg = "checkpoint data does not match its signed hash - refused"; return false; }
    const QJsonObject d = QJsonDocument::fromJson(data.toUtf8()).object();
    const QJsonArray owners = d.value("owners").toArray();
    QSqlQuery q(db);
    QSqlQuery qa(db);                        // [id, creatorIdx, symbol, name, cap, minted, feeMode, feeArg, frozen, ts, lineHash, delisted (EVOTE's registry)]
    qa.prepare("INSERT OR REPLACE INTO assets(id,creator,symbol,name,cap,minted,fee_mode,frozen,ts,delisted) VALUES(?,?,?,?,?,?,?,?,?,?)");
    for (const QJsonValue &av : d.value("assets").toArray()) {
        const QJsonArray a = av.toArray();
        if (!ledger.isEmpty() && a[0].toString() != ledger) continue;
        const qint64 del = a.size() > 11 ? qint64(a[11].toDouble()) : (ledger.isEmpty() ? 0 : asset(ledger).delisted);
        qa.addBindValue(a[0].toString()); qa.addBindValue(owners[a[1].toInt()].toString()); qa.addBindValue(a[2].toString()); qa.addBindValue(a[3].toString());
        qa.addBindValue(qint64(a[4].toDouble())); qa.addBindValue(qint64(a[5].toDouble())); qa.addBindValue(a[6].toString()); qa.addBindValue(a[8].toInt()); qa.addBindValue(qint64(a[9].toDouble()));
        qa.addBindValue(del); qa.exec();
    }
    q.prepare("INSERT OR REPLACE INTO coins(hash,owner,amount,spent,issuer,updated,last,asset) VALUES(?,?,?,?,?,?,?,?)");
    for (const QJsonValue &tv : d.value("tokens").toArray()) {
        const QJsonArray t = tv.toArray();   // [hash, ownerIdx, amount, spent, issuerIdx, ts, updated, lastHash, received, asset]
        if (!ledger.isEmpty() && (t.size() < 10 || t[9].toString() != ledger)) continue;
        q.addBindValue(t[0].toString()); q.addBindValue(owners[t[1].toInt()].toString()); q.addBindValue(qint64(t[2].toDouble()));
        q.addBindValue(t[3].toInt()); q.addBindValue(owners[t[4].toInt()].toString()); q.addBindValue(qint64(t[6].toDouble())); q.addBindValue(t[7].toString());
        q.addBindValue(t.size() > 9 ? t[9].toString() : QString());
        q.exec();
    }
    setMeta("cursor" + sfx, QString::number(qint64(c.value("line_id").toDouble())));
    setMeta("checkpoint" + sfx, QString::number(qint64(c.value("line_id").toDouble())));
    if (ledger.isEmpty()) setMeta("total_lines", QString::number(qint64(c.value("count").toDouble())));
    setMeta("checkpoint_count" + sfx, QString::number(qint64(c.value("count").toDouble())));
    return true;
}
/* one token's own ledger: from its signed checkpoint the first time, then its lines (its own numbering) */
bool OfflineLedger::syncToken(Api &api, const QJsonObject &boot, const QString &id, qint64 &done, qint64 &added, qint64 &skipped, QString &msg) {
    const QString key = "cursor:" + id;
    if (meta(key).isEmpty()) {
        db.transaction();
        if (!loadSnapshot(api, boot, msg, id)) { db.rollback(); return false; }
        if (meta(key).isEmpty()) setMeta(key, "0");
        db.commit();
        done += meta("checkpoint_count:" + id, "0").toLongLong();     // the lines inside its checkpoint count as held
    }
    qint64 cursor = meta(key).toLongLong();
    for (;;) {
        QJsonObject r;
        if (!api.call("pull", QJsonObject{{"since", double(cursor)}, {"ledger", id}}, r)) {
            if (api.lastError.contains("removed") || api.lastError.contains("no such token")) { dropToken(id); return true; }   // delisted and removed meanwhile
            msg = "download stopped: " + api.lastError + " - press again to continue"; return false;
        }
        const QJsonArray lines = r.value("lines").toArray();
        if (lines.isEmpty()) break;
        db.transaction();
        for (const QJsonValue &v : lines) {
            const QJsonObject o = v.toObject(); Line l; QString why;
            if (!parseLine(o.value("line").toString(), l)) { skipped++; continue; }
            if (!applyLine(l, qint64(o.value("id").toDouble()), why, id)) skipped++;
            cursor = qint64(o.value("id").toDouble()); done++; added++;
        }
        setMeta(key, QString::number(cursor));
        db.commit();
        if (lines.size() < 400) break;
    }
    return true;
}
void OfflineLedger::dropToken(const QString &id) {      // a token this copy no longer carries (or whose ledger was removed)
    QSqlQuery q(db);
    q.prepare("DELETE FROM coins WHERE asset=?"); q.addBindValue(id); q.exec();
    q.prepare("DELETE FROM lines WHERE ledger=?"); q.addBindValue(id); q.exec();
    for (const QString &k : {"cursor:" + id, "checkpoint:" + id, "checkpoint_count:" + id}) { QSqlQuery d(db); d.prepare("DELETE FROM meta WHERE k=?"); d.addBindValue(k); d.exec(); }
}

bool OfflineLedger::sync(Api &api, const std::function<bool(qint64, qint64)> &progress, QString &msg) {
    QJsonObject boot;
    if (!api.call("boot", {}, boot)) { msg = "server unreachable: " + api.lastError; return false; }
    const QString pub = boot.value("serverPub").toString();
    const QString pinned = meta("server_pub");
    if (!pinned.isEmpty() && pinned != pub) { msg = "this server's key is different from the one this ledger was downloaded from - refused (use Reset to start over with another server)"; return false; }
    QJsonArray iss; for (const QJsonValue &v : boot.value("issuers").toArray()) iss.append(v.toObject().value("pub"));
    setMeta("server_pub", pub); setMeta("server_url", api.base);
    setMeta("issuers", QString::fromUtf8(QJsonDocument(iss).toJson(QJsonDocument::Compact)));
    setMeta("ballot", QString::fromUtf8(QJsonDocument(boot.value("ballot").toObject()).toJson(QJsonDocument::Compact)));
    const qint64 serverTotal = qint64(boot.value("counts").toObject().value("lines").toDouble());
    const bool sep = boot.value("ledgers").toObject().value("v").toInt() >= 2;    // the server keeps one ledger per token
    if (sep) {
        const QString ep = QString::number(qint64(boot.value("ledgers").toObject().value("epoch").toDouble()));
        if (meta("epoch") != ep) {          // the server moved to one ledger per token (or started over): this copy is rebuilt
            QSqlQuery q(db);
            for (const char *t : {"DELETE FROM coins", "DELETE FROM lines", "DELETE FROM assets",
                                  "DELETE FROM meta WHERE k LIKE 'cursor%' OR k LIKE 'checkpoint%' OR k IN ('total_lines','synced_at')"}) q.exec(t);
            setMeta("epoch", ep);
        }
    }

    // The server may delete lines older than a newer checkpoint (ledger trimming). If its checkpoint is
    // past where this copy stopped, the missing lines may be gone: rebuild from the new signed checkpoint.
    const QJsonObject cp = boot.value("checkpoint").toObject();
    const qint64 cpLine = qint64(cp.value("line_id").toDouble()), cpCount = qint64(cp.value("count").toDouble());
    if (cpCount && cpCount < meta("checkpoint_count", "0").toLongLong()) { msg = "the server offers an older checkpoint than one already verified - refused"; return false; }
    if (!meta("cursor").isEmpty() && cpLine > meta("cursor").toLongLong()) {
        QSqlQuery q(db); q.exec("DELETE FROM coins"); q.exec("DELETE FROM lines"); q.exec("DELETE FROM assets");
        for (const char *k : {"cursor", "checkpoint", "total_lines"}) { QSqlQuery d(db); d.prepare("DELETE FROM meta WHERE k=?"); d.addBindValue(k); d.exec(); }
        q.exec("DELETE FROM meta WHERE k LIKE 'cursor:%' OR k LIKE 'checkpoint:%'");   // the token ledgers start again from their checkpoints too
    }
    if (meta("cursor").isEmpty()) {                          // first download: start from the signed checkpoint
        db.transaction();
        if (!loadSnapshot(api, boot, msg)) { db.rollback(); return false; }
        if (meta("cursor").isEmpty()) setMeta("cursor", "0");
        db.commit();
    }
    qint64 cursor = meta("cursor").toLongLong(), done = lineCount(), added = 0, skipped = 0;
    for (;;) {
        if (!progress(done, serverTotal)) { msg = QString("paused at %1 of %2 lines - press again to continue").arg(done).arg(serverTotal); return true; }
        QJsonObject r;
        QJsonObject pullBody{{"since", double(cursor)}};
        if (!sep && !carryAll()) pullBody.insert("assets", QJsonArray::fromStringList(carried()));   // (shared-ledger servers) EVOTE + only the carried tokens
        if (!api.call("pull", pullBody, r)) { msg = "download stopped: " + api.lastError + " - press again to continue"; return false; }
        const QJsonArray lines = r.value("lines").toArray();
        if (lines.isEmpty()) break;
        db.transaction();
        for (const QJsonValue &v : lines) {
            const QJsonObject o = v.toObject(); Line l; QString why;
            if (!parseLine(o.value("line").toString(), l)) { skipped++; continue; }
            if (!applyLine(l, qint64(o.value("id").toDouble()), why)) skipped++;
            cursor = qint64(o.value("id").toDouble()); done++; added++;
        }
        setMeta("cursor", QString::number(cursor)); setMeta("total_lines", QString::number(done));
        db.commit();
        if (lines.size() < 400) break;
    }
    if (sep) {                              // each carried token's own ledger
        QStringList ids;
        QJsonObject reg; QSet<QString> removed;
        if (api.call("assets", {}, reg))
            for (const QJsonValue &v : reg.value("tokens").toArray()) {
                const QJsonObject t = v.toObject();
                if (t.value("removed").toBool()) removed << t.value("id").toString();
                else if (carryAll()) ids << t.value("id").toString();
            }
        if (!carryAll()) ids = carried();
        for (const QString &id : removed) dropToken(id);
        for (const QString &id : ids) {
            if (removed.contains(id)) continue;
            if (!syncToken(api, boot, id, done, added, skipped, msg)) { setMeta("total_lines", QString::number(done)); return false; }
        }
        setMeta("total_lines", QString::number(done));     // EVOTE's lines + the carried tokens' lines
    }
    setMeta("synced_at", QString::number(QDateTime::currentSecsSinceEpoch()));
    progress(done, serverTotal);
    msg = QString("Ledger up to date: %1 lines (%2 new%3).").arg(done).arg(added).arg(skipped ? QString(", %1 skipped").arg(skipped) : QString());
    return true;
}

// ---------------------------------------------------------------- offline voucher check
VerifyReport OfflineLedger::verify(const QStringList &all, const QStringList &spends, bool remember) {
    VerifyReport rep; rep.ledgerAge = ageText();
    const QSet<QString> issuers = [&] { QSet<QString> s; for (const QJsonValue &v : QJsonDocument::fromJson(meta("issuers", "[]").toUtf8()).array()) s << v.toString(); return s; }();
    const QJsonObject bal = ballot();
    QSet<QString> options; for (const QJsonValue &v : bal.value("options").toArray()) options << v.toString();
    const qint64 now = QDateTime::currentSecsSinceEpoch();
    QMap<QString, QVector<Line>> prov;                       // coin -> voucher lines about it (history)
    for (const QString &raw : all) { Line l; if (parseLine(raw, l) && l.sigOk) prov[l.coin()] << l; }

    QSet<QString> inThisVoucher;
    for (const QString &raw : spends) {
        VerifyItem it; Line l;
        if (!parseLine(raw, l)) { it.message = "not a valid signed line"; rep.items << it; continue; }
        it.kind = l.type == "SIGNED_VOTE" ? "vote" : "transfer"; it.coin = l.coin(); it.from = l.pub;
        if (l.type == "SIGNED_TRANSFER") { it.to = l.p.value(6); it.amount = l.p.value(7).toLongLong(); }
        else it.option = QString::fromUtf8(QByteArray::fromBase64(l.p.value(5).toLatin1()));
        auto fail = [&](const QString &m) { it.state = VerifyItem::Invalid; it.message = m; rep.items << it; };
        if (!l.sigOk) { fail("INVALID SIGNATURE - this line was not signed by the coin's owner key"); continue; }
        if (l.type == "SIGNED_TRANSFER") {
            const qint64 exp = l.p.value(8).toLongLong();
            if (exp < l.ts || exp - l.ts > MAX_EXPIRY_SEC) { fail("bad expiry"); continue; }
            if (now > exp) { fail(QString("EXPIRED at %1").arg(QDateTime::fromSecsSinceEpoch(exp).toString("yyyy-MM-dd HH:mm"))); continue; }
        } else {
            if (bal.value("closed").toBool()) { fail("the ballot was closed when the ledger was downloaded"); continue; }
            if (!options.isEmpty() && !options.contains(it.option)) { fail("\"" + it.option + "\" is not an option on the ballot"); continue; }
        }
        if (inThisVoucher.contains(it.coin)) { fail("DOUBLE SPEND inside this voucher - the same coin appears twice"); continue; }
        inThisVoucher << it.coin;

        QSqlQuery q(db); q.prepare("SELECT owner, spent, amount, last, asset FROM coins WHERE hash=?"); q.addBindValue(it.coin); q.exec();
        if (q.next()) {
            const QString owner = q.value(0).toString(), last = q.value(3).toString();
            it.asset = q.value(4).toString();
            if (!it.asset.isEmpty()) {
                const Asset a = asset(it.asset); it.symbol = a.symbol;
                if (l.type == "SIGNED_VOTE") { fail("TOKEN COIN - only EVOTE coins can vote"); continue; }
                if (a.frozen) { fail("TOKEN FROZEN - " + a.symbol + " was frozen by the admin when the ledger was downloaded"); continue; }
                if (a.delisted) { fail("TOKEN DELISTED - " + a.symbol + " was delisted by the admin: its coins can no longer move"); continue; }
            }
            if (last == l.hash) { fail("ALREADY REDEEMED - this exact spend is already in the ledger"); continue; }
            if (q.value(1).toInt()) { fail("ALREADY SPENT - the coin was used for a vote"); continue; }
            if (owner != l.pub) { fail("NOT THE OWNER - at the time of the ledger the coin belongs to " + shortAddr(owner)); continue; }
            if (l.type == "SIGNED_TRANSFER" && q.value(2).toLongLong() != it.amount) { fail("amount does not match the coin's weight"); continue; }
            it.state = VerifyItem::Valid; it.message = "OK - signed by the owner, unspent in your ledger copy";
            if (l.type == "SIGNED_VOTE") it.amount = q.value(2).toLongLong();
        } else {
            // coin newer than the ledger copy: accept it only if the voucher carries its full history
            QString owner; qint64 amount = 0; bool chain = false;
            QVector<Line> h = prov.value(it.coin);
            std::sort(h.begin(), h.end(), [](const Line &a, const Line &b) { return a.ts < b.ts; });
            for (const Line &x : h) {
                if (x.type == "SIGNED_ISSUE" && x.p.size() == 8 && issuers.contains(x.pub) && owner.isEmpty()) { owner = x.p[6]; amount = x.p[7].toLongLong(); chain = true; }
                else if (x.type == "SIGNED_ASSET_ISSUE" && x.p.size() == 9 && owner.isEmpty()) {   // a token coin: minted by its token's creator
                    const Asset a = asset(x.p[5]);
                    if (!a.id.isEmpty() && a.creator == x.pub) { owner = x.p[7]; amount = x.p[8].toLongLong(); chain = true; it.asset = a.id; it.symbol = a.symbol; }
                }
                else if (chain && x.type == "SIGNED_TRANSFER" && x.hash != l.hash && x.pub == owner && x.p.value(7).toLongLong() == amount) owner = x.p[6];
            }
            if (!chain) { fail("UNKNOWN COIN - not in your ledger copy and the voucher has no history for it (update the ledger when online)"); continue; }
            if (!it.asset.isEmpty() && l.type == "SIGNED_VOTE") { fail("TOKEN COIN - only EVOTE coins can vote"); continue; }
            if (owner != l.pub) { fail("NOT THE OWNER according to the coin's own history"); continue; }
            if (l.type == "SIGNED_TRANSFER" && amount != it.amount) { fail("amount does not match the coin's weight"); continue; }
            it.state = VerifyItem::ValidByHistory; it.amount = amount;
            it.message = "OK by its own history - the coin is newer than your ledger copy, so a later spend can't be ruled out";
        }
        // remembered for the rest of the meet: the same coin shown again in a different spend is a double spend
        QSqlQuery s(db); s.prepare("SELECT line_hash, recipient, ts FROM seen WHERE coin=?"); s.addBindValue(it.coin); s.exec();
        bool dup = false;
        while (s.next()) {
            if (s.value(0).toString() == l.hash) { it.state = VerifyItem::Warning; it.message = "ALREADY CHECKED - the same voucher was shown earlier (" + QDateTime::fromSecsSinceEpoch(s.value(2).toLongLong()).toString("HH:mm") + ")"; }
            else { dup = true; it.state = VerifyItem::Invalid;
                   it.message = "DOUBLE PRESENTATION - this coin was already presented at " + QDateTime::fromSecsSinceEpoch(s.value(2).toLongLong()).toString("HH:mm") + " in a different spend (to " + (s.value(1).toString().startsWith("vote: ") ? s.value(1).toString() : shortAddr(s.value(1).toString())) + ")"; }
        }
        if (remember && !dup && it.state != VerifyItem::Warning) {
            QSqlQuery ins(db); ins.prepare("INSERT OR IGNORE INTO seen(coin,line_hash,recipient,ts) VALUES(?,?,?,?)");
            ins.addBindValue(it.coin); ins.addBindValue(l.hash); ins.addBindValue(it.kind == "vote" ? QString("vote: ") + it.option : it.to); ins.addBindValue(now); ins.exec();
        }
        if (it.state == VerifyItem::Valid || it.state == VerifyItem::ValidByHistory) {
            if (it.asset.isEmpty()) rep.validWeightTo[it.kind == "vote" ? "vote: " + it.option : it.to] += it.amount;
            else rep.validTokensTo[it.symbol + "|" + it.to] += it.amount;      // never counted as EVOTE weight
        }
        rep.items << it;
    }
    return rep;
}

} // namespace evote
