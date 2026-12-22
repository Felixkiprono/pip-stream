"""Wording taken from a real gold channel's history that used to be missed or misread."""
import pytest

from pipstream.common.events import SignalSource
from pipstream.services.parser.engine import SignalParser, SymbolCatalog
from pipstream.services.risk_engine import strategy

P = SignalParser(SymbolCatalog.load())


def read(text, reply=1):
    return P.parse(text, channel_id="c", source=SignalSource(message_id=2, reply_to_id=reply))


def alert(order="SELL XAUUSD", price="@4126", sl="4133", tps=("4111", "4100")):
    return f"SIGNAL ALERT\nASSET :XAUUSD\nORDER TYPE: {order}\nPRICE {price}\nSL : {sl}\n" + "\n".join(f"TP : {t}" for t in tps)


@pytest.mark.parametrize("text", ["Cutloss ledgers", "Cut loss ledgers broke my sellzone", "Just close ledgers", "Cloe now",
                                  "This setup failed ledgers", "Close now ledgers"])
def test_exits(text):
    s = read(text).signal
    assert s.kind == "close" and s.close_fraction == 1.0


def test_cutloss_without_a_reply_only_when_short():
    assert read("Cutloss ledgers", reply=None).signal
    assert read("Cut loss is part of trading, every professional takes one now and then, so stay calm fam", reply=None).signal is None


@pytest.mark.parametrize("text", ["If price breaks the zone close now", "Once price breaks 4120 close now",
                                  "If you're too impatient you can close now"])
def test_plans_for_later_are_not_orders(text):
    assert read(text).rejected.reason == "conditional_close"


def test_still_an_order():
    assert read("If you're still in this trade, close now").signal.kind == "close"


@pytest.mark.parametrize("text", ["Secure your partials", "Scalpers can secure their half profit and move with BE+",
                                  "secure 50% profit and adjust your SL accordingly", "lock in half your profits",
                                  "Close another half", "close the remaining half"])
def test_bank_half(text):
    assert read(text).signal.close_fraction == 0.5


@pytest.mark.parametrize("text,sl,tp", [("Adjust your SL Ledgers to 4120", 4120, None), ("Stops loss is 4120 and not 4210", 4120, None),
                                        ("Adjust your TP1 to 4120.5", None, 4120.5), ("Move SL to 4120", 4120, None),
                                        ("Adjust your TP1 to be 4142 Ledgers and tp2@ 4150.00", None, 4142)])
def test_levels_in_a_sentence(text, sl, tp):
    s = read(text).signal
    assert (s.new_sl, s.new_tp) == (sl, tp)


@pytest.mark.parametrize("sl", ["4233", "4233.483", "4750"])
def test_typo_stop_is_refused(sl):
    assert "sl_too_far" in read(alert(sl=sl)).rejected.reason


@pytest.mark.parametrize("text", [alert(sl="4146"), alert(sl="4138", tps=("4120",)),
                                  "EURUSD SELL 1.0850\nSL 1.1000\nTP 1.0500", "BTCUSD BUY 90000\nSL 87000\nTP 94000"])
def test_wide_but_real_stops_are_kept(text):
    assert read(text, None).signal.kind == "open"


def test_orders_and_zones():
    s = read(alert("SELL LIMIT XAUUSD", "@4065-4068", "4074", ("4033",)), None).signal
    assert (s.entry.type, s.entry.price) == ("limit", 4065)
    s = read(alert("BUY XAUUSD", "(3230-3233)", "3224", ("3245",)), None).signal
    assert s.entry.reference_price() == 3231.5
    assert read("XAUUSD BUY NOW AGAIN", None).signal.levels_pending


def test_entry_order():
    s = read(alert(), None).signal
    assert strategy.entry_order(s, {}, 4123.0, 0.1) == ("limit", 4126)
    assert strategy.entry_order(s, {}, 4125.8, 0.1) == ("market", None)   # 2 pips away: there already
    assert strategy.entry_order(s, {}, 4129.0, 0.1) == ("market", None)   # better than asked
    assert strategy.entry_order(s, {}, None, 0.1) == ("limit", 4126)
