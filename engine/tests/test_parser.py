"""Parser behaviour on PLACEHOLDER posts (invented to cover common channel styles).
Replace/extend with real samples from the target channels."""
import pytest

from pipstream.common.events import SignalSource
from pipstream.services.parser.engine import ParserProfile, ParserTemplate, SignalParser, SymbolCatalog

P = SignalParser(SymbolCatalog.load())


def parse(text, reply=None, profile=None):
    return P.parse(text, channel_id="ch", source=SignalSource(message_id=1, reply_to_id=reply), profile=profile)


@pytest.mark.parametrize("text,symbol,side,entry,sl,tps", [
    ("XAUUSD BUY 2348-2350 SL 2340 TP 2360 / 2375", "XAUUSD", "buy", ("range", 2348, 2350), 2340, [2360, 2375]),
    ("🔥 GOLD SELL NOW @ 2351\nSL: 2358\nTP1: 2345\nTP2: 2340\nTP3: 2330", "XAUUSD", "sell", ("market", 2351), 2358,
     [2345, 2340, 2330]),
    ("XAU/USD SELL 2350-52 SL 2358 TP 2340", "XAUUSD", "sell", ("range", 2350, 2352), 2358, [2340]),
    ("EURUSD sell 1.0850 SL 1.0880 TP 1.0820", "EURUSD", "sell", ("market", 1.085), 1.088, [1.082]),
    ("GBPJPY sell 189.50 sl 190.20 tp 188.80", "GBPJPY", "sell", ("market", 189.5), 190.2, [188.8]),
    ("BTCUSD long 64,250 sl 63,500 tp 66,000", "BTCUSD", "buy", ("market", 64250), 63500, [66000]),
    ("EURUSD BUY LIMIT 1.0850 SL 30 pips TP 60 pips", "EURUSD", "buy", ("limit", 1.085), 1.082, [1.091]),
    ("USDJPY BUY 151.20 SL 25 TP 40", "USDJPY", "buy", ("market", 151.2), 150.95, [151.6]),
    # numbered targets with arrows / dashes: the 1, 2, 3 are indexes, not prices (real channel post)
    ("#XAUUSD\nDirection: SELL 📉\nEntry: 2440.00\nSL - 2450.00\nTP 1 ➜ 2430.00\nTP 2 ➜ 2420.00\nTP 3 ➜ 2405.00",
     "XAUUSD", "sell", ("market", 2440), 2450, [2430, 2420, 2405]),
    ("GOLD BUY 2350 SL 2340 TP 1 - 2360 TP 2 - 2370", "XAUUSD", "buy", ("market", 2350), 2340, [2360, 2370]),
    ("GOLD BUY 2350 SL 2340 TP 1 → 2360\nTP 2 → 2370", "XAUUSD", "buy", ("market", 2350), 2340, [2360, 2370]),
])
def test_open_signals(text, symbol, side, entry, sl, tps):
    r = parse(text)
    assert r.signal, r.rejected
    s = r.signal
    assert (s.kind, s.symbol, s.side) == ("open", symbol, side)
    assert s.entry.type == entry[0]
    if entry[0] == "range":
        assert (s.entry.from_, s.entry.to) == entry[1:]
    else:
        assert s.entry.price == pytest.approx(entry[1])
    assert s.sl == pytest.approx(sl)
    assert s.tps == pytest.approx(tps)


def test_market_without_price():
    s = parse("Buy gold now\nSL 2340\nTP 2360").signal
    assert s.entry.type == "market" and s.entry.price is None and s.sl == 2340


@pytest.mark.parametrize("text,reason", [
    ("Good morning traders, big week ahead!", "noise_prefilter"),
    ("TP1 hit ✅ +50 pips 🚀", "info_update"),
    ("XAUUSD BUY 2348 SL 2355 TP 2360", "low_confidence"),          # SL above a buy entry
    ("US30 buy @ 39000 sl 38900 tp 39200 NAS100 too", "low_confidence"),  # two symbols
    ("BUY 2348 SL 2340 TP 2360", "no_symbol"),
    ("EURUSD BUY 1.08 SELL 1.09", "conflicting_sides"),
])
def test_rejections(text, reason):
    r = parse(text)
    assert r.signal is None
    assert r.rejected.reason.startswith(reason)


def test_followups_need_reply_anchor():
    assert parse("Move SL to entry", reply=99).signal.move_sl_to_entry
    assert parse("close half now", reply=99).signal.close_fraction == 0.5
    assert parse("close 30%", reply=99).signal.close_fraction == pytest.approx(0.3)
    assert parse("Close all trades", reply=99).signal.close_fraction == 1.0
    assert parse("move sl to 2345", reply=99).signal.new_sl == 2345
    assert parse("New TP 3590", reply=99).signal.new_tp == 3590
    assert parse("Close all trades").signal is None  # no reply -> not trusted by default
    lenient = ParserProfile(followups_without_reply=True)
    assert parse("Close all trades", profile=lenient).signal.kind == "close"


def test_options_signal():
    s = parse("V75 RISE 5 ticks stake $2").signal
    assert s.kind == "options" and s.symbol == "R_75"
    assert (s.options.contract, s.options.duration, s.options.duration_unit, s.options.stake) == ("rise", 5, "t", 2)
    s = parse("Boom 1000 FALL 1 min").signal
    assert s.symbol == "BOOM1000" and s.options.duration_unit == "m"


def test_channel_template_and_ignore():
    prof = ParserProfile(id="p", ignore_patterns=[r"\bVIP\b"], templates=[ParserTemplate(
        name="house", pattern=r"#(?P<symbol>\w+)\s+(?P<side>BUY|SELL)\s+E(?P<entry>[\d.]+)\s+S(?P<sl>[\d.]+)\s+T(?P<tp1>[\d.]+)")])
    s = parse("#GOLD BUY E2349 S2340 T2360", profile=prof).signal
    assert s.template == "house" and s.symbol == "XAUUSD" and s.sl == 2340 and s.tps == [2360]
    assert parse("Join VIP: XAUUSD BUY 2348 SL 2340 TP 2360", profile=prof).rejected.reason == "ignored_pattern"


# ---------------------------------------------------------------- signals in pieces (Gold Hunter ICT)
GH = ParserProfile(followups_without_reply=True)
ALERT = ("SIGNAL ALERT\n\nASSET :XAUUSD\nORDER TYPE: SELL XAUUSD\nPRICE @3640\nSL : 3651.00\n\nTP : 3621.00\n"
         "TP : 3613.00\nTP : Open\n\nApply Proper Money Management")


@pytest.mark.parametrize("text,side,price", [
    ("XAUUSD BUY NOW", "buy", None), ("XAUUSD SELL NOW", "sell", None), ("Gold buy now @ 3492", "buy", 3492),
    ("🔥 XAUUSD BUY 🔥", "buy", None),
])
def test_direction_only_post_waits_for_levels(text, side, price):
    s = parse(text).signal
    assert s and s.kind == "open" and s.levels_pending and (s.symbol, s.side) == ("XAUUSD", side)
    assert s.sl is None and s.tps == [] and s.entry.price == price


@pytest.mark.parametrize("text", ["Gold buy looking strong today", "GOLD SELL NOW SL 3651", "XAUUSD BUY 3490 3480"])
def test_not_a_direction_only_post(text):
    r = parse(text)
    assert not (r.signal and r.signal.levels_pending)


def test_alert_with_open_tp_is_a_runner():
    s = parse(ALERT).signal
    assert (s.side, s.entry.price, s.sl, s.tps, s.runner) == ("sell", 3640, 3651, [3621, 3613], True)
    assert not s.levels_pending


@pytest.mark.parametrize("text,frac,be,plus", [
    ("+55pips running now ✅\n\nScalpers, lock in half your profits and shift to BE+ as we head toward our first "
     "checkpoint.", 0.5, True, True),
    ("take 50% now", 0.5, False, False),
    ("Book 30% and move SL to entry", 0.3, True, False),
    ("secure partials, risk free now", 0.5, True, False),
    ("Close your runners now, well done fam", 1.0, False, False),
])
def test_profit_taking_words(text, frac, be, plus):
    s = parse(text, profile=GH).signal
    assert s and s.kind == "close"
    assert (s.close_fraction, s.move_sl_to_entry, s.be_plus) == (frac, be, plus)


@pytest.mark.parametrize("text,plus", [("shift to BE+", True), ("Set BE", False), ("move SL to entry", False),
                                       ("SL to BE+ now", True)])
def test_breakeven_words(text, plus):
    s = parse(text, profile=GH).signal
    assert s and s.kind == "modify" and s.move_sl_to_entry and s.be_plus == plus


def test_without_reply_needs_the_channel_flag():
    assert parse("lock in half your profits").rejected.reason.startswith("low_confidence")
    assert parse("lock in half your profits", reply=1).signal.close_fraction == 0.5


def test_channel_words_and_pip_size():
    prof = ParserProfile(followups_without_reply=True, partial_words=["pay yourself"],
                         breakeven_words=["protect the trade"], close_words=["we're out"], pip_sizes={"XAUUSD": 1.0})
    s = parse("Pay yourself and protect the trade", profile=prof).signal
    assert (s.kind, s.close_fraction, s.move_sl_to_entry) == ("close", 0.5, True)
    assert parse("We're out 🙌", profile=prof).signal.close_fraction == 1.0
    s = parse("GOLD BUY 3492 SL 9 pips TP 19 pips", profile=prof).signal  # this channel's pip is $1
    assert (s.sl, s.tps, s.pip) == (3483, [3511], 1.0)


def test_profile_from_php_with_empty_lists():
    """Laravel stores an empty map as [] and empty word boxes as null; neither may stop the engine."""
    p = ParserProfile.model_validate({"pip_sizes": [], "partial_words": None, "followups_without_reply": True})
    assert p.pip_sizes == {} and p.partial_words == [] and p.followups_without_reply


@pytest.mark.parametrize("text,kind", [
    ("Close all trades now", "close"), ("Close the trade", "close"), ("EXIT NOW", "close"),
    ("TP2 smashed ✅ +360pips 🔥\nClose your runners now, well done fam", "close"),
    ("✅ Price is already below 3759.5, so the NOW trades close at once.", None),  # commentary, not an order
    ("We close at TP2 today", None),
])
def test_close_needs_an_instruction(text, kind):
    r = parse(text, profile=ParserProfile(followups_without_reply=True))
    assert (r.signal.kind if r.signal else None) == kind


# ---------------------------------------------------------------- real-world corpus (competitor failure modes)
@pytest.mark.parametrize("text,exp", [
    ("XAUUSD SELL 3760\nSL-3768\nTP-3752\nTP-3745", ("open", "sell", 3768, [3752, 3745])),      # SL glued to a dash
    ("GOLD BUY NOW @3755\nSl :3748\nTp :3762", ("open", "buy", 3748, [3762])),                  # odd casing/colons
    ("Buy gold 3748-3741\nSL 3735\nTP 3755\nTP 3762", ("open", "buy", 3735, [3755, 3762])),     # entry zone
    ("#XAUUSD 🟢 BUY\nEntry: 3755.5\nStop Loss: 3749.5\nTake Profit 1: 3760\nTake Profit 2: 3765\nTake Profit 3: 3775",
     ("open", "buy", 3749.5, [3760, 3765, 3775])),
    ("XAU/USD Long 3755 | SL 3747 | TP1 3760 TP2 3766", ("open", "buy", 3747, [3760, 3766])),
    ("GOLD SELL 3761/3764\nSL 3770\nTP 3755/3750/3740", ("open", "sell", 3770, [3755, 3750, 3740])),
    ("XAUUSD SELL NOW\nPrice: 3761\nSL: 3769\nTP1: 3755\nTP2: 3748\nTP3: OPEN", ("open", "sell", 3769, [3755, 3748])),
    ("XAUUSD BUY 3755\nSL : 374=38\nTP 3762", None),          # garbled stop: never guess one
    ("XAUUSD BUY 3755\nSL 3762\nTP 3770", None),             # SL on the wrong side
    ("🔥🔥 Another 500 pips this week! Join VIP now, link in bio 🔥🔥", None),
    ("Gold analysis: we may see a buy from 3740 if price holds, wait for confirmation", None),
    ("Good morning traders, markets open soon. Move carefully today.", None),
    ("Results this week: 12 wins 2 losses. SL hit on Tuesday.", None),
    ("TP1 hit ✅ move SL to entry", ("modify",)),
    ("Move SL to 3752", ("sl", 3752)),
    ("SL to 3752 now", ("sl", 3752)),
    ("Close 30% now", ("part", 0.3)),
    ("Close half and let the rest run", ("part", 0.5)),
    ("Exit now", ("close",)),
    ("Hold, don't close yet", None),
])
def test_real_world_corpus(text, exp):
    s = parse(text, profile=ParserProfile(followups_without_reply=True)).signal
    if exp is None:
        assert s is None or s.kind not in ("open", "close"), s
        return
    if exp[0] == "open":
        assert (s.kind, s.side, s.sl, list(s.tps)) == exp and s.symbol == "XAUUSD"
    elif exp[0] == "sl":
        assert s.kind == "modify" and s.new_sl == exp[1]
    elif exp[0] == "part":
        assert s.kind == "close" and s.close_fraction == exp[1]
    else:
        assert s.kind == exp[0]


@pytest.mark.parametrize("text,cancel", [
    ("Cancel the pending order", True), ("Delete buy limit", True), ("Signal cancelled, setup invalid", True),
    ("Pending orders cancelled", True), ("Remove the limit orders", True),
    ("Move stop loss to entry", False), ("Close all now", False),
])
def test_cancel_pending(text, cancel):
    sig = parse(text, reply=10).signal
    assert sig is not None and sig.cancel_pending is cancel


def test_limit_signal_still_opens():
    sig = parse("XAUUSD BUY LIMIT 3510\nSL 3500\nTP1 3530\nTP2 3540").signal
    assert sig.kind == "open" and sig.entry.type == "limit" and not sig.cancel_pending


@pytest.mark.parametrize("text,kind,side,lots", [
    ("SEL GOLD NOW", "open", "sell", None), ("SLL GOLD NOW USE 0.02", "open", "sell", 0.02),
    ("SELL NOW GOLD USE 0.05", "open", "sell", 0.05), ("Sell gold now", "open", "sell", None),
    ("PROFITS", "close", None, None), ("PROFITA", "close", None, None), ("CLOSE THE PROFITA", "close", None, None),
    ("CLOSE ALL PROFITS", "close", None, None), ("SET SL BE AND HOLD", "modify", None, None),
])
def test_trial_channel_posts(text, kind, side, lots):
    sig = parse(text, profile=ParserProfile(followups_without_reply=True)).signal
    assert (sig.kind, sig.side, sig.lots) == (kind, side, lots)


@pytest.mark.parametrize("text,prof,every", [
    ("CLOSE ALL PROFIT POSITIONS", True, True), ("Close all positions in profit", True, True),
    ("CLOSE ALL TRADES", False, True), ("CLOSE ALL PROFITS", False, True), ("CLOSE 50%", False, False),
])
def test_close_profit_positions(text, prof, every):
    sig = parse(text, profile=ParserProfile(followups_without_reply=True)).signal
    assert (sig.kind, sig.profit_only, sig.all_signals) == ("close", prof, every)
    assert parse(text, reply=5).signal.all_signals is False  # a reply closes only that signal


# ----- trader corpus (Dec 2026): formats a signal provider posts that the parser used to miss
@pytest.mark.parametrize("text,symbol,side,etype,price,sl,tps", [
    ("XAUUSD 2650 BUY\nSL 2640\nTP 2665", "XAUUSD", "buy", "market", 2650, 2640, [2665]),
    ("SELL GOLD CMP 2661\nSL 2668\nTP 2655, 2650, 2640", "XAUUSD", "sell", "market", 2661, 2668, [2655, 2650, 2640]),
    ("SELL GOLD NOW 2660\nSL 2667\nTP 2650", "XAUUSD", "sell", "market", 2660, 2667, [2650]),
    ("BUY GOLD LIMIT 2640\nSL 2632\nTP 2650", "XAUUSD", "buy", "limit", 2640, 2632, [2650]),
    ("Buy gold around 2650\nSL 2643\nTP 2660", "XAUUSD", "buy", "market", 2650, 2643, [2660]),
    ("USOIL SELL 71.20 SL 71.90 TP 70.50 TP 69.80", "USOIL", "sell", "market", 71.2, 71.9, [70.5, 69.8]),
    ("GER40 SELL 19850 SL 19920 TP 19750", "GER40", "sell", "market", 19850, 19920, [19750]),
    ("EURAUD BUY 1.6450 SL 1.6400 TP 1.6550", "EURAUD", "buy", "market", 1.645, 1.64, [1.655]),
])
def test_trader_corpus_opens(text, symbol, side, etype, price, sl, tps):
    s = parse(text).signal
    assert s and (s.symbol, s.side, s.entry.type) == (symbol, side, etype)
    assert s.entry.price == pytest.approx(price) and s.sl == pytest.approx(sl) and s.tps == pytest.approx(tps)


def test_change_numbered_tp():
    assert parse("Change TP3 to 2680", reply=9).signal.new_tp == 2680
    assert parse("Set TP 2680", reply=9).signal.new_tp == 2680


def test_followup_naming_the_market_needs_no_reply():
    s = parse("Close all gold trades now").signal
    assert s and s.kind == "close" and s.symbol == "XAUUSD"
    assert parse("Move SL to breakeven guys").signal is None  # which trade? still needs a reply or the flag
