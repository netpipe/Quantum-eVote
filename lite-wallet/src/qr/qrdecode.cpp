// Extracted from qrdecoder/main.cpp (decoder part only, unchanged), see qrdecode.h.
#include "qrdecode.h"
#include <QByteArray>
#include <QHash>
#include <QImage>
#include <QLineF>
#include <QPair>
#include <QPointF>
#include <QRect>
#include <QString>
#include <QVector>
#include <QtMath>
#include <algorithm>
#include <array>
#include <QElapsedTimer>
#include <functional>

namespace {
static bool g_gfReady = false;
static int  g_gfExp[512];
static int  g_gfLog[256];

static void gfInit() {
    if (g_gfReady) return;
    int x = 1;
    for (int i = 0; i < 255; ++i) { g_gfExp[i] = x; g_gfLog[x] = i; x <<= 1; if (x & 0x100) x ^= 0x11d; }
    for (int i = 255; i < 512; ++i) g_gfExp[i] = g_gfExp[i - 255];
    g_gfLog[0] = 0; g_gfReady = true;
}
static inline int gfMul(int a, int b) { return (a == 0 || b == 0) ? 0 : g_gfExp[g_gfLog[a] + g_gfLog[b]]; }

static QHash<int, QVector<int>> g_genCache;
static QVector<int> rsGeneratorPoly(int nsym) {
    gfInit();
    if (g_genCache.contains(nsym)) return g_genCache.value(nsym);
    QVector<int> g(1, 1);
    for (int i = 0; i < nsym; ++i) {
        int a = g_gfExp[i]; QVector<int> h(g.size() + 1, 0); h[0] = g[0];
        for (int j = 1; j < g.size(); ++j) h[j] = g[j] ^ gfMul(a, g[j - 1]);
        h[g.size()] = gfMul(a, g[g.size() - 1]); g = h;
    }
    g_genCache.insert(nsym, g); return g;
}
static QByteArray rsEncode(const QByteArray &data, int nsym) {
    if (nsym <= 0) return QByteArray();
    QVector<int> gen = rsGeneratorPoly(nsym); QVector<int> msg(data.size() + nsym, 0);
    for (int i = 0; i < data.size(); ++i) msg[i] = static_cast<uchar>(data[i]);
    for (int i = 0; i < data.size(); ++i) {
        int coef = msg[i]; if (coef != 0) for (int j = 1; j < gen.size(); ++j) msg[i + j] ^= gfMul(gen[j], coef);
    }
    QByteArray out(nsym, 0);
    for (int i = 0; i < nsym; ++i) out[i] = static_cast<char>(msg[data.size() + i]);
    return out;
}

// ---- Reed-Solomon error correction (not just parity check) ----
// The generator's roots are exp^0 .. exp^(nsym-1) (see rsGeneratorPoly), so the same convention is
// used throughout. Corrects up to nsym/2 symbol errors in a data+ec block, in place. Returns false
// if the errors can't be located/corrected (too many, or an inconsistent result).
static inline int gfInv(int a) { gfInit(); return g_gfExp[255 - g_gfLog[a]]; }
static bool rsCorrect(QByteArray &block, int nsym) {
    gfInit();
    const int n = block.size();
    QVector<int> b(n);
    for (int i = 0; i < n; ++i) b[i] = static_cast<uchar>(block[i]);
    // Syndromes S[i] = block(exp^i); all zero => no errors.
    QVector<int> synd(nsym, 0); bool anyErr = false;
    for (int i = 0; i < nsym; ++i) {
        int s = 0; for (int j = 0; j < n; ++j) s = gfMul(s, g_gfExp[i]) ^ b[j];
        synd[i] = s; if (s) anyErr = true;
    }
    if (!anyErr) return true;
    // Berlekamp-Massey: error-locator polynomial lambda (lambda[0] = 1).
    QVector<int> lambda(1, 1), prev(1, 1);
    int L = 0, m = 1, bb = 1;
    for (int nn = 0; nn < nsym; ++nn) {
        int delta = synd[nn];
        for (int i = 1; i <= L; ++i) delta ^= gfMul(lambda[i], synd[nn - i]);
        if (delta == 0) { ++m; }
        else if (2 * L <= nn) {
            QVector<int> t = lambda;
            int coef = gfMul(delta, gfInv(bb));
            while (lambda.size() < prev.size() + m) lambda.append(0);
            for (int i = 0; i < prev.size(); ++i) lambda[i + m] ^= gfMul(coef, prev[i]);
            L = nn + 1 - L; prev = t; bb = delta; m = 1;
        } else {
            int coef = gfMul(delta, gfInv(bb));
            while (lambda.size() < prev.size() + m) lambda.append(0);
            for (int i = 0; i < prev.size(); ++i) lambda[i + m] ^= gfMul(coef, prev[i]);
            ++m;
        }
    }
    if (L == 0 || L > nsym / 2) return false;
    // Chien search: error positions are the i for which lambda(exp^-i) == 0.
    QVector<int> pos;
    for (int i = 0; i < n; ++i) {
        // evaluate lambda at x = exp^-i; a root means an error at block index n-1-i
        int x = g_gfExp[(255 - i) % 255], ev = 0, xp = 1;
        for (int j = 0; j < lambda.size(); ++j) { ev ^= gfMul(lambda[j], xp); xp = gfMul(xp, x); }
        if (ev == 0) pos.append(n - 1 - i);
    }
    if (pos.size() != L) return false;
    // Forney: error magnitudes. Build Omega = (S * lambda) mod x^nsym.
    QVector<int> omega(nsym, 0);
    for (int i = 0; i < nsym; ++i) { int s = 0; for (int j = 0; j <= i && j < lambda.size(); ++j) s ^= gfMul(synd[i - j], lambda[j]); omega[i] = s; }
    for (int k = 0; k < pos.size(); ++k) {
        int i = (n - 1) - pos[k];                  // error at exponent i (Xk = exp^i)
        int Xk = g_gfExp[i % 255], Xinv = gfInv(Xk);
        // omega(Xinv)
        int num = 0, xp = 1;
        for (int j = 0; j < nsym; ++j) { num ^= gfMul(omega[j], xp); xp = gfMul(xp, Xinv); }
        // lambda'(Xinv): formal derivative = sum of odd-index terms / Xinv
        int den = 0;
        for (int j = 1; j < lambda.size(); j += 2) den ^= gfMul(lambda[j], g_gfExp[(g_gfLog[Xinv == 0 ? 1 : Xinv] * (j - 1)) % 255]);
        if (den == 0) return false;
        int mag = gfMul(num, gfInv(den));
        mag = gfMul(mag, Xk);                       // b=1 convention correction
        b[pos[k]] ^= mag;
    }
    // Verify: syndromes must be zero now.
    for (int i = 0; i < nsym; ++i) { int s = 0; for (int j = 0; j < n; ++j) s = gfMul(s, g_gfExp[i]) ^ b[j]; if (s) return false; }
    for (int i = 0; i < n; ++i) block[i] = static_cast<char>(b[i]);
    return true;
}

//============================================================
// QR Constants, Masks, and Data Parsing
//============================================================
static const int ALIGN_POS[41][7] = {
    {0,0,0,0,0,0,0}, {0,0,0,0,0,0,0}, {6,18,0,0,0,0,0}, {6,22,0,0,0,0,0}, {6,26,0,0,0,0,0}, {6,30,0,0,0,0,0},
    {6,34,0,0,0,0,0}, {6,22,38,0,0,0,0}, {6,24,42,0,0,0,0}, {6,26,46,0,0,0,0}, {6,28,50,0,0,0,0}, {6,30,54,0,0,0,0},
    {6,32,58,0,0,0,0}, {6,34,62,0,0,0,0}, {6,26,46,66,0,0,0}, {6,26,48,70,0,0,0}, {6,26,50,74,0,0,0}, {6,30,54,78,0,0,0},
    {6,30,56,82,0,0,0}, {6,30,58,86,0,0,0}, {6,34,62,90,0,0,0}, {6,28,50,72,94,0,0}, {6,26,50,74,98,0,0}, {6,30,54,78,102,0,0},
    {6,28,54,80,106,0,0}, {6,32,58,84,110,0,0}, {6,30,58,86,114,0,0}, {6,34,62,90,118,0,0}, {6,26,50,74,98,122,0}, {6,30,54,78,102,126,0},
    {6,26,52,78,104,130,0}, {6,30,56,82,108,134,0}, {6,34,60,86,112,138,0}, {6,30,58,86,114,142,0}, {6,34,62,90,118,146,0}, {6,30,54,78,102,126,150},
    {6,24,50,76,102,128,154}, {6,28,54,80,106,132,158}, {6,32,58,84,110,136,162}, {6,26,54,82,110,138,166}, {6,30,58,86,114,142,170}
};
static int alignmentCount(int v) { if(v==1)return 0; if(v<=6)return 2; if(v<=13)return 3; if(v<=20)return 4; if(v<=27)return 5; if(v<=34)return 6; return 7; }
static QVector<QPair<int,int>> alignmentPatterns(int v) {
    QVector<QPair<int,int>> o; QVector<int> c; int n=alignmentCount(v); for(int i=0;i<n;++i)c.append(ALIGN_POS[v][i]);
    if(c.isEmpty())return o; int f=c.first(), l=c.last();
    for(int r:c)for(int cc:c){if((r==f&&cc==f)||(r==f&&cc==l)||(r==l&&cc==f))continue;o.append(qMakePair(r,cc));} return o;
}
static QVector<uchar> buildFunctionMask(int size, int v) {
    QVector<uchar> f(size*size,0); auto mark=[&](int r,int c,int h,int w){for(int rr=qMax(0,r);rr<qMin(size,r+h);++rr)for(int cc=qMax(0,c);cc<qMin(size,c+w);++cc)f[rr*size+cc]=1;};
    mark(0,0,9,9);mark(0,size-8,9,8);mark(size-8,0,8,9);for(int i=0;i<size;++i){f[6*size+i]=1;f[i*size+6]=1;}
    if(v>=7){mark(0,size-11,6,3);mark(size-11,0,3,6);} for(const auto&p:alignmentPatterns(v))mark(p.first-2,p.second-2,5,5); return f;
}
static bool finderExpected(int r,int c){if(r==0||r==6||c==0||c==6)return true;if(r>=2&&r<=4&&c>=2&&c<=4)return true;return false;}
static bool basicStructureOk(const QVector<uchar>&m,int size){
    if(size<21||(size-21)%4!=0||m.size()!=size*size)return false;
    auto at=[&](int r,int c)->bool{return m[r*size+c]!=0;};
    auto checkFinder=[&](int r0,int c0)->int{int err=0;for(int r=0;r<7;++r)for(int c=0;c<7;++c)if(at(r0+r,c0+c)!=finderExpected(r,c))++err;return err;};
    if(checkFinder(0,0)>4||checkFinder(0,size-7)>4||checkFinder(size-7,0)>4)return false; // Relaxed tolerance
    // The always-dark module at (size-8, 8) used to be a hard requirement here, but a single
    // mis-sampled module there would reject an otherwise fine code before Reed-Solomon correction
    // ever ran. The finder check above is enough of a gate; a genuine non-QR grid still fails in RS.
    return true;
}
static bool maskBit(int m,int r,int c){switch(m){case 0:return((r+c)%2)==0;case 1:return(r%2)==0;case 2:return(c%3)==0;case 3:return((r+c)%3)==0;case 4:return(((r/2)+(c/3))%2)==0;case 5:return((r*c)%2)+((r*c)%3)==0;case 6:return(((r*c)%2)+((r*c)%3))%2==0;case 7:return(((r+c)%2)+((r*c)%3))%2==0;default:return false;}}
static QByteArray readCodewords(const QVector<uchar> &modules,
                                int size,
                                const QVector<uchar> &func,
                                int mask,
                                int total)
{
    QByteArray out;
    out.reserve(total);

    int bits = 0;
    int cur = 0;
    bool up = true;

    for (int col = size - 1; col > 0; col -= 2) {
        if (col == 6)
            --col;

        for (int cnt = 0; cnt < size; ++cnt) {
            int row = up ? (size - 1 - cnt) : cnt;

            for (int j = 0; j < 2; ++j) {
                int cc = col - j;
                if (cc < 0)
                    continue;

                int idx = row * size + cc;

                if (func[idx])
                    continue;

                int bit = (modules[idx] ? 1 : 0) ^ (maskBit(mask, row, cc) ? 1 : 0);

                cur = (cur << 1) | bit;

                if (++bits == 8) {
                    out.append(static_cast<char>(cur));
                    cur = 0;
                    bits = 0;

                    if (out.size() == total)
                        return out;
                }
            }
        }

        up = !up;
    }

    return out;
}

static bool deinterleaveVerify(const QByteArray&cw,int ec,int b1,int d1,int b2,int d2,QByteArray&outData){
    if(ec<=0)return false;int tb=b1+b2;if(tb<=0)return false;int td=b1*d1+b2*d2;if(cw.size()!=td+tb*ec)return false;
    QVector<QByteArray> blocks(tb);for(int b=0;b<tb;++b)blocks[b].reserve((b<b1?d1:d2)+ec);
    int idx=0,maxD=qMax(d1,d2);for(int i=0;i<maxD;++i)for(int b=0;b<tb;++b)if(i<(b<b1?d1:d2))blocks[b].append(cw[idx++]);
    for(int i=0;i<ec;++i)for(int b=0;b<tb;++b)blocks[b].append(cw[idx++]);if(idx!=cw.size())return false;outData.clear();
    for(int b=0;b<tb;++b){int db=(b<b1)?d1:d2;QByteArray full=blocks[b];if(!rsCorrect(full,ec))return false;outData.append(full.left(db));}return true;
}
struct BitReader{const QByteArray&bytes;int pos;BitReader(const QByteArray&b):bytes(b),pos(0){}int remaining()const{return bytes.size()*8-pos;}int readBits(int n,bool&ok){if(n==0){ok=true;return 0;}if(n<0||remaining()<n){ok=false;return 0;}ok=true;int v=0;for(int i=0;i<n;++i){int byteIndex=pos>>3,bitIndex=7-(pos&7);v=(v<<1)|((static_cast<uchar>(bytes[byteIndex])>>bitIndex)&1);++pos;}return v;}};
// Character-count bit lengths per mode and version band (ISO/IEC 18004 Table 3).
// Byte mode (4) is 8 bits for v1-9 and 16 bits for v10-40 - the old code used 10/12 for the upper
// bands, which misread the length of every byte-mode code from version 10 up (e.g. ~1 KB payloads).
static int modeCountBits(int m,int v){if(m==1)return v<=9?10:(v<=26?12:14);if(m==2)return v<=9?9:(v<=26?11:13);if(m==4)return v<=9?8:16;return 0;}
static bool parseQRData(const QByteArray&bytes,int v,QByteArray&out){
    BitReader br(bytes);out.clear();while(br.remaining()>=4){bool ok=true;int mode=br.readBits(4,ok);if(!ok)break;if(mode==0)return true;
    if(mode==1){int count=br.readBits(modeCountBits(1,v),ok);if(!ok||count<0)return false;for(int i=0;i<count/3;++i){int val=br.readBits(10,ok);if(!ok||val>=1000)return false;QByteArray s=QByteArray::number(val);while(s.size()<3)s.prepend('0');out+=s;}if(count%3==2){int val=br.readBits(7,ok);if(!ok||val>=100)return false;QByteArray s=QByteArray::number(val);while(s.size()<2)s.prepend('0');out+=s;}else if(count%3==1){int val=br.readBits(4,ok);if(!ok||val>=10)return false;out+=QByteArray::number(val);}}
    else if(mode==2){static const char*ALPHANUM="0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:";int count=br.readBits(modeCountBits(2,v),ok);if(!ok||count<0)return false;for(int i=0;i<count/2;++i){int val=br.readBits(11,ok);if(!ok||val>=2025)return false;out+=ALPHANUM[val/45];out+=ALPHANUM[val%45];}if(count%2){int val=br.readBits(6,ok);if(!ok||val>=45)return false;out+=ALPHANUM[val];}}
    else if(mode==4){int count=br.readBits(modeCountBits(4,v),ok);if(!ok||count<0)return false;for(int i=0;i<count;++i){int val=br.readBits(8,ok);if(!ok)return false;out+=static_cast<char>(val);}}
    else if(mode==7){int first=br.readBits(8,ok);if(!ok)return false;if((first&0x80)==0){}else if((first&0xC0)==0x80)br.readBits(8,ok);else if((first&0xE0)==0x60)br.readBits(16,ok);else if((first&0xF0)==0x40)br.readBits(24,ok);else return false;}
    else return false;}return true;
}
static int formatCode(int data){int rem=data<<10;for(int i=14;i>=10;--i)if(rem&(1<<i))rem^=(0x537<<(i-10));return((data<<10)|(rem&0x3FF))^0x5412;}
static bool decodeFormatBits(int bits,int&ecIdx,int&mask){
    static QVector<int>codes;if(codes.isEmpty())for(int d=0;d<32;++d)codes.append(formatCode(d));
    int best=-1,bestDist=99;for(int d=0;d<32;++d){int dist=0;int x=bits^codes[d];while(x){dist+=(x&1);x>>=1;}if(dist<bestDist){bestDist=dist;best=d;}}
    if(best<0||bestDist>3)return false;mask=best&7;int ecBits=best>>3;if(ecBits==1)ecIdx=0;else if(ecBits==0)ecIdx=1;else if(ecBits==3)ecIdx=2;else if(ecBits==2)ecIdx=3;else return false;return true;
}
static bool safeModule(const QVector<uchar>&m,int s,int r,int c){return(r>=0&&r<s&&c>=0&&c<s)?m[r*s+c]!=0:false;}
static bool tryFormatPositions(const QVector<uchar>&m,int s,const QVector<int>&rows,const QVector<int>&cols,int&ec,int&mask){
    int bits=0,rev=0;for(int i=0;i<15;++i){if(safeModule(m,s,rows[i],cols[i])){bits|=(1<<i);rev|=(1<<(14-i));}}if(decodeFormatBits(bits,ec,mask))return true;if(decodeFormatBits(rev,ec,mask))return true;return false;
}
static bool getFormatInfo(const QVector<uchar>&m,int s,int&ec,int&mask){
    QVector<int>r1,c1;r1<<8<<8<<8<<8<<8<<8<<8<<8<<7<<5<<4<<3<<2<<1<<0;c1<<0<<1<<2<<3<<4<<5<<7<<8<<8<<8<<8<<8<<8<<8<<8;
    if(tryFormatPositions(m,s,r1,c1,ec,mask))return true;QVector<int>r1t=c1,c1t=r1;if(tryFormatPositions(m,s,r1t,c1t,ec,mask))return true;
    QVector<int>r2(15),c2(15);for(int i=0;i<7;++i){r2[i]=s-1-i;c2[i]=8;}for(int i=7;i<15;++i){r2[i]=8;c2[i]=s-8+(i-7);}
    if(tryFormatPositions(m,s,r2,c2,ec,mask))return true;return false;
}
struct ECParams{int ec,b1,d1,b2,d2;};
static const ECParams kECParams[41][4]={
    {{0,0,0,0,0},{0,0,0,0,0},{0,0,0,0,0},{0,0,0,0,0}}, // v0 unused
    {{7,1,19,0,0},{10,1,16,0,0},{13,1,13,0,0},{17,1,9,0,0}}, // v1
    {{10,1,34,0,0},{16,1,28,0,0},{22,1,22,0,0},{28,1,16,0,0}}, // v2
    {{15,1,55,0,0},{26,1,44,0,0},{18,2,17,0,0},{22,2,13,0,0}}, // v3
    {{20,1,80,0,0},{18,2,32,0,0},{26,2,24,0,0},{16,4,9,0,0}}, // v4
    {{26,1,108,0,0},{24,2,43,0,0},{18,2,15,2,16},{22,2,11,2,12}}, // v5
    {{18,2,68,0,0},{16,4,27,0,0},{24,4,19,0,0},{28,4,15,0,0}}, // v6
    {{20,2,78,0,0},{18,4,31,0,0},{18,2,14,4,15},{26,4,13,1,14}}, // v7
    {{24,2,97,0,0},{22,2,38,2,39},{22,4,18,2,19},{26,4,14,2,15}}, // v8
    {{30,2,116,0,0},{22,3,36,2,37},{20,4,16,4,17},{24,4,12,4,13}}, // v9
    {{18,2,68,2,69},{26,4,43,1,44},{24,6,19,2,20},{28,6,15,2,16}}, // v10
    {{20,4,81,0,0},{30,1,50,4,51},{28,4,22,4,23},{24,3,12,8,13}}, // v11
    {{24,2,92,2,93},{22,6,36,2,37},{26,4,20,6,21},{28,7,14,4,15}}, // v12
    {{26,4,107,0,0},{22,8,37,1,38},{24,8,20,4,21},{22,12,11,4,12}}, // v13
    {{30,3,115,1,116},{24,4,40,5,41},{20,11,16,5,17},{24,11,12,5,13}}, // v14
    {{22,5,87,1,88},{24,5,41,5,42},{30,5,24,7,25},{24,11,12,7,13}}, // v15
    {{24,5,98,1,99},{28,7,45,3,46},{24,15,19,2,20},{30,3,15,13,16}}, // v16
    {{28,1,107,5,108},{28,10,46,1,47},{28,1,22,15,23},{28,2,14,17,15}}, // v17
    {{30,5,120,1,121},{26,9,43,4,44},{28,17,22,1,23},{28,2,14,19,15}}, // v18
    {{28,3,113,4,114},{26,3,44,11,45},{26,17,21,4,22},{26,9,13,16,14}}, // v19
    {{28,3,107,5,108},{26,3,41,13,42},{30,15,24,5,25},{28,15,15,10,16}}, // v20
    {{28,4,116,4,117},{26,17,42,0,0},{28,17,22,6,23},{30,19,16,6,17}}, // v21
    {{28,2,111,7,112},{28,17,46,0,0},{30,7,24,16,25},{24,34,13,0,0}}, // v22
    {{30,4,121,5,122},{28,4,47,14,48},{30,11,24,14,25},{30,16,15,14,16}}, // v23
    {{30,6,117,4,118},{28,6,45,14,46},{30,11,24,16,25},{30,30,16,2,17}}, // v24
    {{26,8,106,4,107},{28,8,47,13,48},{30,7,24,22,25},{30,22,15,13,16}}, // v25
    {{28,10,114,2,115},{28,19,46,4,47},{28,28,22,6,23},{30,33,16,4,17}}, // v26
    {{30,8,122,4,123},{28,22,45,3,46},{30,8,23,26,24},{30,12,15,28,16}}, // v27
    {{30,3,117,10,118},{28,3,45,23,46},{30,4,24,31,25},{30,11,15,31,16}}, // v28
    {{30,7,116,7,117},{28,21,45,7,46},{30,1,23,37,24},{30,19,15,26,16}}, // v29
    {{30,5,115,10,116},{28,19,47,10,48},{30,15,24,25,25},{30,23,15,25,16}}, // v30
    {{30,13,115,3,116},{28,2,46,29,47},{30,42,24,1,25},{30,23,15,28,16}}, // v31
    {{30,17,115,0,0},{28,10,46,23,47},{30,10,24,35,25},{30,19,15,35,16}}, // v32
    {{30,17,115,1,116},{28,14,46,21,47},{30,29,24,19,25},{30,11,15,46,16}}, // v33
    {{30,13,115,6,116},{28,14,46,23,47},{30,44,24,7,25},{30,59,16,1,17}}, // v34
    {{30,12,121,7,122},{28,12,47,26,48},{30,39,24,14,25},{30,22,15,41,16}}, // v35
    {{30,6,121,14,122},{28,6,47,34,48},{30,46,24,10,25},{30,2,15,64,16}}, // v36
    {{30,17,122,4,123},{28,29,46,14,47},{30,49,24,10,25},{30,24,15,46,16}}, // v37
    {{30,4,122,18,123},{28,13,46,32,47},{30,48,24,14,25},{30,42,15,32,16}}, // v38
    {{30,20,117,4,118},{28,40,47,7,48},{30,43,24,22,25},{30,10,15,67,16}}, // v39
    {{30,19,118,6,119},{28,18,47,31,48},{30,34,24,34,25},{30,20,15,61,16}} // v40
};
static bool decodeQRMatrix(const QVector<uchar>&modules,int size,QByteArray&out){
    if(size<21||(size-21)%4!=0)return false;int version=(size-21)/4+1;if(version<1||version>40||!basicStructureOk(modules,size))return false;
    QVector<uchar>func=buildFunctionMask(size,version);int dataModules=0;for(int i=0;i<func.size();++i)if(!func[i])++dataModules;
    int totalCodewords=dataModules/8;if(totalCodewords<=0)return false;
    // Every version (1-40) now has its exact error-correction block layout in kECParams, so the same
    // path works for all sizes: for each error-correction level and mask, lay the codewords out into
    // their blocks, Reed-Solomon-correct each block, and parse. The format bits (which carry the real
    // level and mask) only narrow the search; trying all of them is cheap and robust, and a wrong
    // guess fails to decode. This replaces the old brute-force block-structure guessing above v6.
    int fmtEc=-1,fmtMask=-1; getFormatInfo(modules,size,fmtEc,fmtMask);   // fmtEc here is the mask bits' EC index when valid
    for(int pass=0;pass<2;++pass){
        for(int ecIdx=0;ecIdx<4;++ecIdx){
            const ECParams&p=kECParams[version][ecIdx];
            for(int mask=0;mask<8;++mask){
                if(pass==0 && fmtMask>=0 && mask!=fmtMask) continue;   // pass 0: only the format-indicated mask (fast path)
                QByteArray cw=readCodewords(modules,size,func,mask,totalCodewords);
                if(cw.size()!=totalCodewords)continue;
                QByteArray data;
                if(deinterleaveVerify(cw,p.ec,p.b1,p.d1,p.b2,p.d2,data)&&parseQRData(data,version,out))return true;
            }
        }
        if(fmtMask<0)break;   // no valid format bits: pass 0 already tried everything
    }
    return false;
}

//============================================================
// Advanced Image Processing: Otsu Threshold & Finder Detection
//============================================================
struct FinderPattern { QPointF center; double moduleSize; int count; };

static bool checkRatio(int counts[5], double& modSize) {
    int total = counts[0] + counts[1] + counts[2] + counts[3] + counts[4];
    if (total < 7) return false;
    modSize = total / 7.0;
    double maxV = modSize * 0.95; // Very loose tolerance for compressed images
    return qAbs(counts[0] - modSize) <= maxV && qAbs(counts[1] - modSize) <= maxV &&
           qAbs(counts[2] - 3 * modSize) <= maxV * 3 && qAbs(counts[3] - modSize) <= maxV &&
           qAbs(counts[4] - modSize) <= maxV;
}

static bool crossCheckColumn(const QVector<uchar>& bin, int w, int h, int cx, int cy, double expectedMod) {
    if (cx < 0 || cx >= w) return false;
    int counts[5] = {0,0,0,0,0}; int state = -1;
    for (int y = 0; y < h; ++y) {
        int p = bin[y * w + cx];
        if (p == state) counts[4]++;
        else { state = p; counts[0]=counts[1]; counts[1]=counts[2]; counts[2]=counts[3]; counts[3]=counts[4]; counts[4]=1; }
        if (state == 1) {
            double modSize;
            if (checkRatio(counts, modSize)) {
                double centerY = y - counts[4] - counts[3] - counts[2] / 2.0;
                if (qAbs(centerY - cy) < expectedMod * 2.5 && qAbs(modSize - expectedMod) < expectedMod * 0.7) return true;
            }
        }
    }
    return false;
}

static void addOrMerge(QVector<FinderPattern>& patterns, QPointF p, double modSize) {
    for (auto& pat : patterns) {
        if (QLineF(p, pat.center).length() < pat.moduleSize * 2.5) {
            pat.center = (pat.center * pat.count + p) / (pat.count + 1);
            pat.moduleSize = (pat.moduleSize * pat.count + modSize) / (pat.count + 1);
            pat.count++; return;
        }
    }
    patterns.append({p, modSize, 1});
}

static void findPatterns(const QVector<uchar>& bin, int w, int h, QVector<FinderPattern>& patterns) {
    // Horizontal Scan
    for (int y = 0; y < h; ++y) {
        int counts[5] = {0,0,0,0,0}; int state = -1;
        for (int x = 0; x < w; ++x) {
            int p = bin[y * w + x];
            if (p == state) counts[4]++;
            else { state = p; counts[0]=counts[1]; counts[1]=counts[2]; counts[2]=counts[3]; counts[3]=counts[4]; counts[4]=1; }
            if (state == 1) {
                double modSize;
                if (checkRatio(counts, modSize)) {
                    double cx = x - counts[4] - counts[3] - counts[2] / 2.0;
                    if (crossCheckColumn(bin, w, h, qRound(cx), y, modSize)) addOrMerge(patterns, QPointF(cx, y), modSize);
                }
            }
        }
    }
}

static bool selectBestThree(const QVector<FinderPattern>& pats, int& tl, int& tr, int& bl) {
    if (pats.size() < 3) return false;
    double bestScore = 1e9; int bTL = -1, bTR = -1, bBL = -1;
    for (int i = 0; i < pats.size(); ++i) {
        for (int j = 0; j < pats.size(); ++j) {
            if (i == j) continue;
            for (int k = j + 1; k < pats.size(); ++k) {
                if (i == k) continue;
                QPointF v1 = pats[j].center - pats[i].center;
                QPointF v2 = pats[k].center - pats[i].center;
                double len1 = QLineF(QPointF(0,0), v1).length();
                double len2 = QLineF(QPointF(0,0), v2).length();
                if (len1 < 10 || len2 < 10) continue;
                double dot = v1.x()*v2.x() + v1.y()*v2.y();
                double angle = qAbs(qAcos(qBound(-1.0, dot / (len1 * len2), 1.0)) - 1.57079632679);
                double ratio = qAbs(len1 - len2) / qMax(len1, len2);
                double modVar = (qAbs(pats[i].moduleSize - pats[j].moduleSize) + qAbs(pats[i].moduleSize - pats[k].moduleSize)) / pats[i].moduleSize;
                double score = angle * 10.0 + ratio * 5.0 + modVar * 5.0;
                if (score < bestScore) {
                    bestScore = score; bTL = i;
                    double cross = v1.x() * v2.y() - v1.y() * v2.x();
                    if (cross > 0) { bTR = j; bBL = k; } else { bTR = k; bBL = j; }
                }
            }
        }
    }
    if (bTL == -1) return false;
    tl = bTL; tr = bTR; bl = bBL; return true;
}

// Data areas are full of small patches that pass the (deliberately loose) finder test, so the single
// best-looking triangle is sometimes made of fakes. Rank candidate triangles instead: the same shape score
// as selectBestThree, plus a bonus for size (the real finders span the whole code). The caller tries them
// in order; a wrong triangle can never produce data because the Reed-Solomon check rejects it.
static QVector<std::array<int, 3>> rankTriples(QVector<FinderPattern> pats, int w, int h, int maxN, QVector<int> *origIndex) {
    // keep the most-detected candidates (a real finder is hit on many scan lines)
    QVector<int> idx(pats.size()); for (int i = 0; i < idx.size(); ++i) idx[i] = i;
    std::stable_sort(idx.begin(), idx.end(), [&](int a, int b) { return pats[a].count > pats[b].count; });
    if (idx.size() > 120) idx.resize(120);
    QVector<FinderPattern> top; for (int i : idx) top << pats[i];
    *origIndex = idx;
    const double diag = qSqrt(double(w) * w + double(h) * h);
    struct T { double score; std::array<int, 3> t; };
    QVector<T> best;
    auto flush = [&] { std::sort(best.begin(), best.end(), [](const T &a, const T &b) { return a.score < b.score; }); if (best.size() > maxN) best.resize(maxN); };
    for (int i = 0; i < top.size(); ++i) for (int j = 0; j < top.size(); ++j) {
        if (i == j) continue;
        for (int k = j + 1; k < top.size(); ++k) {
            if (i == k) continue;
            const QPointF v1 = top[j].center - top[i].center, v2 = top[k].center - top[i].center;
            const double len1 = qSqrt(v1.x() * v1.x() + v1.y() * v1.y()), len2 = qSqrt(v2.x() * v2.x() + v2.y() * v2.y());
            if (len1 < 10 || len2 < 10) continue;
            const double ratio = qAbs(len1 - len2) / qMax(len1, len2);
            if (ratio > 0.25) continue;                                   // legs of a QR are equal (perspective aside)
            const double dot = v1.x() * v2.x() + v1.y() * v2.y();
            const double angle = qAbs(qAcos(qBound(-1.0, dot / (len1 * len2), 1.0)) - 1.57079632679);
            if (angle > 0.5) continue;
            const double modVar = (qAbs(top[i].moduleSize - top[j].moduleSize) + qAbs(top[i].moduleSize - top[k].moduleSize)) / top[i].moduleSize;
            const double score = angle * 10.0 + ratio * 5.0 + modVar * 5.0 - 3.0 * qMin(len1, len2) / diag;
            const double cross = v1.x() * v2.y() - v1.y() * v2.x();
            best.push_back({score, cross > 0 ? std::array<int, 3>{i, j, k} : std::array<int, 3>{i, k, j}});
            if (best.size() > 4 * maxN) flush();
        }
    }
    flush();
    QVector<std::array<int, 3>> out; for (const T &t : best) out << std::array<int, 3>{idx[t.t[0]], idx[t.t[1]], idx[t.t[2]]};
    return out;
}

// Re-measure a finder from its own rings: along a row and a column through the centre, the black centre
// square, the white ring and the black ring give the outer edges; the centre is their midpoint and the module
// size their width / 7. Candidates merged with a nearby data patch drift by up to a module otherwise.
static void refineFinder(const QVector<uchar> &bin, int w, int h, QPointF &c, double &mod) {
    auto at = [&](int x, int y) { return x >= 0 && y >= 0 && x < w && y < h && bin[y * w + x]; };
    auto outer = [&](bool horiz, int fixed, int start, int &lo, int &hi) -> bool {
        auto px = [&](int i) { return horiz ? at(i, fixed) : at(fixed, i); };
        const int lim = horiz ? w : h, maxRun = int(mod * 5) + 3;
        if (!px(start)) return false;
        int a = start, b = start;
        while (a - 1 >= 0 && px(a - 1) && start - a < maxRun) --a;            // centre square
        while (b + 1 < lim && px(b + 1) && b - start < maxRun) ++b;
        for (int phase = 0; phase < 2; ++phase) {                              // white ring, then black ring
            const bool want = phase == 1;
            int n = 0; while (a - 1 >= 0 && px(a - 1) == want && n < maxRun) { --a; ++n; } if (n == 0) return false;
            n = 0; while (b + 1 < lim && px(b + 1) == want && n < maxRun) { ++b; ++n; } if (n == 0) return false;
        }
        lo = a; hi = b; return true;
    };
    for (int it = 0; it < 2; ++it) {
        int l, r, t, bt;
        if (!outer(true, qRound(c.y()), qRound(c.x()), l, r)) return;
        const double cx = (l + r) / 2.0;
        if (!outer(false, qRound(cx), qRound(c.y()), t, bt)) return;
        const double cy = (t + bt) / 2.0, m = ((r - l + 1) + (bt - t + 1)) / 14.0;
        if (qAbs(m - mod) > mod * 0.5) return;                                 // not this finder's rings - keep as is
        c = QPointF(cx, cy); mod = m;
    }
}

static int otsuThreshold(const QImage& gray) {
    int hist[256] = {0};
    int total = gray.width() * gray.height();
    for (int y = 0; y < gray.height(); ++y) {
        const uchar* line = gray.constScanLine(y);
        for (int x = 0; x < gray.width(); ++x) hist[line[x]]++;
    }
    double sum = 0;
    for (int i = 0; i < 256; ++i) sum += double(i) * hist[i];
    // Everything here is double, not float: for a large image wB*wF*(mB-mF)^2 runs to ~1e15,
    // far past float's ~7 digits, so in float many t values round to the same "maximum" and
    // the average below is pulled to a useless value (e.g. 253). In double it is exact enough.
    double sumB = 0; long long wB = 0, wF = 0; double varMax = -1.0;
    // Average all thresholds that tie for the maximum between-class variance. For a clean
    // bimodal (pure black/white) image every split between the two peaks is optimal, so this
    // returns the midpoint (~127) instead of 0, which the strict "first maximum" picked before.
    long long threshSum = 0; int threshCount = 0;
    for (int t = 0; t < 256; ++t) {
        wB += hist[t]; if (wB == 0) continue;
        wF = total - wB; if (wF == 0) break;
        sumB += double(t) * hist[t];
        double mB = sumB / wB; double mF = (sum - sumB) / wF;
        double varBetween = double(wB) * wF * (mB - mF) * (mB - mF);
        if (varBetween > varMax) { varMax = varBetween; threshSum = t; threshCount = 1; }
        else if (varBetween == varMax) { threshSum += t; ++threshCount; }
    }
    return threshCount ? static_cast<int>(threshSum / threshCount) : 128;
}

// Solve the 3x3 projective transform (homography, 8 DOF) that sends four module-grid points
// (sx,sy) to four image points (dx,dy). Returns the 8 parameters a..h with the implicit "+1" at the
// corner, so image_x = (a*mx + b*my + c)/(g*mx + h*my + 1), image_y = (d*mx + e*my + f)/(...).
// This replaces the 3-point affine map with a 4-point fit, which stays accurate across a large code
// instead of drifting toward the far corner. Gaussian elimination on the 8x8 system.
static bool solveHomography(const double sx[4], const double sy[4],
                            const double dx[4], const double dy[4], double H[8]) {
    double A[8][9] = {{0}};
    for (int i = 0; i < 4; ++i) {
        double *rx = A[i * 2], *ry = A[i * 2 + 1];
        rx[0] = sx[i]; rx[1] = sy[i]; rx[2] = 1; rx[3] = rx[4] = rx[5] = 0;
        rx[6] = -sx[i] * dx[i]; rx[7] = -sy[i] * dx[i]; rx[8] = dx[i];
        ry[0] = ry[1] = ry[2] = 0; ry[3] = sx[i]; ry[4] = sy[i]; ry[5] = 1;
        ry[6] = -sx[i] * dy[i]; ry[7] = -sy[i] * dy[i]; ry[8] = dy[i];
    }
    for (int col = 0; col < 8; ++col) {
        int piv = col; double best = qAbs(A[col][col]);
        for (int r = col + 1; r < 8; ++r) if (qAbs(A[r][col]) > best) { best = qAbs(A[r][col]); piv = r; }
        if (best < 1e-9) return false;
        if (piv != col) for (int k = 0; k <= 8; ++k) std::swap(A[col][k], A[piv][k]);
        for (int r = 0; r < 8; ++r) {
            if (r == col) continue;
            double f = A[r][col] / A[col][col];
            for (int k = col; k <= 8; ++k) A[r][k] -= f * A[col][k];
        }
    }
    for (int i = 0; i < 8; ++i) H[i] = A[i][8] / A[i][i];
    return true;
}
static inline QPointF applyH(const double H[8], double mx, double my) {
    double den = H[6] * mx + H[7] * my + 1.0;
    if (qAbs(den) < 1e-12) den = 1e-12;
    return QPointF((H[0] * mx + H[1] * my + H[2]) / den, (H[3] * mx + H[4] * my + H[5]) / den);
}
// Refine an alignment-pattern centre near an expected image point. An alignment pattern is 5x5 modules:
// a dark centre dot, a light ring, a dark border. Search a small window for the position whose local
// pattern best matches dark-centre / light-ring / dark-border along both axes at the module pitch.
static bool findAlignmentCenter(const QImage &gray, int w, int h, double px, double py,
                                double mod, int threshold, bool inverted, QPointF &out) {
    auto darkAt = [&](double x, double y) -> int {
        int xi = qRound(x), yi = qRound(y);
        if (xi < 0 || yi < 0 || xi >= w || yi >= h) return -1;
        bool d = gray.constScanLine(yi)[xi] < threshold; if (inverted) d = !d;
        return d ? 1 : 0;
    };
    double bestScore = -1; QPointF best;
    for (double oy = -1.2; oy <= 1.2; oy += 0.3) {
        for (double ox = -1.2; ox <= 1.2; ox += 0.3) {
            double cx = px + ox * mod, cy = py + oy * mod;
            // expected: centre dark, ring (±1 mod) light, border (±2 mod) dark
            int score = 0, checks = 0;
            int c = darkAt(cx, cy); if (c < 0) continue; score += (c == 1); ++checks;
            const double R1 = mod, R2 = 2 * mod;
            int ring[4] = { darkAt(cx + R1, cy), darkAt(cx - R1, cy), darkAt(cx, cy + R1), darkAt(cx, cy - R1) };
            int bord[4] = { darkAt(cx + R2, cy), darkAt(cx - R2, cy), darkAt(cx, cy + R2), darkAt(cx, cy - R2) };
            for (int i = 0; i < 4; ++i) { if (ring[i] >= 0) { score += (ring[i] == 0); ++checks; } }
            for (int i = 0; i < 4; ++i) { if (bord[i] >= 0) { score += (bord[i] == 1); ++checks; } }
            if (checks >= 7) { double s = double(score) / checks; if (s > bestScore) { bestScore = s; best = QPointF(cx, cy); } }
        }
    }
    if (bestScore < 0.85) return false;   // not confidently an alignment pattern
    out = best; return true;
}

static bool decodeQRImage(const QImage &img, QByteArray &out) {
    if (img.isNull()) return false;
    QImage gray = img.convertToFormat(QImage::Format_Grayscale8);
    if (gray.isNull()) return false;

    int w = gray.width(), h = gray.height();
    int threshold = otsuThreshold(gray);

    QVector<uchar> bin(w * h, 0);
    int minX = w, minY = h, maxX = -1, maxY = -1;
    long long totalDark = 0;

    for (int y = 0; y < h; ++y) {
        const uchar* line = gray.constScanLine(y);
        for (int x = 0; x < w; ++x) {
            bool isDark = line[x] < threshold;
            bin[y * w + x] = isDark ? 1 : 0;
            if (isDark) {
                totalDark++;
                if (x < minX) minX = x;
                if (x > maxX) maxX = x;
                if (y < minY) minY = y;
                if (y > maxY) maxY = y;
            }
        }
    }

    // Auto-invert if image is mostly dark (e.g. dark mode screenshot)
    bool inverted = false;
    if (totalDark > (w * h) / 2) {
        for (int i = 0; i < bin.size(); ++i) bin[i] = 1 - bin[i];
        inverted = true;
        // Recalculate bounding box for inverted image
        minX = w; minY = h; maxX = -1; maxY = -1;
        for (int y = 0; y < h; ++y) {
            for (int x = 0; x < w; ++x) {
                if (bin[y * w + x]) {
                    if (x < minX) minX = x;
                    if (x > maxX) maxX = x;
                    if (y < minY) minY = y;
                    if (y > maxY) maxY = y;
                }
            }
        }
    }

    if (maxX < 0 || maxY < 0) return false;

    // Add padding to bounding box
    int pad = qMax(10, (maxX - minX) / 20);
    minX = qMax(0, minX - pad);
    minY = qMax(0, minY - pad);
    maxX = qMin(w - 1, maxX + pad);
    maxY = qMin(h - 1, maxY + pad);

    int cw = maxX - minX + 1;
    int ch = maxY - minY + 1;

    // Crop binary image to bounding box
    QVector<uchar> cropped(cw * ch, 0);
    for (int y = 0; y < ch; ++y) {
        for (int x = 0; x < cw; ++x) {
            cropped[y * cw + x] = bin[(minY + y) * w + (minX + x)];
        }
    }

    QVector<FinderPattern> patterns;
    findPatterns(cropped, cw, ch, patterns);
    // Candidate triangles: the ones at the corners of the code's area first, then ranked guesses. (The old
    // selectBestThree compared every combination of ALL candidates: 10+ seconds on a big code with ~700 of them.)
    QVector<std::array<int, 3>> triples;
    // flat scans / screenshots: the real finders are the candidates nearest the corners of the code's area
    {
        auto orient = [&](int i, int j, int k) {
            const QPointF v1 = patterns[j].center - patterns[i].center, v2 = patterns[k].center - patterns[i].center;
            return (v1.x() * v2.y() - v1.y() * v2.x()) > 0 ? std::array<int, 3>{i, j, k} : std::array<int, 3>{i, k, j};
        };
        const QPointF corner[4] = {QPointF(0, 0), QPointF(cw, 0), QPointF(0, ch), QPointF(cw, ch)};
        int near[4] = {-1, -1, -1, -1};
        for (int c = 0; c < 4; ++c) { double bd = 1e18;
            for (int i = 0; i < patterns.size(); ++i) { if (patterns[i].count < 2) continue; const double d = QLineF(corner[c], patterns[i].center).length(); if (d < bd) { bd = d; near[c] = i; } } }
        const int rightAngle[4][3] = {{0, 1, 2}, {1, 3, 0}, {3, 2, 1}, {2, 0, 3}};   // corner at the right angle + its two neighbours
        for (const auto &ra : rightAngle) {
            const int i = near[ra[0]], j = near[ra[1]], k = near[ra[2]];
            if (i < 0 || j < 0 || k < 0 || i == j || j == k || i == k) continue;
            const auto t = orient(i, j, k); if (!triples.contains(t)) triples << t;
        }
    }
    { QVector<int> orig; for (const auto &t : rankTriples(patterns, cw, ch, 40, &orig)) if (!triples.contains(t)) triples << t; }
    if (triples.isEmpty()) return false;

    auto tryTriple = [&](int tl, int tr, int bl) -> bool {
      for (int refine = 0; refine < 2; ++refine) {           // as detected first (unchanged), then re-measured finders
    QVector<FinderPattern> P = patterns;
    if (refine) { for (int k : {tl, tr, bl}) refineFinder(cropped, cw, ch, P[k].center, P[k].moduleSize);
                  if (QLineF(P[tl].center, patterns[tl].center).length() + QLineF(P[tr].center, patterns[tr].center).length() + QLineF(P[bl].center, patterns[bl].center).length() < 0.5) return false; }
    const QVector<FinderPattern> &patterns = P;
    QPointF TL_img = patterns[tl].center + QPointF(minX, minY);
    QPointF TR_img = patterns[tr].center + QPointF(minX, minY);
    QPointF BL_img = patterns[bl].center + QPointF(minX, minY);

    double avgDist = (QLineF(TL_img, TR_img).length() + QLineF(TL_img, BL_img).length()) / 2.0;
    double mod = (patterns[tl].moduleSize + patterns[tr].moduleSize + patterns[bl].moduleSize) / 3.0;
    if (mod < 1.0) return false;

    // Distance between the TL and TR finder centres spans (size - 7) modules, so
    // size = avgDist/mod + 7 and version = (size - 21) / 4 + 1. The trailing +1 was missing,
    // which read every symbol one version too small and corrupted the whole grid.
    int versionEst = qRound(((avgDist / mod + 7.0) - 21.0) / 4.0) + 1;
    versionEst = qBound(1, versionEst, 40);

    // The module size derived from the finder patterns carries a few-percent error, so avgDist/mod
    // can land one or two versions off for larger symbols. Try the estimate and its neighbours and
    // keep the first grid that actually decodes (a wrong version fails the parity check cleanly).
    QPointF BR_img = TR_img + BL_img - TL_img;
    for (int version = qMax(1, versionEst - 2); version <= qMin(40, versionEst + 2); ++version) {
        int size = 21 + 4 * (version - 1);

        // A module's normalised position is (index - 3)/(size - 7); the finder centres sit on
        // module index 3 and size-4. This affine map from the three finders is the base.
        auto affineMap = [&](double mc, double mr) {
            double u = (mc - 3.0) / (size - 7.0), v = (mr - 3.0) / (size - 7.0);
            QPointF p1 = TL_img + u * (TR_img - TL_img);
            QPointF p2 = BL_img + u * (BR_img - BL_img);
            return p1 + v * (p2 - p1);
        };
        // Sample the whole grid with a given module-to-image map, voting over several points inside
        // each cell (a single sub-pixel sample lands on an anti-aliased edge for the odd module and
        // flips it, and a low-error-correction code can't absorb that), then try to decode.
        auto sampleAndDecode = [&](const std::function<QPointF(double,double)> &mapPoint) -> bool {
            QVector<uchar> modules(size * size, 0);
            for (int r = 0; r < size; ++r) {
                for (int c = 0; c < size; ++c) {
                    int dark = 0, votes = 0;
                    for (int sy = -1; sy <= 1; ++sy) {
                        for (int sx = -1; sx <= 1; ++sx) {
                            QPointF img_pt = mapPoint(c + 0.25 * sx, r + 0.25 * sy);
                            double x = img_pt.x(), y = img_pt.y();
                            int x0 = qFloor(x), y0 = qFloor(y);
                            int x1 = x0 + 1, y1 = y0 + 1;
                            if (x0 < 0 || y0 < 0 || x1 >= w || y1 >= h) continue;
                            double dx = x - x0, dy = y - y0;
                            const uchar* line0 = gray.constScanLine(y0);
                            const uchar* line1 = gray.constScanLine(y1);
                            double val0 = line0[x0] + dx * (line0[x1] - line0[x0]);
                            double val1 = line1[x0] + dx * (line1[x1] - line1[x0]);
                            double pixelVal = val0 + dy * (val1 - val0);
                            bool isDark = pixelVal < threshold;
                            if (inverted) isDark = !isDark;
                            ++votes; dark += isDark ? 1 : 0;
                        }
                    }
                    if (votes) modules[r * size + c] = (dark * 2 >= votes) ? 1 : 0;
                }
            }
            return decodeQRMatrix(modules, size, out);
        };

        // Try the plain 3-finder affine map first - it is exact for small/flat codes.
        if (sampleAndDecode(affineMap)) return true;
        // If that fails and there is a bottom-right alignment pattern (version >= 2), detect it and
        // fit a 4-point projective transform. This rescues large codes, where the affine map drifts
        // toward the far corner, without disturbing the codes the affine map already reads.
        if (version >= 2) {
            QPointF expA = affineMap(size - 7, size - 7), ac;
            if (findAlignmentCenter(gray, w, h, expA.x(), expA.y(), mod, threshold, inverted, ac)) {
                double sx4[4] = {3, (double)(size - 4), 3, (double)(size - 7)};
                double sy4[4] = {3, 3, (double)(size - 4), (double)(size - 7)};
                double dx4[4] = {TL_img.x(), TR_img.x(), BL_img.x(), ac.x()};
                double dy4[4] = {TL_img.y(), TR_img.y(), BL_img.y(), ac.y()};
                double H[8];
                if (solveHomography(sx4, sy4, dx4, dy4, H)) {
                    if (sampleAndDecode([&](double mc, double mr) { return applyH(H, mc, mr); })) return true;
                }
            }
        }
    }
      }
    return false;
    };
    QElapsedTimer budget; budget.start();
    for (int n = 0; n < triples.size(); ++n) {
        if (tryTriple(triples[n][0], triples[n][1], triples[n][2])) return true;
        if (n >= 5 && budget.elapsed() > 4000) break;           // no QR here worth waiting for - don't freeze the window
    }
    return false;
}

//============================================================
// UI Wrapper
} // namespace

namespace qrdec {
// A whole page (a scan, or a photo with a lot around the code) can hide a dense code among the other print:
// if the whole picture gives nothing, look again in overlapping parts of it (halves, then a 3 x 3 grid of
// half-size windows). Only runs when the normal read failed, so codes that read today are not affected.
bool decodeImage(const QImage &img, QByteArray &out) {
    if (decodeQRImage(img, out)) return true;
    const int w = img.width(), h = img.height();
    if (w < 200 || h < 200) return false;
    QVector<QRect> parts{QRect(0, 0, w / 2 + w / 8, h), QRect(w / 2 - w / 8, 0, w - (w / 2 - w / 8), h), QRect(0, 0, w, h / 2 + h / 8), QRect(0, h / 2 - h / 8, w, h - (h / 2 - h / 8))};
    for (int gy = 0; gy < 3; ++gy) for (int gx = 0; gx < 3; ++gx) parts << QRect(gx * w / 4, gy * h / 4, w / 2, h / 2);
    QElapsedTimer t; t.start();
    for (const QRect &r : parts) {
        if (decodeQRImage(img.copy(r), out)) return true;
        if (t.elapsed() > 8000) break;               // keep the window responsive
    }
    return false;
}
}
