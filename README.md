# PipStream

Copy the Telegram trading signals you follow to your broker, automatically. Lives at **pips.stream**.

One repository, three parts:

| Part | Where | What it does |
|---|---|---|
| **Laravel 13** core | repo root (`app/`, `routes/`, `database/`) | accounts, roles, JSON API, Telegram linking, brokers, copy styles, billing (off during the trial, see `docs/billing.md`; Paystack wired in), plans set in Admin, alerts, admin, kill switch |
| **React app** (installable PWA) | `web/`, built into `public/spa` | landing page, the customer app (mobile first, installs on the phone) and the admin console |
| **Python engine**, one service | `engine/` | `intake` (Telegram reader + rule-based parser), `risk` (rules, sizing, signed intents), `executor` (paper, MT5 bridge, Deriv), run as child processes in that order and restarted if one stops |

They talk over **Redis Streams** (each worker and Laravel has its own Redis user, so only `risk`
can create a trade) and share **one Postgres schema**, `database/schema/pipstream.sql`, applied by
`php artisan migrate`. Broker passwords and Telegram sessions are sealed (libsodium) to the one
engine worker that needs them; Laravel holds only the public keys.

Parsing is **rule-based only**. No AI model reads Telegram content.

> Channel names, house formats and sample posts in `engine/config/` are invented placeholders.

## Run it locally

```bash
./scripts/test-infra.sh                  # Postgres on :55432, Redis on :56379
composer install && cp .env.example .env && php artisan key:generate
php artisan migrate
php artisan pipstream:admin you@example.com --password=change-me
npm ci && npm run build                  # or `npm run dev` for the Vite dev server on :5173
php artisan serve                        # :8000
php artisan pipstream:consume            # engine events -> alerts, Telegram login answers
php artisan queue:work
pip install -e "engine[dev]" && pipstream keys    # put the keys in .env and your shell
PS_INGESTOR_FAKE_TELEGRAM=1 PS_INGESTOR_SOURCE=replay pipstream run engine
```

With `PS_INGESTOR_FAKE_TELEGRAM=1` the Telegram screens accept code **12345** (or 11111, then
password `demo`, to see the two-step screen). Never set it in production.

## Safety nets

- **Duplicate signals:** a rule copies a post once. The same channel + symbol + side + levels posted
  again within 30 minutes is skipped (`PS_RISK_DUPLICATE_WINDOW_S`, or `limits.duplicate_window_min`
  on a rule; 0 turns it off). An edit of a post that was already copied only moves SL/TP, and an
  "edit" that changes nothing in the text is ignored.
- **Signals in pieces** ("XAUUSD BUY NOW", then the SL/TP post): with **Enter on BUY/SELL NOW**
  (Channels → a channel; off by default) the rule buys at once, as 3 legs, with a safety SL
  (100 pips, `PS_RISK_NOW_SAFETY_SL_PIPS` or `limits.safety_sl_pips`). The channel's full post
  within 3 minutes (`PS_RISK_NOW_WAIT_S`) sets SL and TPs on those legs instead of opening again
  (TP1, TP2, then "TP: Open" as a runner). No full post in time: the legs keep the safety SL and
  the customer is told. Off: the first post is skipped and the full post opens the trade.
- **Profit-taking posts:** "close half", "take 50%", "lock in half", "BE", "BE+" (entry + 10 pips,
  `PS_RISK_BE_PLUS_PIPS` or `limits.be_plus_pips`), "risk free", "close all"; one post can do two
  (close half and move the rest). Admin → Parser lab → Channel wording adds a channel's own words,
  its pip size, and whether management posts that are not replies are followed.
- **Photo signals:** a signal posted as a picture (a screenshot, a signal card, a chart with SL/TP
  labels) is read with tesseract OCR on the engine (no AI model, the picture never leaves the
  server) and parsed like text. A typed caption that is a signal wins over the picture; a caption
  like "GOLD 🔥" plus levels in the picture is read together. Each picture is read several ways
  (dark themes inverted, small screenshots enlarged, white labels on coloured chart boxes) and scored
  for clarity, weighted to the numbers and BUY/SELL/SL/TP; every price must come out the same in a
  second reading. Only a complete new trade (side, SL and a TP) that reads at least 0.75 clear
  (`PS_OCR_MIN_CONFIDENCE`, or a profile's `photo_min_confidence`) is copied, marked `from_photo`.
  Management words and "BUY NOW, levels to follow" in a picture, unclear or incomplete pictures go
  to **Admin → Review** with the text that was read (reasons start with `photo`). Parser lab takes a
  picture to try; Channel wording can stop reading a channel's photos. `PS_INGESTOR_OCR=0` turns it
  off; `pipstream fake-post CHAT "" --photo card.png` tries it locally.
- **Order retries:** a modify or close that failed because MetaTrader was offline, the network
  dropped or no answer came back is tried again after 5, 15, 45 and 120 s
  (`PS_ROUTER_FOLLOWUP_RETRY_S`). Opens are never re-sent after their 5 s window. The EAs (1.14)
  retry a requote, a moved price or a busy server on the spot, and MT5 falls back through filling modes.
- **Watchdog:** `php artisan pipstream:watchdog` runs every minute in the `scheduler` service. It
  opens an incident (Admin → System) and emails `PS_ALERT_EMAILS` (default: the superadmin) when
  the event consumer, the queue worker or an engine worker stops, orders or web errors spike, or a
  customer's MetaTrader stops checking in for 3 minutes (the customer is told too). It emails again
  on recovery. The hourly queue-worker restart and the first 5 minutes after a deploy never alert.

## Tests

```bash
php artisan test                         # Laravel
npm run typecheck                        # React
PS_TEST_DATABASE_URL=postgresql://postgres@127.0.0.1:55432/postgres pytest -q engine/tests
```

## Deploy with NanoDeploi

Site: *Use repository docker-compose.yml*, ingress service **nginx**, port **80**.

- Build commands: `php: composer install --no-dev --optimize-autoloader`, `node: npm ci && npm run build`
- Release commands: `php: php artisan migrate --force`, `php: php artisan optimize`, `php: php artisan queue:restart`
- Site-root `.env`: the output of `pipstream keys` (run it once in the engine container), plus
  `PS_APP_DIR=./src`, `PS_TELEGRAM_API_ID`, `PS_TELEGRAM_API_HASH` and `PS_METAAPI_TOKEN` (MT4/MT5 accounts
  through MetaApi; token at https://app.metaapi.cloud/token)
- `src/.env`: Laravel settings from `.env.example` (APP_KEY, Paystack, bot token, mail)

Prefer NanoDeploi's own services over the repository compose file? See `docs/deploy-nanodeploi.md`.

`docker-compose.yml` shows what runs where. Architecture notes are in `docs/architecture.md`.
