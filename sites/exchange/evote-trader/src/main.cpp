#include <QApplication>
#include <QStyleFactory>
#include <QPalette>
#include "mainwindow.h"

int main(int argc, char *argv[])
{
    QApplication app(argc, argv);
    QApplication::setOrganizationName("EVOTE");
    QApplication::setApplicationName("EVOTE Trader");

    // dark look (same colours as the exchange site)
    app.setStyle(QStyleFactory::create("Fusion"));
    QPalette p;
    p.setColor(QPalette::Window, QColor("#0f1424"));       p.setColor(QPalette::WindowText, QColor("#e7ecf6"));
    p.setColor(QPalette::Base, QColor("#0a0d16"));         p.setColor(QPalette::AlternateBase, QColor("#121827"));
    p.setColor(QPalette::Text, QColor("#e7ecf6"));         p.setColor(QPalette::Button, QColor("#1a2340"));
    p.setColor(QPalette::ButtonText, QColor("#e7ecf6"));   p.setColor(QPalette::Highlight, QColor("#22d3ee"));
    p.setColor(QPalette::HighlightedText, QColor("#04101c")); p.setColor(QPalette::ToolTipBase, QColor("#121827"));
    p.setColor(QPalette::ToolTipText, QColor("#e7ecf6"));  p.setColor(QPalette::PlaceholderText, QColor("#6b7590"));
    p.setColor(QPalette::Disabled, QPalette::Text, QColor("#6b7590")); p.setColor(QPalette::Disabled, QPalette::ButtonText, QColor("#6b7590"));
    app.setPalette(p);

    MainWindow w;
    w.show();
    return app.exec();
}
