# EVOTE Trader - example bot (miniPython)
#
# Keeps one buy just below and one sell just above the last price of a market.
# Start it with "Dry run" ticked: orders are then only logged, nothing is sent.
#
# Data:     markets(), price(sym), ticker(sym), book(sym), balance(asset),
#           orders(sym), watch(sym), now()
# Actions:  buy(sym, amount, price), sell(sym, amount, price) -> request id (0 = refused, see console)
#           cancel(order_id), fetch(url, "handler")
# Hooks:    on_tick()                              every refresh (5 s)
#           on_trade(sym, side, price, amount)     new trades in watched markets
#           on_fill(sym, side, price, amount)      your own orders filled
#           on_order(request_id, ok, info)         result of buy() / sell()
# Limits (Bot tab): dry run, max value per order, max total buys, orders per minute.

SYMBOL = 'VOTE'
SIZE = 5          # coins per order
EDGE = 0.02       # 2% away from the last price
stats = {'ticks': 0, 'fills': 0}

watch(SYMBOL)
print('example bot loaded, trading ' + SYMBOL)


def has_side(side):
    for o in orders(SYMBOL):
        if o['side'] == side:
            return True
    return False


def on_tick():
    stats['ticks'] = stats['ticks'] + 1
    p = price(SYMBOL)
    if p == None:
        return
    bid = int(p * (1 - EDGE) * 10000) / 10000
    ask = int(p * (1 + EDGE) * 10000) / 10000 + 0.0001
    if not has_side('buy') and balance('EVOTE') >= SIZE * bid:
        buy(SYMBOL, SIZE, bid)
    if not has_side('sell') and balance(SYMBOL) >= SIZE:
        sell(SYMBOL, SIZE, ask)


def on_fill(sym, side, price, amount):
    stats['fills'] = stats['fills'] + 1
    print('filled: ' + side + ' ' + str(amount) + ' ' + sym + ' @ ' + str(price) + ' (fill #' + str(stats['fills']) + ')')


def on_order(req, ok, info):
    if not ok:
        print('order ' + str(req) + ' failed: ' + info)
