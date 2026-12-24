// Just enough of MQL and of a broker to run the real PipStream EA source outside MetaTrader (see terminal.py).
#pragma once
#include <algorithm>
#include <arpa/inet.h>
#include <chrono>
#include <cmath>
#include <cstdio>
#include <cstring>
#include <fstream>
#include <iostream>
#include <map>
#include <poll.h>
#include <sstream>
#include <string>
#include <sys/socket.h>
#include <type_traits>
#include <unistd.h>
#include <vector>

struct S : std::string {
   S() {}
   S(const char* c) : std::string(c) {}
   S(const std::string& s) : std::string(s) {}
   template <class T, class = std::enable_if_t<std::is_arithmetic_v<T>>> explicit S(T v) : std::string(std::to_string(v)) {}
};
inline S operator+(const S& a, const S& b) { return S(static_cast<const std::string&>(a) + static_cast<const std::string&>(b)); }
typedef S string;
typedef long datetime;
typedef unsigned int uint;
typedef unsigned long ulong;
template <class T> struct Arr : std::vector<T> {};
template <class T> int ArraySize(const Arr<T>& a) { return (int)a.size(); }
template <class T, size_t N> int ArraySize(const T (&)[N]) { return (int)N; }
template <class T> int ArrayResize(Arr<T>& a, int n) { a.resize(n); return n; }

enum { WHOLE_ARRAY = -1, CP_UTF8 = 65001, clrNONE = -1, clrGold = 1, TIME_SECONDS = 4, INIT_SUCCEEDED = 0, INIT_PARAMETERS_INCORRECT = 32767 };
enum { FILE_READ = 1, FILE_WRITE = 2, FILE_TXT = 4, FILE_ANSI = 8, INVALID_HANDLE = -1 };
enum { OBJ_LABEL, OBJPROP_CORNER, CORNER_LEFT_UPPER, OBJPROP_XDISTANCE, OBJPROP_YDISTANCE, OBJPROP_FONTSIZE, OBJPROP_FONT, OBJPROP_COLOR, OBJPROP_SELECTABLE, OBJPROP_TEXT };
enum { SYMBOL_BID, SYMBOL_ASK, SYMBOL_DIGITS, SYMBOL_POINT, SYMBOL_TRADE_TICK_SIZE, SYMBOL_TRADE_TICK_VALUE, SYMBOL_TRADE_CONTRACT_SIZE, SYMBOL_VOLUME_MIN, SYMBOL_VOLUME_MAX, SYMBOL_VOLUME_STEP };
enum { TERMINAL_TRADE_ALLOWED, TERMINAL_CONNECTED };

// ---------------------------------------------------------------- strings
inline int StringLen(const S& s) { return (int)s.size(); }
inline int StringFind(const S& s, const S& w, int from = 0) { auto p = s.find(w, from); return p == std::string::npos ? -1 : (int)p; }
inline S StringSubstr(const S& s, int a, int n = -1) { return a >= (int)s.size() ? S("") : S(s.substr(a, n < 0 ? std::string::npos : n)); }
inline int StringGetCharacter(const S& s, int i) { return s[i]; }
inline void StringToUpper(S& s) { for (auto& c : s) c = (char)toupper(c); }
inline int StringReplace(S& s, const S& a, const S& b) { size_t p = 0; int n = 0; while ((p = s.find(a, p)) != std::string::npos) { s.replace(p, a.size(), b); p += b.size(); n++; } return n; }
inline int StringSplit(const S& s, char sep, Arr<S>& out) { out.clear(); std::string x; for (char c : s) { if (c == sep) { out.push_back(S(x)); x.clear(); } else x += c; } out.push_back(S(x)); return (int)out.size(); }
inline double StringToDouble(const S& s) { return atof(s.c_str()); }
inline long StringToInteger(const S& s) { return atol(s.c_str()); }
inline S IntegerToString(long v) { return S(std::to_string(v)); }
inline S DoubleToString(double v, int d = 8) { char b[64]; snprintf(b, 64, "%.*f", d, v); return S(b); }
inline double NormalizeDouble(double v, int d) { double p = pow(10, d); return round(v * p) / p; }
inline int StringToCharArray(const S& s, Arr<char>& a, int = 0, int = -1, int = 0) { a.assign(s.begin(), s.end()); a.push_back(0); return (int)a.size(); }
inline S CharArrayToString(const Arr<char>& a, int = 0, int = -1, int = 0) { return S(std::string(a.begin(), a.end())); }
inline double MathAbs(double v) { return fabs(v); }
inline double MathMax(double a, double b) { return a > b ? a : b; }
inline double MathFloor(double v) { return floor(v); }

// ---------------------------------------------------------------- terminal
inline long now_ms() { return std::chrono::duration_cast<std::chrono::milliseconds>(std::chrono::system_clock::now().time_since_epoch()).count(); }
inline long TimeLocal() { return now_ms() / 1000; }
inline S TimeToString(long t, int = 0) { return S(std::to_string(t)); }
inline void Sleep(int ms) { usleep(ms * 1000); }
inline long ChartID() { return 1; }
inline void ChartRedraw(long) {}
template <class... A> void Alert(A...) {}
inline bool EventSetMillisecondTimer(int) { return true; }
inline void EventKillTimer() {}
template <class... A> bool ObjectCreate(A...) { return true; }
template <class... A> bool ObjectDelete(A...) { return true; }
template <class... A> int ObjectFind(A...) { return -1; }
template <class... A> bool ObjectSetInteger(A...) { return true; }
template <class... A> bool ObjectSetString(A...) { return true; }
inline S g_comment;
inline void Comment(const S& s) { g_comment = s; }
inline std::map<std::string, double> g_vars;
inline bool GlobalVariableCheck(const S& n) { return g_vars.count(n); }
inline double GlobalVariableGet(const S& n) { return g_vars[n]; }
inline long GlobalVariableSet(const S& n, double v) { g_vars[n] = v; return 1; }
inline bool GlobalVariableSetOnCondition(const S& n, double v, double was) { if (g_vars[n] != was) return false; g_vars[n] = v; return true; }
inline std::map<int, std::pair<std::string, std::string>> g_files;
inline bool FileIsExist(const S& n) { return std::ifstream(n.c_str()).good(); }
inline bool FileDelete(const S& n) { return unlink(n.c_str()) == 0; }
inline int FileOpen(const S& n, int mode) { if ((mode & FILE_READ) && !FileIsExist(n)) return -1; int h = (int)g_files.size() + 1; g_files[h].first = n; if (mode & FILE_WRITE) std::ofstream(n.c_str()); return h; }
inline S FileReadString(int h) { std::ifstream f(g_files[h].first); std::string l; std::getline(f, l); return S(l); }
inline void FileWriteString(int h, const S& s) { std::ofstream(g_files[h].first) << s; }
inline void FileClose(int) {}
inline int g_error = 0;
inline void ResetLastError() { g_error = 0; }
inline int GetLastError() { return g_error; }
inline int g_drop = 0;   // the next answers of the web app get lost on the way back

inline int WebRequest(const S&, const S& url, const S& headers, int timeout, const Arr<char>& data, Arr<char>& reply, S&) {
   std::string u = url.substr(7);
   size_t sl = u.find('/'), co = u.find(':');
   sockaddr_in a{}; a.sin_family = AF_INET; a.sin_port = htons(atoi(u.substr(co + 1, sl - co - 1).c_str()));
   inet_pton(AF_INET, u.substr(0, co).c_str(), &a.sin_addr);
   int s = socket(AF_INET, SOCK_STREAM, 0);
   timeval tv{timeout / 1000, 0}; setsockopt(s, SOL_SOCKET, SO_RCVTIMEO, &tv, sizeof tv);
   if (connect(s, (sockaddr*)&a, sizeof a)) { close(s); g_error = 5203; return -1; }
   std::string q = "POST " + u.substr(sl) + " HTTP/1.1\r\nHost: " + u.substr(0, sl) + "\r\nConnection: close\r\n" + headers +
                   "Content-Length: " + std::to_string(data.size()) + "\r\n\r\n" + std::string(data.begin(), data.end());
   send(s, q.data(), q.size(), MSG_NOSIGNAL);
   std::string r; char b[65536]; ssize_t n;
   while ((n = recv(s, b, sizeof b, 0)) > 0) r.append(b, n);
   close(s);
   if (g_drop > 0) { g_drop--; g_error = 5203; return -1; }
   size_t h = r.find("\r\n\r\n");
   if (h == std::string::npos) { g_error = 5203; return -1; }
   std::string body = r.substr(h + 4);
   if (r.substr(0, h).find("chunked") != std::string::npos) { std::string o; size_t p = 0; for (;;) { size_t e = body.find("\r\n", p); if (e == std::string::npos) break; long k = strtol(body.c_str() + p, 0, 16); if (!k) break; o += body.substr(e + 2, k); p = e + 4 + k; } body = o; }
   reply.assign(body.begin(), body.end());
   return atoi(r.c_str() + 9);
}

// ---------------------------------------------------------------- broker
struct Sym { std::string name; int digits; double contract, bid, ask; int stop_level; double point() const { return pow(10, -digits); } };
inline std::vector<Sym> g_syms = {{"EURUSDm", 5, 100000, 1.0850, 1.0851, 0}, {"GBPUSDm", 5, 100000, 1.2700, 1.2701, 0}, {"XAUUSDm", 2, 100, 4100.0, 4100.3, 0}};
inline Sym* sym(const S& n) { for (auto& s : g_syms) if (s.name == n) return &s; return nullptr; }
enum { T_BUY, T_SELL, T_BUYLIMIT, T_SELLLIMIT, T_BUYSTOP, T_SELLSTOP };
struct Ord { long ticket; S symbol; int type; double lots, open, sl, tp, close; bool live; S comment, why; int magic; long closed_at = 0; };
inline std::vector<Ord> g_orders;
struct Deal { long ticket, pos; bool in; int magic, reason; double price, profit; };
inline std::vector<Deal> g_deals;   // MT5's history
inline long g_next = 7001;
inline double g_balance = 10000;
inline int g_busy = 0;            // the next orders get "server is busy"
inline int g_refuse_stops = 0;    // the next SL/TP changes are refused
inline bool g_demo = true, g_autotrading = true, g_connected = true;
inline Ord* ord(long t) { for (auto& o : g_orders) if (o.ticket == t) return &o; return nullptr; }
inline bool is_buy(int t) { return t % 2 == 0; }
inline double out_price(const Ord& o) { Sym* s = sym(o.symbol); return is_buy(o.type) ? s->bid : s->ask; }
inline double profit(const Ord& o, double at) { return o.type > T_SELL ? 0 : (at - o.open) * (is_buy(o.type) ? 1 : -1) * o.lots * sym(o.symbol)->contract; }
/** Would the broker take these stops? Measured from the closing price, or a waiting order's own price. */
inline bool stops_ok(const S& name, int type, double open, double sl, double tp) {
   if (g_refuse_stops > 0 && (sl > 0 || tp > 0)) { g_refuse_stops--; return false; }
   Sym* s = sym(name); double d = s->stop_level * s->point(), sg = is_buy(type) ? 1 : -1;
   double ref = type > T_SELL ? open : (is_buy(type) ? s->bid : s->ask);
   return !(sl > 0 && (ref - sl) * sg < std::max(d, s->point()) - 1e-9) && !(tp > 0 && (tp - ref) * sg < std::max(d, s->point()) - 1e-9);
}
inline void deal(const Ord& o, bool in, double at, double lots, const std::string& why) {
   g_deals.push_back({(long)g_deals.size() + 9001, o.ticket, in, in || why != "hand" ? o.magic : 0, why == "sl" ? 4 : why == "tp" ? 5 : why == "hand" ? 0 : 3, at, in ? 0 : profit(o, at) * lots / o.lots});
}
inline void finish(Ord& o, double at, const char* why) { if (o.type <= T_SELL) { g_balance += profit(o, at); deal(o, false, at, o.lots, why); } o.live = false; o.closed_at = TimeLocal(); o.close = at; o.why = why; }
inline void tick(Sym& s) {
   for (auto& o : g_orders) {
      if (!o.live || o.symbol != s.name) continue;
      bool f = o.type == T_BUYLIMIT ? s.ask <= o.open : o.type == T_SELLLIMIT ? s.bid >= o.open : o.type == T_BUYSTOP ? s.ask >= o.open : o.type == T_SELLSTOP ? s.bid <= o.open : false;
      if (f) { o.type = is_buy(o.type) ? T_BUY : T_SELL; deal(o, true, o.open, o.lots, ""); }
      if (o.type > T_SELL) continue;
      double at = out_price(o), sg = is_buy(o.type) ? 1 : -1;
      if (o.sl > 0 && (at - o.sl) * sg <= 1e-9) finish(o, o.sl, "sl");
      else if (o.tp > 0 && (at - o.tp) * sg >= -1e-9) finish(o, o.tp, "tp");
   }
}
/** Close all or some of a trade. MT4 gives the rest a new ticket ("from #old"); MT5 keeps the ticket. */
inline void close_part(long t, double lots, const char* why, bool new_ticket) {
   Ord* o = ord(t); double left = o->lots - lots;
   if (left > 1e-9 && !new_ticket) { g_balance += profit(*o, out_price(*o)) * lots / o->lots; deal(*o, false, out_price(*o), lots, why); o->lots = left; return; }
   Ord rest = *o; o->lots = lots; finish(*o, out_price(*o), why);
   if (left > 1e-9) { rest.ticket = g_next++; rest.lots = left; rest.comment = S("from #" + std::to_string(t)); g_orders.push_back(rest); }
}
inline long TimeCurrent() { return TimeLocal(); }
inline int SymbolsTotal(bool) { return (int)g_syms.size(); }
inline S SymbolName(int i, bool) { return S(g_syms[i].name); }
inline bool SymbolSelect(const S& n, bool) { return sym(n) != nullptr; }
inline double SymbolInfoDouble(const S& n, int p) {
   Sym* s = sym(n); if (!s) return 0;
   switch (p) { case SYMBOL_BID: return s->bid; case SYMBOL_ASK: return s->ask; case SYMBOL_POINT: case SYMBOL_TRADE_TICK_SIZE: return s->point();
      case SYMBOL_TRADE_TICK_VALUE: return s->point() * s->contract; case SYMBOL_TRADE_CONTRACT_SIZE: return s->contract; case SYMBOL_VOLUME_MAX: return 100; default: return 0.01; }
}
inline long SymbolInfoInteger(const S& n, int) { Sym* s = sym(n); return s ? s->digits : 0; }
inline long TerminalInfoInteger(int p) { return p == TERMINAL_CONNECTED ? g_connected : g_autotrading; }
inline double equity() { double e = g_balance; for (auto& o : g_orders) if (o.live) e += profit(o, out_price(o)); return e; }

int OnInit(); void OnTimer();
extern const bool NEW_TICKET;
/** The test drives the terminal over stdin; between commands the EA's timer runs as in MetaTrader. */
inline int run_terminal(int poll_ms) {
   OnInit();
   bool on = true; long next = now_ms() + poll_ms;
   for (;;) {
      pollfd p{0, POLLIN, 0};
      long wait = std::max(0L, next - now_ms());
      if (std::cin.rdbuf()->in_avail() <= 0 && poll(&p, 1, (int)wait) == 0) { if (on) OnTimer(); next = now_ms() + poll_ms; continue; }
      std::string l; if (!std::getline(std::cin, l)) return 0;
      std::istringstream in(l); std::string c, n; in >> c;
      if (c == "quote") { double b, a; in >> n >> b >> a; Sym* s = sym(S(n)); s->bid = b; s->ask = a; tick(*s); }
      else if (c == "level") { int v; in >> n >> v; sym(S(n))->stop_level = v; }
      else if (c == "close") { long t; double v = 0; in >> t >> v; close_part(t, v > 0 ? v : ord(t)->lots, "hand", NEW_TICKET); }
      else if (c == "hand") { double v; in >> n >> v; g_orders.push_back({g_next++, S(n), T_BUY, v, sym(S(n))->ask, 0, 0, 0, true, S("mine"), S(""), 0}); }
      else if (c == "busy") in >> g_busy;
      else if (c == "stops") in >> g_refuse_stops;
      else if (c == "drop") in >> g_drop;
      else if (c == "power") in >> on;
      else if (c == "demo") in >> g_demo;
      std::cout << "{\"balance\":" << g_balance << ",\"comment\":\"" << S(g_comment.substr(0, g_comment.find('\n'))) << "\",\"orders\":[";
      bool f = true; char b[400];
      for (auto& o : g_orders) { snprintf(b, 400, "%s{\"ticket\":%ld,\"symbol\":\"%s\",\"type\":%d,\"lots\":%.2f,\"open\":%.5f,\"sl\":%.5f,\"tp\":%.5f,\"close\":%.5f,\"live\":%s,\"why\":\"%s\",\"magic\":%d,\"comment\":\"%s\"}", f ? "" : ",", o.ticket, o.symbol.c_str(), o.type, o.lots, o.open, o.sl, o.tp, o.close, o.live ? "true" : "false", o.why.c_str(), o.magic, o.comment.c_str()); std::cout << b; f = false; }
      std::cout << "],\"quotes\":{"; f = true;
      for (auto& s : g_syms) { std::cout << (f ? "" : ",") << "\"" << s.name << "\":" << std::to_string((s.bid + s.ask) / 2); f = false; }
      std::cout << "}}" << std::endl;
   }
}
