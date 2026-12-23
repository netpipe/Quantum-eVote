// QR decoder (versions 1-40, all error-correction levels, Reed-Solomon correction) - the same decoder as the
// standalone qrdecoder tool, moved here so the wallet can read QR codes from images.
#pragma once
#include <QByteArray>
#include <QImage>

namespace qrdec {
// Finds and decodes one QR code in the image. Returns false if no code could be read.
bool decodeImage(const QImage &img, QByteArray &out);
}
