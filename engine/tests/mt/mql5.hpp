#pragma once
#include "common.hpp"
const bool NEW_TICKET = false;
enum ENUM_ORDER_TYPE_FILLING { ORDER_FILLING_FOK, ORDER_FILLING_IOC, ORDER_FILLING_RETURN };
enum { ORDER_TYPE_BUY, ORDER_TYPE_SELL, ORDER_TYPE_BUY_LIMIT, ORDER_TYPE_SELL_LIMIT, ORDER_TYPE_BUY_STOP, ORDER_TYPE_SELL_STOP, ORDER_TIME_GTC = 0 };
enum { POSITION_TYPE_BUY, POSITION_TYPE_SELL };
enum { ACCOUNT_TRADE_MODE, ACCOUNT_LOGIN, ACCOUNT_TRADE_MODE_DEMO = 0, ACCOUNT_TRADE_MODE_CONTEST, ACCOUNT_TRADE_MODE_REAL };
enum { ACCOUNT_BALANCE, ACCOUNT_EQUITY, ACCOUNT_CURRENCY, ACCOUNT_SERVER, ACCOUNT_COMPANY, MQL_TRADE_ALLOWED = 0 };
enum { TRADE_RETCODE_REQUOTE = 10004, TRADE_RETCODE_REJECT = 10006, TRADE_RETCODE_PLACED = 10008, TRADE_RETCODE_DONE = 10009, TRADE_RETCODE_DONE_PARTIAL,
       TRADE_RETCODE_INVALID_VOLUME = 10014, TRADE_RETCODE_INVALID_PRICE, TRADE_RETCODE_INVALID_STOPS, TRADE_RETCODE_PRICE_CHANGED = 10020, TRADE_RETCODE_PRICE_OFF,
       TRADE_RETCODE_NO_CHANGES = 10025, TRADE_RETCODE_CLIENT_DISABLES_AT = 10027, TRADE_RETCODE_INVALID_FILL = 10030 };
enum { P_SYMBOL, P_TYPE, P_LOTS, P_OPEN, P_SL, P_TP, P_PROFIT, P_MAGIC };
enum { POSITION_SYMBOL, POSITION_TYPE, POSITION_VOLUME, POSITION_PRICE_OPEN, POSITION_SL, POSITION_TP, POSITION_PROFIT, POSITION_MAGIC };
enum { ORDER_SYMBOL, ORDER_TYPE, ORDER_VOLUME_CURRENT, ORDER_PRICE_OPEN, ORDER_SL, ORDER_TP, ORDER_PROFIT_, ORDER_MAGIC };
enum { DEAL_ENTRY, DEAL_POSITION_ID, DEAL_MAGIC, DEAL_REASON, DEAL_PROFIT, DEAL_SWAP, DEAL_COMMISSION, DEAL_PRICE };
enum { DEAL_ENTRY_IN, DEAL_ENTRY_OUT, DEAL_REASON_SL = 4, DEAL_REASON_TP = 5 };

inline int StringTrimLeft(S& s) { s.erase(0, s.find_first_not_of(" \t\r\n")); return 0; }
inline int StringTrimRight(S& s) { s.erase(s.find_last_not_of(" \t\r\n") + 1); return 0; }
inline Ord g_pos, g_ord;
inline std::vector<long> open_tickets(bool waiting) { std::vector<long> v; for (auto& o : g_orders) if (o.live && (o.type > T_SELL) == waiting) v.push_back(o.ticket); return v; }
inline double field(const Ord& o, int p) { switch (p) { case P_LOTS: return o.lots; case P_OPEN: return o.open; case P_SL: return o.sl; case P_TP: return o.tp; case P_PROFIT: return profit(o, out_price(o)); } return 0; }
inline int PositionsTotal() { return (int)open_tickets(false).size(); }
inline bool PositionSelectByTicket(ulong t) { Ord* o = ord(t); if (!o || !o->live || o->type > T_SELL) return false; g_pos = *o; return true; }
inline ulong PositionGetTicket(int i) { auto v = open_tickets(false); return PositionSelectByTicket(v[i]) ? v[i] : 0; }
inline S PositionGetString(int) { return g_pos.symbol; }
inline double PositionGetDouble(int p) { return field(g_pos, p); }
inline long PositionGetInteger(int p) { return p == P_TYPE ? g_pos.type : g_pos.magic; }
inline int OrdersTotal() { return (int)open_tickets(true).size(); }
inline bool OrderSelect(ulong t) { Ord* o = ord(t); if (!o || !o->live || o->type <= T_SELL) return false; g_ord = *o; return true; }
inline ulong OrderGetTicket(int i) { auto v = open_tickets(true); return OrderSelect(v[i]) ? v[i] : 0; }
inline S OrderGetString(int) { return g_ord.symbol; }
inline double OrderGetDouble(int p) { return field(g_ord, p); }
inline long OrderGetInteger(int p) { return p == P_TYPE ? g_ord.type : g_ord.magic; }

inline std::vector<Deal> g_hist;
inline bool HistorySelect(long, long) { g_hist = g_deals; return true; }
inline bool HistorySelectByPosition(ulong t) { g_hist.clear(); for (auto& d : g_deals) if (d.pos == (long)t) g_hist.push_back(d); return true; }
inline int HistoryDealsTotal() { return (int)g_hist.size(); }
inline ulong HistoryDealGetTicket(int i) { return g_hist[i].ticket; }
inline Deal& hist(ulong t) { return g_deals[t - 9001]; }
inline bool HistoryDealSelect(ulong t) { return t > 9000 && t < 9001 + g_deals.size(); }
inline long HistoryDealGetInteger(ulong t, int p) { Deal& d = hist(t); return p == DEAL_ENTRY ? !d.in : p == DEAL_POSITION_ID ? d.pos : p == DEAL_MAGIC ? d.magic : d.reason; }
inline double HistoryDealGetDouble(ulong t, int p) { Deal& d = hist(t); return p == DEAL_PROFIT ? d.profit : p == DEAL_PRICE ? d.price : 0; }

inline long AccountInfoInteger(int p) { return p == ACCOUNT_LOGIN ? 12345 : g_demo ? 0 : 2; }
inline double AccountInfoDouble(int p) { return p == ACCOUNT_BALANCE ? g_balance : equity(); }
inline S AccountInfoString(int p) { return S(p == ACCOUNT_CURRENCY ? "USD" : p == ACCOUNT_SERVER ? "Sim-Demo" : "Simulated broker"); }
inline long MQLInfoInteger(int) { return g_autotrading; }

struct CTrade {
   int magic = 0, fill = 0; uint rc = 0; ulong order = 0, last_deal = 0; double price = 0, volume = 0;
   void SetExpertMagicNumber(long m) { magic = m; }
   void SetDeviationInPoints(int) {}
   void SetAsyncMode(bool) {}
   void SetTypeFilling(int f) { fill = f; }
   void SetTypeFillingBySymbol(const S&) { fill = ORDER_FILLING_FOK; }   // this broker takes only IOC: the EA has to find out
   bool end(uint code) { rc = code; return code == TRADE_RETCODE_DONE || code == TRADE_RETCODE_PLACED; }
   bool stopped(bool market) {
      order = last_deal = 0; price = volume = 0;
      if (!g_autotrading) { rc = TRADE_RETCODE_CLIENT_DISABLES_AT; return true; }
      if (g_busy > 0) { g_busy--; rc = TRADE_RETCODE_REQUOTE; return true; }
      if (market && fill != ORDER_FILLING_IOC) { rc = TRADE_RETCODE_INVALID_FILL; return true; }
      return false;
   }
   bool send(int type, const S& n, double lots, double at, double sl, double tp, const S& c) {
      if (stopped(type <= T_SELL)) return false;
      Sym* s = sym(n);
      if (lots < 0.01 - 1e-9) return end(TRADE_RETCODE_INVALID_VOLUME);
      if (type <= T_SELL) at = type == T_BUY ? s->ask : s->bid;
      if ((type == T_BUYLIMIT && at >= s->ask) || (type == T_SELLLIMIT && at <= s->bid) || (type == T_BUYSTOP && at <= s->ask) || (type == T_SELLSTOP && at >= s->bid)) return end(TRADE_RETCODE_INVALID_PRICE);
      if (!stops_ok(n, type, at, sl, tp)) return end(TRADE_RETCODE_INVALID_STOPS);
      g_orders.push_back({g_next++, n, type, lots, at, sl, tp, 0, true, c, S(""), magic});
      order = g_orders.back().ticket; volume = lots;   // price stays 0, as at brokers with market execution
      if (type <= T_SELL) { deal(g_orders.back(), true, at, lots, ""); last_deal = g_deals.back().ticket; }
      return end(type > T_SELL ? TRADE_RETCODE_PLACED : TRADE_RETCODE_DONE);
   }
   bool Buy(double v, const S& n, double, double sl, double tp, const S& c) { return send(T_BUY, n, v, 0, sl, tp, c); }
   bool Sell(double v, const S& n, double, double sl, double tp, const S& c) { return send(T_SELL, n, v, 0, sl, tp, c); }
   bool BuyLimit(double v, double p, const S& n, double sl, double tp, int, long, const S& c) { return send(T_BUYLIMIT, n, v, p, sl, tp, c); }
   bool SellLimit(double v, double p, const S& n, double sl, double tp, int, long, const S& c) { return send(T_SELLLIMIT, n, v, p, sl, tp, c); }
   bool BuyStop(double v, double p, const S& n, double sl, double tp, int, long, const S& c) { return send(T_BUYSTOP, n, v, p, sl, tp, c); }
   bool SellStop(double v, double p, const S& n, double sl, double tp, int, long, const S& c) { return send(T_SELLSTOP, n, v, p, sl, tp, c); }
   bool PositionModify(ulong t, double sl, double tp) {
      if (stopped(false)) return false;
      Ord* o = ord(t);
      if (fabs(o->sl - sl) < 1e-9 && fabs(o->tp - tp) < 1e-9) { rc = TRADE_RETCODE_NO_CHANGES; return true; }
      if (!stops_ok(o->symbol, o->type, o->open, sl, tp)) return end(TRADE_RETCODE_INVALID_STOPS);
      o->sl = sl; o->tp = tp; return end(TRADE_RETCODE_DONE);
   }
   bool PositionClosePartial(ulong t, double v) {
      if (stopped(true)) return false;
      price = out_price(*ord(t)); volume = v; close_part(t, v, "ea", false); last_deal = g_deals.back().ticket;
      return end(TRADE_RETCODE_DONE);
   }
   bool PositionClose(ulong t) { return PositionClosePartial(t, ord(t)->lots); }
   bool OrderDelete(ulong t) { if (stopped(false)) return false; finish(*ord(t), 0, "deleted"); return end(TRADE_RETCODE_DONE); }
   uint ResultRetcode() { return rc; }
   ulong ResultOrder() { return order; }
   ulong ResultDeal() { return last_deal; }
   double ResultPrice() { return price; }
   double ResultVolume() { return volume; }
   S ResultRetcodeDescription() { return S("retcode " + std::to_string(rc)); }
};
