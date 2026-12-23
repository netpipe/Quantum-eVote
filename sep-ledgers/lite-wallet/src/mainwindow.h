#pragma once
#include "core.h"
#include "ledger.h"
#include <QImage>
#include <QMainWindow>
#include <memory>

class QLineEdit; class QLabel; class QTableWidget; class QPlainTextEdit; class QSpinBox; class QProgressBar;
class QPushButton; class QTabWidget; class QComboBox; class QButtonGroup; class QVBoxLayout; class QCheckBox; class QRadioButton;

class MainWindow : public QMainWindow {
    Q_OBJECT
public:
    explicit MainWindow(const QString &dataDir, QWidget *parent = nullptr);
    ~MainWindow() override;

    // Actions (no dialogs) - the buttons call these; the GUI test drives them directly.
    QString serverUrl() const;
    void setServerUrl(const QString &url);
    bool openWalletJson(const QByteArray &json, const QString &pass);
    QByteArray createWallet(const QString &label, const QString &pass);          // returns the v3 file
    bool refreshCoinsFromServer();
    bool loadCoinsBundle(const QByteArray &json);
    bool useOfflineLedgerCoins();
    void tickCoins(int n);
    bool pickWeight(qint64 w);
    void setRecipient(const QString &to);
    QStringList signTransfers();
    bool sendToServer();
    QByteArray voucherJson(const QString &kind);                                 // transfer / vote voucher with provenance
    QString rawtxLinkText();
    bool loadBallot();
    void chooseOption(const QString &option);
    QStringList signVotes();
    bool submitVotes();
    bool syncLedger();
    void verifyText(const QString &text);
    void clearMeet();
    // user tokens (shared ledger)
    bool refreshTokens();                                           // balances + the token list, from the server
    bool useOfflineLedgerTokens();
    QStringList sendTokens(const QString &tokenId, qint64 amount, const QString &to);   // exact whole coins, pushed to the server
    void applyCarry(bool all, const QStringList &ids);
    QTableWidget *tokenTable = nullptr, *carryTable = nullptr;
    // ballot rounds (votes that don't spend the coin; a token's rounds take only that token's coins)
    bool loadRounds();
    void chooseRound(int index);
    int voteRound(const QString &option);                          // -> votes accepted by the server
    QVector<QJsonObject> rounds;
    QComboBox *roundCombo = nullptr, *roundOpt = nullptr;
    QLabel *roundInfo = nullptr;
    QPlainTextEdit *roundLog = nullptr;
    QLabel *tokensStatus = nullptr;
    QPlainTextEdit *tokenLog = nullptr;

    // QR codes (QR tab)
    struct QrResult { QImage image; QString info; bool fits = false; int version = 0; QString ecl; int bytes = 0; };
    static QrResult makeQr(const QByteArray &data);                // smallest QR; M if it fits, else L
    QByteArray qrPayload(const QString &what, QString *err);       // "address" / "e2" / "wallet" / "voucher"
    QrResult showQr(const QString &what);                          // builds + shows it on the QR tab
    QString readQr(const QImage &img);                             // "address" / "wallet" / "voucher" / "text" / "" (no QR found)
    QByteArray friendWallet(const QString &label, const QString &pass, QImage *sheet, QString *address);   // new wallet, current one stays open
    bool saveSheetPdf(const QImage &sheet, const QString &path);
    QLabel *qrImageLabel = nullptr, *qrInfo = nullptr;
    QPlainTextEdit *qrLog = nullptr;
    QByteArray pendingWalletQr;                                    // a scanned wallet file waiting for its passphrase

    QTabWidget *tabs = nullptr;
    QLabel *walletStatus = nullptr, *coinsStatus = nullptr, *ballotQuestion = nullptr, *ledgerAge = nullptr, *verifySummary = nullptr;
    QTableWidget *coinTable = nullptr, *verifyTable = nullptr;
    QPlainTextEdit *sendLog = nullptr, *ballotLog = nullptr, *voucherInput = nullptr;

private slots:
    void onOpenWallet();
    void onCreateWallet();
    void onLoadBundle();
    void onSaveVoucher();
    void onCopyLink();
    void onSaveVoteVoucher();
    void onLoadVoucherFile();

private:
    QString dataDir;
    QByteArray walletFile;                    // the open wallet's file as loaded (keeps v4 post-quantum parts for the QR backup)
    QImage lastQr;
    QWidget *buildQrTab();
    evote::Key key;
    QString label;
    QVector<evote::Coin> coins;
    QStringList lastSpends;
    QJsonObject ballot;
    QString option;
    std::unique_ptr<evote::OfflineLedger> ledger;
    bool cancelSync = false;

    QLineEdit *serverEdit = nullptr, *addrEdit = nullptr, *passEdit = nullptr, *toEdit = nullptr;
    QLineEdit *e2Edit = nullptr;              // the wallet's E2 (post-quantum) address, v4 files
    QWidget *e2Row = nullptr;
    QString addr2;
    QSpinBox *weightSpin = nullptr, *hoursSpin = nullptr;
    QProgressBar *syncBar = nullptr;
    QPushButton *syncBtn = nullptr, *cancelBtn = nullptr;
    QVBoxLayout *optionBox = nullptr;
    QButtonGroup *optionGroup = nullptr;
    QCheckBox *rememberBox = nullptr;

    QWidget *buildWalletTab();
    QWidget *buildCoinsTab();
    QWidget *buildBallotTab();
    QWidget *buildLedgerTab();
    QWidget *buildTokensTab();
    void showTokens(const QString &source);
    void showCarryList();
    QVector<evote::TokenBalance> myTokens;      // at the wallet's key id (spendable here)
    QVector<evote::TokenBalance> e2Tokens;      // at the E2 address (shown, moved with the website)
    QVector<evote::Asset> tokenList;            // every token the server (or the offline copy) knows
    QLineEdit *tokTo = nullptr; QSpinBox *tokAmount = nullptr;
    QRadioButton *carryAllRb = nullptr, *carrySomeRb = nullptr;
    void showCoins(const QString &source);
    QVector<evote::Coin> checkedCoins() const;
    QStringList provenanceFor(const QVector<evote::Coin> &cs);
    void renderRedeem(const QJsonObject &r, QPlainTextEdit *log);
    void updateLedgerLabel();
    bool needKey(QPlainTextEdit *log);
};
