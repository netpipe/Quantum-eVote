#include "tradebot.h"
#include "../third_party/miniPython/miniPython.h"
#include <QDateTime>
#include <QJsonValue>
#include <cmath>

extern "C" int minipy_is_number(PyObject *o);

static const long long STEPS_LOAD = 200000;   // statements + calls while loading the script
static const long long STEPS_HOOK = 100000;   // ... per hook call (on_tick, on_trade, ...)
static const int MAX_DEPTH = 100;             // nested function calls

static TradeBot *s_bot = nullptr;              // one interpreter per process
struct TradeBotAccess { static BotHost *host() { return s_bot ? s_bot->m_host : nullptr; } };
static BotHost *host() { return TradeBotAccess::host(); }

/* ---------------- conversions ---------------- */
static PyObject *pyStr(const QString &s) { QByteArray b = s.toUtf8(); return PyUnicode_FromString(b.constData()); }
static PyObject *pyNum(double v) {
    if (std::isfinite(v) && v == std::floor(v) && std::fabs(v) < 1e15) return PyLong_FromLongLong((long long)v);
    return PyFloat_FromDouble(v);
}
static PyObject *pyFromJson(const QJsonValue &v) {
    switch (v.type()) {
    case QJsonValue::Bool: return PyBool_FromLong(v.toBool());
    case QJsonValue::Double: return pyNum(v.toDouble());
    case QJsonValue::String: return pyStr(v.toString());
    case QJsonValue::Array: {
        PyObject *l = PyList_New(0);
        for (const QJsonValue &x : v.toArray()) { PyObject *e = pyFromJson(x); PyList_Append(l, e); Py_DecRef(e); }
        return l;
    }
    case QJsonValue::Object: {
        PyObject *d = PyDict_New();
        const QJsonObject o = v.toObject();
        for (auto it = o.begin(); it != o.end(); ++it) {
            PyObject *k = pyStr(it.key()), *e = pyFromJson(it.value());
            PyDict_SetItem(d, k, e); Py_DecRef(k); Py_DecRef(e);
        }
        return d;
    }
    default: Py_IncRef(Py_None); return Py_None;
    }
}
static bool argStr(PyObject *args, int i, QString &out) {
    PyObject *o = PyMini_GetArg(args, i);
    if (!o || !PyMini_IsString(o)) return false;
    out = QString::fromUtf8(PyUnicode_AsUTF8(o)); return true;
}
static bool argNum(PyObject *args, int i, double &out) {
    PyObject *o = PyMini_GetArg(args, i);
    if (!o || !minipy_is_number(o)) return false;
    out = PyFloat_AsDouble(o); return true;
}
static PyObject *fail(const char *msg) { PyMini_SetError(msg); return nullptr; }

/* ---------------- builtins ---------------- */
static PyObject *b_print(PyObject *args) {
    QStringList parts;
    for (int i = 0; i < PyMini_ArgCount(args); i++) {
        PyObject *s = PyObject_Str(PyMini_GetArg(args, i));
        parts << QString::fromUtf8(s ? PyUnicode_AsUTF8(s) : "");
        if (s) Py_DecRef(s);
    }
    if (host()) host()->botLog(parts.join(' '), false);
    return Py_None;
}
static PyObject *b_markets(PyObject *) {
    PyObject *l = PyList_New(0);
    if (host()) for (const QString &s : host()->botSymbols()) { PyObject *e = pyStr(s); PyList_Append(l, e); Py_DecRef(e); }
    return l;
}
static PyObject *b_ticker(PyObject *args) {
    QString sym; if (!argStr(args, 0, sym)) return fail("ticker(symbol) takes a coin symbol, e.g. ticker('VOTE')");
    QJsonObject t; if (!host() || !host()->botTicker(sym.toUpper(), t)) return Py_None;
    return pyFromJson(t);
}
static PyObject *b_price(PyObject *args) {
    QString sym; if (!argStr(args, 0, sym)) return fail("price(symbol) takes a coin symbol, e.g. price('VOTE')");
    QJsonObject t; if (!host() || !host()->botTicker(sym.toUpper(), t)) return Py_None;
    return PyFloat_FromDouble(t.value("last").toDouble());
}
static PyObject *b_book(PyObject *args) {
    QString sym; if (!argStr(args, 0, sym)) return fail("book(symbol) takes a coin symbol");
    QJsonObject b; if (!host()) return Py_None;
    if (!host()->botBook(sym.toUpper(), b)) { host()->botWatch(sym.toUpper()); return Py_None; }   // watched from now on
    return pyFromJson(b);
}
static PyObject *b_balance(PyObject *args) {
    QString asset = "EVOTE";
    if (PyMini_ArgCount(args) > 0 && !argStr(args, 0, asset)) return fail("balance(asset) takes an asset name, e.g. balance('EVOTE')");
    return PyFloat_FromDouble(host() ? host()->botBalance(asset.toUpper()) : 0.0);
}
static PyObject *b_orders(PyObject *args) {
    QString sym;
    if (PyMini_ArgCount(args) > 0 && !argStr(args, 0, sym)) return fail("orders(symbol) takes a coin symbol (or nothing for all)");
    return pyFromJson(host() ? host()->botOrders(sym.toUpper()) : QJsonArray());
}
static PyObject *b_watch(PyObject *args) {
    QString sym; if (!argStr(args, 0, sym)) return fail("watch(symbol) takes a coin symbol");
    if (host()) host()->botWatch(sym.toUpper());
    return Py_None;
}
static PyObject *place(PyObject *args, const char *side) {
    QString sym; double amount = 0, price = 0;
    if (PyMini_ArgCount(args) != 3 || !argStr(args, 0, sym) || !argNum(args, 1, amount) || !argNum(args, 2, price))
        return fail("buy/sell(symbol, amount, price) - e.g. buy('VOTE', 10, 0.45)");
    QString err;
    int id = host() ? host()->botPlace(sym.toUpper(), side, amount, price, err) : 0;
    if (!id && host()) host()->botLog(QString("%1 refused: %2").arg(side, err), true);
    return PyLong_FromLongLong(id);
}
static PyObject *b_buy(PyObject *args) { return place(args, "buy"); }
static PyObject *b_sell(PyObject *args) { return place(args, "sell"); }
static PyObject *b_cancel(PyObject *args) {
    double id = 0; if (!argNum(args, 0, id)) return fail("cancel(order_id) takes an order id");
    QString err;
    int ok = host() ? host()->botCancel((int)id, err) : 0;
    if (!ok && host()) host()->botLog("cancel refused: " + err, true);
    return PyLong_FromLongLong(ok);
}
static PyObject *b_fetch(PyObject *args) {
    QString url, handler;
    if (PyMini_ArgCount(args) != 2 || !argStr(args, 0, url) || !argStr(args, 1, handler) || handler.isEmpty())
        return fail("fetch(url, \"handler_name\") takes two strings");
    PyObject *h = PyMini_GetGlobal(handler.toUtf8().constData());
    if (!h) return fail("fetch(): define the handler function before calling fetch()");
    Py_DecRef(h);
    QString err;
    int id = host() ? host()->botFetch(url, handler, err) : 0;
    if (id <= 0) { static QByteArray keep; keep = err.toUtf8(); return fail(keep.constData()); }
    return PyLong_FromLongLong(id);
}
static PyObject *b_now(PyObject *) { return PyLong_FromLongLong(QDateTime::currentSecsSinceEpoch()); }

/* ---------------- engine ---------------- */
TradeBot::TradeBot(BotHost *host, QObject *parent) : QObject(parent), m_host(host) {}
TradeBot::~TradeBot() { stop(); }

void TradeBot::stop() {
    if (m_running) Py_Finalize();
    m_running = false;
    if (s_bot == this) s_bot = nullptr;
}

bool TradeBot::start(const QString &script) {
    stop();
    s_bot = this;
    Py_Initialize();
    PyMini_SetLimits(STEPS_LOAD, MAX_DEPTH);
    PyMini_AddFunction("print", b_print);
    PyMini_AddFunction("markets", b_markets);
    PyMini_AddFunction("price", b_price);
    PyMini_AddFunction("ticker", b_ticker);
    PyMini_AddFunction("book", b_book);
    PyMini_AddFunction("balance", b_balance);
    PyMini_AddFunction("orders", b_orders);
    PyMini_AddFunction("watch", b_watch);
    PyMini_AddFunction("buy", b_buy);
    PyMini_AddFunction("sell", b_sell);
    PyMini_AddFunction("cancel", b_cancel);
    PyMini_AddFunction("fetch", b_fetch);
    PyMini_AddFunction("now", b_now);
    m_running = true;
    PyMini_ResetSteps();
    QByteArray src = script.toUtf8();
    if (PyMini_RunString(src.constData()) < 0) {
        m_host->botLog(QString("Script error: ") + PyMini_LastError(), true);
        stop();
        return false;
    }
    return true;
}

bool TradeBot::has(const char *fn) const {
    if (!m_running) return false;
    PyObject *f = PyMini_GetGlobal(fn);
    if (!f) return false;
    Py_DecRef(f);
    return true;
}

void TradeBot::call(const char *fn, const QVariantList &args) {
    if (!m_running) return;
    PyObject *f = PyMini_GetGlobal(fn);
    if (!f) return;
    PyObject *a = PyMini_NewArgs();
    for (const QVariant &v : args) {
        PyObject *x;
        if (v.type() == QVariant::String) x = pyStr(v.toString());
        else if (v.type() == QVariant::Int || v.type() == QVariant::LongLong) x = PyLong_FromLongLong(v.toLongLong());
        else x = PyFloat_FromDouble(v.toDouble());
        PyMini_AppendArg(a, x); Py_DecRef(x);
    }
    PyMini_SetLimits(STEPS_HOOK, MAX_DEPTH);
    PyMini_ResetSteps();
    PyObject *r = PyObject_CallObject(f, a);
    if (!r) m_host->botLog(QString("%1() error: %2").arg(fn, PyMini_LastError()), true);
    else Py_DecRef(r);
    Py_DecRef(a);
    Py_DecRef(f);
}
