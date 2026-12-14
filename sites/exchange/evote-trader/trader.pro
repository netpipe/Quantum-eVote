QT += widgets charts network
CONFIG += c++14
TARGET = evote-trader
SOURCES += src/main.cpp src/exchangeapi.cpp src/mainwindow.cpp src/tradebot.cpp src/minipy_impl.c
HEADERS += src/exchangeapi.h src/mainwindow.h src/tradebot.h src/chartview.h third_party/miniPython/miniPython.h
RESOURCES += bots/bots.qrc
unix:LIBS += -lm   # miniPython uses libm
