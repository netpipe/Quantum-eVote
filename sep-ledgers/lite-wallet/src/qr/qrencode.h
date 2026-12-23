// Thin wrapper over Nayuki's QR Code generator (MIT, Project Nayuki): encode text or binary data and
// render the result to a QImage. Used by the app's "Generate" panel and by the round-trip tests.
#pragma once
#include <QImage>
#include <QByteArray>
#include <vector>
#include <stdexcept>
#include "QrCode.hpp"

namespace qrgen {

// Render a QR symbol to a grayscale QImage: black modules on white, `scale` pixels per module and a
// quiet zone of `quiet` modules on every side (the standard is 4).
inline QImage render(const qrcodegen::QrCode &qr, int scale, int quiet) {
    if (scale < 1) scale = 1;
    if (quiet < 0) quiet = 0;
    const int size = qr.getSize();
    const int dim = (size + 2 * quiet) * scale;
    QImage img(dim, dim, QImage::Format_Grayscale8);
    img.fill(255);
    for (int y = 0; y < size; ++y) {
        for (int x = 0; x < size; ++x) {
            if (!qr.getModule(x, y)) continue;
            for (int dy = 0; dy < scale; ++dy) {
                uchar *line = img.scanLine((y + quiet) * scale + dy);
                for (int dx = 0; dx < scale; ++dx) line[(x + quiet) * scale + dx] = 0;
            }
        }
    }
    return img;
}

// Encode arbitrary bytes (e.g. a wallet file) at the chosen error-correction level. Nayuki picks the
// smallest version that fits and the best mask. Throws std::length_error if the data is too large for
// a version-40 code at that level.
inline qrcodegen::QrCode encodeBytes(const QByteArray &data, qrcodegen::QrCode::Ecc ecl) {
    std::vector<std::uint8_t> v(data.begin(), data.end());
    return qrcodegen::QrCode::encodeBinary(v, ecl);
}

// Encode text. Nayuki automatically uses numeric / alphanumeric mode when the text allows it, which
// packs more characters into the same size than raw bytes.
inline qrcodegen::QrCode encodeText(const QByteArray &text, qrcodegen::QrCode::Ecc ecl) {
    return qrcodegen::QrCode::encodeText(text.constData(), ecl);
}

} // namespace qrgen
