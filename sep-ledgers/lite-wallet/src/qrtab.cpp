// EVOTE Lite Wallet - QR codes: show / save the address, the wallet file and vouchers as QR codes, read them
// back from an image or the clipboard, and make a printable wallet for a friend.
#include "mainwindow.h"
#include "qr/qrdecode.h"
#include "qr/qrencode.h"
#include <QApplication>
#include <QClipboard>
#include <QComboBox>
#include <QDateTime>
#include <QFile>
#include <QFileDialog>
#include <QFormLayout>
#include <QGroupBox>
#include <QHBoxLayout>
#include <QInputDialog>
#include <QJsonDocument>
#include <QLabel>
#include <QLineEdit>
#include <QMessageBox>
#include <QPainter>
#include <QPdfWriter>
#include <QPlainTextEdit>
#include <QPushButton>
#include <QTabWidget>
#include <QVBoxLayout>
#include <stdexcept>

using namespace evote;

// Largest payload of one QR code (version 40, byte mode).
static const int QR_MAX_M = 2331, QR_MAX_L = 2953;

MainWindow::QrResult MainWindow::makeQr(const QByteArray &data) {
    QrResult r; r.bytes = data.size();
    // M (15% damage tolerance) is the better choice for printed / photographed codes; L only when M is too small
    const struct { qrcodegen::QrCode::Ecc e; const char *n; } levels[] = {{qrcodegen::QrCode::Ecc::MEDIUM, "M"}, {qrcodegen::QrCode::Ecc::LOW, "L"}};
    for (const auto &lv : levels) {
        try {
            const qrcodegen::QrCode qr = qrgen::encodeBytes(data, lv.e);
            r.image = qrgen::render(qr, 1, 4); r.version = qr.getVersion(); r.ecl = lv.n; r.fits = true;
            r.info = QString("%1 bytes - QR version %2 (%3 x %3 modules), error correction %4. One QR holds up to %5 bytes (%6 at level L).")
                         .arg(r.bytes).arg(r.version).arg(qr.getSize()).arg(r.ecl).arg(QR_MAX_M).arg(QR_MAX_L);
            if (r.version > 25) r.info += " This is a dense code: print it at least 8 cm wide and scan it in good light.";
            return r;
        } catch (const std::exception &) {}
    }
    r.info = QString("%1 bytes - too big for one QR code (the maximum is %2 bytes).").arg(r.bytes).arg(QR_MAX_L);
    return r;
}

QByteArray MainWindow::qrPayload(const QString &what, QString *err) {
    auto fail = [&](const QString &e) { if (err) *err = e; return QByteArray(); };
    if (what == "address") { if (!key.valid()) return fail("Open or create a wallet first."); return key.id.toUtf8(); }
    if (what == "e2") { if (addr2.isEmpty()) return fail("This wallet has no E2 (post-quantum) address - only v4 files have one."); return addr2.toUtf8(); }
    if (what == "wallet") {
        if (walletFile.isEmpty()) return fail("Open or create a wallet first.");
        return walletFile;           // the encrypted file exactly as it is: it still needs the passphrase to open
    }
    if (what == "voucher") {
        const QStringList spends = signTransfers();            // signed once: the QR gets exactly these lines
        if (spends.isEmpty()) return fail("On the \"Coins & Send\" tab: enter the recipient and tick the coins first (see the log there).");
        const QVector<Coin> cs = checkedCoins();
        // The full voucher (with the coins' history, so the receiver can check it offline) while it stays an easy
        // scan (version 35 or less - in practice a 1-coin voucher); otherwise just the signed lines - the receiver checks those with the server
        // or a downloaded ledger copy. (The #rawtx link is not used here: its percent-encoding makes it ~30% bigger.)
        const QByteArray full = QJsonDocument(makeVoucher("transfer", key.id, toEdit->text().trimmed(), provenanceFor(cs), spends)).toJson(QJsonDocument::Compact);
        const QrResult fq = makeQr(full);
        if (fq.fits && fq.version <= 35) return full;
        const QByteArray lines = spends.join('\n').toUtf8();
        if (makeQr(lines).fits) { if (err) *err = "coin history left out to keep the code small - the receiver checks it with the server or a downloaded ledger copy"; return lines; }
        const int fitCoins = qMax(1, int(qint64(cs.size()) * QR_MAX_L / qMax(1, lines.size())) - 1);
        return fail(QString("%1 coins don't fit in one QR code (%2 bytes even without history). Tick fewer coins - about %3 fit - and make a second QR for the rest.")
                        .arg(cs.size()).arg(lines.size()).arg(fitCoins));
    }
    return fail("unknown QR content");
}

MainWindow::QrResult MainWindow::showQr(const QString &what) {
    if (auto *kind = findChild<QComboBox *>("qrKind")) { const int i = kind->findData(what); if (i >= 0) kind->setCurrentIndex(i); }
    QString note; const QByteArray data = qrPayload(what, &note);
    QrResult r;
    if (data.isEmpty()) { qrInfo->setText(note); qrImageLabel->clear(); lastQr = QImage(); qrLog->appendPlainText(note); return r; }
    r = makeQr(data);
    if (!r.fits) { qrInfo->setText(r.info); qrImageLabel->clear(); lastQr = QImage(); qrLog->appendPlainText(r.info); return r; }
    lastQr = r.image;
    const int px = qMax(4, 360 / r.image.width());
    qrImageLabel->setPixmap(QPixmap::fromImage(r.image.scaled(r.image.width() * px, r.image.height() * px, Qt::KeepAspectRatio, Qt::FastTransformation)));
    QString text = r.info;
    if (what == "wallet") text += "\nThis is your ENCRYPTED wallet file: whoever scans it still needs the passphrase. Keep the QR as private as the file.";
    if (what == "voucher") text += QString("\nVoucher signed%1. Give it once: until it is redeemed you could still sign a conflicting spend.").arg(note.isEmpty() ? QString() : " (" + note + ")");
    qrInfo->setText(text);
    qrLog->appendPlainText(QString("QR made: %1, %2 bytes, version %3.").arg(what).arg(r.bytes).arg(r.version));
    return r;
}

QString MainWindow::readQr(const QImage &img) {
    QByteArray data;
    if (img.isNull() || !qrdec::decodeImage(img, data)) {
        qrLog->appendPlainText("No QR code found in that image. Try a sharper / larger picture with the whole code and its white border.");
        return QString();
    }
    const QString text = QString::fromUtf8(data).trimmed();
    if (isAddress(text)) {
        setRecipient(text); tokTo->setText(text);
        qrLog->appendPlainText("Address read: " + shortAddr(text) + " - filled in as the recipient on the Coins and Tokens tabs.");
        return "address";
    }
    const QJsonObject o = QJsonDocument::fromJson(data).object();
    if (o.value("format").toString() == "evote-wallet") {
        pendingWalletQr = data;
        if (!passEdit->text().isEmpty() && openWalletJson(data, passEdit->text())) {
            qrLog->appendPlainText("Wallet \"" + label + "\" read from the QR and opened. Save it as a file (Wallet tab) if you want to keep it on this computer.");
            pendingWalletQr.clear();
        } else qrLog->appendPlainText("A wallet file was read from the QR (\"" + o.value("label").toString() + "\"). Type its passphrase on the Wallet tab and press \"Open the scanned wallet\".");
        return "wallet";
    }
    QStringList all, spends; QString err;
    if (readTransactions(text, all, spends, err) && !spends.isEmpty()) {
        voucherInput->setPlainText(text); verifyText(text);
        qrLog->appendPlainText(QString("Voucher read: %1 signed line(s) - checked on the \"Offline ledger & Verify\" tab.").arg(spends.size()));
        return "voucher";
    }
    QApplication::clipboard()->setText(text);
    qrLog->appendPlainText("QR text (not an EVOTE address, wallet or voucher, copied to the clipboard): " + text.left(300));
    return "text";
}

QByteArray MainWindow::friendWallet(const QString &lbl, const QString &pass, QImage *sheet, QString *address) {
    const Key k = generateKey();
    const QByteArray file = QJsonDocument(walletEncrypt(k, pass, lbl)).toJson(QJsonDocument::Compact);
    if (address) *address = k.id;
    if (sheet) {
        // printable A4 page at 150 dpi: the encrypted wallet + the address to send coins to
        QImage page(1240, 1754, QImage::Format_RGB32); page.fill(Qt::white);
        QPainter p(&page);
        p.setRenderHint(QPainter::Antialiasing);
        QFont title = p.font(); title.setPixelSize(54); title.setBold(true);
        QFont body = p.font(); body.setPixelSize(26);
        QFont small = p.font(); small.setPixelSize(19);
        p.setFont(title); p.drawText(QRect(80, 70, 1080, 80), Qt::AlignLeft | Qt::AlignVCenter, "EVOTE wallet");
        p.setFont(body); p.drawText(QRect(80, 150, 1080, 44), Qt::AlignLeft | Qt::AlignVCenter, QString("\"%1\" - made %2").arg(lbl, QDate::currentDate().toString(Qt::ISODate)));
        const QrResult w = makeQr(file), a = makeQr(k.id.toUtf8());
        const int wq = 760, aq = 330;
        p.drawImage(QRect(80, 230, wq, wq), w.image.scaled(wq, wq, Qt::KeepAspectRatio, Qt::FastTransformation));
        p.drawImage(QRect(1240 - 80 - aq, 230, aq, aq), a.image.scaled(aq, aq, Qt::KeepAspectRatio, Qt::FastTransformation));
        p.setFont(small);
        p.drawText(QRect(1240 - 80 - aq, 230 + aq + 10, aq, 120), Qt::TextWordWrap, "ADDRESS - scan this to send coins to this wallet");
        p.setFont(body);
        p.drawText(QRect(80, 1020, 1080, 300), Qt::TextWordWrap,
                   "Big code = the wallet itself (encrypted). To use it: EVOTE Lite Wallet > QR codes > Read a QR code "
                   "(a photo or scan of this page), then type the passphrase.\n\n"
                   "The passphrase is NOT on this sheet. It was given to you separately - keep it apart from this page. "
                   "Anyone with this page AND the passphrase can spend the coins.");
        p.setFont(small);
        p.drawText(QRect(80, 1340, 1080, 300), Qt::TextWrapAnywhere, "Address: " + k.id);
        p.drawText(QRect(80, 1640, 1080, 40), Qt::AlignLeft, QString("Wallet QR: version %1, %2 bytes.").arg(w.version).arg(w.bytes));
        p.end();
        *sheet = page;
    }
    return file;
}

bool MainWindow::saveSheetPdf(const QImage &sheet, const QString &path) {
    QPdfWriter pdf(path);
    pdf.setPageSize(QPageSize(QPageSize::A4)); pdf.setPageMargins(QMarginsF(0, 0, 0, 0)); pdf.setResolution(150);
    QPainter p;
    if (!p.begin(&pdf)) return false;
    p.drawImage(QRect(0, 0, pdf.width(), pdf.height()), sheet);
    return p.end();
}

QWidget *MainWindow::buildQrTab() {
    auto *w = new QWidget; auto *h = new QHBoxLayout(w);
    auto *left = new QVBoxLayout;
    auto *mk = new QGroupBox("Show as a QR code"); auto *mv = new QVBoxLayout(mk);
    auto *kind = new QComboBox; kind->setObjectName("qrKind");
    kind->addItem("My address (to receive coins)", "address");
    kind->addItem("My E2 address (post-quantum, v4 wallets)", "e2");
    kind->addItem("Voucher: the ticked coins to the recipient (Coins tab)", "voucher");
    kind->addItem("My wallet file (encrypted backup / move to a phone)", "wallet");
    auto *mkBtn = new QPushButton("Make QR"), *saveBtn = new QPushButton("Save PNG...");
    connect(mkBtn, &QPushButton::clicked, this, [this, kind] { showQr(kind->currentData().toString()); });
    connect(saveBtn, &QPushButton::clicked, this, [this] {
        if (lastQr.isNull()) { qrLog->appendPlainText("Make a QR first."); return; }
        const QString f = QFileDialog::getSaveFileName(this, "Save QR", "evote-qr.png", "PNG image (*.png)"); if (f.isEmpty()) return;
        const int px = qMax(8, 1000 / lastQr.width());
        if (lastQr.scaled(lastQr.width() * px, lastQr.height() * px, Qt::KeepAspectRatio, Qt::FastTransformation).save(f, "PNG")) qrLog->appendPlainText("Saved " + f);
    });
    mv->addWidget(kind); auto *mr = new QHBoxLayout; mr->addWidget(mkBtn); mr->addWidget(saveBtn); mr->addStretch(); mv->addLayout(mr);
    left->addWidget(mk);

    auto *rd = new QGroupBox("Read a QR code"); auto *rv = new QVBoxLayout(rd);
    auto *fileBtn = new QPushButton("From an image file..."), *clipBtn = new QPushButton("From the clipboard (screenshot / copied image)");
    auto *openScanned = new QPushButton("Open the scanned wallet");
    connect(fileBtn, &QPushButton::clicked, this, [this] {
        const QString f = QFileDialog::getOpenFileName(this, "QR image", QString(), "Images (*.png *.jpg *.jpeg *.bmp *.gif)"); if (f.isEmpty()) return;
        readQr(QImage(f));
    });
    connect(clipBtn, &QPushButton::clicked, this, [this] {
        const QImage img = QApplication::clipboard()->image();
        if (img.isNull()) { qrLog->appendPlainText("The clipboard has no image. Copy a screenshot or a picture of the QR first."); return; }
        readQr(img);
    });
    connect(openScanned, &QPushButton::clicked, this, [this] {
        if (pendingWalletQr.isEmpty()) { qrLog->appendPlainText("Read a wallet QR first."); return; }
        bool ok = false; const QString pass = passEdit->text().isEmpty() ? QInputDialog::getText(this, "Wallet passphrase", "Passphrase of the scanned wallet:", QLineEdit::Password, QString(), &ok) : passEdit->text();
        if (pass.isEmpty()) return;
        if (openWalletJson(pendingWalletQr, pass)) { qrLog->appendPlainText("Scanned wallet \"" + label + "\" opened."); pendingWalletQr.clear(); }
        else qrLog->appendPlainText("Wrong passphrase for the scanned wallet (" + walletStatus->text() + ")");
    });
    rv->addWidget(fileBtn); rv->addWidget(clipBtn); rv->addWidget(openScanned);
    auto *rn = new QLabel("An address fills in the recipient; a voucher is checked on the Verify tab; a wallet file asks for its passphrase.");
    rn->setWordWrap(true); rn->setStyleSheet("color:#666"); rv->addWidget(rn);
    left->addWidget(rd);

    auto *fr = new QGroupBox("Make a wallet for a friend"); auto *fv = new QFormLayout(fr);
    auto *fLabel = new QLineEdit; fLabel->setPlaceholderText("their name"); fLabel->setObjectName("friendLabel");
    auto *fPass = new QLineEdit; fPass->setEchoMode(QLineEdit::Password); fPass->setPlaceholderText("a passphrase you give them separately"); fPass->setObjectName("friendPass");
    auto *fBtn = new QPushButton("Create + save the wallet file and a printable page...");
    connect(fBtn, &QPushButton::clicked, this, [this, fLabel, fPass] {
        if (fPass->text().size() < 8) { qrLog->appendPlainText("Use a passphrase of at least 8 characters for the friend's wallet."); return; }
        const QString lbl = fLabel->text().trimmed().isEmpty() ? QString("friend") : fLabel->text().trimmed();
        QImage sheet; QString addr;
        const QByteArray file = friendWallet(lbl, fPass->text(), &sheet, &addr);
        const QString base = QFileDialog::getSaveFileName(this, "Save the friend's wallet file", "evote-wallet-" + lbl + ".json", "EVOTE wallet (*.json)");
        if (base.isEmpty()) return;
        QFile o(base); if (!o.open(QIODevice::WriteOnly)) { qrLog->appendPlainText("Cannot write " + base); return; }
        o.write(QJsonDocument::fromJson(file).toJson());
        o.close();
        QString stem = base; if (stem.endsWith(".json")) stem.chop(5);
        sheet.save(stem + "-print.png", "PNG"); saveSheetPdf(sheet, stem + "-print.pdf");
        setRecipient(addr); tokTo->setText(addr); fPass->clear();
        qrLog->appendPlainText(QString("Friend's wallet \"%1\" saved: %2, printable page %3-print.pdf / .png.\nTheir address is now the recipient on the Coins and Tokens tabs - "
                                       "tick coins there to give them some. Your own wallet stays open.").arg(lbl, base, stem));
    });
    fv->addRow("Name", fLabel); fv->addRow("Passphrase", fPass); fv->addRow(fBtn);
    left->addWidget(fr);
    qrLog = new QPlainTextEdit; qrLog->setReadOnly(true); qrLog->setMaximumBlockCount(500);
    left->addWidget(qrLog, 1);
    h->addLayout(left, 1);

    auto *right = new QVBoxLayout;
    qrImageLabel = new QLabel; qrImageLabel->setMinimumSize(380, 380); qrImageLabel->setAlignment(Qt::AlignCenter);
    qrImageLabel->setStyleSheet("background:white;border:1px solid #ccc");
    qrInfo = new QLabel("Pick what to show and press Make QR."); qrInfo->setWordWrap(true); qrInfo->setMaximumWidth(420);
    right->addWidget(qrImageLabel); right->addWidget(qrInfo); right->addStretch();
    h->addLayout(right);
    return w;
}
