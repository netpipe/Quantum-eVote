// EVOTE node ledger: the website's rules, line for line.
//
//  - admit()  = php-new3-3 ingest_one_tx(): what a NEW line must pass (signature, fields, issuer list,
//               max coin weight, expiry window, ballot open + option, owner, not spent). Same checks in
//               the same order with the same error words, so a node and the site accept/reject alike.
//  - replay() = the website's replay(): the state is rebuilt from the stored lines in one fixed order -
//               lines the site confirmed (by site line id) first, then the rest in the order this node
//               accepted them -
//               with retry passes for lines that arrive before the line they depend on. Every node that
//               holds the same lines computes the same coins, owners and votes.
#pragma once
#include "core.h"
#include <QHash>
#include <QSet>
#include <QSqlDatabase>

namespace evote {

static const qint64 MAX_COIN_WEIGHT = 1000000;
static const qint64 MAX_EXPIRY_SEC = 30 * 86400;
static const int MAX_LINE_LEN = 4096;

struct Ballot {
    QString question;
    QStringList options;
    bool closed = false;
    qint64 ts = 0;          // signed ballot time (standalone mode)
    QString signer;         // issuer that signed it ("" = from the bridged website)
    QJsonObject toJson() const;
};

struct Token { QString hash, owner, issuer; qint64 amount = 0, ts = 0, updated = 0; bool spent = false; QStringList history; QString asset; };   // asset = user token id ("" = EVOTE)
/* A user token on the shared ledger (SIGNED_ASSET): created by any key, minted by its creator up to the cap,
   frozen/unfrozen by an issuer. Token coins never vote and never count as EVOTE. */
struct Asset { QString id, creator, symbol, name, feeMode, feeArg, line; qint64 cap = 0, minted = 0, ts = 0, delisted = 0; bool frozen = false; };
static const qint64 ASSET_MAX_CAP = 1000000000;
/* A ballot round (SIGNED_BALLOT): EVOTE (opened by an issuer) or one token's (opened by its creator). A vote in
   it (SIGNED_BVOTE) does not spend the coin; each coin votes at most once per round, even after a transfer. */
struct Round { QString id, asset, creator, question, line; QStringList options; qint64 closes = 0, ts = 0; bool closed = false; };
struct RoundVote { QString round, coin, candidate, voter, hash; qint64 amount = 0, ts = 0; };
static const int ASSET_MAX_FEE_REFS = 20;
struct Vote { QString candidate, voter, hash; qint64 ts = 0, amount = 0; };
struct Conflict { QString coin, kind, first, second; };

struct Entry {
    Line l;
    qint64 siteId = -1;     // the bridged website's line id (its first-come order), -1 = not confirmed by a site
    QString siteLedger;     // which of the website's ledgers that id counts in: '' = EVOTE, a token id = that token's own ledger
    qint64 seq = 0;         // local arrival order
    bool siteRejected = false;
    int endorsements = 0;   // anchor nodes that signed this line into their order (Phase B)
    bool anchored = false;  // endorsed by at least `threshold` anchors
    QString status;         // after replay: "" applied, otherwise why it has no effect
};

class NodeLedger {
public:
    enum Mode {
        New,        // a fresh line (wallet, peer broadcast, local API): every website rule incl. clock + ballot
        History,    // a line a trusted peer already accepted earlier: no "expired now" / ballot-state checks
        Site        // a line the bridged website accepted (with its line id): format checks, order from the site
    };
    struct Result { bool ok = false; QString err; bool dup = false, orphan = false, conflict = false; QString hash; };

    explicit NodeLedger(const QString &dbFile);
    ~NodeLedger();

    Result admit(const QString &line, Mode mode, qint64 siteId = -1, const QString &ledger = QString());
    int retryOrphans();                       // after new lines: orphans whose coin now exists
    void markSiteRejected(const QString &hash, const QString &why);

    void beginBatch();                        // many lines (sync / pull): one transaction, one replay
    void endBatch();

    // configuration
    QSet<QString> issuers;                    // keys allowed to SIGNED_ISSUE (issuers.txt + bridged site's list)
    QString treasury;                         // gets the token creation fees (the bridged site's key, else the first issuer)
    int assetFeePct = 6;                      // token creation fee rules - same as the website's (taken from it when bridged)
    qint64 assetFlatFee = 10;
    QStringList assetModes{"pct", "flat"};
    // one ledger per token (website part 14): which token ledgers this node keeps (tokens.txt "carry all" / "carry <id>,<id>"),
    // and the tokens whose ledger the website removed after a delist
    bool carryAll = true;
    QSet<QString> carryIds, removedAssets;
    bool carries(const QString &asset) const { return asset.isEmpty() || ((carryAll || carryIds.contains(asset)) && !removedAssets.contains(asset)); }
    QString assetOf(const Line &v) const;     // the token ledger a line belongs to ('' = EVOTE / the token registry)
    QString siteLedgerOf(const QString &hash) const { auto it = m_index.constFind(hash); return it == m_index.constEnd() ? QString() : m_entries[*it].siteLedger; }
    void clearMeta(const QString &likePattern);
    Ballot ballot;
    qint64 now() const;                       // clock (tests can shift it)
    qint64 clockOffset = 0;

    // state (rebuilt by replay)
    const QHash<QString, Token> &tokens() const { return m_tokens; }
    const QHash<QString, Asset> &assets() const { return m_assets; }
    const QHash<QString, Round> &rounds() const { return m_rounds; }
    const QHash<QString, RoundVote> &roundVotes() const { return m_roundVotes; }   // key: round|coin
    const QHash<QString, Vote> &votes() const { return m_votes; }
    const QVector<Conflict> &conflicts() const { return m_conflicts; }
    const QVector<Entry> &entries() const { return m_entries; }
    QVector<Entry> orderedEntries() const;    // in replay order
    int orphanCount() const;
    QVector<Token> coinsOf(const QString &owner) const;          // EVOTE coins only
    QVector<Token> tokenCoinsOf(const QString &owner) const;     // user-token coins
    QMap<QString, qint64> tally() const;      // option -> weight
    QStringList unconfirmedLines() const;     // not yet confirmed by the site (to push)
    QString stateHash() const;                // compact fingerprint of coins + votes (nodes compare it)
    bool has(const QString &hash) const { return m_index.contains(hash); }
    qint64 siteIdOf(const QString &hash) const { auto it = m_index.constFind(hash); return it == m_index.constEnd() ? -2 : m_entries[*it].siteId; }
    QString lineOf(const QString &hash) const;

    QString meta(const QString &k, const QString &def = QString()) const;
    void setMeta(const QString &k, const QString &v);

    void replay();

    // ---- anchors (Phase B): known node keys that sign the order of the lines they accepted.
    // A line endorsed by >= threshold anchors is "anchor-confirmed" and goes before every unconfirmed
    // line, so all nodes pick the same winner of a double spend without a website.
    QStringList anchors;
    int threshold = 0;                         // 0 = anchors off
    int effectiveThreshold() const { return anchors.isEmpty() ? 0 : (threshold > 0 ? qMin(threshold, anchors.size()) : anchors.size() / 2 + 1); }
    bool acceptOrder(const QString &orderLine, QString *err = nullptr);   // verifies, stores, updates endorsements
    QString makeOrder(const Key &anchorKey, int maxLines = 500);         // next ORDER record for this anchor ("" = nothing new)
    QStringList orderLines() const;                                       // every stored ORDER record (for sync)
    int endorsementsOf(const QString &hash) const;
    int pendingEndorsements(const QString &anchorPub) const;              // lines in effect that this anchor hasn't signed yet

private:
    QSqlDatabase db;
    QString conn;
    QVector<Entry> m_entries;
    QHash<QString, int> m_index;               // hash -> entries index
    QSet<QString> m_nonces;                    // pub + '|' + nonce
    QHash<QString, Token> m_tokens;
    QHash<QString, Asset> m_assets;
    QHash<QString, Round> m_rounds;
    QHash<QString, RoundVote> m_roundVotes;
    QSet<QString> m_feeRefs;                  // EVOTE transfer lines already used to pay for a token
    QHash<QString, Vote> m_votes;
    QVector<Conflict> m_conflicts;
    qint64 m_seq = 0;
    int m_batch = 0;
    bool m_dirty = false;

    QHash<QString, QString> m_spendOf;
    QHash<QString, QSet<QString>> m_endorse;   // line hash -> anchors that signed it
    QHash<QString, qint64> m_anchorSeq;        // anchor -> highest ORDER seq stored
    QSet<QString> m_orderKeys;                 // anchor|seq already stored
    bool isAnchored(const QString &hash) const;
    QSet<QString> m_decided;                   // tie-break winners (all anchors voted, nobody reached the threshold)
    QSet<QString> decideTies();                // recompute m_decided, returns the newly decided hashes
    QHash<QString, QString> m_conflictRaw;     // refused double spends (raw line), in case anchors confirm one later
    QString applyOne(const Entry &e);
    Result check(const Line &v, Mode mode);
    void store(const Line &v, qint64 siteId, const QString &ledger = QString());
    void persistSiteId(const QString &hash, qint64 siteId, const QString &ledger = QString());
    void addOrphan(const QString &line, Mode mode);
};

// PHP ctype_digit + (int) with saturation (huge values behave like PHP_INT_MAX)
bool digits(const QString &s);
qint64 toIntSat(const QString &s);
// PHP base64_decode($s, true)
bool b64StrictDecode(const QString &s, QByteArray &out);

} // namespace evote
