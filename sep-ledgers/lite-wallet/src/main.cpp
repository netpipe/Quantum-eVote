#include "mainwindow.h"
#include <QApplication>
#include <QDir>
#include <QFileInfo>
#include <QPixmap>
#include <QSplashScreen>
#include <QTimer>
#include <QStandardPaths>

int main(int argc, char *argv[]) {
    QApplication app(argc, argv);
    QCoreApplication::setOrganizationName("EVOTE");
    QCoreApplication::setApplicationName("EVOTE Lite Wallet");
    const QString dir = QStandardPaths::writableLocation(QStandardPaths::AppDataLocation);
    QDir().mkpath(dir);
    // optional splash: logo.png next to the program (macOS: Contents/Resources)
    QSplashScreen *splash = nullptr;
    for (const QString &p : {QCoreApplication::applicationDirPath() + "/logo.png", QCoreApplication::applicationDirPath() + "/../Resources/logo.png"}) {
        QPixmap px(p); if (px.isNull()) continue;
        splash = new QSplashScreen(px.scaled(480, 480, Qt::KeepAspectRatio, Qt::SmoothTransformation));
        splash->showMessage("Loading...", Qt::AlignBottom | Qt::AlignHCenter, Qt::white); splash->show(); app.processEvents(); break;
    }
    MainWindow w(dir);
    w.show();
    if (splash) { splash->finish(&w); QTimer::singleShot(2000, splash, &QSplashScreen::close); }
    return app.exec();
}
