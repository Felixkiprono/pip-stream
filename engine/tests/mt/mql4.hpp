#pragma once
#include "common.hpp"
const bool NEW_TICKET = true;
enum { OP_BUY, OP_SELL, OP_BUYLIMIT, OP_SELLLIMIT, OP_BUYSTOP, OP_SELLSTOP };
enum { SELECT_BY_POS, SELECT_BY_TICKET, MODE_TRADES = 0, MODE_HISTORY = 1 };
enum { MODE_POINT = 11, MODE_DIGITS, MODE_BID, MODE_ASK, MODE_LOTSTEP, MODE_MINLOT, MODE_MAXLOT, MODE_LOTSIZE, MODE_TICKSIZE, MODE_TICKVALUE };
inline S StringTrimLeft(S s) { s.erase(0, s.find_first_not_of(" \t\r\n")); return s; }
inline S StringTrimRight(S s) { s.erase(s.find_last_not_of(" \t\r\n") + 1); return s; }
#define Point (sym(S("XAUUSDm"))->point())   /* the chart's symbol: customers put the EA on a gold chart */
inline double MarketInfo(const S& n, int p) {
   Sym* s = sym(n); if (!s) return 0;
   switch (p) { case MODE_BID: return s->bid; case MODE_ASK: return s->ask; case MODE_DIGITS: return s->digits; case MODE_POINT: case MODE_TICKSIZE: return s->point();
      case MODE_TICKVALUE: return s->point() * s->contract; case MODE_LOTSIZE: return s->contract; case MODE_MAXLOT: return 100; default: return 0.01; }
}
inline bool RefreshRates() { return true; }
inline bool IsTradeAllowed() { return g_autotrading; }
inline bool IsDemo() { return g_demo; }
inline double AccountBalance() { return g_balance; }
inline double AccountEquity() { return equity(); }
inline S AccountCurrency() { return S("USD"); }
inline int AccountNumber() { return 12345; }
inline S AccountServer() { return S("Sim-Demo"); }
inline S AccountCompany() { return S("Simulated broker"); }
inline Ord g_sel;
inline std::vector<long> live_tickets() { std::vector<long> v; for (auto& o : g_orders) if (o.live) v.push_back(o.ticket); return v; }
inline int OrdersTotal() { return (int)live_tickets().size(); }
inline std::vector<long> ended_tickets() { std::vector<long> v; for (auto& o : g_orders) if (!o.live) v.push_back(o.ticket); return v; }
inline int OrdersHistoryTotal() { return (int)ended_tickets().size(); }
inline bool OrderSelect(long i, int by, int pool = 0) { if (by == SELECT_BY_POS) { auto v = pool == MODE_HISTORY ? ended_tickets() : live_tickets(); if (i < 0 || i >= (long)v.size()) return false; i = v[i]; } Ord* o = ord(i); if (!o) return false; g_sel = *o; return true; }
inline int OrderTicket() { return (int)g_sel.ticket; }
inline S OrderSymbol() { return g_sel.symbol; }
inline int OrderType() { return g_sel.type; }
inline double OrderLots() { return g_sel.lots; }
inline double OrderOpenPrice() { return g_sel.open; }
inline double OrderClosePrice() { return g_sel.live ? out_price(g_sel) : g_sel.close; }
inline long OrderCloseTime() { return g_sel.closed_at; }
inline double OrderStopLoss() { return g_sel.sl; }
inline double OrderTakeProfit() { return g_sel.tp; }
inline double OrderProfit() { return profit(g_sel, OrderClosePrice()); }
inline double OrderSwap() { return 0; }
inline double OrderCommission() { return 0; }
inline int OrderMagicNumber() { return g_sel.magic; }
inline S OrderComment() { return g_sel.why == "sl" || g_sel.why == "tp" ? S(g_sel.comment + "[" + g_sel.why + "]") : g_sel.comment; }
inline bool blocked() { if (!g_autotrading) { g_error = 4109; return true; } if (g_busy > 0) { g_busy--; g_error = 146; return true; } return false; }
inline int OrderSend(const S& n, int type, double lots, double at, int, double sl, double tp, const S& comment, int magic, long, int) {
   if (blocked()) return -1;
   Sym* s = sym(n);
   if (lots < 0.01 - 1e-9) { g_error = 131; return -1; }
   if ((type == T_BUYLIMIT && at >= s->ask) || (type == T_SELLLIMIT && at <= s->bid) || (type == T_BUYSTOP && at <= s->ask) || (type == T_SELLSTOP && at >= s->bid)) { g_error = 130; return -1; }
   if (!stops_ok(n, type, at, sl, tp)) { g_error = 130; return -1; }
   g_orders.push_back({g_next++, n, type, lots, at, sl, tp, 0, true, comment, S(""), magic});
   return (int)g_orders.back().ticket;
}
inline bool OrderModify(long t, double, double sl, double tp, long, int) {
   if (blocked()) return false;
   Ord* o = ord(t);
   if (!o || !o->live) { g_error = 4108; return false; }
   if (fabs(o->sl - sl) < 1e-9 && fabs(o->tp - tp) < 1e-9) { g_error = 1; return false; }
   if (!stops_ok(o->symbol, o->type, o->open, sl, tp)) { g_error = 130; return false; }
   o->sl = sl; o->tp = tp; return true;
}
inline bool OrderDelete(long t) { if (blocked()) return false; Ord* o = ord(t); if (!o || !o->live || o->type <= T_SELL) { g_error = 4108; return false; } finish(*o, 0, "deleted"); return true; }
inline bool OrderClose(long t, double lots, double, int, int) { if (blocked()) return false; Ord* o = ord(t); if (!o || !o->live) { g_error = 4108; return false; } close_part(t, lots, "ea", true); return true; }
