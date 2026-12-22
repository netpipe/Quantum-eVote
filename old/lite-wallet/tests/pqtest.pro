QT += core
QT -= gui
CONFIG += c++14 console
CONFIG -= app_bundle
TARGET = pqtest
SOURCES += pqtest.cpp ../src/mldsa.cpp
HEADERS += ../src/mldsa.h
LIBS += -lssl -lcrypto
