# QR codes: decoder (versions 1-40) + Nayuki's generator (MIT). Included by evote-lite.pro and the test projects.
DEFINES += BARCODE
INCLUDEPATH += $$PWD
SOURCES += $$PWD/qrdecode.cpp $$PWD/QrCode.cpp $$PWD/../qrtab.cpp
HEADERS += $$PWD/qrdecode.h $$PWD/QrCode.hpp $$PWD/qrencode.h
