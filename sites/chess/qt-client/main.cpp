/*
═══════════════════════════════════════════════════════════════════════════════
  GAMBIT HALL — native client · single file · Qt 5.12 (Widgets + Network)
  No Q_OBJECT / no moc — plain qmake build. C++14.

  BUILD (command line):
    mkdir ghclient && cd ghclient         # put main.cpp here
    cat > gambit.pro <<'EOF'
      QT += widgets network
      CONFIG += c++14
      TARGET = GambitHall
      SOURCES += main.cpp
    EOF
    qmake gambit.pro && make -j4
    ./GambitHall                          # macOS: open GambitHall.app

  BUILD (Qt Creator): New Project → Other Project → Empty qmake Project,
  add main.cpp, put the three CONFIG lines above in the .pro, Build & Run.

  FIRST RUN:
    • Set the server URL to wherever index.php lives, e.g.
        http://localhost:8000/index.php
        http://127.0.0.1:8080/chess/index.php   (qservod bundle)
    • "Play as guest" provisions an account; the login key is stored in
      QSettings and sent as  Authorization: Bearer …  (+ X-Login-Key fallback
      for CGI SAPIs that strip Authorization). No cookies needed.
    • Claim a name / paste a login key from the web client to share ratings,
      credits and live games across devices.

  TEST TIP: launch two instances → join each other's open tables for real
  human-vs-human. "House" tables and the Computer opponent reply instantly.
═══════════════════════════════════════════════════════════════════════════════
*/
#include <QApplication>
#include <QMainWindow>
#include <QStyleFactory>
#include <QPalette>
#include <QFont>
#include <QFontMetrics>
#include <QNetworkAccessManager>
#include <QNetworkRequest>
#include <QNetworkReply>
#include <QSslError>
#include <QUrl>
#include <QUrlQuery>
#include <QJsonDocument>
#include <QJsonObject>
#include <QJsonArray>
#include <QJsonValue>
#include <QTimer>
#include <QElapsedTimer>
#include <QSettings>
#include <QClipboard>
#include <QInputDialog>
#include <QMessageBox>
#include <QDialog>
#include <QVBoxLayout>
#include <QHBoxLayout>
#include <QGridLayout>
#include <QLabel>
#include <QPushButton>
#include <QLineEdit>
#include <QComboBox>
#include <QCheckBox>
#include <QSpinBox>
#include <QDoubleSpinBox>
#include <QPlainTextEdit>
#include <QTabWidget>
#include <QTableWidget>
#include <QTableWidgetItem>
#include <QHeaderView>
#include <QAbstractItemView>
#include <QTextBrowser>
#include <QTextDocument>
#include <QScrollBar>
#include <QToolBar>
#include <QStatusBar>
#include <QMenuBar>
#include <QMenu>
#include <QAction>
#include <QShortcut>
#include <QKeySequence>
#include <QGroupBox>
#include <QFrame>
#include <QSplitter>
#include <QScrollArea>
#include <QSizePolicy>
#include <QWidget>
#include <QObject>
#include <QPainter>
#include <QPainterPath>
#include <QPixmap>
#include <QIcon>
#include <QStringList>
#include <QBrush>
#include <QPen>
#include <QColor>
#include <QLinearGradient>
#include <QRadialGradient>
#include <QPointF>
#include <QRectF>
#include <QSize>
#include <QMouseEvent>
#include <QPaintEvent>
#include <QCloseEvent>
#include <QVariantAnimation>
#include <QEasingCurve>
#include <QDateTime>
#include <QLocale>
#include <QRandomGenerator>
#include <QRegularExpression>
#include <QRegularExpressionMatch>
#include <QMap>
#include <QVector>
#include <QList>
#include <QPair>
#include <QVariant>
#include <QStyle>
#include <QDebug>
#include <functional>
#include <cmath>
#include <cstdlib>
#include <algorithm>
#include <memory>

/* ───────────────────────── palette / helpers ───────────────────────── */
static const QColor C_felt950("#060f0a"), C_felt900("#0a1710"), C_felt850("#0e1d14"),
    C_felt800("#12251a"), C_felt700("#1a3524"), C_felt600("#255232"),
    C_line("#26402e"), C_lineSoft("#1b3122"), C_ivory("#f2ead6"), C_dim("#c3cbb4"),
    C_muted("#8fa08c"), C_brass("#e6a83c"), C_brassHi("#ffcf7d"), C_brassDeep("#b57e22"),
    C_blue("#5db2ff"), C_green("#7ede83"), C_red("#ff6257"), C_magenta("#d979ff"),
    C_ember("#ff7a3c"), C_ink("#241c12");

struct BoardTheme { QColor light, dark, frame, acc; };
static BoardTheme themeFor(const QString& key){
    if(key=="atomic")    return {QColor("#d9c2a6"),QColor("#6b3a24"),QColor("#2a130a"),C_ember};
    if(key=="antichess") return {QColor("#e3d3e6"),QColor("#5d3a63"),QColor("#1d0f24"),C_magenta};
    if(key=="midnight")  return {QColor("#b9c6d6"),QColor("#3c4f66"),QColor("#0d1420"),C_blue};
    return {QColor("#e8d9b0"),QColor("#8a6134"),QColor("#241708"),C_brass};
}
static QString vName(const QString& v){ return v=="antichess"?"Suicide":(v=="atomic"?"Atomic":"Standard"); }
static QColor vColor(const QString& v){ return v=="atomic"?C_ember:(v=="antichess"?C_magenta:C_brassHi); }
static QString reasonText(const QString& r){
    if(r=="checkmate")return "Checkmate"; if(r=="explosion")return "King detonated";
    if(r=="lost-all")return "All pieces surrendered"; if(r=="stalemate")return "Stalemate";
    if(r=="resignation")return "Resignation"; if(r=="abandonment")return "Opponent away (abandoned)"; if(r=="timeout")return "Flag fell";
    if(r=="agreement")return "Draw agreed"; if(r=="fifty")return "Fifty-move rule";
    if(r=="repetition")return "Threefold repetition"; if(r=="material")return "Insufficient material";
    if(r=="bare")return "Bare kings"; if(r=="abort")return "Aborted"; if(r=="cancelled")return "Cancelled";
    return r;
}
static QColor hueColor(const QString& name){
    static const QColor pal[7]={C_brass,C_blue,C_green,C_magenta,C_ember,QColor("#9ad0ff"),C_brassHi};
    uint h=0; for(int i=0;i<name.size();++i) h=h*31+name.at(i).unicode();
    return pal[h%7];
}
static QString fmtN(qint64 n){ return QLocale().toString(n); }
/* EVOTE amounts: up to 3 decimals, no trailing zeros (2.5, 10, 0.125) */
static QString fmtE(double v){ QString t=QLocale().toString(v,'f',3); if(t.contains(QLocale().decimalPoint())){ while(t.endsWith('0'))t.chop(1); if(t.endsWith(QLocale().decimalPoint()))t.chop(1); } return t; }
static QString fmtClock(qint64 ms,int baseSec){
    if(baseSec<=0) return QString::fromUtf8("\xE2\x88\x9E");
    if(ms<0)ms=0;
    if(ms<10000) return QString::number(ms/1000.0,'f',1);
    return QString("%1:%2").arg(ms/60000).arg((ms%60000)/1000,2,10,QChar('0'));
}
static QString agoStr(qint64 at){
    qint64 d=QDateTime::currentMSecsSinceEpoch()-at;
    if(d<60000)return "just now"; if(d<3600000)return QString::number(d/60000)+"m ago";
    if(d<86400000)return QString::number(d/3600000)+"h ago"; return QString::number(d/86400000)+"d ago";
}
static QString esc(const QString& s){ return s.toHtmlEscaped(); }
static qint64 nowMs(){ return QDateTime::currentMSecsSinceEpoch(); }
static QFont monoFont(int pt=10,bool bold=false){
#ifdef Q_OS_MACOS
    QFont f("Menlo");
#elif defined(Q_OS_WIN)
    QFont f("Consolas");
#else
    QFont f("DejaVu Sans Mono");
#endif
    f.setStyleHint(QFont::TypeWriter); f.setPointSize(pt); f.setBold(bold); return f;
}
static QFont serifFont(int pt=16,bool bold=true,bool italic=false){
    QFont f("Georgia"); f.setStyleHint(QFont::Serif); f.setPointSize(pt); f.setBold(bold); f.setItalic(italic); return f;
}
static QString tcLabel(int base,int inc){ return base<=0?QString("Untimed"):QString("%1+%2").arg(base/60).arg(inc); }

/* ───────────────────────── piece art (vector, no assets) ───────────────────────── */
namespace PieceArt {
static void basePath(QPainterPath& p){
    p.addRoundedRect(QRectF(22,80,56,10),4,4);
    p.addRoundedRect(QRectF(28,73,44,8),3,3);
}
static void draw(QPainter& p, QChar ch, const QRectF& cell){
    if(ch=='.'||ch.isNull())return;
    const bool white = ch.isUpper();
    const QChar t = ch.toUpper();
    p.save();
    p.translate(cell.topLeft());
    p.scale(cell.width()/100.0, cell.height()/100.0);
    p.setRenderHint(QPainter::Antialiasing,true);
    QColor fill = white?QColor("#f6eed9"):QColor("#2b2115");
    QColor stroke = white?QColor("#3a2a12"):QColor("#120d08");
    QColor detail = white?QColor("#3a2a12"):QColor(232,217,176,170);
    p.setPen(Qt::NoPen); p.setBrush(QColor(0,0,0,55));
    p.drawEllipse(QRectF(28,86,44,6));
    QPen pen(stroke,3.2); pen.setJoinStyle(Qt::RoundJoin); p.setPen(pen); p.setBrush(fill);
    QPainterPath body;
    if(t=='P'){
        body.addEllipse(QPointF(50,32),12,12);
        body.moveTo(38,44); body.lineTo(62,44); body.lineTo(68,73); body.lineTo(32,73); body.closeSubpath();
        body.addRoundedRect(QRectF(36,42,28,7),3,3);
    } else if(t=='R'){
        body.moveTo(28,32); body.lineTo(28,16); body.lineTo(40,16); body.lineTo(40,23); body.lineTo(46,23);
        body.lineTo(46,16); body.lineTo(54,16); body.lineTo(54,23); body.lineTo(60,23); body.lineTo(60,16);
        body.lineTo(72,16); body.lineTo(72,32); body.closeSubpath();
        body.moveTo(32,32); body.lineTo(68,32); body.lineTo(64,73); body.lineTo(36,73); body.closeSubpath();
        body.addRoundedRect(QRectF(30,32,40,6),2,2);
    } else if(t=='N'){
        body.moveTo(32,73);
        body.cubicTo(32,55,34,46,42,38);
        body.cubicTo(38,32,39,24,46,19);
        body.lineTo(49,10); body.lineTo(55,19);
        body.cubicTo(68,22,74,35,73,50);
        body.cubicTo(72,61,69,68,67,73);
        body.closeSubpath();
    } else if(t=='B'){
        body.addEllipse(QPointF(50,11),4.5,4.5);
        body.moveTo(50,17);
        body.cubicTo(63,28,67,37,67,46);
        body.cubicTo(67,57,60,63,50,63);
        body.cubicTo(40,63,33,57,33,46);
        body.cubicTo(33,37,37,28,50,17);
        body.closeSubpath();
        body.addRoundedRect(QRectF(34,61,32,8),3,3);
        body.moveTo(40,69); body.lineTo(60,69); body.lineTo(64,73); body.lineTo(36,73); body.closeSubpath();
    } else if(t=='Q'){
        body.addEllipse(QPointF(28,19),4,4);
        body.addEllipse(QPointF(50,12),4.5,4.5);
        body.addEllipse(QPointF(72,19),4,4);
        body.moveTo(26,44); body.lineTo(28,22); body.lineTo(40,37); body.lineTo(50,17);
        body.lineTo(60,37); body.lineTo(72,22); body.lineTo(74,44); body.closeSubpath();
        body.addRoundedRect(QRectF(28,44,44,7),3,3);
        body.moveTo(30,51); body.cubicTo(32,60,35,67,37,73); body.lineTo(63,73);
        body.cubicTo(65,67,68,60,70,51); body.closeSubpath();
    } else if(t=='K'){
        body.addRoundedRect(QRectF(47,6,6,18),1.5,1.5);
        body.addRoundedRect(QRectF(41,12,18,6),1.5,1.5);
        body.moveTo(31,42);
        body.cubicTo(31,31,40,26,50,26);
        body.cubicTo(60,26,69,31,69,42);
        body.cubicTo(69,53,64,61,62,73);
        body.lineTo(38,73);
        body.cubicTo(36,61,31,53,31,42);
        body.closeSubpath();
        body.addRoundedRect(QRectF(33,42,34,7),3,3);
    }
    basePath(body);
    p.drawPath(body);
    if(!white){ QPen rim(QColor(232,217,176,70),1.4); p.setPen(rim); p.setBrush(Qt::NoBrush); p.drawPath(body); }
    QPen dp(detail,3.0); dp.setCapStyle(Qt::RoundCap); p.setPen(dp); p.setBrush(Qt::NoBrush);
    if(t=='N'){
        p.setBrush(detail); p.setPen(Qt::NoPen);
        p.drawEllipse(QPointF(53,30),2.6,2.6);
        p.drawEllipse(QPointF(66,49),2.2,2.2);
        p.setPen(dp); p.setBrush(Qt::NoBrush);
        QPainterPath mane; mane.moveTo(45,24); mane.cubicTo(55,26,62,34,63,44); p.drawPath(mane);
    } else if(t=='B'){
        p.drawLine(QPointF(50,27),QPointF(57,40));
    }
    p.restore();
}
static QPixmap pixmap(QChar ch,int size,qreal dpr){
    QPixmap pm(QSize(size,size)*dpr); pm.setDevicePixelRatio(dpr); pm.fill(Qt::transparent);
    QPainter p(&pm); p.setRenderHint(QPainter::Antialiasing,true);
    draw(p,ch,QRectF(2,2,size-4,size-4)); p.end(); return pm;
}
static QPixmap miniBoard(const QString& b,const BoardTheme& th,int size,qreal dpr){
    QPixmap pm(QSize(size,size)*dpr); pm.setDevicePixelRatio(dpr); pm.fill(th.frame);
    QPainter p(&pm); p.setRenderHint(QPainter::Antialiasing,true);
    double c=(size-4)/8.0;
    for(int i=0;i<64;++i){
        int r=i/8,f=i%8; QRectF cell(2+f*c,2+r*c,c,c);
        p.fillRect(cell,((r+f)%2==0)?th.light:th.dark);
        if(i<b.size()&&b.at(i)!='.') draw(p,b.at(i),cell.adjusted(0.5,0.5,-0.5,-0.5));
    }
    p.setPen(QPen(C_brassDeep,1)); p.setBrush(Qt::NoBrush); p.drawRect(QRectF(1,1,size-2,size-2));
    p.end(); return pm;
}
static QPixmap avatarPix(const QString& name,int size,qreal dpr){
    QPixmap pm(QSize(size,size)*dpr); pm.setDevicePixelRatio(dpr); pm.fill(Qt::transparent);
    QPainter p(&pm); p.setRenderHint(QPainter::Antialiasing,true);
    p.setPen(Qt::NoPen); p.setBrush(hueColor(name)); p.drawEllipse(QRectF(0,0,size,size));
    p.setPen(C_ink); QFont f=serifFont(size*0.42,true); p.setFont(f);
    p.drawText(QRectF(0,0,size,size),Qt::AlignCenter,name.isEmpty()?"?":name.left(1).toUpper());
    p.end(); return pm;
}
static QPixmap appIconPix(){
    const int s=64; QPixmap pm(s,s); pm.fill(Qt::transparent);
    QPainter p(&pm); p.setRenderHint(QPainter::Antialiasing,true);
    QLinearGradient g(0,0,s,s); g.setColorAt(0,C_brassHi); g.setColorAt(0.55,C_brass); g.setColorAt(1,C_brassDeep);
    p.setPen(Qt::NoPen); p.setBrush(g); p.drawEllipse(QRectF(1,1,s-2,s-2));
    draw(p,QChar('n'),QRectF(10,8,44,48)); p.end(); return pm;
}
} // namespace PieceArt

/* ───────────────────────── API ───────────────────────── */
class Api {
public:
    QNetworkAccessManager nam;
    QString base="http://localhost:8000/index.php";
    QString key;
    typedef std::function<void(const QJsonObject&,const QString&)> Cb;
    void get(const QString& name,const QUrlQuery& q,Cb cb){ req(false,name,QJsonObject(),q,cb); }
    void post(const QString& name,const QJsonObject& body,Cb cb){ req(true,name,body,QUrlQuery(),cb); }
private:
    void req(bool post,const QString& name,const QJsonObject& body,const QUrlQuery& q,Cb cb){
        QUrl u(base); QUrlQuery qq; qq.addQueryItem("api",name);
        const QList<QPair<QString,QString>> items=q.queryItems();
        for(int i=0;i<items.size();++i) qq.addQueryItem(items.at(i).first,items.at(i).second);
        u.setQuery(qq);
        QNetworkRequest r(u);
        r.setHeader(QNetworkRequest::ContentTypeHeader,"application/json");
        if(!key.isEmpty()){
            r.setRawHeader("Authorization","Bearer "+key.toUtf8());
            r.setRawHeader("X-Login-Key",key.toUtf8());
        }
        QNetworkReply* rep = post ? nam.post(r,QJsonDocument(body).toJson(QJsonDocument::Compact)) : nam.get(r);
        QTimer::singleShot(12000,rep,[rep]{ if(rep->isRunning()) rep->abort(); });
        // LAN/embedded servers often use self-signed TLS; this client targets trusted local servers.
        QObject::connect(rep,&QNetworkReply::sslErrors,rep,[rep](const QList<QSslError>&){ rep->ignoreSslErrors(); });
        QObject::connect(rep,&QNetworkReply::finished,rep,[rep,cb]{
            const QByteArray bytes=rep->readAll();
            QJsonParseError pe; const QJsonDocument d=QJsonDocument::fromJson(bytes,&pe);
            const QJsonObject o=d.object(); QString err;
            if(pe.error!=QJsonParseError::NoError||!o.contains("ok"))
                err = rep->error()!=QNetworkReply::NoError ? rep->errorString() : QString("Bad response from server");
            else if(!o.value("ok").toBool())
                err = o.value("error").toString("Request failed");
            if(cb) cb(o,err);
            rep->deleteLater();
        });
    }
};
static QString normalizeServer(QString s){
    s=s.trimmed();
    if(!s.contains("://")) s="http://"+s;
    QUrl u(s);
    QString path=u.path();
    if(path.isEmpty()||path=="/") path="/index.php";
    else if(path.endsWith('/')) path+="index.php";
    u.setPath(path); u.setQuery(QString()); u.setFragment(QString());
    return u.toString();
}

/* ───────────────────────── shared context ───────────────────────── */
struct Me {
    int id=0; QString name; int rating=1200,gp=0,w=0,l=0,d=0; double credits=0;   // credits = EVOTE balance
    QString evSite; bool evReady=false; double maxWager=100;
    bool guest=true; QString token,ip,cip; qint64 created=0,faucet=0; int activeGame=0;
    void load(const QJsonObject& o){
        id=o["id"].toInt(); name=o["name"].toString(); rating=o["rating"].toInt();
        gp=o["gp"].toInt(); w=o["w"].toInt(); l=o["l"].toInt(); d=o["d"].toInt();
        credits=o["credits"].toDouble(); guest=o["guest"].toBool(); token=o["token"].toString();
        { QJsonObject e=o["evote"].toObject(); evSite=e["site"].toString(); evReady=e["ready"].toBool(); maxWager=e["max_wager"].toDouble(100); }
        ip=o["ip"].toString(); cip=o["created_ip"].toString();
        created=(qint64)o["created"].toDouble(); faucet=(qint64)o["faucet"].toDouble();
        activeGame=o["active_game"].isNull()?0:o["active_game"].toInt();
    }
};
struct Ctx {
    Api* api=nullptr; Me* me=nullptr;
    std::function<void()> chips;
    std::function<void(int)> openGame;
    std::function<void()> toLobby;
    std::function<void(const QString&)> status;
    std::function<bool()> beeps;
    std::function<void(bool)> turnChanged;
    std::function<void()> alert;
};

/* ───────────────────────── board widget ───────────────────────── */
class BoardWidget : public QWidget {
public:
    struct Legal { int f,t; QChar p; };
    struct Particle { QPointF pos,vel; qreal life; QColor col; };
    QString board=QString(64,'.');
    QChar myColor='s';
    bool flip=false, interactive=false;
    QString waitingText;
    QVector<Legal> legal;
    int sel=-1, hover=-1, lastF=-1, lastT=-1, checkSq=-1;
    BoardTheme th=themeFor("standard");
    std::function<void(int,int)> onAttempt;
    std::function<void(int)> onArrow;
    std::function<void()> onEscape;

    explicit BoardWidget(QWidget* parent=nullptr):QWidget(parent){
        setMouseTracking(true); setFocusPolicy(Qt::ClickFocus);
        setMinimumSize(300,300);
        QSizePolicy sp(QSizePolicy::Expanding,QSizePolicy::Expanding); sp.setHeightForWidth(false);
        setSizePolicy(sp);
        anim=new QVariantAnimation(this); anim->setDuration(170);
        anim->setStartValue(0.0); anim->setEndValue(1.0); anim->setEasingCurve(QEasingCurve::OutCubic);
        QObject::connect(anim,&QVariantAnimation::valueChanged,this,[this](const QVariant& v){ animK=v.toReal(); update(); });
        QObject::connect(anim,&QVariantAnimation::finished,this,[this]{ animOn=false; ensureFx(); update(); });
        fx=new QTimer(this); fx->setInterval(30);
        QObject::connect(fx,&QTimer::timeout,this,[this]{ stepFx(); update(); });
        pulse.start();
    }
    QSize sizeHint() const override { return QSize(520,520); }
    void setTheme(const QString& key){ th=themeFor(key); update(); }
    void setFlip(bool f){ flip=f; update(); }
    void clearSel(){ sel=-1; update(); }
    void setContent(const QString& b,int lf,int lt,int ck,const QJsonArray& lg,bool inter){
        board=b; lastF=lf; lastT=lt; checkSq=ck; interactive=inter;
        legal.clear();
        for(int i=0;i<lg.size();++i){ QJsonObject m=lg.at(i).toObject();
            Legal L; L.f=m["f"].toInt(); L.t=m["t"].toInt();
            QString ps=m["p"].toString(); L.p=ps.isEmpty()?QChar('.'):ps.at(0); legal.append(L); }
        ensureFx(); update();
    }
    bool hasLegal(int f,int t) const {
        for(int i=0;i<legal.size();++i) if(legal.at(i).f==f&&legal.at(i).t==t) return true;
        return false;
    }
    void animateMove(int f,int t,QChar piece){
        animOn=true; animF=f; animT=t; animPiece=piece; animK=0;
        anim->stop(); anim->start(); ensureFx();
    }
    void explode(int idx){
        QPointF c=cellRect(idx).center();
        const QColor cols[4]={C_ember,C_brassHi,C_red,C_ivory};
        for(int k=0;k<16;++k){
            double a=QRandomGenerator::global()->generateDouble()*2*3.14159265358979323846;
            double sp=2.0+QRandomGenerator::global()->generateDouble()*4.5;
            Particle pt; pt.pos=c; pt.vel=QPointF(std::cos(a)*sp,std::sin(a)*sp); pt.life=1.0; pt.col=cols[k%4];
            particles.append(pt);
        }
        ringOn=true; ringK=0; ringC=c; ensureFx();
    }
protected:
    void paintEvent(QPaintEvent*) override {
        QPainter p(this); p.setRenderHint(QPainter::Antialiasing,true);
        p.fillRect(rect(),th.frame);
        QRectF br=boardRect(); double c=br.width()/8.0;
        QPen hair(QColor(181,126,34,160),1); p.setPen(hair); p.setBrush(Qt::NoBrush);
        p.drawRect(br.adjusted(-1,-1,-1,-1));
        QFont coordF=monoFont(8,true);
        for(int v=0;v<64;++v){
            int i=flip?63-v:v; int r=i/8,f=i%8;
            QRectF cell=cellRect(i);
            bool light=((r+f)%2==0);
            p.fillRect(cell,light?th.light:th.dark);
            if((i==lastF||i==lastT)&&lastF>=0){ p.fillRect(cell,QColor(230,168,60,80)); }
            if(i==sel){ p.fillRect(cell,QColor(255,207,125,90));
                p.setPen(QPen(C_brassHi,3)); p.setBrush(Qt::NoBrush); p.drawRect(cell.adjusted(1.5,1.5,-1.5,-1.5)); }
            if(i==checkSq&&checkSq>=0){
                double k=0.55+0.45*std::sin(pulse.elapsed()/160.0);
                QRadialGradient rg(cell.center(),c*0.72);
                rg.setColorAt(0,QColor(255,60,50,int(170*k))); rg.setColorAt(1,QColor(255,60,50,0));
                p.setPen(Qt::NoPen); p.setBrush(rg); p.drawEllipse(cell);
            }
            if(interactive&&sel>=0){
                for(int n=0;n<legal.size();++n){ const Legal& L=legal.at(n);
                    if(L.f!=sel||L.t!=i)continue;
                    bool cap = board.at(i)!='.' ||
                        ((std::abs(L.t-L.f)==7||std::abs(L.t-L.f)==9) && board.at(sel).toUpper()=='P');
                    if(cap){ p.setPen(QPen(QColor(180,50,35,160),c*0.09)); p.setBrush(Qt::NoBrush);
                        p.drawEllipse(cell.adjusted(c*0.06,c*0.06,-c*0.06,-c*0.06)); }
                    else{ p.setPen(Qt::NoPen); p.setBrush(QColor(20,16,8,90));
                        p.drawEllipse(cell.center(),c*0.14,c*0.14); }
                }
            }
            if(i==hover&&hover>=0&&(dragOn||sel>=0)&&i!=sel){
                p.setPen(QPen(QColor(242,234,214,180),2.5)); p.setBrush(Qt::NoBrush);
                p.drawRect(cell.adjusted(1,1,-1,-1));
            }
            p.setFont(coordF);
            if(v/8==7){ p.setPen(light?QColor("#7a5c33"):QColor("#e8d9b0"));
                p.drawText(cell.adjusted(0,0,-3,-1),Qt::AlignRight|Qt::AlignBottom,QString(QChar('a'+f))); }
            if(v%8==0){ p.setPen(light?QColor("#7a5c33"):QColor("#e8d9b0"));
                p.drawText(cell.adjusted(3,1,0,0),Qt::AlignLeft|Qt::AlignTop,QString::number(8-r)); }
        }
        for(int i=0;i<64;++i){
            QChar ch=board.at(i); if(ch=='.')continue;
            if(animOn&&i==animT)continue;
            QRectF cell=cellRect(i).adjusted(c*0.05,c*0.05,-c*0.05,-c*0.05);
            if(dragOn&&i==dragFrom){ p.setOpacity(0.35); PieceArt::draw(p,ch,cell); p.setOpacity(1.0); }
            else PieceArt::draw(p,ch,cell);
        }
        if(animOn){
            QPointF a=cellRect(animF).center(), b=cellRect(animT).center();
            QPointF pos=a+(b-a)*animK;
            QRectF cell(pos.x()-c*0.45,pos.y()-c*0.45,c*0.9,c*0.9);
            PieceArt::draw(p,animPiece,cell);
        }
        if(dragOn){
            QRectF cell(dragPos.x()-c*0.56,dragPos.y()-c*0.56,c*1.12,c*1.12);
            p.setOpacity(0.96); PieceArt::draw(p,board.at(dragFrom),cell); p.setOpacity(1.0);
        }
        if(ringOn){
            p.setPen(QPen(QColor(255,122,60,int(255*(1-ringK))),3)); p.setBrush(Qt::NoBrush);
            double rr=c*(0.2+1.5*ringK); p.drawEllipse(ringC,rr,rr);
        }
        for(int i=0;i<particles.size();++i){ const Particle& pt=particles.at(i);
            p.setPen(Qt::NoPen); QColor cc=pt.col; cc.setAlpha(int(255*pt.life)); p.setBrush(cc);
            p.drawEllipse(pt.pos,3.4*pt.life+1.2,3.4*pt.life+1.2); }
        if(!waitingText.isEmpty()){
            p.fillRect(br,QColor(6,15,10,205));
            p.setPen(C_brassHi); p.setFont(serifFont(17,true));
            p.drawText(br.adjusted(20,0,-20,-26),Qt::AlignCenter,waitingText);
            p.setPen(C_muted); p.setFont(monoFont(9));
            p.drawText(br.adjusted(20,30,-20,0),Qt::AlignCenter,"share the invite link · or wait for the hall");
        }
    }
    void mousePressEvent(QMouseEvent* e) override {
        setFocus();
        int i=sqAt(e->pos());
        if(e->button()==Qt::RightButton){ sel=-1; update(); return; }
        if(!interactive||i<0)return;
        QChar ch=board.at(i);
        bool mine = ch!='.' && ((myColor=='w')==ch.isUpper());
        if(sel>=0&&i!=sel&&hasLegal(sel,i)){ if(onAttempt)onAttempt(sel,i); return; }
        if(mine){
            sel=i; dragOn=true; dragMoved=false; dragFrom=i; dragPos=e->pos(); dragStart=e->pos(); update();
        } else if(sel>=0){ if(onAttempt)onAttempt(sel,i); }
    }
    void mouseMoveEvent(QMouseEvent* e) override {
        hover=sqAt(e->pos());
        if(dragOn){
            if((e->pos()-dragStart).manhattanLength()>5) dragMoved=true;
            dragPos=e->pos();
        }
        update();
    }
    void mouseReleaseEvent(QMouseEvent* e) override {
        if(!dragOn)return;
        bool wasDrag=dragMoved; int from=dragFrom; dragOn=false;
        int i=sqAt(e->pos());
        if(i>=0&&i!=from&&hasLegal(from,i)){ if(onAttempt)onAttempt(from,i); }
        else if(wasDrag){ /* keep selection */ }
        update();
    }
private:
    QRectF boardRect() const {
        double s=qMin(width(),height())-10;
        return QRectF((width()-s)/2.0,(height()-s)/2.0,s,s);
    }
    QRectF cellRect(int i) const {
        QRectF br=boardRect(); double c=br.width()/8.0; int v=flip?63-i:i;
        return QRectF(br.left()+(v%8)*c,br.top()+(v/8)*c,c,c);
    }
    int sqAt(const QPointF& pos) const {
        QRectF br=boardRect(); if(!br.contains(pos))return -1;
        double c=br.width()/8.0;
        int f=int((pos.x()-br.left())/c), r=int((pos.y()-br.top())/c);
        if(f<0||f>7||r<0||r>7)return -1;
        int v=r*8+f; return flip?63-v:v;
    }
    void ensureFx(){
        bool need = animOn||!particles.isEmpty()||ringOn||checkSq>=0;
        if(need&&!fx->isActive())fx->start();
        if(!need&&fx->isActive())fx->stop();
    }
    void stepFx(){
        for(int i=particles.size()-1;i>=0;--i){
            Particle& pt=particles[i]; pt.pos+=pt.vel; pt.vel*=0.92; pt.life-=0.055;
            if(pt.life<=0)particles.removeAt(i);
        }
        if(ringOn){ ringK+=0.07; if(ringK>=1)ringOn=false; }
        ensureFx();
    }
    QVariantAnimation* anim=nullptr; QTimer* fx=nullptr; QElapsedTimer pulse;
    bool animOn=false,dragOn=false,dragMoved=false,ringOn=false;
    QPointF dragStart;
    int animF=0,animT=0,dragFrom=-1; QChar animPiece='.';
    qreal animK=0,ringK=0; QPointF dragPos,ringC;
    QVector<Particle> particles;
};

/* ───────────────────────── clock label ───────────────────────── */
class ClockLabel : public QWidget {
public:
    explicit ClockLabel(QWidget* parent=nullptr):QWidget(parent){ phase.start(); setMinimumSize(112,46); }
    void setVals(qint64 ms,int baseSec,bool active){
        m_ms=ms; m_base=baseSec; m_active=active; update();
    }
protected:
    void paintEvent(QPaintEvent*) override {
        QPainter p(this); p.setRenderHint(QPainter::Antialiasing,true);
        bool urgent=m_active&&m_base>0&&m_ms<30000;
        bool flag=m_base>0&&m_ms<=0;
        QRectF r=QRectF(rect()).adjusted(1,1,-1,-1);
        p.setBrush(C_felt900);
        QColor border=C_line;
        if(flag||urgent){ double k=0.6+0.4*std::sin(phase.elapsed()/140.0);
            border=QColor(255,98,87,int(120+135*k)); }
        else if(m_active) border=C_brass;
        p.setPen(QPen(border,1.6)); p.drawRoundedRect(r,10,10);
        if(m_base>0){
            double ratio=qBound(0.0,double(m_ms)/double(m_base*1000),1.0);
            QColor bar=urgent?C_red:C_brass;
            p.setPen(Qt::NoPen); p.setBrush(bar);
            p.drawRoundedRect(QRectF(r.left()+3,r.bottom()-5,(r.width()-6)*ratio,3),1.5,1.5);
        }
        p.setFont(monoFont(15,true));
        p.setPen(flag||urgent?C_red:(m_active?C_brassHi:C_ivory));
        p.drawText(r.adjusted(0,0,0,-3),Qt::AlignCenter,fmtClock(m_ms,m_base));
    }
private:
    qint64 m_ms=0; int m_base=0; bool m_active=false; QElapsedTimer phase;
};

/* ───────────────────────── player plate ───────────────────────── */
class Plate : public QFrame {
public:
    QLabel* av=nullptr; QLabel* name=nullptr; QLabel* tray=nullptr; QLabel* think=nullptr; ClockLabel* clock=nullptr;
    explicit Plate(QWidget* parent=nullptr):QFrame(parent){
        setObjectName("plate");
        QHBoxLayout* h=new QHBoxLayout(this); h->setContentsMargins(10,8,10,8); h->setSpacing(10);
        av=new QLabel(this); av->setFixedSize(36,36);
        QVBoxLayout* v=new QVBoxLayout(); v->setSpacing(3);
        name=new QLabel(this); name->setTextFormat(Qt::RichText);
        tray=new QLabel(this); tray->setMinimumHeight(18);
        v->addWidget(name); v->addWidget(tray);
        think=new QLabel("thinking…",this); think->setFont(monoFont(8)); think->setStyleSheet("color:#5db2ff;"); think->hide();
        clock=new ClockLabel(this);
        h->addWidget(av); h->addLayout(v,1); h->addWidget(think); h->addWidget(clock);
    }
    void setTurn(bool t){
        setProperty("turn",t);
        style()->unpolish(this); style()->polish(this);
    }
    void setUser(const QJsonObject& u,const QString& mySide,QChar side,bool isTurn,bool thinking,qreal dpr){
        if(u.isEmpty()){
            av->setPixmap(PieceArt::avatarPix("?",36,dpr));
            name->setText("<span style='color:#8fa08c'>Waiting for a challenger…</span>");
            tray->clear(); setTurn(false); think->hide(); return;
        }
        QString nm=u["name"].toString();
        av->setPixmap(PieceArt::avatarPix(nm,36,dpr));
        QString badge;
        if(u["ai"].toInt()) badge=" <span style='color:#5db2ff;font-size:10px'>[engine]</span>";
        else if(u["house"].toInt()) badge=" <span style='color:#5db2ff;font-size:10px'>[house]</span>";
        QString you = (mySide==QString(side))?" <span style='color:#ffcf7d;font-size:10px'>· you</span>":"";
        name->setText(QString("<b style='font-size:13px'>%1</b>%2%3 <span style='color:#8fa08c;font-family:Menlo,Consolas,monospace;font-size:11px'>%4</span>")
            .arg(esc(nm),badge,you).arg(u["rating"].toInt()));
        setTurn(isTurn); think->setVisible(thinking);
    }
    void setTray(const QStringList& caps,int adv,qreal dpr){
        if(caps.isEmpty()&&adv<=0){ tray->clear(); return; }
        int n=caps.size(); int w=qMax(20,n*17+(adv>0?34:0));
        QPixmap pm(QSize(w,18)*dpr); pm.setDevicePixelRatio(dpr); pm.fill(Qt::transparent);
        QPainter p(&pm); p.setRenderHint(QPainter::Antialiasing,true);
        for(int i=0;i<n;++i){ QString s=caps.at(i); if(s.isEmpty())continue;
            PieceArt::draw(p,s.at(0),QRectF(i*17,1,16,16)); }
        if(adv>0){ p.setPen(C_green); p.setFont(monoFont(8,true));
            p.drawText(QRectF(n*17+3,0,32,18),Qt::AlignVCenter|Qt::AlignLeft,"+"+QString::number(adv)); }
        p.end(); tray->setPixmap(pm);
    }
};

/* ───────────────────────── small dialogs ───────────────────────── */
class PromoDialog : public QDialog {
public:
    QChar chosen='q';
    PromoDialog(QChar color,const QList<QChar>& opts,QWidget* parent=nullptr):QDialog(parent){
        setWindowTitle("Promote to…");
        QHBoxLayout* h=new QHBoxLayout(this); h->setSpacing(8); h->setContentsMargins(14,14,14,14);
        qreal dpr=devicePixelRatioF();
        for(int i=0;i<opts.size();++i){
            QChar o=opts.at(i);
            QPushButton* b=new QPushButton(this);
            b->setIcon(QIcon(PieceArt::pixmap(color=='w'?o.toUpper():o.toLower(),44,dpr)));
            b->setIconSize(QSize(44,44)); b->setFixedSize(60,60);
            QObject::connect(b,&QPushButton::clicked,this,[this,o]{ chosen=o; accept(); });
            h->addWidget(b);
        }
    }
};
class InviteDialog : public QDialog {
public:
    InviteDialog(const QString& base,const QString& code,QWidget* parent=nullptr):QDialog(parent){
        setWindowTitle("Invite link"); setMinimumWidth(460);
        QVBoxLayout* v=new QVBoxLayout(this); v->setSpacing(10); v->setContentsMargins(18,18,18,18);
        QLabel* t=new QLabel("Invite link",this); t->setFont(serifFont(17)); v->addWidget(t);
        QLabel* s=new QLabel("Anyone with the link takes the open seat — or spectates a full table.\nNative clients can join with the code below.",this);
        s->setWordWrap(true); s->setProperty("muted",true); v->addWidget(s);
        QString url=base+"?join="+code;
        QLineEdit* e=new QLineEdit(url,this); e->setReadOnly(true); e->setFont(monoFont(9)); v->addWidget(e);
        QLabel* c=new QLabel("Join code: <b style='color:#ffcf7d;font-family:Menlo,Consolas,monospace'>"+esc(code)+"</b>",this);
        c->setTextFormat(Qt::RichText); v->addWidget(c);
        QHBoxLayout* h=new QHBoxLayout();
        QPushButton* copy=new QPushButton("Copy link",this); copy->setProperty("pri",true);
        QPushButton* copyCode=new QPushButton("Copy code",this);
        QPushButton* close=new QPushButton("Close",this);
        QObject::connect(copy,&QPushButton::clicked,this,[url]{ QApplication::clipboard()->setText(url); });
        QObject::connect(copyCode,&QPushButton::clicked,this,[code]{ QApplication::clipboard()->setText(code); });
        QObject::connect(close,&QPushButton::clicked,this,&QDialog::accept);
        h->addWidget(copy); h->addWidget(copyCode); h->addStretch(); h->addWidget(close);
        v->addLayout(h);
    }
};

/* ───────────────────────── game view ───────────────────────── */
class GameView : public QWidget {
public:
    Ctx ctx; int gameId=0;
    explicit GameView(const Ctx& c,QWidget* parent=nullptr):QWidget(parent),ctx(c){
        QSettings st; themeKey=st.value("theme","auto").toString();
        buildUi();
        pollT=new QTimer(this); pollT->setInterval(1200);
        QObject::connect(pollT,&QTimer::timeout,this,[this]{ poll(false); }); pollT->start();
        uiT=new QTimer(this); uiT->setInterval(100);
        QObject::connect(uiT,&QTimer::timeout,this,[this]{ tickClocks(); }); uiT->start();
        board->onAttempt=[this](int f,int t){ tryMove(f,t); };
        board->onArrow=[this](int dir){ arrowReview(dir); };
        board->onEscape=[this]{ board->clearSel(); };
        QShortcut* scF=new QShortcut(QKeySequence(Qt::Key_F),board); scF->setContext(Qt::WidgetWithChildrenShortcut);
        QObject::connect(scF,&QShortcut::activated,this,[this]{ doFlip(); });
        QShortcut* scL=new QShortcut(QKeySequence(Qt::Key_Left),board); scL->setContext(Qt::WidgetWithChildrenShortcut);
        QObject::connect(scL,&QShortcut::activated,this,[this]{ arrowReview(-1); });
        QShortcut* scR=new QShortcut(QKeySequence(Qt::Key_Right),board); scR->setContext(Qt::WidgetWithChildrenShortcut);
        QObject::connect(scR,&QShortcut::activated,this,[this]{ arrowReview(1); });
        QShortcut* scE=new QShortcut(QKeySequence(Qt::Key_Escape),board); scE->setContext(Qt::WidgetWithChildrenShortcut);
        QObject::connect(scE,&QShortcut::activated,this,[this]{ board->clearSel(); });
        renderEmpty();
    }
    void setActiveFn(std::function<bool()> f){ activeFn=f; }
    void open(int id){
        gameId=id; g=QJsonObject(); allMoves=QJsonArray(); have=0; chatSince=0; review=-1;
        resultShown=false; orientationSet=false; movesRendered=0; pending=false; lastTickSec=-1;
        moves->setRowCount(0); chat->clear();
        resultBanner->hide(); drawBar->hide(); reviewBar->hide();
        poll(true); board->setFocus();
    }
    void poll(bool force){
        if(gameId==0||busy)return;
        if(pending&&!force)return;
        if(activeFn&&!activeFn()&&!force)return;
        busy=true;
        QUrlQuery q; q.addQueryItem("id",QString::number(gameId));
        q.addQueryItem("have",QString::number(have)); q.addQueryItem("chat_since",QString::number(chatSince));
        ctx.api->get("game",q,[this](const QJsonObject& o,const QString& err){
            busy=false;
            if(!err.isEmpty()){
                if(err.contains("Out of sync")){ have=0; }
                return;
            }
            ingest(o,false);
        });
    }
    void doFlip(){ flip=!flip; board->setFlip(flip); renderAll(QJsonObject()); }
    void offerDraw(){ act("draw",QJsonObject{{"act","offer"}}); }
    void acceptDraw(){ act("draw",QJsonObject{{"act","accept"}}); }
    void declineDraw(){ act("draw",QJsonObject{{"act","decline"}}); }
    void resign(){
        if(gameId==0)return;
        if(QMessageBox::question(this,"Resign","Resign this game? Your opponent takes the pot.",
            QMessageBox::Yes|QMessageBox::No)!=QMessageBox::Yes)return;
        act("resign",QJsonObject());
    }
    void abort(){
        if(QMessageBox::question(this,"Abort","Abort the table? Wagers are refunded.",
            QMessageBox::Yes|QMessageBox::No)!=QMessageBox::Yes)return;
        act("abort",QJsonObject());
    }
    void cancelTable(){
        if(QMessageBox::question(this,"Cancel table","Cancel this open table? Your wager is refunded.",
            QMessageBox::Yes|QMessageBox::No)!=QMessageBox::Yes)return;
        QJsonObject b{{"id",gameId}};
        ctx.api->post("cancel",b,[this](const QJsonObject&,const QString& err){
            if(!err.isEmpty()){ QMessageBox::warning(this,"Cancel",err); return; }
            gameId=0; renderEmpty(); ctx.toLobby(); ctx.status("Table cancelled — wager refunded.");
        });
    }
    void rematch(){
        if(gameId==0)return;
        QJsonObject b{{"id",gameId}};
        ctx.api->post("rematch",b,[this](const QJsonObject& o,const QString& err){
            if(!err.isEmpty()){ QMessageBox::warning(this,"Rematch",err); return; }
            ctx.openGame(o["id"].toInt());
        });
    }
    void leave(){
        if(!g.isEmpty()&&g["status"].toString()=="active"&&myTurnNow())
            ctx.status("Your clock keeps running while you are away.");
        ctx.toLobby();
    }
    void copyPgn(){
        if(gameId==0||allMoves.isEmpty()){ ctx.status("No moves to export yet."); return; }
        QString w=g["w"].toObject()["name"].toString(), b=g["b"].toObject()["name"].toString();
        QString res=g["result"].toString(); if(res.isEmpty())res="*";
        QString pgn=QString("[Event \"Gambit Hall\"]\n[Site \"%1\"]\n[Variant \"%2\"]\n[White \"%3\"]\n[Black \"%4\"]\n[TimeControl \"%5+%6\"]\n[Result \"%7\"]\n\n")
            .arg(ctx.api->base,g["variant"].toString(),w,b).arg(g["base"].toInt()).arg(g["inc"].toInt()).arg(res);
        for(int i=0;i<allMoves.size();++i){
            if(i%2==0)pgn+=QString::number(i/2+1)+". ";
            pgn+=allMoves.at(i).toObject()["san"].toString()+" ";
        }
        pgn+=res;
        QApplication::clipboard()->setText(pgn); ctx.status("PGN copied to clipboard.");
    }
    void copyInvite(){
        if(gameId==0)return;
        InviteDialog d(ctx.api->base,g["code"].toString(),this); d.exec();
    }
    void sendChat(const QString& text){
        QString body=text.trimmed(); if(body.isEmpty()||gameId==0)return;
        if(nowMs()-lastChat<650){ ctx.status("Easy — one message at a time."); return; }
        lastChat=nowMs(); chatIn->clear();
        QJsonObject b{{"scope",gameId},{"body",body}};
        ctx.api->post("chat",b,[this,body](const QJsonObject&,const QString& err){
            if(!err.isEmpty()){ ctx.status(err); chatIn->setText(body); return; }
            poll(true);
        });
    }
private:
    std::function<bool()> activeFn;
    QJsonObject g; QJsonArray allMoves;
    int have=0,chatSince=0,review=-1,movesRendered=0,lastTickSec=-1;
    bool busy=false,pending=false,resultShown=false,orientationSet=false,flip=false;
    QChar myColor='s'; QString turn="w"; bool clocksActive=false;
    qint64 cw=0,cb=0,lastChat=0; QElapsedTimer sync;
    QString themeKey;
    QTimer* pollT=nullptr; QTimer* uiT=nullptr;
    BoardWidget* board=nullptr; Plate* topPlate=nullptr; Plate* botPlate=nullptr;
    QLabel* chips=nullptr; QLabel* specMeta=nullptr;
    QTableWidget* moves=nullptr; QTextBrowser* chat=nullptr; QLineEdit* chatIn=nullptr;
    QFrame* reviewBar=nullptr; QLabel* reviewTxt=nullptr;
    QFrame* resultBanner=nullptr; QLabel* rbTitle=nullptr; QLabel* rbSub=nullptr; QPushButton* rbRematch=nullptr;
    QFrame* drawBar=nullptr; QLabel* drawTxt=nullptr; QPushButton* drawYes=nullptr; QPushButton* drawNo=nullptr;
    QPushButton* btnDraw=nullptr; QPushButton* btnAbort=nullptr; QPushButton* btnResign=nullptr;
    QPushButton* btnInvite=nullptr; QPushButton* btnCancel=nullptr; QPushButton* btnLeave=nullptr;
    QComboBox* themeCombo=nullptr;

    void buildUi(){
        QHBoxLayout* root=new QHBoxLayout(this); root->setContentsMargins(0,0,0,0);
        QSplitter* sp=new QSplitter(Qt::Horizontal,this); root->addWidget(sp);
        QWidget* left=new QWidget(sp); QVBoxLayout* lv=new QVBoxLayout(left); lv->setContentsMargins(0,0,0,0); lv->setSpacing(8);
        reviewBar=new QFrame(left); reviewBar->setObjectName("banner");
        QHBoxLayout* rvh=new QHBoxLayout(reviewBar); rvh->setContentsMargins(10,6,10,6);
        reviewTxt=new QLabel(reviewBar); reviewTxt->setFont(monoFont(9,true)); reviewTxt->setStyleSheet("color:#ffcf7d;");
        QPushButton* live=new QPushButton("Live",reviewBar); live->setProperty("pri",true); live->setProperty("sm",true);
        QObject::connect(live,&QPushButton::clicked,this,[this]{ review=-1; renderAll(QJsonObject()); });
        rvh->addWidget(reviewTxt); rvh->addStretch(); rvh->addWidget(live); reviewBar->hide();
        topPlate=new Plate(left);
        board=new BoardWidget(left);
        botPlate=new Plate(left);
        QHBoxLayout* ctl=new QHBoxLayout(); ctl->setSpacing(6);
        QPushButton* flipB=new QPushButton("Flip (F)",left); flipB->setProperty("sm",true);
        QObject::connect(flipB,&QPushButton::clicked,this,[this]{ doFlip(); });
        themeCombo=new QComboBox(left);
        themeCombo->addItem("Theme · auto","auto"); themeCombo->addItem("Walnut","standard");
        themeCombo->addItem("Ember","atomic"); themeCombo->addItem("Plum","antichess"); themeCombo->addItem("Midnight","midnight");
        for(int i=0;i<themeCombo->count();++i) if(themeCombo->itemData(i).toString()==themeKey) themeCombo->setCurrentIndex(i);
        QObject::connect(themeCombo,QOverload<int>::of(&QComboBox::currentIndexChanged),this,[this](int){
            themeKey=themeCombo->currentData().toString(); QSettings().setValue("theme",themeKey); applyTheme(); });
        btnInvite=new QPushButton("Invite",left); btnInvite->setProperty("sm",true);
        QObject::connect(btnInvite,&QPushButton::clicked,this,[this]{ copyInvite(); });
        btnCancel=new QPushButton("Cancel table",left); btnCancel->setProperty("danger",true); btnCancel->setProperty("sm",true);
        QObject::connect(btnCancel,&QPushButton::clicked,this,[this]{ cancelTable(); });
        btnDraw=new QPushButton("½ Draw",left); btnDraw->setProperty("sm",true);
        QObject::connect(btnDraw,&QPushButton::clicked,this,[this]{ offerDraw(); });
        btnAbort=new QPushButton("Abort",left); btnAbort->setProperty("danger",true); btnAbort->setProperty("sm",true);
        QObject::connect(btnAbort,&QPushButton::clicked,this,[this]{ abort(); });
        btnResign=new QPushButton("Resign",left); btnResign->setProperty("danger",true); btnResign->setProperty("sm",true);
        QObject::connect(btnResign,&QPushButton::clicked,this,[this]{ resign(); });
        btnLeave=new QPushButton("Leave",left); btnLeave->setProperty("sm",true);
        QObject::connect(btnLeave,&QPushButton::clicked,this,[this]{ leave(); });
        QPushButton* pgn=new QPushButton("PGN",left); pgn->setProperty("sm",true);
        QObject::connect(pgn,&QPushButton::clicked,this,[this]{ copyPgn(); });
        ctl->addWidget(flipB); ctl->addWidget(themeCombo); ctl->addWidget(btnInvite); ctl->addWidget(btnCancel);
        ctl->addStretch(); ctl->addWidget(btnDraw); ctl->addWidget(btnAbort); ctl->addWidget(btnResign);
        ctl->addWidget(pgn); ctl->addWidget(btnLeave);
        lv->addWidget(reviewBar); lv->addWidget(topPlate); lv->addWidget(board,1); lv->addWidget(botPlate); lv->addLayout(ctl);
        QWidget* right=new QWidget(sp); QVBoxLayout* rv=new QVBoxLayout(right); rv->setContentsMargins(0,0,0,0); rv->setSpacing(10);
        chips=new QLabel(right); chips->setTextFormat(Qt::RichText); chips->setWordWrap(true);
        resultBanner=new QFrame(right); resultBanner->setObjectName("banner");
        QVBoxLayout* rbv=new QVBoxLayout(resultBanner); rbv->setContentsMargins(12,10,12,10); rbv->setSpacing(4);
        rbTitle=new QLabel(resultBanner); rbTitle->setFont(serifFont(14)); rbTitle->setWordWrap(true);
        rbSub=new QLabel(resultBanner); rbSub->setProperty("muted",true); rbSub->setWordWrap(true);
        QHBoxLayout* rbh=new QHBoxLayout();
        rbRematch=new QPushButton("Rematch",resultBanner); rbRematch->setProperty("pri",true); rbRematch->setProperty("sm",true);
        QObject::connect(rbRematch,&QPushButton::clicked,this,[this]{ rematch(); });
        QPushButton* rbLobby=new QPushButton("Lobby",resultBanner); rbLobby->setProperty("sm",true);
        QObject::connect(rbLobby,&QPushButton::clicked,this,[this]{ ctx.toLobby(); });
        rbh->addWidget(rbRematch); rbh->addWidget(rbLobby); rbh->addStretch();
        rbv->addWidget(rbTitle); rbv->addWidget(rbSub); rbv->addLayout(rbh); resultBanner->hide();
        drawBar=new QFrame(right); drawBar->setObjectName("banner");
        QHBoxLayout* dbh=new QHBoxLayout(drawBar); dbh->setContentsMargins(12,8,12,8);
        drawTxt=new QLabel(drawBar); drawYes=new QPushButton("Accept",drawBar); drawNo=new QPushButton("Decline",drawBar);
        drawYes->setProperty("success",true); drawYes->setProperty("sm",true); drawNo->setProperty("sm",true);
        QObject::connect(drawYes,&QPushButton::clicked,this,[this]{ acceptDraw(); });
        QObject::connect(drawNo,&QPushButton::clicked,this,[this]{ declineDraw(); });
        dbh->addWidget(drawTxt,1); dbh->addWidget(drawYes); dbh->addWidget(drawNo); drawBar->hide();
        QFrame* movesCard=new QFrame(right); movesCard->setObjectName("card");
        QVBoxLayout* mv=new QVBoxLayout(movesCard); mv->setContentsMargins(12,10,12,12); mv->setSpacing(8);
        QLabel* mt=new QLabel("Moves",movesCard); mt->setObjectName("cardTitle");
        specMeta=new QLabel(movesCard); specMeta->setProperty("muted",true); specMeta->setFont(monoFont(8));
        QHBoxLayout* mh=new QHBoxLayout(); mh->addWidget(mt); mh->addStretch(); mh->addWidget(specMeta);
        moves=new QTableWidget(0,3,movesCard);
        moves->setHorizontalHeaderLabels(QStringList()<<"#"<<"White"<<"Black");
        moves->verticalHeader()->hide(); moves->setEditTriggers(QAbstractItemView::NoEditTriggers);
        moves->setSelectionMode(QAbstractItemView::SingleSelection); moves->setFont(monoFont(10));
        moves->horizontalHeader()->setSectionResizeMode(QHeaderView::Stretch);
        moves->setColumnWidth(0,36); moves->setShowGrid(false);
        QObject::connect(moves,&QTableWidget::cellClicked,this,[this](int row,int col){
            if(col==0)return; QTableWidgetItem* it=moves->item(row,col); if(!it)return;
            review=it->data(Qt::UserRole).toInt(); renderAll(QJsonObject()); });
        mv->addLayout(mh); mv->addWidget(moves,1);
        QFrame* chatCard=new QFrame(right); chatCard->setObjectName("card"); chatCard->setMinimumHeight(240);
        QVBoxLayout* cv=new QVBoxLayout(chatCard); cv->setContentsMargins(12,10,12,12); cv->setSpacing(8);
        QLabel* ct=new QLabel("Table chat",chatCard); ct->setObjectName("cardTitle");
        chat=new QTextBrowser(chatCard); chat->setOpenExternalLinks(false); chat->document()->setMaximumBlockCount(400);
        QHBoxLayout* quick=new QHBoxLayout(); quick->setSpacing(5);
        const char* phrases[4]={"Good luck!","Good game!","Nice move!","Oops!"};
        for(int i=0;i<4;++i){ QPushButton* qb=new QPushButton(phrases[i],chatCard); qb->setProperty("sm",true);
            QString txt=phrases[i]; QObject::connect(qb,&QPushButton::clicked,this,[this,txt]{ sendChat(txt); });
            quick->addWidget(qb); }
        quick->addStretch();
        QHBoxLayout* ci=new QHBoxLayout(); ci->setSpacing(6);
        chatIn=new QLineEdit(chatCard); chatIn->setMaxLength(300); chatIn->setPlaceholderText("Talk at the table…");
        QPushButton* send=new QPushButton("Send",chatCard); send->setProperty("pri",true); send->setProperty("sm",true);
        QObject::connect(send,&QPushButton::clicked,this,[this]{ sendChat(chatIn->text()); });
        QObject::connect(chatIn,&QLineEdit::returnPressed,this,[this]{ sendChat(chatIn->text()); });
        ci->addWidget(chatIn,1); ci->addWidget(send);
        cv->addWidget(ct); cv->addWidget(chat,1); cv->addLayout(quick); cv->addLayout(ci);
        rv->addWidget(chips); rv->addWidget(resultBanner); rv->addWidget(drawBar); rv->addWidget(movesCard,1); rv->addWidget(chatCard);
        sp->addWidget(left); sp->addWidget(right); sp->setStretchFactor(0,62); sp->setStretchFactor(1,38);
        sp->setSizes(QList<int>()<<640<<380);
        applyTheme();
    }
    void applyTheme(){
        QString key = themeKey=="auto" ? (g.isEmpty()?QString("standard"):g["variant"].toString()) : themeKey;
        board->setTheme(key);
    }
    void renderEmpty(){
        g=QJsonObject(); allMoves=QJsonArray(); have=0;
        board->setContent(QString(64,'.'),-1,-1,-1,QJsonArray(),false);
        board->waitingText="No table open — set one in the lobby";
        topPlate->setUser(QJsonObject(),"",'b',false,false,devicePixelRatioF());
        botPlate->setUser(QJsonObject(),"",'w',false,false,devicePixelRatioF());
        topPlate->clock->setVals(0,0,false); botPlate->clock->setVals(0,0,false);
        chips->setText("<span style='color:#8fa08c'>Join or create a table to play.</span>");
        btnDraw->hide(); btnAbort->hide(); btnResign->hide(); btnInvite->hide(); btnCancel->hide();
        resultBanner->hide(); drawBar->hide(); reviewBar->hide();
    }
    bool seated() const { return myColor=='w'||myColor=='b'; }
    bool myTurnNow() const {
        return !g.isEmpty()&&g["status"].toString()=="active"&&seated()&&turn==QString(myColor)
            && g["ai_color"].toString()!=QString(myColor);
    }
    void ingest(const QJsonObject& o,bool fromMove){
        bool same=!g.isEmpty()&&g["id"].toInt()==o["id"].toInt();
        int prevLen=same?have:0;
        bool wasActive=same&&g["status"].toString()=="active";
        bool wasOpen=same&&g["status"].toString()=="open";
        QJsonArray slice=o["moves"].toArray();
        if(o["reset"].toBool()||!same||prevLen==0){
            allMoves=QJsonArray();
            for(int i=0;i<slice.size();++i)allMoves.append(slice.at(i));
        } else {
            for(int i=0;i<slice.size();++i)allMoves.append(slice.at(i));
        }
        int len=o["len"].toInt();
        while(allMoves.size()>len)allMoves.removeAt(0);
        have=len;
        QJsonObject lastRemote;
        for(int ix=prevLen;ix<allMoves.size();++ix){
            QJsonObject rec=allMoves.at(ix).toObject();
            QChar mover=(ix%2==0)?'w':'b';
            bool audible=ctx.beeps&&ctx.beeps()&&activeFn&&activeFn();
            if(rec["exp"].toArray().size()>0){ board->explode(rec["t"].toInt()); if(audible&&seated())QApplication::beep(); }
            else if(audible&&seated()&&mover!=myColor) QApplication::beep();
            lastRemote=rec;
        }
        g=o;
        QString my=o["my"].toString();
        myColor = my=="w"?'w':(my=="b"?'b':'s');
        if(!orientationSet){ flip=(myColor=='b'); orientationSet=true; board->setFlip(flip); }
        turn=o["turn"].toString();
        // looking back at old moves must not block playing: a new move that makes it my turn returns to the live board
        if(review>=0&&allMoves.size()>prevLen&&o["status"].toString()=="active"&&turn==QString(myColor)){ review=-1; ctx.status("Your move - back to the live board"); }
        cw=(qint64)o["cw"].toDouble(); cb=(qint64)o["cb"].toDouble();
        clocksActive=o["status"].toString()=="active"; sync.restart();
        applyTheme();
        renderAll(lastRemote);
        appendChat(o["chat"].toArray());
        if(!o["me_lite"].isNull()){
            QJsonObject ml=o["me_lite"].toObject();
            ctx.me->credits=ml["credits"].toDouble(); ctx.me->rating=ml["rating"].toInt(); ctx.chips();
        }
        if(wasOpen&&o["status"].toString()=="active") ctx.status("A challenger sits down — game on!");
        if(wasActive&&o["status"].toString()!="active"){
            if(seated()&&!resultShown){ resultShown=true; showResult(); }
            else if(!seated()&&ctx.beeps&&ctx.beeps()) QApplication::beep();
        }
        if(ctx.turnChanged)ctx.turnChanged(myTurnNow());
        Q_UNUSED(fromMove);
    }
    void renderAll(const QJsonObject& lastRemote){
        if(g.isEmpty())return;
        qreal dpr=devicePixelRatioF();
        QString status=g["status"].toString();
        bool waiting = status=="open"&&seated();
        board->waitingText = waiting ? "Table set — waiting for a challenger" : QString();
        QString b; int lf=-1,lt=-1,ck=-1;
        QJsonObject animRec;
        if(review>=0&&review<allMoves.size()){
            QJsonObject rec=allMoves.at(review).toObject();
            b=rec["b"].toString(); lf=rec["f"].toInt(); lt=rec["t"].toInt(); ck=rec["ck"].toInt();
        } else {
            b=g["board"].toString(); ck=g["ck"].toInt();
            if(allMoves.size()>0){ QJsonObject rec=allMoves.at(allMoves.size()-1).toObject();
                lf=rec["f"].toInt(); lt=rec["t"].toInt(); }
            animRec=lastRemote;
        }
        bool inter = myTurnNow()&&review<0&&!pending&&!waiting;
        board->myColor=myColor;
        board->setContent(b,lf,lt,ck,review<0?g["legal"].toArray():QJsonArray(),inter);
        board->waitingText = waiting ? "Table set — waiting for a challenger" : QString();
        if(!animRec.isEmpty()&&review<0){
            int f=animRec["f"].toInt(),t=animRec["t"].toInt();
            if(t>=0&&t<b.size()) board->animateMove(f,t,b.at(t));
        }
        QString topSide=flip?"w":"b", botSide=flip?"b":"w";
        QJsonObject tu=g[topSide].toObject(), bu=g[botSide].toObject();
        QString aiSide=g["ai_color"].toString();
        topPlate->setUser(tu,QString(myColor),topSide.at(0),status=="active"&&turn==topSide,pending&&aiSide==topSide,dpr);
        botPlate->setUser(bu,QString(myColor),botSide.at(0),status=="active"&&turn==botSide,pending&&aiSide==botSide,dpr);
        renderTrays(dpr);
        renderChips();
        renderMoves();
        renderBanners();
        bool active=status=="active";
        btnResign->setVisible(seated()&&active);
        btnDraw->setVisible(seated()&&active&&aiSide.isEmpty());
        btnAbort->setVisible(seated()&&active&&allMoves.size()<2);
        btnInvite->setVisible(status=="open"||status=="active");
        btnCancel->setVisible(waiting);
        btnLeave->setVisible(true);
        if(review>=0){ reviewBar->show();
            QString san=review<allMoves.size()?allMoves.at(review).toObject()["san"].toString():"";
            reviewTxt->setText(QString("Reviewing ply %1 · %2").arg(review+1).arg(san)); }
        else reviewBar->hide();
    }
    void renderTrays(qreal dpr){
        QStringList byW,byB;
        for(int i=0;i<allMoves.size();++i){
            QJsonArray caps=allMoves.at(i).toObject()["cap"].toArray();
            for(int k=0;k<caps.size();++k){
                QString pc=caps.at(k).toString();
                if(i%2==0)byW<<pc; else byB<<pc;
            }
        }
        auto val=[](const QStringList& l){ int s=0; for(int i=0;i<l.size();++i){ QString p=l.at(i).toLower();
            if(p=="q")s+=9; else if(p=="r")s+=5; else if(p=="b"||p=="n")s+=3; else if(p=="p")s+=1; } return s; };
        int vw=val(byW),vb=val(byB);
        auto sortCaps=[](QStringList l){ std::sort(l.begin(),l.end(),[](const QString&a,const QString&b){
            const QString order="qrbnpk"; return order.indexOf(a.toLower())<order.indexOf(b.toLower()); }); return l; };
        topPlate->setTray(sortCaps(flip?byW:byB),flip?qMax(0,vw-vb):qMax(0,vb-vw),dpr);
        botPlate->setTray(sortCaps(flip?byB:byW),flip?qMax(0,vb-vw):qMax(0,vw-vb),dpr);
    }
    void renderChips(){
        QString v=g["variant"].toString();
        QString html=QString("<span style='color:%1;font-weight:600'>%2</span>").arg(vColor(v).name(),vName(v));
        html+=" <span style='color:#8fa08c'>·</span> <span style='font-family:Menlo,Consolas,monospace'>"+tcLabel(g["base"].toInt(),g["inc"].toInt())+"</span>";
        html+=QString(" <span style='color:#8fa08c'>·</span> %1").arg(g["rated"].toInt()?"rated":"casual");
        if(g["wager"].toDouble()>0) html+=QString(" <span style='color:#8fa08c'>·</span> <span style='color:#ffcf7d'>pot %1 EVOTE</span>").arg(fmtE(g["wager"].toDouble()*2));
        if(g["priv"].toInt()) html+=" <span style='color:#8fa08c'>· private</span>";
        if(g["demo"].toInt()) html+=" <span style='color:#5db2ff'>· exhibition</span>";
        html+=QString(" <span style='color:#8fa08c'>·</span> <span style='color:#7ede83'>%1 watching</span>").arg(g["specs"].toInt());
        if(!seated()) html+=" <span style='color:#5db2ff'>· spectating</span>";
        chips->setText(html);
        specMeta->setText(QString("%1 watching").arg(g["specs"].toInt()));
    }
    void renderMoves(){
        if(movesRendered>allMoves.size()){ moves->setRowCount(0); movesRendered=0; }
        for(int i=movesRendered;i<allMoves.size();++i){
            QString san=allMoves.at(i).toObject()["san"].toString();
            if(i%2==0){ int row=moves->rowCount(); moves->insertRow(row); moves->setRowHeight(row,24);
                QTableWidgetItem* n=new QTableWidgetItem(QString::number(i/2+1)+".");
                n->setForeground(C_muted); n->setFlags(Qt::ItemIsEnabled); moves->setItem(row,0,n); }
            int row=moves->rowCount()-1; int col=(i%2==0)?1:2;
            QTableWidgetItem* it=new QTableWidgetItem(san);
            it->setData(Qt::UserRole,i); it->setFlags(Qt::ItemIsEnabled|Qt::ItemIsSelectable);
            moves->setItem(row,col,it);
        }
        movesRendered=allMoves.size();
        int cur=review>=0?review:allMoves.size()-1;
        for(int r=0;r<moves->rowCount();++r)for(int c=1;c<3;++c){
            QTableWidgetItem* it=moves->item(r,c); if(!it)continue;
            bool on=it->data(Qt::UserRole).toInt()==cur;
            it->setBackground(on?QBrush(C_brass):QBrush(Qt::transparent));
            it->setForeground(on?QBrush(C_ink):QBrush(C_ivory));
        }
        if(review<0)moves->scrollToBottom();
    }
    void renderBanners(){
        QString status=g["status"].toString();
        if(status=="finished"||status=="aborted"){
            resultBanner->show();
            QString verdict;
            if(status=="aborted")verdict="Table aborted";
            else if(g["result"].toString()=="1/2-1/2")verdict="Draw";
            else if(!g["winner"].isNull()&&g["winner"].toInt()==ctx.me->id)verdict="You won";
            else if(seated())verdict="You lost";
            else verdict=(g["result"].toString()=="1-0"?g["w"].toObject()["name"].toString():g["b"].toObject()["name"].toString())+" won";
            rbTitle->setText(verdict+" · "+reasonText(g["reason"].toString()));
            QStringList bits;
            if(seated()){
                int dr=myColor=='w'?g["dw"].toInt():g["db"].toInt();
                double dc=myColor=='w'?g["pw"].toDouble():g["pb"].toDouble();
                if(dr!=0)bits<<QString("%1%2 rating").arg(dr>0?"+":"").arg(dr);
                if(dc!=0)bits<<QString("%1%2 EVOTE").arg(dc>0?"+":"").arg(fmtE(dc));
            }
            rbSub->setText(bits.isEmpty()?(status=="aborted"?"Wagers refunded.":"A clean result."):bits.join(" · "));
            rbRematch->setVisible(seated()&&status=="finished");
        } else resultBanner->hide();
        if(status=="active"&&!g["draw_by"].isNull()&&seated()){
            drawBar->show();
            bool mine=g["draw_by"].toInt()==ctx.me->id;
            drawTxt->setText(mine?"Draw offered — waiting for the reply…":"Your opponent offers a draw");
            drawYes->setVisible(!mine); drawNo->setText(mine?"Cancel":"Decline");
        } else drawBar->hide();
    }
    void appendChat(const QJsonArray& rows){
        if(rows.isEmpty())return;
        QScrollBar* sb=chat->verticalScrollBar();
        bool nearBottom=sb->value()>=sb->maximum()-24;
        for(int i=0;i<rows.size();++i){
            QJsonObject m=rows.at(i).toObject();
            chatSince=qMax(chatSince,m["id"].toInt());
            QString tm=QDateTime::fromMSecsSinceEpoch((qint64)m["at"].toDouble()).toString("HH:mm");
            if(m["kind"].toString()=="system"){
                chat->append(QString("<i style='color:#e6a83c'>· %1</i>").arg(esc(m["body"].toString())));
            } else {
                QString nm=m["name"].toString();
                bool mine=m["uid"].toInt()==ctx.me->id;
                QColor col=mine?C_brassHi:hueColor(nm);
                chat->append(QString("<b style='color:%1'>%2</b> %3 <span style='color:#8fa08c;font-size:9px'>%4</span>")
                    .arg(col.name(),esc(nm),esc(m["body"].toString()),tm));
                if(!mine&&ctx.beeps&&ctx.beeps()&&activeFn&&activeFn())QApplication::beep();
            }
        }
        if(nearBottom)sb->setValue(sb->maximum());
    }
    void tickClocks(){
        if(g.isEmpty()||!activeFn||!activeFn())return;
        qint64 el=sync.isValid()?sync.elapsed():0;
        qint64 wRem=cw-((clocksActive&&turn=="w")?el:0);
        qint64 bRem=cb-((clocksActive&&turn=="b")?el:0);
        int base=g["base"].toInt();
        QString topSide=flip?"w":"b";
        topPlate->clock->setVals(topSide=="w"?wRem:bRem,base,clocksActive&&turn==topSide);
        botPlate->clock->setVals(topSide=="w"?bRem:wRem,base,clocksActive&&turn!=topSide);
        if(clocksActive&&myTurnNow()&&base>0){
            qint64 myRem=myColor=='w'?wRem:bRem;
            if(myRem<10000){ int sec=int(myRem/1000);
                if(sec!=lastTickSec){ lastTickSec=sec; if(ctx.beeps&&ctx.beeps())QApplication::beep(); } }
        }
    }
    void tryMove(int f,int t){
        if(!myTurnNow()||pending||review>=0)return;
        QJsonArray lg=g["legal"].toArray();
        QList<QChar> promos; int count=0;
        for(int i=0;i<lg.size();++i){ QJsonObject m=lg.at(i).toObject();
            if(m["f"].toInt()==f&&m["t"].toInt()==t){ ++count;
                QString p=m["p"].toString(); if(!p.isEmpty())promos.append(p.at(0)); } }
        if(count==0){ board->clearSel(); ctx.status("Illegal move."); return; }
        QChar promo='.';
        if(promos.size()>1){
            PromoDialog d(myColor,promos,this);
            if(d.exec()!=QDialog::Accepted)return;
            promo=d.chosen;
        } else if(promos.size()==1) promo=promos.at(0);
        sendMove(f,t,promo);
    }
    void sendMove(int f,int t,QChar promo){
        pending=true; board->interactive=false; board->clearSel(); ctx.status("Sending move…");
        QJsonObject b{{"id",gameId},{"f",f},{"t",t},{"p",promo=='.'?QString():QString(promo)},
                      {"ply",have},{"chat_since",chatSince}};
        ctx.api->post("move",b,[this](const QJsonObject& o,const QString& err){
            pending=false;
            if(!err.isEmpty()){ QMessageBox::warning(this,"Move rejected",err); have=0; poll(true); return; }
            ingest(o,true); ctx.status("");
        });
    }
    void act(const QString& name,const QJsonObject& extra){
        if(gameId==0)return;
        QJsonObject b=extra; b["id"]=gameId;
        ctx.api->post(name,b,[this,name](const QJsonObject&,const QString& err){
            if(!err.isEmpty()){ QMessageBox::warning(this,"Action failed",err); return; }
            poll(true);
        });
    }
    void arrowReview(int dir){
        if(allMoves.isEmpty())return;
        if(dir<0)review=qMax(0,(review>=0?review:allMoves.size())-1);
        else if(review>=0)review=(review>=allMoves.size()-1)?-1:review+1;
        renderAll(QJsonObject());
    }
    void showResult(){
        QDialog d(this); d.setWindowTitle("Game over"); d.setMinimumWidth(380);
        QVBoxLayout* v=new QVBoxLayout(&d); v->setSpacing(10); v->setContentsMargins(24,22,24,22);
        bool won=!g["winner"].isNull()&&g["winner"].toInt()==ctx.me->id;
        bool draw=g["result"].toString()=="1/2-1/2"||g["status"].toString()=="aborted";
        QString title=g["status"].toString()=="aborted"?"Aborted":(draw?"Draw":(won?"Victory":"Defeat"));
        QLabel* glyph=new QLabel(won?QString::fromUtf8("\xE2\x99\x94"):(draw?"½":QString::fromUtf8("\xE2\x99\x9A")),&d);
        glyph->setFont(serifFont(30)); glyph->setAlignment(Qt::AlignCenter); glyph->setStyleSheet("color:#ffcf7d;");
        QLabel* t=new QLabel(title,&d); t->setFont(serifFont(26)); t->setAlignment(Qt::AlignCenter);
        t->setStyleSheet(QString("color:%1;").arg(draw?C_ivory.name():(won?C_brassHi.name():C_red.name())));
        QLabel* s=new QLabel(reasonText(g["reason"].toString())+" · "+vName(g["variant"].toString()),&d);
        s->setAlignment(Qt::AlignCenter); s->setProperty("muted",true);
        v->addWidget(glyph); v->addWidget(t); v->addWidget(s);
        QHBoxLayout* deltas=new QHBoxLayout(); deltas->setSpacing(8);
        int dr=myColor=='w'?g["dw"].toInt():g["db"].toInt();
        double dc=myColor=='w'?g["pw"].toDouble():g["pb"].toDouble();
        auto chip=[&](const QString& txt,bool up){ QLabel* l=new QLabel(txt,&d);
            l->setFont(monoFont(10,true)); l->setAlignment(Qt::AlignCenter);
            l->setStyleSheet(QString("color:%1;border:1px solid %2;border-radius:8px;padding:6px 12px;background:#0a1710;")
                .arg(up?C_green.name():C_red.name(),up?"#3f6b41":"#6b3f3f"));
            deltas->addWidget(l); };
        if(dr!=0)chip(QString("%1%2 rating").arg(dr>0?"+":"").arg(dr),dr>0);
        if(dc!=0)chip(QString("%1%2 EVOTE").arg(dc>0?"+":"").arg(fmtE(dc)),dc>0);
        if(g["status"].toString()=="aborted")chip("wagers refunded",true);
        v->addLayout(deltas);
        QHBoxLayout* h=new QHBoxLayout(); h->setSpacing(8);
        QPushButton* re=new QPushButton("Rematch",&d); re->setProperty("pri",true);
        QPushButton* rev=new QPushButton("Review board",&d);
        QPushButton* lob=new QPushButton("Back to hall",&d);
        re->setVisible(g["status"].toString()=="finished");
        QObject::connect(re,&QPushButton::clicked,&d,[&d,this]{ d.accept(); rematch(); });
        QObject::connect(rev,&QPushButton::clicked,&d,&QDialog::accept);
        QObject::connect(lob,&QPushButton::clicked,&d,[&d,this]{ d.accept(); ctx.toLobby(); });
        h->addWidget(re); h->addWidget(rev); h->addWidget(lob);
        v->addLayout(h);
        if(ctx.beeps&&ctx.beeps())QApplication::beep();
        d.exec();
    }
};

/* ───────────────────────── lobby view ───────────────────────── */
class LobbyView : public QWidget {
public:
    Ctx ctx;
    explicit LobbyView(const Ctx& c,QWidget* parent=nullptr):QWidget(parent),ctx(c){
        buildUi();
        pollT=new QTimer(this); pollT->setInterval(2600);
        QObject::connect(pollT,&QTimer::timeout,this,[this]{ poll(false); }); pollT->start();
    }
    void setActiveFn(std::function<bool()> f){ activeFn=f; }
    void poll(bool force){
        if(busy)return; if(activeFn&&!activeFn()&&!force)return;
        busy=true;
        QUrlQuery q; q.addQueryItem("chat_since",QString::number(chatSince));
        ctx.api->get("lobby",q,[this](const QJsonObject& o,const QString& err){
            busy=false; if(!err.isEmpty())return;
            ctx.me->load(o["me"].toObject()); ctx.api->key=ctx.me->token; ctx.chips();
            render(o);
        });
    }
    void joinByCode(){
        bool ok=false;
        QString in=QInputDialog::getText(this,"Join by invite","Paste an invite link or join code:",QLineEdit::Normal,"",&ok);
        if(!ok||in.trimmed().isEmpty())return;
        QString code=in.trimmed();
        QRegularExpression rx("join=([A-Za-z0-9]+)");
        QRegularExpressionMatch m=rx.match(in);
        if(m.hasMatch())code=m.captured(1);
        QJsonObject b{{"code",code}};
        ctx.api->post("join",b,[this](const QJsonObject& o,const QString& err){
            if(!err.isEmpty()){ QMessageBox::warning(this,"Join",err); return; }
            if(o["spectate"].toBool())ctx.status("Table is full — you are spectating.");
            else ctx.status("You took the seat — good luck!");
            ctx.openGame(o["id"].toInt());
        });
    }
private:
    std::function<bool()> activeFn;
    QTimer* pollT=nullptr; bool busy=false; int chatSince=0; qint64 lastChat=0;
    QString sigOpen,sigLive,sigFeed,sigOnline;
    QMap<QString,QPixmap> miniCache;
    QLabel* stOnline=nullptr; QLabel* stLive=nullptr; QLabel* stMoves=nullptr;
    QFrame* resumeBanner=nullptr; QLabel* resumeTxt=nullptr; int resumeId=0;
    QFrame* guestBanner=nullptr; QLabel* guestTxt=nullptr;
    QTableWidget* openT=nullptr; QTableWidget* liveT=nullptr; QTextBrowser* feed=nullptr;
    QTextBrowser* chat=nullptr; QLineEdit* chatIn=nullptr; QLabel* online=nullptr;
    QComboBox *oppC=nullptr,*levelC=nullptr,*varC=nullptr,*tcC=nullptr,*sideC=nullptr;
    QCheckBox *ratedC=nullptr,*privC=nullptr; QDoubleSpinBox* wagerS=nullptr;
    QLabel* varDesc=nullptr; QLabel* wagerHint=nullptr; QPushButton* createB=nullptr;

    static QFrame* card(QWidget* parent,const QString& title,QVBoxLayout** out){
        QFrame* f=new QFrame(parent); f->setObjectName("card");
        QVBoxLayout* v=new QVBoxLayout(f); v->setContentsMargins(14,12,14,14); v->setSpacing(9);
        QLabel* t=new QLabel(title,f); t->setObjectName("cardTitle"); v->addWidget(t);
        if(out)*out=v; return f;
    }
    void buildUi(){
        QHBoxLayout* root=new QHBoxLayout(this); root->setContentsMargins(0,0,0,0);
        QSplitter* sp=new QSplitter(Qt::Horizontal,this); root->addWidget(sp);
        /* left: create */
        QScrollArea* createScroll=new QScrollArea(sp); createScroll->setWidgetResizable(true); createScroll->setFrameShape(QFrame::NoFrame);
        QWidget* cw=new QWidget(createScroll); QVBoxLayout* cv=new QVBoxLayout(cw); cv->setContentsMargins(0,0,8,0); cv->setSpacing(10);
        QGroupBox* grp=new QGroupBox("Set a table",cw);
        QGridLayout* gl=new QGridLayout(grp); gl->setContentsMargins(14,20,14,14); gl->setVerticalSpacing(9); gl->setHorizontalSpacing(10);
        int row=0;
        auto lbl=[&](const QString& s){ QLabel* l=new QLabel(s,grp); l->setProperty("muted",true); l->setFont(monoFont(8,true)); return l; };
        gl->addWidget(lbl("OPPONENT"),row,0);
        oppC=new QComboBox(grp); oppC->addItem("Human pool","human"); oppC->addItem("Computer","ai");
        gl->addWidget(oppC,row++,1);
        levelC=new QComboBox(grp); levelC->addItem("Casual engine · depth 1",1); levelC->addItem("Club engine · depth 2",2); levelC->addItem("Master engine · depth 3",3);
        levelC->setCurrentIndex(1); levelC->setEnabled(false); gl->addWidget(levelC,row++,1);
        gl->addWidget(lbl("VARIANT"),row,0);
        varC=new QComboBox(grp); varC->addItem("Standard","standard"); varC->addItem("Atomic","atomic"); varC->addItem("Suicide","antichess");
        gl->addWidget(varC,row++,1);
        varDesc=new QLabel(grp); varDesc->setWordWrap(true); varDesc->setProperty("muted",true);
        gl->addWidget(varDesc,row++,0,1,2);
        gl->addWidget(lbl("CLOCK"),row,0);
        tcC=new QComboBox(grp);
        const int tcs[6][2]={{0,0},{60,0},{180,2},{300,0},{600,0},{900,10}};
        const char* tcn[6]={"Untimed","1+0 Bullet","3+2 Blitz","5+0 Blitz","10+0 Rapid","15+10 Classical"};
        for(int i=0;i<6;++i)tcC->addItem(tcn[i],QVariantList()<<tcs[i][0]<<tcs[i][1]);
        tcC->setCurrentIndex(3); gl->addWidget(tcC,row++,1);
        gl->addWidget(lbl("YOUR SIDE"),row,0);
        sideC=new QComboBox(grp); sideC->addItem("White","w"); sideC->addItem("Random","random"); sideC->addItem("Black","b");
        sideC->setCurrentIndex(1); gl->addWidget(sideC,row++,1);
        ratedC=new QCheckBox("Rated (Elo ladder)",grp); ratedC->setChecked(true); gl->addWidget(ratedC,row++,0,1,2);
        privC=new QCheckBox("Private table (invite link only)",grp); gl->addWidget(privC,row++,0,1,2);
        gl->addWidget(lbl("WAGER · EVOTE"),row,0);
        wagerS=new QDoubleSpinBox(grp); wagerS->setDecimals(3); wagerS->setRange(0,100); wagerS->setSingleStep(0.1); wagerS->setFont(monoFont(10,true));
        gl->addWidget(wagerS,row++,1);
        wagerHint=new QLabel("Winner takes the pot. Draws refund.",grp); wagerHint->setWordWrap(true); wagerHint->setProperty("muted",true);
        gl->addWidget(wagerHint,row++,0,1,2);
        createB=new QPushButton("Open challenge",grp); createB->setProperty("pri",true); createB->setMinimumHeight(42);
        gl->addWidget(createB,row++,0,1,2);
        cv->addWidget(grp); cv->addStretch();
        createScroll->setWidget(cw);
        QObject::connect(oppC,QOverload<int>::of(&QComboBox::currentIndexChanged),this,[this](int){
            bool ai=oppC->currentData().toString()=="ai";
            levelC->setEnabled(ai); ratedC->setEnabled(!ai); privC->setEnabled(!ai); wagerS->setEnabled(!ai);
            if(ai){ ratedC->setChecked(false); privC->setChecked(false); wagerS->setValue(0); }
            createB->setText(ai?"Start vs computer":"Open challenge"); updateWagerHint(); });
        QObject::connect(varC,QOverload<int>::of(&QComboBox::currentIndexChanged),this,[this](int){
            QString v=varC->currentData().toString();
            varDesc->setText(v=="atomic"?"Every capture detonates — blast the enemy king to win.":
                v=="antichess"?"Captures are compulsory. Lose every piece (or get stalemated) to win.":
                "Classical chess. Checkmate the king."); });
        varDesc->setText("Classical chess. Checkmate the king.");
        QObject::connect(wagerS,QOverload<double>::of(&QDoubleSpinBox::valueChanged),this,[this](double){ updateWagerHint(); });
        QObject::connect(createB,&QPushButton::clicked,this,[this]{ createGame(); });
        /* middle */
        QScrollArea* midScroll=new QScrollArea(sp); midScroll->setWidgetResizable(true); midScroll->setFrameShape(QFrame::NoFrame);
        QWidget* mw=new QWidget(midScroll); QVBoxLayout* mv=new QVBoxLayout(mw); mv->setContentsMargins(4,0,4,0); mv->setSpacing(12);
        QLabel* hero=new QLabel(mw); hero->setTextFormat(Qt::RichText);
        hero->setText("<span style='font-family:Georgia;font-size:30px;font-weight:700'>The hall is <i style='color:#ffcf7d'>open.</i></span>");
        QLabel* sub=new QLabel("Classical, Atomic & Suicide · rated ladders · EVOTE wagers · spectators welcome.",mw);
        sub->setProperty("muted",true); sub->setWordWrap(true);
        QHBoxLayout* stats=new QHBoxLayout(); stats->setSpacing(10);
        auto stat=[&](const QString& cap,QLabel** num){ QFrame* f=new QFrame(mw); f->setObjectName("stat");
            QVBoxLayout* v=new QVBoxLayout(f); v->setContentsMargins(14,8,14,8); v->setSpacing(0);
            QLabel* n=new QLabel("0",f); n->setObjectName("statNum"); n->setFont(monoFont(16,true));
            QLabel* c=new QLabel(cap,f); c->setProperty("muted",true); c->setFont(monoFont(8));
            v->addWidget(n); v->addWidget(c); stats->addWidget(f); *num=n; };
        stat("IN THE HALL",&stOnline); stat("TABLES IN PLAY",&stLive); stat("MOVES TODAY",&stMoves);
        stats->addStretch();
        resumeBanner=new QFrame(mw); resumeBanner->setObjectName("banner");
        QHBoxLayout* rbh=new QHBoxLayout(resumeBanner); rbh->setContentsMargins(12,8,12,8);
        resumeTxt=new QLabel(resumeBanner); resumeTxt->setFont(monoFont(9,true)); resumeTxt->setStyleSheet("color:#ffcf7d;");
        QPushButton* ret=new QPushButton("Return to game",resumeBanner); ret->setProperty("pri",true); ret->setProperty("sm",true);
        QObject::connect(ret,&QPushButton::clicked,this,[this]{ if(resumeId)ctx.openGame(resumeId); });
        rbh->addWidget(resumeTxt,1); rbh->addWidget(ret); resumeBanner->hide();
        guestBanner=new QFrame(mw); guestBanner->setObjectName("banner");
        QHBoxLayout* gbh=new QHBoxLayout(guestBanner); gbh->setContentsMargins(12,8,12,8);
        guestTxt=new QLabel(guestBanner); guestTxt->setWordWrap(true);
        QPushButton* claim=new QPushButton("Claim",guestBanner); claim->setProperty("pri",true); claim->setProperty("sm",true);
        QPushButton* gx=new QPushButton("✕",guestBanner); gx->setProperty("sm",true); gx->setFixedWidth(34);
        QObject::connect(claim,&QPushButton::clicked,this,[this]{ externClaim(); });
        QObject::connect(gx,&QPushButton::clicked,this,[this]{ QSettings().setValue("wx",true); guestBanner->hide(); });
        gbh->addWidget(guestTxt,1); gbh->addWidget(claim); gbh->addWidget(gx); guestBanner->hide();
        QVBoxLayout* ov=nullptr; QFrame* openCard=card(mw,"Open tables",&ov);
        openT=new QTableWidget(0,5,openCard); setupList(openT,QStringList()<<"Host"<<"Variant"<<"Clock"<<"Wager"<<"");
        ov->addWidget(openT);
        QVBoxLayout* lvv=nullptr; QFrame* liveCard=card(mw,"Tables in play",&lvv);
        liveT=new QTableWidget(0,5,liveCard); setupList(liveT,QStringList()<<""<<"Game"<<"Variant"<<"Info"<<"");
        lvv->addWidget(liveT);
        QVBoxLayout* fv=nullptr; QFrame* feedCard=card(mw,"Recent verdicts",&fv);
        feed=new QTextBrowser(feedCard); feed->setOpenExternalLinks(false); feed->setMinimumHeight(150);
        fv->addWidget(feed);
        mv->addWidget(hero); mv->addWidget(sub); mv->addLayout(stats);
        mv->addWidget(resumeBanner); mv->addWidget(guestBanner);
        mv->addWidget(openCard); mv->addWidget(liveCard); mv->addWidget(feedCard); mv->addStretch();
        midScroll->setWidget(mw);
        /* right: chat */
        QVBoxLayout* chv=nullptr; QFrame* chatCard=card(sp,"Hall chat",&chv);
        online=new QLabel(chatCard); online->setTextFormat(Qt::RichText); online->setWordWrap(true);
        chv->addWidget(online);
        chat=new QTextBrowser(chatCard); chat->setOpenExternalLinks(false); chat->document()->setMaximumBlockCount(400);
        chv->addWidget(chat,1);
        QHBoxLayout* ci=new QHBoxLayout(); ci->setSpacing(6);
        chatIn=new QLineEdit(chatCard); chatIn->setMaxLength(300); chatIn->setPlaceholderText("Say something to the hall…");
        QPushButton* send=new QPushButton("Send",chatCard); send->setProperty("pri",true); send->setProperty("sm",true);
        QObject::connect(send,&QPushButton::clicked,this,[this]{ sendChat(); });
        QObject::connect(chatIn,&QLineEdit::returnPressed,this,[this]{ sendChat(); });
        ci->addWidget(chatIn,1); ci->addWidget(send); chv->addLayout(ci);
        sp->addWidget(createScroll); sp->addWidget(midScroll); sp->addWidget(chatCard);
        sp->setStretchFactor(0,0); sp->setStretchFactor(1,1); sp->setStretchFactor(2,0);
        sp->setSizes(QList<int>()<<320<<620<<320);
    }
    void externClaim();
    void setupList(QTableWidget* t,const QStringList& heads){
        t->setHorizontalHeaderLabels(heads); t->verticalHeader()->hide();
        t->setEditTriggers(QAbstractItemView::NoEditTriggers); t->setSelectionMode(QAbstractItemView::NoSelection);
        t->setShowGrid(false); t->horizontalHeader()->setSectionResizeMode(QHeaderView::Stretch);
        t->setColumnWidth(heads.size()-1,92); t->setFont(QFont());
    }
    void updateWagerHint(){
        bool over=wagerS->value()>ctx.me->credits;
        wagerS->setMaximum(ctx.me->maxWager);
        wagerHint->setText(over?"Not enough EVOTE for that wager - deposit with Account > EVOTE wallet.":"Winner takes the pot. Draws refund. House and computer games are free.");
        wagerHint->setStyleSheet(over?"color:#ff6257;":"");
        createB->setEnabled(!over);
    }
    void createGame(){
        QVariantList tc=tcC->currentData().toList();
        QJsonObject b{{"variant",varC->currentData().toString()},
            {"base",tc.at(0).toInt()},{"inc",tc.at(1).toInt()},
            {"rated",ratedC->isChecked()},{"wager",wagerS->value()},{"priv",privC->isChecked()},
            {"side",sideC->currentData().toString()},{"opp",oppC->currentData().toString()},
            {"level",levelC->currentData().toInt()}};
        createB->setEnabled(false);
        ctx.api->post("create",b,[this](const QJsonObject& o,const QString& err){
            createB->setEnabled(true);
            if(!err.isEmpty()){ QMessageBox::warning(this,"Create",err); return; }
            ctx.status(o["status"].toString()=="active"?"Game on — good luck!":"Table set — waiting for a challenger.");
            ctx.openGame(o["id"].toInt());
            if(privC->isChecked()&&o["status"].toString()=="open"){
                InviteDialog d(ctx.api->base,o["code"].toString(),this); d.exec(); }
        });
    }
    void sendChat(){
        QString body=chatIn->text().trimmed(); if(body.isEmpty())return;
        if(nowMs()-lastChat<650){ ctx.status("Easy — one message at a time."); return; }
        lastChat=nowMs(); chatIn->clear();
        QJsonObject b{{"scope","lobby"},{"body",body}};
        ctx.api->post("chat",b,[this,body](const QJsonObject&,const QString& err){
            if(!err.isEmpty()){ ctx.status(err); chatIn->setText(body); return; }
            poll(true);
        });
    }
    void render(const QJsonObject& o){
        QJsonObject stats=o["stats"].toObject();
        stOnline->setText(QString::number(stats["online"].toInt()));
        stLive->setText(QString::number(stats["live"].toInt()));
        stMoves->setText(fmtN(stats["moves"].toInt()));
        if(ctx.me->guest&&!QSettings().value("wx",false).toBool()){
            guestBanner->show();
            guestTxt->setText(QString("Playing as <b>%1</b> — claim a name & password to keep this ladder spot.").arg(esc(ctx.me->name)));
        } else guestBanner->hide();
        if(!o["my_active"].isNull()){
            QJsonObject a=o["my_active"].toObject(); resumeId=a["id"].toInt();
            resumeTxt->setText(QString("Live vs %1%2").arg(esc(a["opp"].toString()),a["my_turn"].toBool()?" — your move!":""));
            resumeBanner->show();
        } else { resumeId=0; resumeBanner->hide(); }
        renderOpen(o["open"].toArray());
        renderLive(o["live"].toArray());
        renderFeed(o["recent"].toArray());
        renderOnline(o["online"].toArray(),stats["online"].toInt());
        appendChat(o["chat"].toArray());
        updateWagerHint();
    }
    void renderOpen(const QJsonArray& arr){
        QString sig; for(int i=0;i<arr.size();++i){ QJsonObject x=arr.at(i).toObject();
            sig+=QString("%1,%2,%3;").arg(x["id"].toInt()).arg(x["wager"].toDouble()).arg(x["mine"].toBool()); }
        if(sig==sigOpen)return; sigOpen=sig;
        openT->setRowCount(0);
        for(int i=0;i<arr.size();++i){
            QJsonObject x=arr.at(i).toObject(); QJsonObject host=x["host"].toObject();
            int r=openT->rowCount(); openT->insertRow(r); openT->setRowHeight(r,40);
            QString hn=host["name"].toString();
            QString badge=host["house"].toInt()?" <span style='color:#5db2ff;font-size:9px'>[house]</span>":"";
            QString priv=x["priv"].toInt()?" <span style='color:#8fa08c;font-size:9px'>[private]</span>":"";
            QLabel* h=new QLabel(QString("<b>%1</b>%2%3 <span style='color:#8fa08c;font-family:Menlo,Consolas,monospace;font-size:10px'>%4</span>")
                .arg(esc(hn),badge,priv).arg(host["rating"].toInt()),openT);
            h->setTextFormat(Qt::RichText); openT->setCellWidget(r,0,h);
            QString v=x["variant"].toString();
            QLabel* vl=new QLabel(QString("<span style='color:%1'>%2</span>").arg(vColor(v).name(),vName(v)),openT);
            vl->setTextFormat(Qt::RichText); openT->setCellWidget(r,1,vl);
            QLabel* tl=new QLabel(x["tc"].toString(),openT); tl->setFont(monoFont(9)); openT->setCellWidget(r,2,tl);
            QLabel* wl=new QLabel(x["wager"].toDouble()>0?QString("<span style='color:#ffcf7d'>%1 EVOTE</span>").arg(fmtE(x["wager"].toDouble())):QString("—"),openT);
            wl->setTextFormat(Qt::RichText); wl->setFont(monoFont(9)); openT->setCellWidget(r,3,wl);
            int id=x["id"].toInt();
            QPushButton* b=new QPushButton(x["mine"].toBool()?"Waiting…":"Join",openT);
            b->setProperty(x["mine"].toBool()?"ghost":"pri",true); b->setProperty("sm",true);
            const bool mine=x["mine"].toBool();
            QObject::connect(b,&QPushButton::clicked,this,[this,id,mine]{
                if(mine){ ctx.openGame(id); return; }          // my own table: just open it
                // audit fix: the lobby "Join" button only opened the table as a spectator; it now takes the seat
                ctx.api->post("join",QJsonObject{{"id",id}},[this](const QJsonObject& o,const QString& err){
                    if(!err.isEmpty()){ QMessageBox::warning(this,"Join",err); return; }
                    if(o["spectate"].toBool())ctx.status("Table is full — you are spectating.");
                    else ctx.status("You took the seat — good luck!");
                    ctx.openGame(o["id"].toInt());
                });
            });
            openT->setCellWidget(r,4,b);
        }
        if(arr.isEmpty()){ openT->setRowCount(1); openT->setRowHeight(0,40);
            QLabel* e=new QLabel("The hall is quiet — set the first table.",openT); e->setProperty("muted",true);
            openT->setCellWidget(0,0,e); openT->setSpan(0,0,1,5); }
        else openT->clearSpans();
    }
    void renderLive(const QJsonArray& arr){
        QString sig; for(int i=0;i<arr.size();++i){ QJsonObject x=arr.at(i).toObject();
            sig+=QString("%1,%2,%3;").arg(x["id"].toInt()).arg(x["ply"].toInt()).arg(x["specs"].toInt()); }
        if(sig==sigLive)return; sigLive=sig;
        qreal dpr=devicePixelRatioF();
        liveT->setRowCount(0);
        for(int i=0;i<arr.size();++i){
            QJsonObject x=arr.at(i).toObject();
            int r=liveT->rowCount(); liveT->insertRow(r); liveT->setRowHeight(r,92);
            QString bs=x["b"].toString(); QString key=QString::number(x["id"].toInt())+"|"+bs;
            if(!miniCache.contains(key))miniCache.insert(key,PieceArt::miniBoard(bs,themeFor(x["variant"].toString()),84,dpr));
            QLabel* mb=new QLabel(liveT); mb->setPixmap(miniCache.value(key)); mb->setAlignment(Qt::AlignCenter);
            liveT->setCellWidget(r,0,mb);
            QString wn=x["w"].toObject()["name"].toString(), bn=x["b"].toObject()["name"].toString();
            QString demo=x["demo"].toInt()?" <span style='color:#5db2ff;font-size:9px'>[exhibition]</span>":"";
            QLabel* nm=new QLabel(QString("<b>%1</b> <span style='color:#8fa08c'>vs</span> <b>%2</b>%3")
                .arg(esc(wn),esc(bn),demo),liveT);
            nm->setTextFormat(Qt::RichText); nm->setWordWrap(true); liveT->setCellWidget(r,1,nm);
            QString v=x["variant"].toString();
            QLabel* vl=new QLabel(QString("<span style='color:%1'>%2</span><br><span style='color:#8fa08c;font-family:Menlo,Consolas,monospace;font-size:10px'>%3</span>")
                .arg(vColor(v).name(),vName(v),x["tc"].toString()),liveT);
            vl->setTextFormat(Qt::RichText); liveT->setCellWidget(r,2,vl);
            QLabel* inf=new QLabel(QString("move %1<br><span style='color:#7ede83'>%2 watching</span>")
                .arg(x["ply"].toInt()/2+1).arg(x["specs"].toInt()),liveT);
            inf->setTextFormat(Qt::RichText); inf->setFont(monoFont(8)); liveT->setCellWidget(r,3,inf);
            int id=x["id"].toInt();
            QPushButton* b=new QPushButton("Watch",liveT); b->setProperty("sm",true);
            QObject::connect(b,&QPushButton::clicked,this,[this,id]{ ctx.openGame(id); });
            liveT->setCellWidget(r,4,b);
        }
        if(arr.isEmpty()){ liveT->setRowCount(1); liveT->setRowHeight(0,40);
            QLabel* e=new QLabel("No tables in play right now.",liveT); e->setProperty("muted",true);
            liveT->setCellWidget(0,0,e); liveT->setSpan(0,0,1,5); }
        else liveT->clearSpans();
        if(miniCache.size()>60)miniCache.clear();
    }
    void renderFeed(const QJsonArray& arr){
        QString sig; for(int i=0;i<arr.size();++i)sig+=QString::number(arr.at(i).toObject()["id"].toInt())+",";
        if(sig==sigFeed)return; sigFeed=sig;
        QString html;
        for(int i=0;i<arr.size()&&i<10;++i){
            QJsonObject x=arr.at(i).toObject();
            QString wn=x["w"].toObject()["name"].toString(), bn=x["b"].toObject()["name"].toString();
            QString core;
            if(x["result"].toString()=="1/2-1/2")
                core=QString("<b style='color:#c3cbb4'>½ %1 · %2</b>").arg(esc(wn),esc(bn));
            else{
                QString win=x["result"].toString()=="1-0"?wn:bn, lose=x["result"].toString()=="1-0"?bn:wn;
                core=QString("<b style='color:#7ede83'>%1</b> <span style='color:#8fa08c'>def.</span> <span style='color:#ff6257'>%2</span>")
                    .arg(esc(win),esc(lose));
            }
            QString pot=(x["wager"].toDouble()>0&&x["result"].toString()!="1/2-1/2")
                ?QString(" <span style='color:#ffcf7d'>+%1 EVOTE</span>").arg(fmtE(x["wager"].toDouble())):"";
            html+=QString("<div style='margin:4px 0'>%1 <span style='color:%2;font-size:10px'>%3</span>%4 "
                "<span style='color:#8fa08c;font-size:10px'>· %5 · %6</span></div>")
                .arg(core,vColor(x["variant"].toString()).name(),vName(x["variant"].toString()),pot,
                    reasonText(x["reason"].toString()),agoStr((qint64)x["ended"].toDouble()));
        }
        feed->setHtml(html.isEmpty()?"<i style='color:#8fa08c'>No verdicts yet.</i>":html);
    }
    void renderOnline(const QJsonArray& arr,int count){
        QString sig; for(int i=0;i<arr.size();++i)sig+=arr.at(i).toObject()["name"].toString()+",";
        if(sig==sigOnline)return; sigOnline=sig;
        QString html;
        for(int i=0;i<arr.size();++i){ QJsonObject u=arr.at(i).toObject();
            html+=QString("<span style='color:%1;font-weight:600'>%2</span> ").arg(hueColor(u["name"].toString()).name(),esc(u["name"].toString())); }
        html+=QString("<span style='color:#7ede83;font-family:Menlo,Consolas,monospace;font-size:10px'>· %1 online</span>").arg(count);
        online->setText(html);
    }
    void appendChat(const QJsonArray& rows){
        if(rows.isEmpty())return;
        QScrollBar* sb=chat->verticalScrollBar();
        bool nearBottom=sb->value()>=sb->maximum()-24;
        for(int i=0;i<rows.size();++i){
            QJsonObject m=rows.at(i).toObject();
            chatSince=qMax(chatSince,m["id"].toInt());
            QString tm=QDateTime::fromMSecsSinceEpoch((qint64)m["at"].toDouble()).toString("HH:mm");
            if(m["kind"].toString()=="system")
                chat->append(QString("<i style='color:#e6a83c'>· %1</i>").arg(esc(m["body"].toString())));
            else{
                QString nm=m["name"].toString(); bool mine=m["uid"].toInt()==ctx.me->id;
                chat->append(QString("<b style='color:%1'>%2</b> %3 <span style='color:#8fa08c;font-size:9px'>%4</span>")
                    .arg((mine?C_brassHi:hueColor(nm)).name(),esc(nm),esc(m["body"].toString()),tm));
            }
        }
        if(nearBottom)sb->setValue(sb->maximum());
    }
};

/* ───────────────────────── ranks view ───────────────────────── */
class RanksView : public QWidget {
public:
    Ctx ctx;
    explicit RanksView(const Ctx& c,QWidget* parent=nullptr):QWidget(parent),ctx(c){
        QVBoxLayout* v=new QVBoxLayout(this); v->setContentsMargins(0,0,0,0); v->setSpacing(12);
        QLabel* t=new QLabel(this); t->setTextFormat(Qt::RichText);
        t->setText("<span style='font-family:Georgia;font-size:28px;font-weight:700'>Hall of <i style='color:#ffcf7d'>Ranks</i></span>");
        myRank=new QLabel(this); myRank->setFont(monoFont(10,true)); myRank->setStyleSheet("color:#ffcf7d;");
        QHBoxLayout* pod=new QHBoxLayout(); pod->setSpacing(12);
        for(int i=0;i<3;++i){ QFrame* f=new QFrame(this); f->setObjectName("stat");
            QVBoxLayout* pv=new QVBoxLayout(f); pv->setContentsMargins(16,12,16,12); pv->setSpacing(2);
            QLabel* medal=new QLabel(f); medal->setFont(serifFont(20)); medal->setAlignment(Qt::AlignCenter);
            QLabel* nm=new QLabel(f); nm->setFont(serifFont(13)); nm->setAlignment(Qt::AlignCenter);
            QLabel* rt=new QLabel(f); rt->setFont(monoFont(15,true)); rt->setAlignment(Qt::AlignCenter); rt->setStyleSheet("color:#ffcf7d;");
            QLabel* wl=new QLabel(f); wl->setFont(monoFont(8)); wl->setAlignment(Qt::AlignCenter); wl->setProperty("muted",true);
            pv->addWidget(medal); pv->addWidget(nm); pv->addWidget(rt); pv->addWidget(wl);
            podMedal[i]=medal; podName[i]=nm; podRating[i]=rt; podWl[i]=wl; pod->addWidget(f,1); }
        QSplitter* sp=new QSplitter(Qt::Horizontal,this);
        QFrame* ladderCard=new QFrame(sp); ladderCard->setObjectName("card");
        QVBoxLayout* lv=new QVBoxLayout(ladderCard); lv->setContentsMargins(14,12,14,14); lv->setSpacing(9);
        QLabel* lt=new QLabel("Ladder · top 25",ladderCard); lt->setObjectName("cardTitle"); lv->addWidget(lt);
        table=new QTableWidget(0,5,ladderCard);
        table->setHorizontalHeaderLabels(QStringList()<<"#"<<"Player"<<"Rating"<<"W / L / D"<<"Games");
        table->verticalHeader()->hide(); table->setEditTriggers(QAbstractItemView::NoEditTriggers);
        table->setSelectionMode(QAbstractItemView::NoSelection); table->setShowGrid(false);
        table->horizontalHeader()->setSectionResizeMode(QHeaderView::Stretch); table->setFont(monoFont(9));
        lv->addWidget(table,1);
        QFrame* feedCard=new QFrame(sp); feedCard->setObjectName("card");
        QVBoxLayout* fv=new QVBoxLayout(feedCard); fv->setContentsMargins(14,12,14,14); fv->setSpacing(9);
        QLabel* ft=new QLabel("Recent verdicts · last 20",feedCard); ft->setObjectName("cardTitle"); fv->addWidget(ft);
        feed=new QTextBrowser(feedCard); feed->setOpenExternalLinks(false); fv->addWidget(feed,1);
        sp->setStretchFactor(0,3); sp->setStretchFactor(1,2);
        v->addWidget(t); v->addWidget(myRank); v->addLayout(pod); v->addWidget(sp,1);
        pollT=new QTimer(this); pollT->setInterval(6000);
        QObject::connect(pollT,&QTimer::timeout,this,[this]{ poll(false); }); pollT->start();
    }
    void setActiveFn(std::function<bool()> f){ activeFn=f; }
    void poll(bool force){
        if(busy)return; if(activeFn&&!activeFn()&&!force)return; busy=true;
        ctx.api->get("ranks",QUrlQuery(),[this](const QJsonObject& o,const QString& err){
            busy=false; if(!err.isEmpty())return;
            myRank->setText(QString("You sit at #%1 with %2.").arg(o["my_rank"].toInt()).arg(fmtN(ctx.me->rating)));
            QJsonArray leaders=o["leaders"].toArray();
            const int order[3]={1,0,2};
            const QString medals[3]={QString::fromUtf8("\xE2\x99\x94"),QString::fromUtf8("\xE2\x99\x95"),QString::fromUtf8("\xE2\x99\x96")};
            const QColor mcols[3]={C_brassHi,QColor("#c9d3dc"),QColor("#c98d5a")};
            for(int i=0;i<3;++i){
                int ix=order[i];
                if(ix<leaders.size()){ QJsonObject u=leaders.at(ix).toObject();
                    podMedal[i]->setText(medals[i]); podMedal[i]->setStyleSheet(QString("color:%1;").arg(mcols[i].name()));
                    podName[i]->setText(u["name"].toString());
                    podRating[i]->setText(QString::number(u["rating"].toInt()));
                    podWl[i]->setText(QString("%1W · %2L · %3D").arg(u["w"].toInt()).arg(u["l"].toInt()).arg(u["d"].toInt()));
                } else { podName[i]->setText("—"); podRating[i]->setText(""); podWl[i]->setText(""); }
            }
            table->setRowCount(0);
            for(int i=0;i<leaders.size();++i){
                QJsonObject u=leaders.at(i).toObject();
                int r=table->rowCount(); table->insertRow(r); table->setRowHeight(r,28);
                bool me=u["id"].toInt()==ctx.me->id;
                QString nm=u["name"].toString()+(u["house"].toInt()?"  [house]":"")+(me?"  · you":"");
                const QString cells[5]={QString::number(i+1),nm,QString::number(u["rating"].toInt()),
                    QString("%1 / %2 / %3").arg(u["w"].toInt()).arg(u["l"].toInt()).arg(u["d"].toInt()),
                    QString::number(u["gp"].toInt())};
                for(int c=0;c<5;++c){ QTableWidgetItem* it=new QTableWidgetItem(cells[c]);
                    if(me||c==2)it->setForeground(C_brassHi);
                    if(me)it->setBackground(QBrush(QColor(230,168,60,26)));
                    table->setItem(r,c,it); }
            }
            QJsonArray recent=o["recent"].toArray(); QString html;
            for(int i=0;i<recent.size();++i){
                QJsonObject x=recent.at(i).toObject();
                QString wn=x["w"].toObject()["name"].toString(), bn=x["b"].toObject()["name"].toString();
                QString core;
                if(x["result"].toString()=="1/2-1/2")core=QString("<b style='color:#c3cbb4'>½ %1 · %2</b>").arg(esc(wn),esc(bn));
                else{ QString win=x["result"].toString()=="1-0"?wn:bn, lose=x["result"].toString()=="1-0"?bn:wn;
                    core=QString("<b style='color:#7ede83'>%1</b> <span style='color:#8fa08c'>def.</span> <span style='color:#ff6257'>%2</span>").arg(esc(win),esc(lose)); }
                QString pot=(x["wager"].toDouble()>0&&x["result"].toString()!="1/2-1/2")?QString(" <span style='color:#ffcf7d'>+%1 EVOTE</span>").arg(fmtE(x["wager"].toDouble())):"";
                html+=QString("<div style='margin:4px 0'>%1 <span style='color:%2;font-size:10px'>%3</span>%4 <span style='color:#8fa08c;font-size:10px'>· %5 · %6</span></div>")
                    .arg(core,vColor(x["variant"].toString()).name(),vName(x["variant"].toString()),pot,
                        reasonText(x["reason"].toString()),agoStr((qint64)x["ended"].toDouble()));
            }
            feed->setHtml(html.isEmpty()?"<i style='color:#8fa08c'>No games yet.</i>":html);
        });
    }
private:
    std::function<bool()> activeFn;
    QTimer* pollT=nullptr; bool busy=false;
    QLabel* myRank=nullptr; QLabel* podMedal[3]; QLabel* podName[3]; QLabel* podRating[3]; QLabel* podWl[3];
    QTableWidget* table=nullptr; QTextBrowser* feed=nullptr;
};

/* ───────────────────────── account dialog ───────────────────────── */
class AccountDialog : public QDialog {
public:
    Ctx ctx;
    std::shared_ptr<bool> alive=std::make_shared<bool>(true);
    ~AccountDialog() override { *alive=false; }
    explicit AccountDialog(const Ctx& c,QWidget* parent=nullptr):QDialog(parent),ctx(c){
        setWindowTitle("Account"); setMinimumSize(460,640);
        QVBoxLayout* root=new QVBoxLayout(this); root->setContentsMargins(0,0,0,0);
        QScrollArea* sc=new QScrollArea(this); sc->setWidgetResizable(true); sc->setFrameShape(QFrame::NoFrame);
        QWidget* w=new QWidget(sc); QVBoxLayout* v=new QVBoxLayout(w); v->setContentsMargins(18,18,18,18); v->setSpacing(14);
        QHBoxLayout* head=new QHBoxLayout(); head->setSpacing(12);
        av=new QLabel(w); av->setFixedSize(44,44);
        nameL=new QLabel(w); nameL->setFont(serifFont(16));
        sinceL=new QLabel(w); sinceL->setProperty("muted",true); sinceL->setFont(monoFont(8));
        QVBoxLayout* hv=new QVBoxLayout(); hv->addWidget(nameL); hv->addWidget(sinceL);
        head->addWidget(av); head->addLayout(hv,1); v->addLayout(head);
        QGridLayout* sg=new QGridLayout(); sg->setSpacing(8);
        for(int i=0;i<6;++i){ QFrame* f=new QFrame(w); f->setObjectName("stat");
            QVBoxLayout* sv=new QVBoxLayout(f); sv->setContentsMargins(10,7,10,7); sv->setSpacing(0);
            statV[i]=new QLabel(f); statV[i]->setFont(monoFont(12,true)); statV[i]->setStyleSheet("color:#ffcf7d;"); statV[i]->setAlignment(Qt::AlignCenter);
            statC[i]=new QLabel(f); statC[i]->setProperty("muted",true); statC[i]->setFont(monoFont(7)); statC[i]->setAlignment(Qt::AlignCenter);
            sv->addWidget(statV[i]); sv->addWidget(statC[i]); sg->addWidget(f,i/3,i%3); }
        v->addLayout(sg);
        claimBox=new QGroupBox("Claim this account",w);
        QVBoxLayout* cbv=new QVBoxLayout(claimBox); cbv->setContentsMargins(12,18,12,12); cbv->setSpacing(8);
        claimName=new QLineEdit(claimBox); claimName->setPlaceholderText("Username (3–18)"); claimName->setMaxLength(18);
        claimPass=new QLineEdit(claimBox); claimPass->setPlaceholderText("Password (6+)"); claimPass->setEchoMode(QLineEdit::Password);
        QPushButton* claimB=new QPushButton("Claim name & password",claimBox); claimB->setProperty("pri",true);
        QObject::connect(claimB,&QPushButton::clicked,this,[this]{
            QJsonObject b{{"username",claimName->text().trimmed()},{"password",claimPass->text()}};
            std::shared_ptr<bool> a=alive;
            ctx.api->post("claim",b,[this,a](const QJsonObject& o,const QString& err){
                if(!*a)return;
                if(!err.isEmpty()){ QMessageBox::warning(this,"Claim",err); return; }
                ctx.me->load(o["me"].toObject()); ctx.chips(); claimPass->clear(); refresh();
                ctx.status("Account claimed — welcome, "+ctx.me->name);
            }); });
        cbv->addWidget(claimName); cbv->addWidget(claimPass); cbv->addWidget(claimB);
        v->addWidget(claimBox);
        QGroupBox* keyBox=new QGroupBox("Login key · any device",w);
        QVBoxLayout* kv=new QVBoxLayout(keyBox); kv->setContentsMargins(12,18,12,12); kv->setSpacing(8);
        keyL=new QLabel(keyBox); keyL->setFont(monoFont(9)); keyL->setWordWrap(true); keyL->setStyleSheet("color:#ffcf7d;");
        QHBoxLayout* kh=new QHBoxLayout();
        revealB=new QPushButton("Reveal",keyBox); revealB->setProperty("sm",true);
        QPushButton* copyB=new QPushButton("Copy key",keyBox); copyB->setProperty("sm",true);
        QObject::connect(revealB,&QPushButton::clicked,this,[this]{ revealed=!revealed; refreshKey(); });
        QObject::connect(copyB,&QPushButton::clicked,this,[this]{ QApplication::clipboard()->setText(ctx.me->token); ctx.status("Login key copied."); });
        kh->addWidget(revealB); kh->addWidget(copyB); kh->addStretch();
        QLabel* kn=new QLabel("Keep this secret. It restores your rating, EVOTE balance and live game anywhere — and authenticates native API clients.",keyBox);
        kn->setWordWrap(true); kn->setProperty("muted",true);
        kv->addWidget(keyL); kv->addLayout(kh); kv->addWidget(kn);
        v->addWidget(keyBox);
        QHBoxLayout* fh=new QHBoxLayout();
        faucetB=new QPushButton("EVOTE wallet…",w); faucetB->setProperty("success",true);
        faucetHint=new QLabel(w); faucetHint->setProperty("muted",true); faucetHint->setWordWrap(true);
        QObject::connect(faucetB,&QPushButton::clicked,this,[this]{ walletDialog(); });
        fh->addWidget(faucetB); fh->addWidget(faucetHint,1); v->addLayout(fh);
        QFrame* histCard=new QFrame(w); histCard->setObjectName("card");
        QVBoxLayout* hv2=new QVBoxLayout(histCard); hv2->setContentsMargins(12,10,12,12); hv2->setSpacing(8);
        QLabel* ht=new QLabel("My tables",histCard); ht->setObjectName("cardTitle"); hv2->addWidget(ht);
        hist=new QTableWidget(0,5,histCard);
        hist->setHorizontalHeaderLabels(QStringList()<<"Status"<<"Variant"<<"Opponent"<<"When"<<"");
        hist->verticalHeader()->hide(); hist->setEditTriggers(QAbstractItemView::NoEditTriggers);
        hist->setSelectionMode(QAbstractItemView::NoSelection); hist->setShowGrid(false);
        hist->horizontalHeader()->setSectionResizeMode(QHeaderView::Stretch); hist->setColumnWidth(4,74);
        hist->setMinimumHeight(190); hv2->addWidget(hist);
        v->addWidget(histCard);
        QFrame* ledCard=new QFrame(w); ledCard->setObjectName("card");
        QVBoxLayout* lv2=new QVBoxLayout(ledCard); lv2->setContentsMargins(12,10,12,12); lv2->setSpacing(8);
        QLabel* lt2=new QLabel("Credit history",ledCard); lt2->setObjectName("cardTitle"); lv2->addWidget(lt2);
        ledger=new QTextBrowser(ledCard); ledger->setOpenExternalLinks(false); ledger->setMinimumHeight(120);
        lv2->addWidget(ledger); v->addWidget(ledCard);
        ipL=new QLabel(w); ipL->setProperty("muted",true); ipL->setWordWrap(true); ipL->setFont(monoFont(8));
        v->addWidget(ipL);
        QHBoxLayout* bh=new QHBoxLayout();
        QPushButton* out=new QPushButton("Sign out",w); out->setProperty("danger",true);
        QPushButton* close=new QPushButton("Close",w);
        QObject::connect(close,&QPushButton::clicked,this,&QDialog::accept);
        QObject::connect(out,&QPushButton::clicked,this,[this]{
            std::shared_ptr<bool> a=alive;
            ctx.api->post("logout",QJsonObject(),[this,a](const QJsonObject& o,const QString& err){
                if(!*a)return;
                if(!err.isEmpty()){ QMessageBox::warning(this,"Sign out",err); return; }
                ctx.me->load(o["me"].toObject()); ctx.api->key=ctx.me->token;
                QSettings().setValue("key",ctx.api->key); ctx.chips(); accept();
                ctx.status("Signed out — fresh guest seat issued."); ctx.toLobby();
            }); });
        bh->addWidget(out); bh->addStretch(); bh->addWidget(close); v->addLayout(bh);
        sc->setWidget(w); root->addWidget(sc);
        refresh(); loadHistory();
    }
private:
    QLabel* av=nullptr; QLabel* nameL=nullptr; QLabel* sinceL=nullptr;
    QLabel* statV[6]; QLabel* statC[6];
    QGroupBox* claimBox=nullptr; QLineEdit* claimName=nullptr; QLineEdit* claimPass=nullptr;
    QLabel* keyL=nullptr; QPushButton* revealB=nullptr; bool revealed=false;
    QPushButton* faucetB=nullptr; QLabel* faucetHint=nullptr;
    QTableWidget* hist=nullptr; QTextBrowser* ledger=nullptr; QLabel* ipL=nullptr;
    void refreshKey(){
        keyL->setText(revealed?ctx.me->token:QString(32,QChar(0x2022)));
        revealB->setText(revealed?"Hide":"Reveal");
    }
    void refresh(){
        qreal dpr=devicePixelRatioF();
        av->setPixmap(PieceArt::avatarPix(ctx.me->name,44,dpr));
        nameL->setText(ctx.me->name);
        sinceL->setText("member since "+QDateTime::fromMSecsSinceEpoch(ctx.me->created).toString("yyyy-MM-dd"));
        const QString vals[6]={QString::number(ctx.me->rating),QString("%1/%2/%3").arg(ctx.me->w).arg(ctx.me->l).arg(ctx.me->d),
            fmtE(ctx.me->credits),QString::number(ctx.me->gp),
            ctx.me->gp?QString::number(ctx.me->w*100/ctx.me->gp)+"%":"—",
            QString::number(qMax<qint64>(1,(nowMs()-ctx.me->created)/86400000))};
        const QString caps[6]={"RATING","W / L / D","EVOTE","GAMES","WIN RATE","DAYS IN HALL"};
        for(int i=0;i<6;++i){ statV[i]->setText(vals[i]); statC[i]->setText(caps[i]); }
        claimBox->setVisible(ctx.me->guest);
        refreshKey();
        faucetB->setEnabled(ctx.me->evReady&&!ctx.me->guest);
        faucetHint->setText(!ctx.me->evReady?"EVOTE is not set up on this server yet.":
            ctx.me->guest?"Claim a name & password first, then deposit EVOTE.":QString("Balance %1 EVOTE · deposit / withdraw").arg(fmtE(ctx.me->credits)));
        ipL->setText(QString("Session: bearer login key · last seen from %1 · account created from %2").arg(ctx.me->ip,ctx.me->cip));
    }
    /* deposit (voucher / signed lines to the site address) and withdraw (whole EVOTE) */
    void walletDialog(){
        QDialog dlg(this); dlg.setWindowTitle("EVOTE wallet"); dlg.resize(560,420);
        QVBoxLayout* v=new QVBoxLayout(&dlg);
        QLabel* bal=new QLabel(QString("Balance: <b>%1 EVOTE</b>").arg(fmtE(ctx.me->credits)),&dlg); v->addWidget(bal);
        QLabel* sl=new QLabel("Site address (send coins / make vouchers out to it):",&dlg); sl->setProperty("muted",true); v->addWidget(sl);
        QLineEdit* site=new QLineEdit(ctx.me->evSite,&dlg); site->setReadOnly(true); site->setFont(monoFont(8)); v->addWidget(site);
        v->addWidget(new QLabel("Deposit: paste a voucher or signed transfer lines",&dlg));
        QPlainTextEdit* dep=new QPlainTextEdit(&dlg); dep->setFont(monoFont(8)); v->addWidget(dep,1);
        QPushButton* depB=new QPushButton("Deposit",&dlg); depB->setProperty("success",true); v->addWidget(depB);
        v->addWidget(new QLabel("Withdraw whole EVOTE to your address:",&dlg));
        QHBoxLayout* wh=new QHBoxLayout(); QLineEdit* to=new QLineEdit(&dlg); to->setPlaceholderText("your EVOTE address");
        QSpinBox* amt=new QSpinBox(&dlg); amt->setRange(1,1000000); QPushButton* wdB=new QPushButton("Withdraw",&dlg);
        wh->addWidget(to,1); wh->addWidget(amt); wh->addWidget(wdB); v->addLayout(wh);
        auto done=[this,bal](const QJsonObject& o){ ctx.me->load(o["me"].toObject()); ctx.chips(); refresh(); loadHistory();
            bal->setText(QString("Balance: <b>%1 EVOTE</b>").arg(fmtE(ctx.me->credits))); };
        QObject::connect(depB,&QPushButton::clicked,&dlg,[this,&dlg,dep,done]{
            if(dep->toPlainText().trimmed().isEmpty()){ QMessageBox::warning(&dlg,"Deposit","Paste the voucher first."); return; }
            ctx.api->post("ev_deposit",QJsonObject{{"voucher",dep->toPlainText().trimmed()}},[this,&dlg,dep,done](const QJsonObject& o,const QString& err){
                if(!err.isEmpty()){ QMessageBox::warning(&dlg,"Deposit",err); return; }
                dep->clear(); done(o); ctx.status(QString("Deposited %1 EVOTE.").arg(o["credited"].toInt())); }); });
        QObject::connect(wdB,&QPushButton::clicked,&dlg,[this,&dlg,to,amt,done]{
            ctx.api->post("ev_withdraw",QJsonObject{{"to",to->text().trimmed()},{"weight",QString::number(amt->value())}},[this,&dlg,done](const QJsonObject& o,const QString& err){
                if(!err.isEmpty()){ QMessageBox::warning(&dlg,"Withdraw",err); return; }
                done(o); ctx.status(QString("Sent %1 EVOTE to your address. %2").arg(o["sent"].toInt()).arg(o["note"].toString())); }); });
        dlg.exec();
    }
    void loadHistory(){
        std::shared_ptr<bool> a=alive;
        ctx.api->get("history",QUrlQuery(),[this,a](const QJsonObject& o,const QString& err){
            if(!*a||!err.isEmpty())return;
            QJsonArray games=o["games"].toArray();
            hist->setRowCount(0);
            for(int i=0;i<games.size();++i){
                QJsonObject x=games.at(i).toObject();
                int r=hist->rowCount(); hist->insertRow(r); hist->setRowHeight(r,32);
                QString st=x["status"].toString();
                QString res= st=="active"?"live": st=="open"?"open": st=="aborted"?"abort":
                    x["result"].toString()=="1/2-1/2"?"½": (x["won"].toBool()?"W":"L");
                QColor rc= res=="W"?C_green: res=="L"?C_red: (res=="live"||res=="open")?C_blue:C_dim;
                QTableWidgetItem* s=new QTableWidgetItem(res); s->setForeground(rc); s->setFont(monoFont(9,true)); hist->setItem(r,0,s);
                QTableWidgetItem* v=new QTableWidgetItem(vName(x["variant"].toString())); v->setForeground(vColor(x["variant"].toString())); hist->setItem(r,1,v);
                hist->setItem(r,2,new QTableWidgetItem(x["opp"].toString()));
                QTableWidgetItem* w=new QTableWidgetItem(agoStr((qint64)x["at"].toDouble())); w->setForeground(C_muted); hist->setItem(r,3,w);
                int id=x["id"].toInt();
                QPushButton* b=new QPushButton(st=="active"?"Return":st=="open"?"Wait":"View",hist); b->setProperty("sm",true);
                QObject::connect(b,&QPushButton::clicked,this,[this,id]{ ctx.openGame(id); accept(); });
                hist->setCellWidget(r,4,b);
            }
            QJsonArray led=o["ledger"].toArray(); QString html;
            for(int i=0;i<led.size();++i){ QJsonObject l=led.at(i).toObject();
                double d=l["delta"].toDouble();
                html+=QString("<div style='margin:3px 0'><b style='color:%1;font-family:Menlo,Consolas,monospace'>%2%3</b> "
                    "<span style='color:#c3cbb4'>%4</span> <span style='color:#8fa08c;font-size:10px'>· %5</span></div>")
                    .arg(d>=0?C_green.name():C_red.name()).arg(d>=0?"+":"").arg(fmtE(d))
                    .arg(esc(l["reason"].toString()),agoStr((qint64)l["at"].toDouble()));
            }
            ledger->setHtml(html.isEmpty()?"<i style='color:#8fa08c'>No EVOTE moves yet.</i>":html);
        });
    }
};
void LobbyView::externClaim(){ AccountDialog d(ctx,this); d.exec(); poll(true); }

/* ───────────────────────── auth dialog ───────────────────────── */
class AuthDialog : public QDialog {
public:
    QString outKey,outBase;
    Api tmp;
    std::shared_ptr<bool> alive=std::make_shared<bool>(true);
    ~AuthDialog() override { *alive=false; }
    explicit AuthDialog(const QString& base,const QString& key,QWidget* parent=nullptr):QDialog(parent){
        setWindowTitle("Gambit Hall — sign in"); setMinimumWidth(440);
        QVBoxLayout* v=new QVBoxLayout(this); v->setSpacing(12); v->setContentsMargins(22,20,22,20);
        QLabel* t=new QLabel(this); t->setTextFormat(Qt::RichText);
        t->setText("<span style='font-family:Georgia;font-size:22px;font-weight:700'>Return to your <i style='color:#ffcf7d'>seat</i></span>");
        v->addWidget(t);
        QHBoxLayout* sr=new QHBoxLayout();
        QLabel* sl=new QLabel("Server",this); sl->setProperty("muted",true); sl->setFont(monoFont(8,true));
        serverE=new QLineEdit(base,this); serverE->setFont(monoFont(9));
        sr->addWidget(sl); sr->addWidget(serverE,1); v->addLayout(sr);
        QTabWidget* tabs=new QTabWidget(this); tabs->setDocumentMode(true);
        QWidget* pg=new QWidget(tabs); QVBoxLayout* gv=new QVBoxLayout(pg); gv->setSpacing(10);
        QLabel* gi=new QLabel("Instant guest seat — a rating and a login key are provisioned for you (0 EVOTE: claim a name, then deposit). Claim a name later from the Account panel.",pg);
        gi->setWordWrap(true); gi->setProperty("muted",true);
        QPushButton* gb=new QPushButton("Play as guest",pg); gb->setProperty("pri",true); gb->setMinimumHeight(40);
        gv->addWidget(gi); gv->addWidget(gb); gv->addStretch();
        QWidget* pp=new QWidget(tabs); QVBoxLayout* pv=new QVBoxLayout(pp); pv->setSpacing(10);
        QLineEdit* un=new QLineEdit(pp); un->setPlaceholderText("Username"); un->setMaxLength(18);
        QLineEdit* pw=new QLineEdit(pp); pw->setPlaceholderText("Password"); pw->setEchoMode(QLineEdit::Password);
        QPushButton* pb=new QPushButton("Sign in",pp); pb->setProperty("pri",true); pb->setMinimumHeight(40);
        pv->addWidget(un); pv->addWidget(pw); pv->addWidget(pb); pv->addStretch();
        QWidget* kp=new QWidget(tabs); QVBoxLayout* kv=new QVBoxLayout(kp); kv->setSpacing(10);
        QLineEdit* ke=new QLineEdit(key,kp); ke->setPlaceholderText("48-character login key"); ke->setFont(monoFont(9));
        QLabel* ki=new QLabel("Restores your rating, EVOTE balance and any live game on this device.",kp);
        ki->setWordWrap(true); ki->setProperty("muted",true);
        QPushButton* kb=new QPushButton("Restore account",kp); kb->setProperty("pri",true); kb->setMinimumHeight(40);
        kv->addWidget(ke); kv->addWidget(ki); kv->addWidget(kb); kv->addStretch();
        tabs->addTab(pg,"Guest"); tabs->addTab(pp,"Password"); tabs->addTab(kp,"Login key");
        if(!key.isEmpty())tabs->setCurrentIndex(2);
        v->addWidget(tabs);
        status=new QLabel(this); status->setProperty("muted",true); status->setWordWrap(true);
        v->addWidget(status);
        auto finish=[this](const QJsonObject& o,const QString& err){
            if(!err.isEmpty()){ status->setText(err); status->setStyleSheet("color:#ff6257;"); return; }
            QJsonObject me=o["me"].toObject();
            outKey=me["token"].toString(); outBase=normalizeServer(serverE->text());
            accept();
        };
        QObject::connect(gb,&QPushButton::clicked,this,[this,finish]{
            tmp.base=normalizeServer(serverE->text()); tmp.key.clear();
            status->setText("Provisioning guest seat…"); status->setStyleSheet("");
            std::shared_ptr<bool> a=alive;
            tmp.get("bootstrap",QUrlQuery(),[this,a,finish](const QJsonObject& o,const QString& e){ if(*a)finish(o,e); }); });
        QObject::connect(pb,&QPushButton::clicked,this,[this,finish,un,pw]{
            tmp.base=normalizeServer(serverE->text()); tmp.key.clear();
            status->setText("Signing in…"); status->setStyleSheet("");
            std::shared_ptr<bool> a=alive;
            tmp.post("login",QJsonObject{{"username",un->text().trimmed()},{"password",pw->text()}},[this,a,finish](const QJsonObject& o,const QString& e){ if(*a)finish(o,e); }); });
        QObject::connect(kb,&QPushButton::clicked,this,[this,finish,ke]{
            tmp.base=normalizeServer(serverE->text()); tmp.key.clear();
            status->setText("Restoring…"); status->setStyleSheet("");
            std::shared_ptr<bool> a=alive;
            tmp.post("keylogin",QJsonObject{{"token",ke->text().trimmed()}},[this,a,finish](const QJsonObject& o,const QString& e){ if(*a)finish(o,e); }); });
        QObject::connect(pw,&QLineEdit::returnPressed,pb,&QPushButton::click);
        QObject::connect(ke,&QLineEdit::returnPressed,kb,&QPushButton::click);
    }
private:
    QLineEdit* serverE=nullptr; QLabel* status=nullptr;
};

/* ───────────────────────── main window ───────────────────────── */
class MainWindow : public QMainWindow {
public:
    Api api; Api probe; Me me; Ctx ctx;
    MainWindow():QMainWindow(nullptr){
        setWindowIcon(QIcon(PieceArt::appIconPix()));
        setWindowTitle("Gambit Hall");
        setMinimumSize(1060,720);
        QSettings st;
        api.base=st.value("server","http://localhost:8000/index.php").toString();
        api.key=st.value("key","").toString();
        beepsA=new QAction("Beeps (system alert)",this); beepsA->setCheckable(true);
        beepsA->setChecked(st.value("beeps",false).toBool());
        QObject::connect(beepsA,&QAction::toggled,this,[this](bool on){ QSettings().setValue("beeps",on); });
        ctx.api=&api; ctx.me=&me;
        ctx.chips=[this]{ refreshChips(); };
        ctx.openGame=[this](int id){ openGame(id); };
        ctx.toLobby=[this]{ tabs->setCurrentIndex(0); };
        ctx.status=[this](const QString& s){ statusBar()->showMessage(s,4500); };
        ctx.beeps=[this]{ return beepsA->isChecked(); };
        ctx.alert=[this]{ QApplication::alert(this,3000); };
        ctx.turnChanged=[this](bool mine){
            QString t=QString("Gambit Hall — %1 · %2").arg(me.name).arg(me.rating);
            if(mine)t+=" — your move";
            setWindowTitle(t);
            if(mine&&!isActiveWindow()&&ctx.alert)ctx.alert();
        };
        tabs=new QTabWidget(this); tabs->setDocumentMode(true);
        lobby=new LobbyView(ctx,tabs); game=new GameView(ctx,tabs); ranks=new RanksView(ctx,tabs);
        lobby->setActiveFn([this]{ return tabs->currentWidget()==lobby; });
        game->setActiveFn([this]{ return tabs->currentWidget()==game; });
        ranks->setActiveFn([this]{ return tabs->currentWidget()==ranks; });
        tabs->addTab(lobby,"Lobby"); tabs->addTab(game,"Table"); tabs->addTab(ranks,"Ranks");
        QObject::connect(tabs,&QTabWidget::currentChanged,this,[this](int ix){
            if(ix==0)lobby->poll(true); else if(ix==1){ if(game->gameId)game->poll(true); }
            else if(ix==2)ranks->poll(true); });
        QWidget* central=new QWidget(this); QVBoxLayout* cl=new QVBoxLayout(central);
        cl->setContentsMargins(12,10,12,10); cl->addWidget(tabs); setCentralWidget(central);
        buildToolbar(); buildMenus();
        serverL=new QLabel(api.base,this); serverL->setFont(monoFont(8)); serverL->setStyleSheet("color:#8fa08c;");
        statusBar()->addPermanentWidget(serverL);
        statusBar()->showMessage("Welcome to the hall.",3000);
        if(st.contains("geo"))restoreGeometry(st.value("geo").toByteArray()); else resize(1280,820);
        QTimer::singleShot(0,this,[this]{ boot(); });
    }
    void openGame(int id){ game->open(id); tabs->setCurrentIndex(1); }
protected:
    void closeEvent(QCloseEvent* e) override {
        QSettings st; st.setValue("geo",saveGeometry());
        st.setValue("server",api.base); st.setValue("key",api.key);
        QMainWindow::closeEvent(e);
    }
private:
    QTabWidget* tabs=nullptr; LobbyView* lobby=nullptr; GameView* game=nullptr; RanksView* ranks=nullptr;
    QAction* beepsA=nullptr; QLabel* creditsL=nullptr; QLabel* ratingL=nullptr; QLabel* serverL=nullptr;
    void buildToolbar(){
        QToolBar* tb=new QToolBar("Main",this); tb->setMovable(false); addToolBar(tb);
        creditsL=new QLabel(tb); creditsL->setFont(monoFont(10,true)); creditsL->setStyleSheet("color:#ffcf7d;");
        creditsL->setToolTip("Your EVOTE balance — wager at tables");
        ratingL=new QLabel(tb); ratingL->setFont(monoFont(10,true)); ratingL->setStyleSheet("color:#f2ead6;");
        ratingL->setToolTip("Your ladder rating");
        QWidget* sp=new QWidget(tb); sp->setSizePolicy(QSizePolicy::Expanding,QSizePolicy::Preferred);
        QAction* joinA=new QAction("Join by code…",this);
        QObject::connect(joinA,&QAction::triggered,this,[this]{ lobby->joinByCode(); });
        QAction* serverA=new QAction("Server…",this);
        QObject::connect(serverA,&QAction::triggered,this,[this]{ changeServer(); });
        QAction* acctA=new QAction("Account",this);
        QObject::connect(acctA,&QAction::triggered,this,[this]{ AccountDialog d(ctx,this); d.exec(); refreshChips(); });
        tb->addWidget(creditsL); tb->addWidget(ratingL); tb->addWidget(sp);
        tb->addAction(beepsA); tb->addAction(joinA); tb->addAction(serverA); tb->addAction(acctA);
    }
    void buildMenus(){
        QMenu* file=menuBar()->addMenu("&File");
        QAction* serverA=file->addAction("Server…"); serverA->setShortcut(QKeySequence("Ctrl+,"));
        QObject::connect(serverA,&QAction::triggered,this,[this]{ changeServer(); });
        QAction* signinA=file->addAction("Sign in / switch account…");
        QObject::connect(signinA,&QAction::triggered,this,[this]{ signIn(); });
        QAction* outA=file->addAction("Sign out");
        QObject::connect(outA,&QAction::triggered,this,[this]{
            api.post("logout",QJsonObject(),[this](const QJsonObject& o,const QString& err){
                if(!err.isEmpty()){ QMessageBox::warning(this,"Sign out",err); return; }
                me.load(o["me"].toObject()); api.key=me.token; QSettings().setValue("key",api.key);
                game->gameId=0; refreshChips(); tabs->setCurrentIndex(0); lobby->poll(true);
                statusBar()->showMessage("Signed out — fresh guest seat issued.",4000);
            }); });
        file->addSeparator();
        QAction* quitA=file->addAction("Quit"); quitA->setShortcut(QKeySequence::Quit);
        QObject::connect(quitA,&QAction::triggered,this,&QWidget::close);
        QMenu* table=menuBar()->addMenu("&Table");
        QAction* joinA=table->addAction("Join by invite / code…"); joinA->setShortcut(QKeySequence("Ctrl+J"));
        QObject::connect(joinA,&QAction::triggered,this,[this]{ lobby->joinByCode(); });
        QAction* flipA=table->addAction("Flip board (F)");
        QObject::connect(flipA,&QAction::triggered,this,[this]{ game->doFlip(); });
        QAction* invA=table->addAction("Invite link…"); invA->setShortcut(QKeySequence("Ctrl+L"));
        QObject::connect(invA,&QAction::triggered,this,[this]{ game->copyInvite(); });
        QAction* pgnA=table->addAction("Copy PGN"); pgnA->setShortcut(QKeySequence("Ctrl+Shift+P"));
        QObject::connect(pgnA,&QAction::triggered,this,[this]{ game->copyPgn(); });
        table->addSeparator();
        QAction* drawA=table->addAction("Offer draw"); drawA->setShortcut(QKeySequence("Ctrl+D"));
        QObject::connect(drawA,&QAction::triggered,this,[this]{ game->offerDraw(); });
        QAction* resA=table->addAction("Resign…");
        QObject::connect(resA,&QAction::triggered,this,[this]{ game->resign(); });
        QAction* abA=table->addAction("Abort…");
        QObject::connect(abA,&QAction::triggered,this,[this]{ game->abort(); });
        QAction* reA=table->addAction("Rematch");
        QObject::connect(reA,&QAction::triggered,this,[this]{ game->rematch(); });
        QAction* leaveA=table->addAction("Leave table");
        QObject::connect(leaveA,&QAction::triggered,this,[this]{ game->leave(); });
        QMenu* view=menuBar()->addMenu("&View");
        QAction* v0=view->addAction("Lobby"); v0->setShortcut(QKeySequence("Ctrl+1"));
        QObject::connect(v0,&QAction::triggered,this,[this]{ tabs->setCurrentIndex(0); });
        QAction* v1=view->addAction("Table"); v1->setShortcut(QKeySequence("Ctrl+2"));
        QObject::connect(v1,&QAction::triggered,this,[this]{ tabs->setCurrentIndex(1); });
        QAction* v2=view->addAction("Ranks"); v2->setShortcut(QKeySequence("Ctrl+3"));
        QObject::connect(v2,&QAction::triggered,this,[this]{ tabs->setCurrentIndex(2); });
        view->addSeparator(); view->addAction(beepsA);
        QMenu* help=menuBar()->addMenu("&Help");
        QAction* about=help->addAction("About Gambit Hall");
        QObject::connect(about,&QAction::triggered,this,[this]{
            QMessageBox::about(this,"Gambit Hall",
                "<b>Gambit Hall</b> — native client<br>"
                "Standard · Atomic · Suicide chess, clocks, wagers, spectators, chat.<br><br>"
                "Server: PHP + SQLite · JSON API · bearer login-key auth.<br>"
                "Qt 5.12 · single file · no external assets."); });
    }
    void refreshChips(){
        creditsL->setText(QString("  ◉ %1 EVOTE  ").arg(fmtE(me.credits)));
        ratingL->setText(QString("  ♔ %1  ").arg(me.rating));
        QString t=QString("Gambit Hall — %1 · %2").arg(me.name).arg(me.rating);
        setWindowTitle(t);
    }
    void changeServer(){
        bool ok=false;
        QString s=QInputDialog::getText(this,"Server","Base URL of index.php:",QLineEdit::Normal,api.base,&ok);
        if(!ok||s.trimmed().isEmpty())return;
        QString nb=normalizeServer(s);
        probe.base=nb; probe.key=api.key;
        probe.get("bootstrap",QUrlQuery(),[this,nb](const QJsonObject& o,const QString& err){
            if(!err.isEmpty()){ QMessageBox::warning(this,"Server","Could not reach "+nb+"\n"+err); return; }
            api.base=nb; QSettings().setValue("server",api.base); serverL->setText(api.base);
            me.load(o["me"].toObject()); api.key=me.token; QSettings().setValue("key",api.key);
            refreshChips(); lobby->poll(true); statusBar()->showMessage("Server set: "+api.base,4000);
        });
    }
    void signIn(){
        AuthDialog d(api.base,api.key,this);
        if(d.exec()!=QDialog::Accepted)return;
        api.base=d.outBase; api.key=d.outKey;
        QSettings().setValue("server",api.base); QSettings().setValue("key",api.key);
        serverL->setText(api.base);
        api.get("bootstrap",QUrlQuery(),[this](const QJsonObject& o,const QString& err){
            if(!err.isEmpty()){ QMessageBox::warning(this,"Sign in",err); return; }
            me.load(o["me"].toObject()); api.key=me.token; QSettings().setValue("key",api.key);
            game->gameId=0; refreshChips();
            if(me.activeGame)openGame(me.activeGame); else{ tabs->setCurrentIndex(0); lobby->poll(true); }
            statusBar()->showMessage("Welcome back, "+me.name,4000);
        });
    }
    void boot(){
        if(api.key.isEmpty()){
            signIn();
            if(api.key.isEmpty()){ // cancelled → provision a guest so the hall is still usable
                api.get("bootstrap",QUrlQuery(),[this](const QJsonObject& o,const QString& err){
                    if(!err.isEmpty()){ statusBar()->showMessage("No session — use File ▸ Sign in.",8000); return; }
                    me.load(o["me"].toObject()); api.key=me.token; QSettings().setValue("key",api.key);
                    refreshChips(); tabs->setCurrentIndex(0); lobby->poll(true);
                });
            }
            return;
        }
        api.get("bootstrap",QUrlQuery(),[this](const QJsonObject& o,const QString& err){
            if(!err.isEmpty()){ signIn(); return; }
            me.load(o["me"].toObject()); api.key=me.token; QSettings().setValue("key",api.key);
            refreshChips();
            if(me.activeGame){ statusBar()->showMessage("Restored your live game.",4000); openGame(me.activeGame); }
            else{ tabs->setCurrentIndex(0); lobby->poll(true); }
        });
    }
};

/* ───────────────────────── stylesheet ───────────────────────── */
static const char* QSS = R"QSS(
QMainWindow,QDialog{background:qradialgradient(cx:0.18,cy:0.0,radius:1.4,fx:0.18,fy:0.0,
  stop:0 #12251a,stop:0.45 #0a1710,stop:1 #060f0a);}
QWidget{color:#f2ead6;font-size:13px;}
QLabel{background:transparent;}
QLabel[muted="true"]{color:#8fa08c;}
#card{background:qlineargradient(x1:0,y1:0,x2:0.3,y2:1,stop:0 #0e1d14,stop:1 #0a1710);
  border:1px solid #26402e;border-radius:14px;}
#cardTitle{font-family:Georgia,'Times New Roman',serif;font-size:16px;font-weight:600;color:#f2ead6;}
#stat{background:#0e1d14;border:1px solid #26402e;border-radius:12px;}
#statNum{color:#ffcf7d;}
#banner{background:#12251a;border:1px solid #b57e22;border-radius:11px;}
#plate{background:#0e1d14;border:1px solid #26402e;border-radius:12px;}
#plate[turn="true"]{border:1px solid #e6a83c;}
QPushButton{background:#12251a;border:1px solid #26402e;border-radius:10px;color:#f2ead6;
  font-weight:600;padding:8px 15px;}
QPushButton:hover{border-color:#b57e22;color:#ffcf7d;}
QPushButton:pressed{background:#1a3524;}
QPushButton:disabled{color:#5c6b58;border-color:#1b3122;}
QPushButton[pri="true"]{background:qlineargradient(x1:0,y1:0,x2:1,y2:1,
  stop:0 #ffcf7d,stop:0.55 #e6a83c,stop:1 #b57e22);color:#241c12;border:1px solid #b57e22;}
QPushButton[pri="true"]:hover{background:qlineargradient(x1:0,y1:0,x2:1,y2:1,
  stop:0 #ffe0a3,stop:0.55 #f0b44e,stop:1 #c88f2e);}
QPushButton[pri="true"]:disabled{background:#4a3a1c;color:#8a7a54;border-color:#4a3a1c;}
QPushButton[danger="true"]{background:#2a1512;border-color:#7a3a34;color:#ff6257;}
QPushButton[danger="true"]:hover{background:#3a1c18;border-color:#ff6257;}
QPushButton[success="true"]{background:#12251a;border-color:#3f6b41;color:#7ede83;}
QPushButton[success="true"]:hover{border-color:#7ede83;}
QPushButton[sm="true"]{padding:5px 11px;font-size:12px;border-radius:8px;}
QLineEdit,QComboBox,QSpinBox,QTextBrowser,QTextEdit{background:#0a1710;border:1px solid #26402e;
  border-radius:10px;padding:8px 11px;color:#f2ead6;selection-background-color:#b57e22;selection-color:#241c12;}
QLineEdit:focus,QComboBox:focus,QSpinBox:focus{border-color:#b57e22;}
QLineEdit:disabled,QComboBox:disabled,QSpinBox:disabled{color:#5c6b58;}
QComboBox::drop-down{border:0;width:22px;}
QComboBox::down-arrow{width:0;height:0;border-left:4px solid transparent;border-right:4px solid transparent;
  border-top:5px solid #e6a83c;margin-right:7px;}
QComboBox QAbstractItemView{background:#0e1d14;border:1px solid #26402e;border-radius:8px;
  selection-background-color:#b57e22;selection-color:#241c12;outline:0;}
QSpinBox::up-button,QSpinBox::down-button{width:18px;background:#12251a;border-left:1px solid #26402e;}
QSpinBox::up-button{border-top-right-radius:9px;}
QSpinBox::down-button{border-bottom-right-radius:9px;}
QSpinBox::up-arrow{width:0;height:0;border-left:4px solid transparent;border-right:4px solid transparent;
  border-bottom:5px solid #e6a83c;}
QSpinBox::down-arrow{width:0;height:0;border-left:4px solid transparent;border-right:4px solid transparent;
  border-top:5px solid #e6a83c;}
QCheckBox{spacing:8px;background:transparent;}
QCheckBox::indicator{width:16px;height:16px;border:1px solid #26402e;border-radius:5px;background:#0a1710;}
QCheckBox::indicator:checked{background:#e6a83c;border-color:#b57e22;}
QCheckBox:disabled{color:#5c6b58;}
QTabWidget::pane{border:0;}
QTabBar::tab{background:transparent;color:#c3cbb4;padding:9px 18px;font-weight:600;
  border-bottom:2px solid transparent;}
QTabBar::tab:hover{color:#f2ead6;}
QTabBar::tab:selected{color:#ffcf7d;border-bottom:2px solid #e6a83c;}
QTableWidget{background:#0a1710;alternate-background-color:#0e1d14;border:1px solid #26402e;
  border-radius:10px;gridline-color:#1b3122;outline:0;}
QTableWidget::item{padding:3px 6px;}
QTableWidget::item:selected{background:#b57e22;color:#241c12;}
QHeaderView::section{background:#12251a;color:#e6a83c;font-weight:600;font-size:10px;
  padding:6px;border:0;border-bottom:1px solid #26402e;}
QTableCornerButton::section{background:#12251a;border:0;}
QTextBrowser{padding:8px;}
QScrollBar:vertical{background:#0a1710;width:10px;margin:0;border-radius:5px;}
QScrollBar::handle:vertical{background:#255232;border-radius:5px;min-height:26px;}
QScrollBar::handle:vertical:hover{background:#b57e22;}
QScrollBar::add-line:vertical,QScrollBar::sub-line:vertical{height:0;}
QScrollBar:horizontal{background:#0a1710;height:10px;margin:0;border-radius:5px;}
QScrollBar::handle:horizontal{background:#255232;border-radius:5px;min-width:26px;}
QScrollBar::handle:horizontal:hover{background:#b57e22;}
QScrollBar::add-line:horizontal,QScrollBar::sub-line:horizontal{width:0;}
QScrollBar::add-page,QScrollBar::sub-page{background:transparent;}
QToolBar{background:#060f0a;border-bottom:1px solid #1b3122;spacing:8px;padding:6px 10px;}
QToolBar QToolButton{background:#12251a;border:1px solid #26402e;border-radius:9px;color:#c3cbb4;
  padding:6px 12px;font-weight:600;}
QToolBar QToolButton:hover{color:#ffcf7d;border-color:#b57e22;}
QToolBar QToolButton:checked{background:#1a3524;color:#ffcf7d;border-color:#b57e22;}
QMenuBar{background:#060f0a;color:#c3cbb4;}
QMenuBar::item{padding:5px 10px;background:transparent;}
QMenuBar::item:selected{background:#1a3524;color:#ffcf7d;}
QMenu{background:#0e1d14;border:1px solid #26402e;padding:6px;}
QMenu::item{padding:6px 22px;border-radius:6px;color:#f2ead6;}
QMenu::item:selected{background:#b57e22;color:#241c12;}
QMenu::separator{height:1px;background:#1b3122;margin:5px 8px;}
QStatusBar{background:#060f0a;color:#8fa08c;border-top:1px solid #1b3122;}
QStatusBar QLabel{color:#8fa08c;}
QGroupBox{background:#0e1d14;border:1px solid #26402e;border-radius:12px;margin-top:14px;
  font-family:Georgia,'Times New Roman',serif;font-size:14px;font-weight:600;color:#e6a83c;}
QGroupBox::title{subcontrol-origin:margin;left:12px;padding:0 6px;}
QSplitter::handle{background:#1b3122;}
QSplitter::handle:horizontal{width:2px;}
QToolTip{background:#12251a;color:#f2ead6;border:1px solid #b57e22;padding:5px;}
QScrollArea{background:transparent;border:0;}
QMessageBox{background:#0e1d14;}
QMessageBox QLabel{color:#f2ead6;}
)QSS";

/* ───────────────────────── main ───────────────────────── */
int main(int argc,char** argv){
    QApplication::setAttribute(Qt::AA_EnableHighDpiScaling);
    QApplication::setAttribute(Qt::AA_UseHighDpiPixmaps);
    QApplication app(argc,argv);
    QApplication::setStyle(QStyleFactory::create("Fusion"));
    QApplication::setOrganizationName("GambitHall");
    QApplication::setApplicationName("GambitHallClient");
    QPalette pal;
    pal.setColor(QPalette::Window,C_felt950); pal.setColor(QPalette::WindowText,C_ivory);
    pal.setColor(QPalette::Base,C_felt900); pal.setColor(QPalette::AlternateBase,C_felt850);
    pal.setColor(QPalette::Text,C_ivory); pal.setColor(QPalette::Button,C_felt800);
    pal.setColor(QPalette::ButtonText,C_ivory); pal.setColor(QPalette::BrightText,C_brassHi);
    pal.setColor(QPalette::Highlight,C_brassDeep); pal.setColor(QPalette::HighlightedText,C_ink);
    pal.setColor(QPalette::ToolTipBase,C_felt800); pal.setColor(QPalette::ToolTipText,C_ivory);
    pal.setColor(QPalette::Link,C_blue);
    pal.setColor(QPalette::Disabled,QPalette::Text,C_muted);
    pal.setColor(QPalette::Disabled,QPalette::ButtonText,C_muted);
    pal.setColor(QPalette::PlaceholderText,C_muted);
    QApplication::setPalette(pal);
#ifdef Q_OS_MACOS
    QFont body("Avenir Next");
#elif defined(Q_OS_WIN)
    QFont body("Segoe UI");
#else
    QFont body("Ubuntu");
#endif
    body.setStyleHint(QFont::SansSerif); body.setPointSize(10);
    QApplication::setFont(body);
    app.setStyleSheet(QString::fromUtf8(QSS));
    MainWindow w;
#ifdef Q_OS_MACOS
    w.setUnifiedTitleAndToolBarOnMac(true);
#endif
    w.show();
    return app.exec();
}