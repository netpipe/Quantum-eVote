#include "nodeledger.h"
#include <QDateTime>
#include <QJsonDocument>
#include <QRegularExpression>
#include <QSqlError>
#include <QSqlQuery>
#include <QUuid>
#include <QVariant>
#include <algorithm>

namespace evote {

QJsonObject Ballot::toJson() const {
    return QJsonObject{{"question", question}, {"options", QJsonArray::fromStringList(options)}, {"closed", closed}};
}

bool digits(const QString &s) {
    if (s.isEmpty()) return false;
    for (QChar c : s) if (c < '0' || c > '9') return false;
    return true;
}
qint64 toIntSat(const QString &s) {
    QString t = s; while (t.size() > 1 && t[0] == '0') t.remove(0, 1);
    if (t.size() > 18) return std::numeric_limits<qint64>::max();
    return t.toLongLong();
}
bool b64StrictDecode(const QString &s, QByteArray &out) {
    // PHP strict mode: only the alphabet (+ '=' padding at the end), whitespace ignored
    QByteArray b; for (QChar c : s) if (!c.isSpace()) b += c.toLatin1();
    static const QRegularExpression re("^[A-Za-z0-9+/]*={0,2}$");
    if (!re.match(QString::fromLatin1(b)).hasMatch()) return false;
    const QByteArray body = QByteArray(b).replace("=", "");
    if (body.size() % 4 == 1) return false;
    out = QByteArray::fromBase64(b);
    return true;
}
static QByteArray phpTrim(const QByteArray &s) {
    const QByteArray ws(" \t\n\r\0\x0B", 6);
    int a = 0, b = s.size();
    while (a < b && ws.contains(s[a])) a++;
    while (b > a && ws.contains(s[b - 1])) b--;
    return s.mid(a, b - a);
}
static bool hex64(const QString &s) { static const QRegularExpression re("^[0-9a-f]{64}$"); return re.match(s).hasMatch(); }

NodeLedger::NodeLedger(const QString &file) {
    conn = "nodeledger-" + QUuid::createUuid().toString();
    db = QSqlDatabase::addDatabase("QSQLITE", conn);
    db.setDatabaseName(file);
    db.open();
    QSqlQuery q(db);
    q.exec("PRAGMA journal_mode=WAL");
    q.exec("CREATE TABLE IF NOT EXISTS lines (seq INTEGER PRIMARY KEY, hash TEXT UNIQUE NOT NULL, line TEXT NOT NULL,"
           " site_id INTEGER NOT NULL DEFAULT -1, site_rejected INTEGER NOT NULL DEFAULT 0, recv INTEGER NOT NULL)");
    {   bool has = false; QSqlQuery c(db); c.exec("PRAGMA table_info(lines)");
        while (c.next()) if (c.value(1).toString() == "site_ledger") has = true;
        c.finish();                                         // an open read keeps the table locked: the ALTER would fail silently
        if (!has && !q.exec("ALTER TABLE lines ADD COLUMN site_ledger TEXT NOT NULL DEFAULT ''")) qWarning("node ledger: could not add site_ledger: %s", qPrintable(q.lastError().text())); }
    q.exec("CREATE TABLE IF NOT EXISTS orphans (line TEXT PRIMARY KEY, mode INTEGER NOT NULL, ts INTEGER NOT NULL)");
    q.exec("CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)");
    q.exec("CREATE TABLE IF NOT EXISTS orders (anchor TEXT NOT NULL, seq INTEGER NOT NULL, line TEXT NOT NULL, PRIMARY KEY(anchor, seq))");
    q.exec("CREATE TABLE IF NOT EXISTS conflict_lines (hash TEXT PRIMARY KEY, line TEXT NOT NULL, ts INTEGER NOT NULL)");
    q.exec("SELECT hash, line FROM conflict_lines");
    while (q.next()) m_conflictRaw.insert(q.value(0).toString(), q.value(1).toString());
    q.exec("SELECT seq, line, site_id, site_rejected, site_ledger FROM lines ORDER BY seq");
    while (q.next()) {
        Entry e;
        if (!parseLine(q.value(1).toString(), e.l)) continue;
        e.seq = q.value(0).toLongLong(); e.siteId = q.value(2).toLongLong(); e.siteRejected = q.value(3).toInt(); e.siteLedger = q.value(4).toString();
        m_index.insert(e.l.hash, m_entries.size());
        m_nonces.insert(e.l.pub + '|' + e.l.nonce);
        m_entries << e; m_seq = qMax(m_seq, e.seq);
    }
    {   QSqlQuery o(db); o.exec("SELECT anchor, seq, line FROM orders ORDER BY anchor, seq");
        while (o.next()) {
            Line x; if (!parseLine(o.value(2).toString(), x) || x.p.size() != 7) continue;
            const QByteArray hs = QByteArray::fromBase64(x.p[6].toLatin1());
            for (int i = 0; i + 32 <= hs.size(); i += 32) m_endorse[QString::fromLatin1(hs.mid(i, 32).toHex())].insert(x.pub);
            m_anchorSeq[x.pub] = qMax(m_anchorSeq.value(x.pub), o.value(1).toLongLong());
            m_orderKeys.insert(x.pub + '|' + o.value(1).toString());
        } }
    const QJsonObject b = QJsonDocument::fromJson(meta("ballot", "{}").toUtf8()).object();
    ballot.question = b.value("question").toString();
    for (const QJsonValue &o : b.value("options").toArray()) ballot.options << o.toString();
    ballot.closed = b.value("closed").toBool(); ballot.ts = qint64(b.value("ts").toDouble()); ballot.signer = b.value("signer").toString();
    replay();
}
NodeLedger::~NodeLedger() { db.close(); db = QSqlDatabase(); QSqlDatabase::removeDatabase(conn); }

qint64 NodeLedger::now() const { return QDateTime::currentSecsSinceEpoch() + clockOffset; }
QString NodeLedger::meta(const QString &k, const QString &def) const {
    QSqlQuery q(db); q.prepare("SELECT v FROM meta WHERE k=?"); q.addBindValue(k);
    return q.exec() && q.next() ? q.value(0).toString() : def;
}
void NodeLedger::setMeta(const QString &k, const QString &v) {
    QSqlQuery q(db); q.prepare("INSERT OR REPLACE INTO meta(k,v) VALUES(?,?)"); q.addBindValue(k); q.addBindValue(v); q.exec();
}
void NodeLedger::clearMeta(const QString &likePattern) { QSqlQuery q(db); q.prepare("DELETE FROM meta WHERE k LIKE ?"); q.addBindValue(likePattern); q.exec(); }
QString NodeLedger::assetOf(const Line &v) const {
    const QStringList &p = v.p;
    if ((v.type == "SIGNED_ASSET_ISSUE" || v.type == "SIGNED_ASSET_FREEZE") && p.size() > 5) return p[5];
    if (v.type == "SIGNED_BALLOT" && p.size() > 6) return p[6] == "-" ? QString() : p[6];
    if (v.type == "SIGNED_TRANSFER" && p.size() > 5) { auto t = m_tokens.constFind(p[5]); return t == m_tokens.constEnd() ? QString() : t->asset; }
    if ((v.type == "SIGNED_BVOTE" || v.type == "SIGNED_BALLOT_CLOSE") && p.size() > 5) { auto b = m_rounds.constFind(p[5]); return b == m_rounds.constEnd() ? QString() : b->asset; }
    return QString();                                    // EVOTE lines, and the token registry (creation / delist) on the EVOTE ledger
}
void NodeLedger::beginBatch() { if (m_batch++ == 0) db.transaction(); }
void NodeLedger::endBatch() {
    if (m_batch == 0 || --m_batch > 0) return;
    db.commit();
    if (m_dirty) replay();
}

// The website's ingest_one_tx(), same order of checks, same error words.
NodeLedger::Result NodeLedger::check(const Line &v, Mode mode) {
    Result r; r.hash = v.hash;
    auto fail = [&](const QString &e) { r.err = e; return r; };
    auto note = [&](const QString &coin, const QString &kind, const QString &first) {
        r.conflict = true;
        if (!m_conflictRaw.contains(v.hash) && m_conflictRaw.size() < 100000) {
            m_conflictRaw.insert(v.hash, v.raw);
            QSqlQuery c(db); c.prepare("INSERT OR IGNORE INTO conflict_lines(hash,line,ts) VALUES(?,?,?)");
            c.addBindValue(v.hash); c.addBindValue(v.raw); c.addBindValue(QDateTime::currentSecsSinceEpoch()); c.exec();
        }
        for (const Conflict &c : m_conflicts) if (c.second == v.hash) return;
        m_conflicts << Conflict{coin, kind, first, v.hash};
    };
    const QStringList &p = v.p;
    if (m_nonces.contains(v.pub + '|' + v.nonce)) { r.dup = true; return fail("nonce replay"); }
    if (mode != Site) { const QString ast = assetOf(v);
        if (!ast.isEmpty()) { auto a = m_assets.constFind(ast); if (a != m_assets.constEnd() && a->delisted) return fail("token delisted by the admin"); } }

    if (v.type == "SIGNED_ISSUE") {
        if (p.size() != 8) return fail("issue fields");
        if (mode != Site && !issuers.contains(v.pub)) return fail("not an issuer");   // the website enforces its own issuer list
        if (!digits(p[7])) return fail("issue values");
        const qint64 amt = toIntSat(p[7]);
        if (!hex64(p[5]) || rawFromPubId(p[6]).isEmpty() || amt < 1 || amt > MAX_COIN_WEIGHT) return fail("issue values");
    } else if (v.type == "SIGNED_VOTE") {
        if (p.size() != 7) return fail("vote fields");
        QByteArray cand;
        if (!b64StrictDecode(p[5], cand) || phpTrim(cand).isEmpty() || cand.size() > 200) return fail("candidate");
        if (mode == New) {
            if (ballot.closed) return fail("ballot closed");
            if (!ballot.options.contains(QString::fromUtf8(cand)) || QString::fromUtf8(cand).toUtf8() != cand) return fail("not a ballot option");
        }
        if (mode != Site) {
            auto t = m_tokens.constFind(p[6]);
            if (t == m_tokens.constEnd()) { r.orphan = true; return fail("orphan"); }
            if (t->owner != v.pub) return fail("not owner");
            if (!t->asset.isEmpty()) return fail("only EVOTE coins can vote");
            if (t->spent) { note(p[6], "double-spend vote", t->history.value(t->history.size() - 1)); return fail("already spent"); }
        }
    } else if (v.type == "SIGNED_TRANSFER") {
        if (p.size() != 9) return fail("transfer fields");
        if (!digits(p[7]) || !digits(p[8])) return fail("transfer values");
        const qint64 amt = toIntSat(p[7]), exp = toIntSat(p[8]);
        if (rawFromPubId(p[6]).isEmpty() || amt < 1) return fail("transfer values");
        if (exp < v.ts || exp - v.ts > MAX_EXPIRY_SEC) return fail("bad expiry");
        if (mode == New && now() > exp) return fail("expired");
        if (mode != Site) {
            auto t = m_tokens.constFind(p[5]);
            if (t == m_tokens.constEnd()) { r.orphan = true; return fail("orphan"); }
            if (t->owner != v.pub) {
                // a previous owner signing the same coin again = double spend attempt (the site says "not owner")
                for (const QString &h : t->history) { const QString l = lineOf(h); Line x; if (parseLine(l, x) && x.type == "SIGNED_TRANSFER" && x.pub == v.pub) { note(p[5], "double-spend transfer", h); break; } }
                return fail("not owner");
            }
            if (t->spent) { note(p[5], "double-spend transfer", t->history.value(t->history.size() - 1)); return fail("already spent"); }
            if (t->amount != amt) return fail("amount mismatch");
            if (!t->asset.isEmpty()) { auto a = m_assets.constFind(t->asset); if (a != m_assets.constEnd() && a->frozen) return fail("token frozen by the admin"); }
        }
    } else if (v.type == "SIGNED_ASSET") {                   // a user token is created
        if (p.size() != 11) return fail("token fields");
        QByteArray sym, name;
        if (!hex64(p[5]) || !b64StrictDecode(p[6], sym) || !b64StrictDecode(p[7], name) || !digits(p[8])) return fail("token values");
        static const QRegularExpression symRe("^[A-Z0-9]{2,10}$");
        const QString symS = QString::fromLatin1(sym), nameS = QString::fromUtf8(name);
        if (!symRe.match(symS).hasMatch() || symS == "EVOTE") return fail("symbol: 2-10 capital letters / digits (not EVOTE)");
        static const QRegularExpression badName("[\\x00-\\x1f\\x7f|]");
        if (nameS.toUtf8() != name || phpTrim(name).isEmpty() || nameS.toUcs4().size() > 48 || badName.match(nameS).hasMatch()) return fail("name: 1-48 characters");
        const qint64 cap = toIntSat(p[8]);
        if (cap < 1 || cap > ASSET_MAX_CAP) return fail("supply cap: 1 to " + QString::number(ASSET_MAX_CAP));
        if (mode != Site) {
            if (m_assets.contains(p[5])) return fail("token id already exists");
            for (const Asset &a : m_assets) if (a.symbol == symS) return fail("symbol " + symS + " is taken");
            if (!assetModes.contains(p[9])) return fail("this creation fee option is switched off by the admin");
            if (p[9] == "pct") {
                if (!digits(p[10]) || toIntSat(p[10]) != assetFeePct) return fail(QString("the creation fee is %1% of the supply").arg(assetFeePct));
            } else {
                QStringList refs; for (const QString &x : p[10].split(',')) if (!x.isEmpty() && !refs.contains(x)) refs << x;
                if (refs.isEmpty() || refs.size() > ASSET_MAX_FEE_REFS) return fail("name the fee payment lines");
                qint64 paid = 0;
                for (const QString &h : refs) {
                    if (!hex64(h)) return fail("fee payment reference");
                    Line fl; if (!m_index.contains(h) || !parseLine(lineOf(h), fl) || fl.type != "SIGNED_TRANSFER") { r.orphan = true; return fail("fee payment not on the ledger yet"); }
                    const auto coin = m_tokens.constFind(fl.p.value(5));
                    if (fl.pub != v.pub || fl.p.value(6) != treasury || (coin != m_tokens.constEnd() && !coin->asset.isEmpty())) return fail("the fee must be EVOTE sent by the creator to the treasury address");
                    if (m_feeRefs.contains(h)) return fail("that fee payment was already used for another token");
                    paid += toIntSat(fl.p.value(7));
                }
                if (paid < assetFlatFee) return fail(QString("the creation fee is %1 EVOTE (paid %2)").arg(assetFlatFee).arg(paid));
            }
        }
    } else if (v.type == "SIGNED_ASSET_ISSUE") {             // the creator mints, up to the cap
        if (p.size() != 9) return fail("token issue fields");
        const auto a = m_assets.constFind(p[5]);
        if (mode != Site) {
            if (a == m_assets.constEnd()) { r.orphan = true; return fail("orphan"); }
            if (a->creator != v.pub) return fail("only the token creator can mint it");
            if (a->frozen) return fail("token frozen by the admin");
        }
        if (!hex64(p[6]) || rawFromPubId(p[7]).isEmpty() || !digits(p[8]) || toIntSat(p[8]) < 1) return fail("token issue values");
        if (mode != Site) {
            if (m_tokens.contains(p[6])) return fail("coin id already exists");
            if (a->minted + toIntSat(p[8]) > a->cap) return fail(QString("over the supply cap (%1 left)").arg(a->cap - a->minted));
        }
    } else if (v.type == "SIGNED_ASSET_FREEZE") {            // an issuer freezes / unfreezes a token
        if (p.size() != 7) return fail("freeze fields");
        if (mode != Site) {
            if (!issuers.contains(v.pub)) return fail("not an issuer");
            if (!m_assets.contains(p[5])) { r.orphan = true; return fail("orphan"); }
        }
        if (p[6] != "0" && p[6] != "1") return fail("freeze values");
    } else if (v.type == "SIGNED_ASSET_DELIST") {            // an issuer delists a token (1) or takes it back in the grace period (0)
        if (p.size() != 7) return fail("delist fields");
        if (mode != Site) {
            if (!issuers.contains(v.pub)) return fail("not an issuer");
            auto a = m_assets.constFind(p[5]); if (a == m_assets.constEnd()) { r.orphan = true; return fail("orphan"); }
            if (p[6] != "0" && p[6] != "1") return fail("delist values");
            if ((p[6] == "1") == (a->delisted > 0)) return fail(p[6] == "1" ? "already delisted" : "not delisted");
        } else if (p[6] != "0" && p[6] != "1") return fail("delist values");
    } else if (v.type == "SIGNED_BALLOT") {                  // a ballot round (website: same checks, same order, same words)
        if (p.size() != 10) return fail("ballot fields");
        QByteArray q, oj;
        if (!hex64(p[5]) || (p[6] != "-" && !hex64(p[6])) || !b64StrictDecode(p[7], q) || !b64StrictDecode(p[8], oj) || !digits(p[9])) return fail("ballot values");
        auto textOk = [](const QByteArray &b, int max) {
            static const QRegularExpression ctl("[\\x{00}-\\x{1f}\\x{7f}]");
            const QString s = QString::fromUtf8(b);
            return s.toUtf8() == b && !phpTrim(b).isEmpty() && s.toUcs4().size() <= max && !ctl.match(s).hasMatch();
        };
        if (!textOk(q, 200)) return fail("question: 1-200 characters");
        const QJsonDocument od = QJsonDocument::fromJson(oj); QStringList opts; bool okOpts = od.isArray();
        for (const QJsonValue &o : od.array()) { if (!o.isString()) { okOpts = false; break; } const QByteArray ob = o.toString().toUtf8();
            if (!textOk(ob, 60) || phpTrim(ob) != ob) { okOpts = false; break; } opts << o.toString(); }
        if (!okOpts || opts.size() < 2 || opts.size() > 12 || opts.removeDuplicates() > 0) return fail("options: 2-12 different answers, up to 60 characters each");
        const qint64 closes = toIntSat(p[9]);
        if (closes != 0 && closes <= v.ts) return fail("the closing time must be after the ballot opens");
        if (mode != Site) {
            if (m_rounds.contains(p[5])) return fail("ballot id already exists");
            if (p[6] == "-") { if (!issuers.contains(v.pub)) return fail("only an issuer can open an EVOTE ballot"); }
            else { auto a = m_assets.constFind(p[6]); if (a == m_assets.constEnd()) { r.orphan = true; return fail("orphan"); }
                   if (a->creator != v.pub) return fail("only the token creator can open a ballot for it"); }
        }
    } else if (v.type == "SIGNED_BALLOT_CLOSE") {
        if (p.size() != 6) return fail("ballot close fields");
        if (mode != Site) {
            auto b = m_rounds.constFind(p[5]); if (b == m_rounds.constEnd()) { r.orphan = true; return fail("orphan"); }
            if (b->creator != v.pub) return fail("only the ballot creator can close it");
            if (b->closed) return fail("ballot already closed");
        }
    } else if (v.type == "SIGNED_BVOTE") {                   // a vote that does not spend the coin
        if (p.size() != 8) return fail("vote fields");
        QByteArray cand;
        if (!b64StrictDecode(p[6], cand) || phpTrim(cand).isEmpty() || cand.size() > 200) return fail("candidate");
        if (mode != Site) {
            auto b = m_rounds.constFind(p[5]); if (b == m_rounds.constEnd()) { r.orphan = true; return fail("orphan"); }
            if (b->closed || (b->closes && ((mode == New && now() > b->closes) || v.ts > b->closes))) return fail("ballot closed");
            if (!b->options.contains(QString::fromUtf8(cand)) || QString::fromUtf8(cand).toUtf8() != cand) return fail("not a ballot option");
            auto t = m_tokens.constFind(p[7]); if (t == m_tokens.constEnd()) { r.orphan = true; return fail("orphan"); }
            if (t->owner != v.pub) return fail("not owner");
            if (t->spent) return fail("already spent");
            if (t->asset != b->asset) return fail(b->asset.isEmpty() ? "only EVOTE coins can vote in this ballot" : "only coins of this ballot's token can vote in it");
            if (!t->asset.isEmpty()) { auto a = m_assets.constFind(t->asset); if (a != m_assets.constEnd() && a->frozen) return fail("token frozen by the admin"); }
            if (m_roundVotes.contains(p[5] + '|' + p[7])) return fail("this coin already voted in this ballot");
        }
    } else {
        return fail("unknown type");
    }
    r.ok = true;
    return r;
}

NodeLedger::Result NodeLedger::admit(const QString &raw, Mode mode, qint64 siteId, const QString &ledger) {
    Result r;
    if (raw.size() > MAX_LINE_LEN) { r.err = "oversize"; return r; }
    Line v;
    if (!parseLine(raw, v) || !v.sigOk || v.sig.size() != 64 || rawFromPubId(v.pub).isEmpty()) { r.err = "bad signature"; return r; }
    r.hash = v.hash;
    auto it = m_index.constFind(v.hash);
    if (it != m_index.constEnd()) {
        // a line we hold unconfirmed that the site now confirms: take the site's position in the order
        Entry &x = m_entries[*it];
        // a token ledger's first line is a copy of its creation line: that one keeps its number on the EVOTE ledger
        const bool genesisCopy = !ledger.isEmpty() && x.l.type == "SIGNED_ASSET";
        if (mode == Site && siteId >= 0 && !genesisCopy && (x.siteId != siteId || x.siteLedger != ledger)) {
            x.siteId = siteId; x.siteLedger = ledger; x.siteRejected = false; persistSiteId(v.hash, siteId, ledger);
            if (m_batch) m_dirty = true; else replay();
        }
        r.dup = true; r.err = "duplicate"; return r;
    }
    if (v.ts > now() + 3600) { r.err = "timestamp in future"; return r; }
    if (!carries(assetOf(v))) { r.err = "token not carried by this node"; return r; }
    if (m_dirty && mode != Site) replay();
    // already confirmed by the anchors: like a site-confirmed line, it takes its place in the agreed order
    // even if this node had let another spend of the coin through first
    const bool anchoredLine = mode != Site && isAnchored(v.hash);
    r = check(v, anchoredLine ? Site : mode);
    if (!r.ok) { if (r.orphan) addOrphan(raw, mode); return r; }
    store(v, mode == Site ? siteId : -1, mode == Site ? ledger : QString());
    if (anchoredLine) { if (m_batch) m_dirty = true; else replay(); return r; }
    // A Site line can land anywhere in the order -> replay. New/History lines passed check() against
    // the current state, so applying them on top gives the same result as a full replay.
    if (mode == Site) { if (m_batch) m_dirty = true; else replay(); }
    else { Entry &e = m_entries.last(); e.status = applyOne(e); }
    return r;
}

void NodeLedger::store(const Line &v, qint64 siteId, const QString &ledger) {
    Entry e; e.l = v; e.siteId = siteId; e.siteLedger = ledger; e.seq = ++m_seq; e.endorsements = endorsementsOf(v.hash); e.anchored = isAnchored(v.hash);
    m_index.insert(v.hash, m_entries.size());
    m_nonces.insert(v.pub + '|' + v.nonce);
    m_entries << e;
    QSqlQuery q(db);
    q.prepare("INSERT OR IGNORE INTO lines(seq,hash,line,site_id,recv,site_ledger) VALUES(?,?,?,?,?,?)");
    q.addBindValue(e.seq); q.addBindValue(v.hash); q.addBindValue(v.raw); q.addBindValue(siteId); q.addBindValue(QDateTime::currentSecsSinceEpoch()); q.addBindValue(ledger.isNull() ? QStringLiteral("") : ledger);   // never NULL: the column is NOT NULL and OR IGNORE would drop the row
    q.exec();
    QSqlQuery d(db); d.prepare("DELETE FROM orphans WHERE line=?"); d.addBindValue(v.raw); d.exec();
}
void NodeLedger::persistSiteId(const QString &hash, qint64 siteId, const QString &ledger) {
    QSqlQuery q(db); q.prepare("UPDATE lines SET site_id=?, site_ledger=?, site_rejected=0 WHERE hash=?"); q.addBindValue(siteId); q.addBindValue(ledger.isNull() ? QStringLiteral("") : ledger); q.addBindValue(hash); q.exec();
}
void NodeLedger::markSiteRejected(const QString &hash, const QString &why) {
    auto it = m_index.constFind(hash); if (it == m_index.constEnd()) return;
    if (m_entries[*it].siteId >= 0) return;
    m_entries[*it].siteRejected = true; m_entries[*it].status = "rejected by the website: " + why;
    QSqlQuery q(db); q.prepare("UPDATE lines SET site_rejected=1 WHERE hash=?"); q.addBindValue(hash); q.exec();
    if (m_batch) m_dirty = true; else replay();
}
void NodeLedger::addOrphan(const QString &line, Mode mode) {
    QSqlQuery q(db); q.prepare("INSERT OR IGNORE INTO orphans(line,mode,ts) VALUES(?,?,?)");
    q.addBindValue(line.trimmed()); q.addBindValue(int(mode)); q.addBindValue(QDateTime::currentSecsSinceEpoch()); q.exec();
}
int NodeLedger::orphanCount() const { QSqlQuery q(db); q.exec("SELECT COUNT(*) FROM orphans"); return q.next() ? q.value(0).toInt() : 0; }

// like push_lines(): up to 4 passes over parked lines, drop the ones that fail for good, forget after 24 h
int NodeLedger::retryOrphans() {
    int total = 0;
    for (int pass = 0; pass < 4; pass++) {
        QSqlQuery q(db); q.exec("SELECT line, mode FROM orphans ORDER BY rowid LIMIT 400");
        QVector<QPair<QString, int>> rows; while (q.next()) rows << qMakePair(q.value(0).toString(), q.value(1).toInt());
        if (rows.isEmpty()) break;
        bool progress = false;
        for (const auto &row : rows) {
            QSqlQuery d(db); d.prepare("DELETE FROM orphans WHERE line=?"); d.addBindValue(row.first); d.exec();
            const Result r = admit(row.first, Mode(row.second));
            if (r.ok) { progress = true; total++; }
        }
        if (!progress) break;
    }
    QSqlQuery old(db); old.prepare("DELETE FROM orphans WHERE ts < ?"); old.addBindValue(QDateTime::currentSecsSinceEpoch() - 86400); old.exec();
    return total;
}

QVector<Entry> NodeLedger::orderedEntries() const {
    QVector<Entry> arr;
    for (const Entry &e : m_entries) if (!e.siteRejected) arr << e;
    std::stable_sort(arr.begin(), arr.end(), [](const Entry &a, const Entry &b) {
        if (a.siteId >= 0 && b.siteId >= 0) {
            if (a.siteLedger != b.siteLedger) return a.siteLedger.isEmpty() ? true : b.siteLedger.isEmpty() ? false : a.siteLedger < b.siteLedger;
            return a.siteId < b.siteId;
        }
        if (a.siteId >= 0) return true;
        if (b.siteId >= 0) return false;
        // then anchor-confirmed lines (conflicting spends can't both be confirmed, so any fixed order works)
        if (a.anchored != b.anchored) return a.anchored;
        if (a.anchored) return a.l.ts != b.l.ts ? a.l.ts < b.l.ts : a.l.hash < b.l.hash;
        return a.seq < b.seq;   // not confirmed by a site: the order this node accepted them in (signer-chosen
                                // timestamps can't reorder anything; peers sync in their own accepted order)
    });
    return arr;
}

QString NodeLedger::applyOne(const Entry &e) {   // "retry", "" applied, or the reason it does nothing
    QHash<QString, QString> &spendOf = m_spendOf;
        const Line &l = e.l; const QStringList &p = l.p;
        if (!removedAssets.isEmpty() && l.type != "SIGNED_ASSET" && l.type != "SIGNED_ASSET_DELIST") {
            const QString ast = assetOf(l); if (!ast.isEmpty() && removedAssets.contains(ast)) return "token ledger removed by the website";
        }
        if (l.type == "SIGNED_ISSUE" && p.size() == 8) {
            if (!issuers.contains(l.pub) && e.siteId < 0) return "issuer not on this node's issuer list";
            const qint64 amt = digits(p[7]) ? toIntSat(p[7]) : 0;
            if (!hex64(p[5]) || amt < 1 || amt > MAX_COIN_WEIGHT) return "issue values";
            if (m_tokens.contains(p[5])) return "coin already issued";
            Token t; t.hash = p[5]; t.owner = p[6]; t.amount = amt; t.issuer = l.pub; t.ts = l.ts; t.updated = l.ts; t.history << l.hash;
            m_tokens.insert(t.hash, t);
        } else if (l.type == "SIGNED_ASSET" && p.size() == 11) {
            QByteArray sym, name; static const QRegularExpression symRe("^[A-Z0-9]{2,10}$");
            if (!hex64(p[5]) || !b64StrictDecode(p[6], sym) || !b64StrictDecode(p[7], name) || !digits(p[8])) return "token values";
            const QString symS = QString::fromLatin1(sym); const qint64 cap = toIntSat(p[8]);
            if (!symRe.match(symS).hasMatch() || symS == "EVOTE" || cap < 1 || cap > ASSET_MAX_CAP) return "token values";
            if (m_assets.contains(p[5])) return "token already exists";
            for (const Asset &x : m_assets) if (x.symbol == symS) return "symbol taken";
            Asset a; a.id = p[5]; a.creator = l.pub; a.symbol = symS; a.name = QString::fromUtf8(name); a.cap = cap; a.feeMode = p[9]; a.feeArg = p[10]; a.ts = l.ts; a.line = l.hash;
            if (p[9] == "pct" && digits(p[10])) {         // the treasury's share: one coin every replica makes the same way
                const qint64 fee = (cap * toIntSat(p[10]) + 99) / 100;
                if (fee > 0) {
                    Token t; t.hash = sha256Hex(("EVOTE-ASSET-FEE|" + p[5]).toUtf8()); t.owner = treasury; t.amount = fee; t.issuer = l.pub; t.ts = l.ts; t.updated = l.ts; t.history << l.hash; t.asset = a.id;
                    m_tokens.insert(t.hash, t); a.minted = fee;
                }
            } else if (p[9] == "flat") { for (const QString &x : p[10].split(',')) if (!x.isEmpty()) m_feeRefs.insert(x); }
            m_assets.insert(a.id, a);
        } else if (l.type == "SIGNED_ASSET_ISSUE" && p.size() == 9) {
            auto a = m_assets.find(p[5]);
            if (a == m_assets.end()) return "retry";
            const qint64 amt = digits(p[8]) ? toIntSat(p[8]) : 0;
            if (a->creator != l.pub) return "only the token creator can mint it";
            if (a->frozen) return "token frozen";
            if (a->delisted && e.siteId < 0) return "token delisted";   // lines the website confirmed came before its delist
            if (!hex64(p[6]) || amt < 1) return "token issue values";
            if (m_tokens.contains(p[6])) return "coin already issued";
            if (a->minted + amt > a->cap) return "over the supply cap";
            Token t; t.hash = p[6]; t.owner = p[7]; t.amount = amt; t.issuer = l.pub; t.ts = l.ts; t.updated = l.ts; t.history << l.hash; t.asset = a->id;
            m_tokens.insert(t.hash, t); a->minted += amt;
        } else if (l.type == "SIGNED_BALLOT" && p.size() == 10) {
            if (m_rounds.contains(p[5]) || !hex64(p[5]) || !digits(p[9])) return "ballot exists or bad values";
            QByteArray q, oj; if (!b64StrictDecode(p[7], q) || !b64StrictDecode(p[8], oj)) return "ballot values";
            const QJsonDocument od = QJsonDocument::fromJson(oj); if (!od.isArray()) return "ballot values";
            QStringList opts; for (const QJsonValue &o : od.array()) opts << o.toString();
            QStringList dd = opts; dd.removeDuplicates();
            if (opts.size() < 2 || opts.size() > 12 || dd.size() != opts.size()) return "ballot values";
            Round b; b.id = p[5]; b.question = QString::fromUtf8(q); b.options = opts; b.closes = toIntSat(p[9]); b.ts = l.ts; b.creator = l.pub; b.line = l.hash;
            if (p[6] == "-") { if (!issuers.contains(l.pub) && e.siteId < 0) return "issuer not on this node's issuer list"; }
            else { auto a = m_assets.constFind(p[6]); if (a == m_assets.constEnd()) return "retry"; if (a->creator != l.pub) return "only the token creator can open a ballot for it"; b.asset = p[6]; }
            m_rounds.insert(b.id, b);
        } else if (l.type == "SIGNED_BALLOT_CLOSE" && p.size() == 6) {
            auto b = m_rounds.find(p[5]); if (b == m_rounds.end()) return "retry";
            if (b->creator == l.pub) b->closed = true;
        } else if (l.type == "SIGNED_BVOTE" && p.size() == 8) {
            auto b = m_rounds.constFind(p[5]); auto t = m_tokens.constFind(p[7]);
            if (b == m_rounds.constEnd() || t == m_tokens.constEnd() || t->owner != l.pub) return "retry";
            QByteArray cand; if (!b64StrictDecode(p[6], cand)) return "candidate";
            const QString key = p[5] + '|' + p[7];
            if (m_roundVotes.contains(key)) return "this coin already voted in this ballot";
            if (b->closed || (b->closes && l.ts > b->closes)) return "ballot closed";
            if (t->spent || t->asset != b->asset || !b->options.contains(QString::fromUtf8(cand))) return "vote not valid for this ballot";
            if (!t->asset.isEmpty() && m_assets.value(t->asset).frozen) return "token frozen";
            if (!t->asset.isEmpty() && m_assets.value(t->asset).delisted && e.siteId < 0) return "token delisted";
            RoundVote rv; rv.round = p[5]; rv.coin = p[7]; rv.candidate = QString::fromUtf8(cand); rv.voter = l.pub; rv.amount = t->amount; rv.ts = l.ts; rv.hash = l.hash;
            m_roundVotes.insert(key, rv);
        } else if (l.type == "SIGNED_ASSET_FREEZE" && p.size() == 7) {
            if (!issuers.contains(l.pub) && e.siteId < 0) return "issuer not on this node's issuer list";
            auto a = m_assets.find(p[5]);
            if (a == m_assets.end()) return "retry";
            if (p[6] == "0" || p[6] == "1") a->frozen = p[6] == "1";
        } else if (l.type == "SIGNED_ASSET_DELIST" && p.size() == 7) {
            if (!issuers.contains(l.pub) && e.siteId < 0) return "issuer not on this node's issuer list";
            auto a = m_assets.find(p[5]);
            if (a == m_assets.end()) return "retry";
            if (p[6] == "1" && !a->delisted) a->delisted = l.ts; else if (p[6] == "0") a->delisted = 0;
        } else if (l.type == "SIGNED_TRANSFER" && p.size() == 9) {
            auto t = m_tokens.find(p[5]);
            if (t == m_tokens.end() || t->owner != l.pub) return "retry";
            if (t->spent) { m_conflicts << Conflict{p[5], "transfer after spend", spendOf.value(p[5]), l.hash}; return "coin already spent"; }
            const qint64 amt = digits(p[7]) ? toIntSat(p[7]) : -1;
            if (t->amount != amt) return "amount mismatch";
            if (!t->asset.isEmpty() && m_assets.value(t->asset).frozen) return "token frozen";
            if (!t->asset.isEmpty() && m_assets.value(t->asset).delisted && e.siteId < 0) return "token delisted";
            t->owner = p[6]; t->updated = l.ts; t->history << l.hash; spendOf.insert(p[5], l.hash);
        } else if (l.type == "SIGNED_VOTE" && p.size() == 7) {
            QByteArray cand; if (!b64StrictDecode(p[5], cand) || phpTrim(cand).isEmpty()) return "candidate";
            auto t = m_tokens.find(p[6]);
            if (t == m_tokens.end() || t->owner != l.pub) return "retry";
            if (!t->asset.isEmpty()) return "only EVOTE coins can vote";
            if (t->spent) { m_conflicts << Conflict{p[6], "double spend", spendOf.value(p[6]), l.hash}; return "coin already spent"; }
            t->spent = true; t->updated = l.ts; t->history << l.hash; spendOf.insert(p[6], l.hash);
            m_votes.insert(p[6], Vote{QString::fromUtf8(cand), l.pub, l.hash, l.ts, t->amount});
        } else return "unknown type";
        return QString();
}

// The website's replay(): same order, same per-type rules, same retry passes.
void NodeLedger::replay() {
    m_dirty = false;
    decideTies();
    for (Entry &e : m_entries) { e.endorsements = endorsementsOf(e.l.hash); e.anchored = isAnchored(e.l.hash); }
    m_tokens.clear(); m_votes.clear(); m_assets.clear(); m_feeRefs.clear(); m_rounds.clear(); m_roundVotes.clear();
    QVector<Conflict> admissionConflicts = m_conflicts; m_conflicts.clear();
    m_spendOf.clear();
    const QVector<Entry> arr = orderedEntries();
    QHash<QString, QString> status;
    QVector<Entry> pending, waitingConfirmed;
    // A confirmed line (site or anchors) that waits for its coin is retried right after every line that
    // applies, before the next unconfirmed line gets a turn: otherwise an unconfirmed spend could take the
    // coin first just because the coin's issue line itself is not confirmed yet.
    auto retryConfirmed = [&] {
        for (bool progress = true; progress && !waitingConfirmed.isEmpty();) {
            progress = false; QVector<Entry> still;
            for (const Entry &w : waitingConfirmed) { const QString s = applyOne(w); if (s == "retry") still << w; else { status.insert(w.l.hash, s); progress = true; } }
            waitingConfirmed = still;
        }
    };
    for (const Entry &e : arr) {
        const QString s = applyOne(e);
        if (s == "retry") { if (e.siteId >= 0 || e.anchored) waitingConfirmed << e; else pending << e; continue; }
        status.insert(e.l.hash, s);
        if (s.isEmpty()) retryConfirmed();
    }
    pending = waitingConfirmed + pending;
    for (int pass = 0; !pending.isEmpty() && pass < 50; pass++) {
        const int before = pending.size(); QVector<Entry> next;
        for (const Entry &e : pending) { const QString s = applyOne(e); if (s == "retry") next << e; else status.insert(e.l.hash, s); }
        pending = next;
        if (pending.size() == before) break;
    }
    for (const Entry &e : pending) {   // lost to an earlier spend in the order (e.g. the site confirmed another one)
        const Line &l = e.l; const QString coin = l.coin();
        const auto t = m_tokens.constFind(coin);
        if (t != m_tokens.constEnd()) {
            for (const QString &h : t->history) { Line x; if (parseLine(lineOf(h), x) && x.type == "SIGNED_TRANSFER" && x.pub == l.pub && x.hash != l.hash) { m_conflicts << Conflict{coin, "double spend (lost on order)", h, l.hash}; break; } }
            status.insert(l.hash, "signer is not the owner in the agreed order (double spend that lost)");
        } else status.insert(l.hash, "coin unknown");
    }
    for (Entry &e : m_entries) e.status = e.siteRejected ? (e.status.isEmpty() ? QString("rejected by the website") : e.status) : status.value(e.l.hash);
    // keep admission-time conflict notes (rejected lines never enter the ledger) without duplicates
    for (const Conflict &c : admissionConflicts) {
        bool seen = false; for (const Conflict &x : m_conflicts) if (x.second == c.second) { seen = true; break; }
        if (!seen && !m_index.contains(c.second)) m_conflicts << c;
    }
}

QString NodeLedger::lineOf(const QString &hash) const { auto it = m_index.constFind(hash); return it == m_index.constEnd() ? QString() : m_entries[*it].l.raw; }
QVector<Token> NodeLedger::coinsOf(const QString &owner) const {
    QVector<Token> out; for (const Token &t : m_tokens) if (t.owner == owner && !t.spent && t.asset.isEmpty()) out << t;
    std::sort(out.begin(), out.end(), [](const Token &a, const Token &b) { return a.updated != b.updated ? a.updated < b.updated : a.hash < b.hash; });
    return out;
}
QVector<Token> NodeLedger::tokenCoinsOf(const QString &owner) const {
    QVector<Token> out; for (const Token &t : m_tokens) if (t.owner == owner && !t.spent && !t.asset.isEmpty()) out << t;
    std::sort(out.begin(), out.end(), [](const Token &a, const Token &b) { return a.asset != b.asset ? a.asset < b.asset : a.hash < b.hash; });
    return out;
}
QMap<QString, qint64> NodeLedger::tally() const { QMap<QString, qint64> m; for (const Vote &v : m_votes) m[v.candidate] += v.amount; return m; }
QStringList NodeLedger::unconfirmedLines() const {
    // only lines that are in effect here: a spend of a coin the site refused would only be parked there forever
    QStringList out; for (const Entry &e : orderedEntries()) if (e.siteId < 0 && !e.siteRejected && e.status.isEmpty()) out << e.l.raw; return out;
}
QString NodeLedger::stateHash() const {
    QStringList rows;
    for (const Token &t : m_tokens) rows << QString("%1:%2:%3:%4").arg(t.hash, t.owner).arg(t.amount).arg(t.spent ? 1 : 0) + (t.asset.isEmpty() ? QString() : ":" + t.asset);
    for (const Asset &a : m_assets) rows << QString("a:%1:%2:%3:%4:%5").arg(a.id, a.symbol).arg(a.cap).arg(a.minted).arg(a.frozen ? 1 : 0) + (a.delisted ? ":d" : "");
    for (const Round &b : m_rounds) rows << QString("b:%1:%2:%3:%4:%5").arg(b.id, b.asset, b.creator).arg(b.closed ? 1 : 0).arg(b.options.join('\x1f'));
    for (const RoundVote &x : m_roundVotes) rows << QString("bv:%1:%2:%3:%4:%5").arg(x.round, x.coin, x.candidate, x.voter).arg(x.amount);
    for (auto it = m_votes.constBegin(); it != m_votes.constEnd(); ++it) rows << QString("v:%1:%2:%3").arg(it.key(), it->candidate, it->voter);
    rows.sort();
    return sha256Hex(rows.join('\n').toUtf8());
}

} // namespace evote

namespace evote {
// ---------------------------------------------------------------- anchors (Phase B)
int NodeLedger::endorsementsOf(const QString &hash) const {
    int n = 0; for (const QString &a : m_endorse.value(hash)) if (anchors.contains(a)) n++; return n;
}
bool NodeLedger::isAnchored(const QString &hash) const {
    const int t = effectiveThreshold(); return t > 0 && (endorsementsOf(hash) >= t || m_decided.contains(hash));
}
// Competing spends of one coin by one signer, where every anchor has voted and none reached the threshold
// (e.g. 1-1 with two anchors): the one with most votes wins, equal votes -> lowest hash. Every node computes
// the same winner from the same signed votes. An anchor only signs a spend that is in effect for it, so the
// loser never gains votes afterwards.
QSet<QString> NodeLedger::decideTies() {
    const QSet<QString> before = m_decided;
    m_decided.clear();
    const int t = effectiveThreshold();
    if (t <= 0) return {};
    QHash<QString, QStringList> groups;
    for (auto it = m_endorse.constBegin(); it != m_endorse.constEnd(); ++it) {
        QString raw = lineOf(it.key()); if (raw.isEmpty()) raw = m_conflictRaw.value(it.key());
        Line l; if (raw.isEmpty() || !parseLine(raw, l)) continue;
        if (l.type != "SIGNED_TRANSFER" && l.type != "SIGNED_VOTE") continue;
        groups[l.coin() + '|' + l.pub] << it.key();
    }
    for (auto g = groups.constBegin(); g != groups.constEnd(); ++g) {
        if (g->size() < 2) continue;
        QSet<QString> voters; int best = -1; QString winner; bool settled = false;
        for (const QString &h : *g) {
            const int n = endorsementsOf(h);
            if (n >= t) { settled = true; break; }
            for (const QString &a : m_endorse.value(h)) if (anchors.contains(a)) voters.insert(a);
            if (n > best || (n == best && h < winner)) { best = n; winner = h; }
        }
        if (!settled && voters.size() == anchors.size()) m_decided.insert(winner);
    }
    return m_decided - before;
}
// ORDER|1|anchorPub|ts|nonce|seq|base64(32-byte line hashes...)|sig
bool NodeLedger::acceptOrder(const QString &raw, QString *err) {
    auto fail = [&](const QString &e) { if (err) *err = e; return false; };
    if (raw.size() > 64 * 1024) return fail("oversize");
    Line o;
    if (!parseLine(raw, o) || !o.sigOk || o.type != "ORDER" || o.p.size() != 7) return fail("bad order record");
    if (!anchors.contains(o.pub)) return fail("not an anchor");
    if (!digits(o.p[5])) return fail("bad sequence");
    const qint64 seq = toIntSat(o.p[5]);
    if (m_orderKeys.contains(o.pub + '|' + QString::number(seq))) { if (err) *err = "duplicate"; return false; }
    const QByteArray hs = QByteArray::fromBase64(o.p[6].toLatin1());
    if (hs.isEmpty() || hs.size() % 32 != 0) return fail("bad hash list");
    bool flips = false; QStringList bring;
    for (int i = 0; i + 32 <= hs.size(); i += 32) {
        const QString h = QString::fromLatin1(hs.mid(i, 32).toHex());
        const bool before = isAnchored(h);
        m_endorse[h].insert(o.pub);
        if (!before && isAnchored(h)) { if (m_index.contains(h)) flips = true; else if (m_conflictRaw.contains(h)) bring << m_conflictRaw.value(h); }
    }
    for (const QString &h : decideTies()) { if (m_index.contains(h)) flips = true; else if (m_conflictRaw.contains(h)) bring << m_conflictRaw.value(h); }
    m_orderKeys.insert(o.pub + '|' + QString::number(seq));
    m_anchorSeq[o.pub] = qMax(m_anchorSeq.value(o.pub), seq);
    QSqlQuery q(db); q.prepare("INSERT OR IGNORE INTO orders(anchor,seq,line) VALUES(?,?,?)");
    q.addBindValue(o.pub); q.addBindValue(seq); q.addBindValue(o.raw); q.exec();
    if (flips) { if (m_batch) m_dirty = true; else replay(); }
    else for (Entry &e : m_entries) e.endorsements = endorsementsOf(e.l.hash);
    for (const QString &l : bring) admit(l, History);   // a refused spend the anchors chose after all
    return true;
}
int NodeLedger::pendingEndorsements(const QString &a) const {
    int n = 0; for (const Entry &e : m_entries) if (e.status.isEmpty() && !e.siteRejected && !m_endorse.value(e.l.hash).contains(a)) n++; return n;
}
// An anchor signs the lines that are in effect on it and that it hasn't signed yet - so it votes for at
// most one spend of a coin at a time, and switches only after another spend was confirmed by the others.
QString NodeLedger::makeOrder(const Key &k, int maxLines) {
    if (!anchors.contains(k.id)) return QString();
    if (m_dirty) replay();
    QByteArray hs; int n = 0;
    for (const Entry &e : orderedEntries()) {
        if (!e.status.isEmpty() || m_endorse.value(e.l.hash).contains(k.id)) continue;
        hs += QByteArray::fromHex(e.l.hash.toLatin1());
        if (++n >= maxLines) break;
    }
    if (!n) return QString();
    const QString line = makeLine(k, "ORDER", {QString::number(m_anchorSeq.value(k.id) + 1), QString::fromLatin1(hs.toBase64())});
    acceptOrder(line);
    return line;
}
QStringList NodeLedger::orderLines() const {
    QStringList out; QSqlQuery q(db); q.exec("SELECT line FROM orders ORDER BY anchor, seq"); while (q.next()) out << q.value(0).toString(); return out;
}

} // namespace evote
