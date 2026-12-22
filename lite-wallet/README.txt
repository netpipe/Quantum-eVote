EVOTE Lite Wallet (App 1) - Qt 5.12 C++
========================================

A small desktop wallet that talks only to the EVOTE server API (index.php). No node, no peers.
Your key never leaves the app: transfers and votes are signed locally and only the signed lines are sent.


BUILD
-----
Needs Qt 5.12 (modules: core gui widgets network sql) and OpenSSL 1.1.1 or 3.x.

  qmake evote-lite.pro
  make
  ./evote-lite          (macOS: open evote-lite.app)

macOS: the .pro looks for OpenSSL in the same brew folder as your newer3 node (~/Desktop/brew),
then in /opt/homebrew and /usr/local. If yours is somewhere else:
  qmake OPENSSL=/path/to/openssl evote-lite.pro
Windows: set OPENSSL_DIR to your OpenSSL folder before running qmake.

Tested here on Linux with Qt 5.12.12 and OpenSSL 3.0.


TABS
----
1. Wallet
   - Server URL (the full .../index.php address), remembered between runs.
   - Open evote-wallet.json with its passphrase. Old v2 and new v3 files both open. For a v2 file it
     offers to save a fixed v3 copy (v2 left half of the key unencrypted).
   - Create a new wallet. Saved as v3, exactly the same format the website writes. The website opens
     these files and the app opens the website's files (both directions tested).

2. Coins & Send
   - Coins from: the server (balance API), an "Export coins" file from the website, or the offline ledger.
   - Tick coins by hand, or enter a weight and press "Pick coins for this weight". It finds an exact set
     (same method as the website). If none exists it says the closest weights below and above, because
     coins can't be split.
   - To address + expiry (1 h to 30 days, the server's limit).
   - Send to server: signs and posts to the redeem API, then shows the result per coin.
   - Save voucher: an evote-voucher file with the coins' history included, not broadcast. Redeemable on
     the website, the dice site and the change machine.
   - Copy #rawtx link: opening it on the site fills the redeem box.

3. Ballot
   - Load ballot: from the server, or from the offline ledger when there's no connection.
   - Pick an option. The coins ticked on the Coins tab vote with their weight.
   - Sign & submit, or save a vote voucher.

4. Offline ledger & Verify
   - "Download / update ledger" (optional):
     - Fetches the server's signed checkpoint, checks its signature against the server key and its data
       against the signed hash, then pulls the newer lines in chunks (400 per request) with a progress bar.
     - Every line's signature is checked.
     - Cancel at any time. The next press continues where it stopped, and later updates fetch only the
       new lines.
     - If the server has made a newer checkpoint since your last update (it may have trimmed older
       lines), the copy rebuilds from that checkpoint by itself.
     - Refused: a different server key, a tampered checkpoint, or an older checkpoint than one already seen.
   - "Verify voucher" works with no internet. Paste or load a voucher, signed lines, or a #rawtx link.
     Each spend gets one of these results:
       VALID    - signed by the owner and unspent in your ledger copy
       VALID*   - coin is newer than your copy but the voucher carries its full signed history
                  (a later spend can't be ruled out)
       SEEN     - this exact voucher was already checked at this meet
       REJECT   - with the reason: invalid signature, expired, not the owner, already spent, already
                  redeemed, unknown coin, vote for a non-option, double spend inside the voucher, or
                  DOUBLE PRESENTATION (the same coin shown earlier at this meet in a different spend)
   - The summary shows the weight that checks out per recipient.
   - "Ledger as of <time> (x min ago)" is always shown. Offline it can't see spends made after the
     download, so receivers should redeem as soon as they're back online.
   - Meet list: on by default. "Clear meet list" starts a new meet.

Data is stored in the normal per-user app folder:
  Linux: ~/.local/share/EVOTE/EVOTE Lite Wallet
  macOS: ~/Library/Application Support/EVOTE/EVOTE Lite Wallet


QR CODES TAB
------------
Show as a QR code (Make QR / Save PNG):
  - My address: to receive coins (152 bytes, a small version-8 code).
  - My E2 address (v4 wallets).
  - Voucher: the ticked coins to the recipient on the Coins tab. One coin keeps its history (the receiver can
    check it fully offline, version 33). More coins carry just the signed lines (2 coins = version 26), which
    the receiver checks with the server or a downloaded ledger copy. If the coins don't fit in one code it
    says how many do - tick fewer and make a second QR for the rest. Give a voucher once.
  - My wallet file: the ENCRYPTED file exactly as it is (v3 ~800 bytes = version 23; v4 files keep their
    post-quantum part). Whoever scans it still needs the passphrase.
  The size line shows bytes, version and error correction (M, or L only when M is too small); above
  version 25 it reminds you to print it at least 8 cm wide.
Read a QR code: from an image file (photo / scan / screenshot) or from the clipboard.
  - an address fills in the recipient on the Coins and Tokens tabs;
  - a voucher goes to the Verify tab and is checked;
  - a wallet file asks for its passphrase ("Open the scanned wallet"), or opens right away if the
    passphrase is already typed on the Wallet tab;
  - anything else is shown and copied to the clipboard.
Make a wallet for a friend: name + passphrase -> saves their wallet file plus a printable A4 page (PDF and
  PNG) with the wallet QR and their address QR. The passphrase is NOT on the page (give it separately).
  Their address becomes the recipient so you can send them coins right away; your own wallet stays open.
  (No webcam reading: Qt 5.12 needs the extra Multimedia module for that - take a photo or screenshot.)

QR decoder: the same decoder as the standalone qrdecoder tool, with a fix found while testing this
  (it only tried one guess for the three corner squares, and data patterns sometimes fooled it - about 1 in
  8 clean codes around version 18-24 failed; now it tries the corners and ranked guesses, re-measures the
  squares, and gives up after 4 seconds instead of freezing). It is also much faster: 0.07 s for a wallet
  code, 0.3 s for the largest code (it was 0.6 s and 11 s).

FILES
-----
  evote-lite.pro       the app
  src/core.*           Ed25519 keys/signing (OpenSSL), wallet file v2/v3, line format, vouchers, API
  src/ledger.*         offline ledger (SQLite): chunked download, verification, meet list
  src/mainwindow.*     the GUI
  src/qrtab.cpp        the QR codes tab
  src/qr/              QR decoder (qrdecode.*), Nayuki QR generator (QrCode.*, MIT), qr.pri
  tests/tests.pro      core tests          ./evote-lite-tests <url> <admin token> <fixtures> <work dir> [2nd server url]
  tests/guitest.pro    drives the real window through every flow (QT_QPA_PLATFORM=offscreen)
  tests/guiqr.pro      the QR tab: every QR made is read back by the decoder  ./evote-gui-qr <url> <admin token> <work dir>
  screenshots/         from the GUI test run


TESTS RUN (against a local copy of the latest index.php)
---------------------------------------------------------
Core: 38/38. GUI: 25/25. Tokens GUI: 10/10. Tokens: 16/16. QR GUI: 29/29 (twice). Latest run 22-Dec against part11.
QR highlights: every QR the app makes is read back by its own decoder - address, the encrypted wallet (wrong
passphrase refused, right one opens the same address), a photo-like picture (rotated, scaled, grey paper),
a 1-coin voucher with history, a 2-coin voucher whose lines the website then accepts, "41 coins don't fit"
with a suggestion that really fits, the friend's printable page (both codes, also after printing the PDF to
an image at 150 dpi) and the friend opening it with the passphrase.
Highlights:
  - Opens wallet files made by the website (v2 + v3). The website opens wallets made by the app.
  - Server accepts transfers and votes signed by the app. Balance API matches.
  - Voucher made by the app is redeemed by the server's voucher API (the same call the dice site and
    change machine use). Vote voucher is counted.
  - Download cancelled part-way, then resumed to exactly the server's line count. Offline coin
    balances equal the server's.
  - Every verify case above, each with a passing and a failing example.
  - A tampered checkpoint (one coin's owner changed) is refused. The same proxy without tampering is
    accepted.
  - A server with a different key is refused. A newer checkpoint triggers a rebuild, and the meet list
    survives it.


HOSTING NOTE (apps talk to index.php directly)
----------------------------------------------
The app calls index.php the same way the dice site / change machine do. Some free hosts (e.g. InfinityFree,
*.page.gd / *.epizy / *.rf.gd) put a JavaScript "browser check" in front of every page: browsers pass it,
apps and server-to-server calls only get that check page back. The app now says so plainly:
"the web host answered with a browser check (anti-bot page)". Use a host without that check (any normal PHP
host or small VPS with PHP 8 + sqlite + sodium). Until then: send with "Copy #rawtx link" (opened in the
browser) and load coins from an "Export coins" file - both work through the browser.
Other bad replies are explained too (a web page instead of data -> wrong URL; PHP warnings before the data).
http -> https redirects are followed (Qt 5.12 can't redirect a POST by itself); https -> http is refused.


POST-QUANTUM (v2 lines) - phase B slice 1
-----------------------------------------
- The app reads and checks v2 lines:
    TYPE|2|E2-address|ts|nonce|fields...|key|Ed25519 signature|ML-DSA-44 signature
  The key must hash to the E2 address and BOTH signatures must be valid, the same rules as the website.
- ML-DSA-44 (FIPS 204) in C++: src/mldsa.cpp. Public domain (CC0). It uses OpenSSL's SHAKE (1.1.1 or 3.x),
  so there's nothing new to install. Verify ~0.12 ms, sign ~0.44 ms.
- E2 addresses work as recipients: send your coins to your E2 address.
- The offline ledger keeps coins at E2 addresses right, and "Verify voucher" checks v2 spends: valid,
  double presentation, forged, wrong owner, already spent.
- Not yet: making v2 keys and signing v2 lines from this app (next slice, with wallet file v4). Until then,
  use the website tools (tools/v2tool.php) for that.
- Tests:
  - tests/pqtest.pro: the C++ ML-DSA against the same vectors as the PHP. Keys and deterministic
    signatures are identical on 40 random cases, all 300 tamper verdicts match, SHAKE is right for every
    length 0-410, and both reference libraries verify the C++ signatures.
      ./pqtest <folder with vectors.json, shake_lengths.json> out.json
  - tests/v2wallet.pro: against a v2-capable index.php. Lines signed by the PHP and by the independent JS
    library verify, forgeries fail, the offline ledger matches the server, and the voucher checks work.
