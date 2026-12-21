# PipStream: trust, security and growth audit (14 Dec 2026)

Scope: the brief "Product, Trust, Security & Growth Readiness Plan". Work is on the `dev` branch.
Verified = read in code or proven by an automated test. Assumption = not verified in production.
No live trades were placed. All execution tests use fixtures and the Practice (paper) account.

## 1. Architecture and integration map (verified)

| Part | Where | Notes |
|---|---|---|
| Laravel 13 API + admin | `app/`, `routes/app-api.php` | session cookie + CSRF, JSON API under `/api/v1`, roles `customer`, `admin`, `superadmin` |
| React PWA | `web/`, built to `public/spa` | landing, customer app, admin console (lazy-loaded) |
| Python engine | `engine/` | `intake` (Telegram reader + rule-based parser, OCR), `risk` (rules, sizing, signed intents), `executor` (paper, EA bridge, MetaApi, Deriv) |
| Bus | Redis Streams, per-worker ACL users | only `risk` may create a trade intent; intents are signed and expire after 5 s |
| Database | one Postgres schema (`database/schema/pipstream.sql` + migrations) | RLS policies on customer tables; workers connect as owner |
| Secrets | libsodium sealed boxes | Telegram sessions and broker passwords sealed to the one engine worker that needs them; Laravel holds only public keys |
| Third parties | Telegram, MetaApi, Paystack, Resend, ipinfo/Cloudflare, Deriv | |
| Deploy | NanoDeploi, `docker-compose.yml` | release runs `migrate --force` |

Signal flow: Telegram post → intake parser (`signals`) → risk (`trade_intents`, or a `risk.limit_hit` that becomes a "signal skipped" notification) → executor (`orders`) → tracker (`positions`).

"Mobile app accounts": PipStream has no integration with broker mobile apps. Trades placed on an MT4/MT5 account through the EA or MetaApi are visible in the broker's mobile app because it is the same account. The product now says so instead of implying mobile management.

## 2. Findings

Severity: P0 critical, P1 high, P2 medium, P3 low.

| # | Sev | Finding (evidence) | Status |
|---|---|---|---|
| F1 | P0 | "It wasn't me" (bot), password change and suspension did not end other sessions in production. They deleted rows in the `sessions` table, but `SESSION_DRIVER=redis` (`.env.example`), so sessions lived on for up to 30 days (`SESSION_LIFETIME=43200`). | Fixed: `login_sessions` + `TrackLoginSession` middleware; tests `AccountSecurityTest` |
| F2 | P1 | No second factor. | Fixed: email 2FA (opt-in), tests |
| F3 | P1 | Login brute force limited only per IP (10/min). No per-account limit. | Fixed: 10 wrong passwords per email per 15 min, same response for unknown emails |
| F4 | P1 | No record of sign-ins or failed attempts; customers could not see or end devices. | Fixed: Settings → Security |
| F5 | P1 | Password reset link signed the browser in and did not end other sessions. | Fixed: reset ends all sessions; with 2FA on it no longer signs in |
| F6 | P1 | Audit log: no actor type/role, subject, outcome, IP, request id, reason; admin page showed the last 200 rows only; any admin could read it; secrets not filtered; no tamper evidence beyond the UPDATE/DELETE trigger. | Fixed: audit v2 with hash chain, redaction, superadmin-only search/detail/export |
| F7 | P1 | Admin access to a customer's record was not logged. | Fixed: `admin_viewed_customer` |
| F8 | P2 | Founding number shown immediately at sign-up; welcome email and billing promised "hosted MetaTrader" (not built, on hold); "free for life" undefined. | Fixed: badge without number until cohort closes; Founding Member Offer terms; promise removed |
| F9 | P2 | Legal acceptance stored as one version on the user row; no per-document record; no way to ask existing users to accept an update. | Fixed: `legal_acceptances`, in-app re-acceptance (never pre-ticked, never blocks pausing) |
| F10 | P2 | Terms §10 excluded liability "however caused" and §13 deemed acceptance by continued use. | Softened; **needs counsel** |
| F11 | P2 | No in-app feedback (support only via Telegram bot). | Fixed: Send feedback, Your feedback, admin triage |
| F12 | P2 | Signal detail existed but did not separate attempt / response / confirmation, did not show the settings that applied, and had no list, filters or export. | Fixed: Activity log, inspect, read-only replay, CSV/JSON export |
| F13 | P2 | Dashboard mixed operational state and P/L; no view of "are orders being answered". | Added System health panel (24 h), results kept separate |
| F14 | P2 | No email verification step at sign-up. Verified only by reset or turning on 2FA. | Fixed (2026-12-21): sign-up emails a one-time link (`EmailLinks`, 24 h, hashed); Home shows a Resend note until confirmed; tests `EmailVerificationTest` |
| F15 | P2 | No email change flow at all (so no email-change notice). | Fixed (2026-12-21): Settings → Email, password plus a link to the new address; the old address gets a notice; audit `email_changed` |
| F16 | P3 | Landing shows "N of 10 founding spots left": factual (live count), not fabricated scarcity. | Kept |
| F17 | P3 | Watchdog incidents exist (`system_alerts`) but there is no public status page. | Fixed (2026-12-21): public `/status` from platform `system_alerts` (no customer alerts or details), 14-day history; tests `StatusPageTest` |

Correctness (verified in code, existing tests): duplicate window, idempotency keys on intents, opens never re-sent after their 5 s window, follow-up retries only for modify/close, live gate per MT login, stale-signal and price-beyond-SL checks. Not re-tested end to end against a broker in this pass.

Performance: not measured in production (no access from this environment). Health endpoint uses a fixed number of queries; history pages use a fixed number of queries per page of 25. Recommended next: p50/p95 of `/api/v1/home`, `/health`, `/history` from nginx logs, and post → fill latency from `orders.latency_ms` (now shown on Home as median and p95).

## 3. What was built (Deliverable 3)

Backend
- `2026_12_14_000001_account_security`: `users.two_factor_email_at`, `two_factor_codes`, `login_sessions`, `login_attempts`.
- `2026_12_14_000002_audit_log_accountability`: audit columns, `audit_log_digest()`, chain trigger, retention exception, indexes; backfills existing rows.
- `2026_12_14_000003_trust_feedback_history`: `legal_acceptances` (backfilled), `feedback`, `copy_rule_versions` + trigger (backfilled).
- `App\Pipstream\Security\TwoFactor`, `LoginSessions`; middleware `TrackLoginSession`, `AssignRequestId` (X-Request-Id on every response and audit row).
- `AuditController` (superadmin), `AuditChain`, commands `pipstream:audit-verify`, `pipstream:prune-security` (scheduled 02:30 UTC).
- `HistoryController` + `App\Pipstream\History`, `SecurityController`, `FeedbackController`, `HomeController::health`, `Legal`.

Frontend
- Sign-in code step, risk summary before consent, Security page, Activity log + Inspect + Replay, feedback dialog and list, System health panel, legal update banner, Founding badge rules, integrations roadmap on Brokers, safe-testing checklist after setup, admin Audit log and Feedback pages, admin customer security section.
- Legal: new How PipStream Works, Founding Member Offer, Acceptable Use, Cookies and Storage pages; Terms, Privacy, Risk updated. Versions bumped to 2026-12-14 (existing customers are asked to accept in-app).

### 2FA policy
6 digits from `random_int`, HMAC-SHA256(APP_KEY, id|code) stored, 10 min expiry, single use (race-safe update), 5 wrong tries burn the code, a new code invalidates older ones, 1 code per minute and 5 per hour per account and purpose. Codes go by email only, never the Telegram bot. Turning 2FA off needs password + code. Recovery: support verifies identity, then a superadmin resets it with a mandatory reason (audited, customer emailed, all sessions ended). Email codes are documented in the UI as weaker than an authenticator app or passkey.

### Admin audit log
- Event catalogue (categories in `AuditController::CATEGORIES`): security (password, 2FA, sessions, staff sign-ins), customer (status, role, founding, trial, legal), billing, integrations (broker, EA key, channel, Telegram, bot, live confirm), trading (kill switch, rules, close all, EA ping, channel tests), platform settings, data access (record views, audit views/exports, history replays/exports).
- Fields: `uid` (event id), `seq`, `at` (UTC, microseconds), actor, actor_type, actor_role, action, outcome, entity, entity_id, subject_user_id, reason, ip, coarse device, request_id, redacted detail, prev_hash, hash.
- Permission matrix: customer: none. admin: sees a customer's recent audit entries on that customer's page (view is logged), can sign a customer out with a reason. superadmin: full search, event detail, export, chain verify, 2FA reset.
- Integrity: UPDATE/DELETE refused by trigger; hash chain computed by Postgres under an advisory lock; `pipstream:audit-verify` finds the first changed or missing row. A database owner can still disable triggers, which is why the chain exists. Recommended: ship nightly `audit-verify` output and a copy of the latest hash off-box.
- Retention: `PS_AUDIT_RETENTION_DAYS` (default 730; 0 = keep, for legal hold). Pruning removes oldest rows only, in its own transaction with `pipstream.audit_prune=on`, and records itself.

### Customer automation history
- Lifecycle mapping: received (signals.payload.source.posted_at, else receive time) → parsed/ignored (signals.status) → validated (intent exists = passed; signal_skipped notification = stopped with reason; neither = no rule acted) → submitted (trade_intents, "Sent by PipStream") → response (orders, "Answer received": filled, refused, or "No answer recorded" after expiry) → confirmed (positions row with the ticket, "Seen on account") → follow-ups and closes.
- An order is never labelled executed without an `orders` row with status `executed`; the Practice account is labelled a simulated fill.
- Settings snapshot: `copy_rule_versions` written by a DB trigger on every change; the version in force at the signal's time is shown, or "not recorded" for signals older than the first snapshot.
- Replay safety: `GET` only; the controller only reads; test `test_replay_is_read_only_and_audited` asserts no rows in intents/orders/positions and no stream events, and that POST is refused. No demo re-test was added; the existing channel "Test a signal" remains the separate, explicit action.
- Export: CSV and JSON, filters (date, channel, account, symbol, outcome), customer time zone next to UTC, max 1 year and 5,000 signals, streamed and never stored (so no links to expire), `Cache-Control: no-store`, spreadsheet formula escaping, audited. JSON includes the definitions. PDF not built (no clear need yet).

## 4. Roadmap (Deliverable 2)

| Pri | Item | Approach | Effort | Done when |
|---|---|---|---|---|
| P0 | Deploy this batch | migrate on staging copy, run `audit-verify`, then production | S | migrations green, chain OK |
| P1 | Email verification at sign-up | signed link, gate live copying (not practice) on verified email | S | test: unverified can't confirm live |
| P1 | Email change flow | confirm at new address + notice to old | S | tests + security notice |
| P1 | Production measurements | p50/p95 per endpoint from logs; post → fill from orders | S | numbers in this doc |
| P1 | Off-box backups + restore drill | nightly pg_dump to object storage, quarterly restore test | M | restore proven |
| P2 | Public status page | `/status` from `system_alerts` (no customer data) + incident notes | M | page live |
| P2 | Activation metrics | time to first practice fill, % connected source + account, % first test signal, weekly active | S | admin Insights tiles |
| P2 | Changelog page | static list in the app | S | page live |
| P2 | Dashboard visual refresh | fewer gradients, denser health-first layout | M | design review |
| P2 | Authenticator app (TOTP) and passkeys | stronger than email | M | tests |
| P3 | Further integrations | only after API/terms review per platform | L | per item |
| P3 | Referral programme | only once terms are written | M | |

## 5. Verification (Deliverable 4)

- `php artisan test`: full suite green (see commit), including 28 new tests: AccountSecurityTest (12), AdminAuditLogTest (8), AutomationHistoryTest (6), FeedbackAndLegalTest (2).
- `npm run typecheck` and `npm run build`: green.
- Migration upgrade path tested on a database with pre-existing audit rows, users and copy rules: backfill correct, chain verifies, rollback and re-migrate clean.

Not done or not verified
- Legal copy has **not** been reviewed by counsel. Needs review for each market (Kenya Data Protection Act, consumer law, GDPR if EU users), especially liability limits, governing law and international transfers.
- IP geolocation uses the existing ipinfo/Cloudflare setup; a data-protection assessment of storing sign-in IPs and places for 180 days is still needed.
- Engine tests (`pytest engine/tests`) not re-run: no engine code changed.
- No production performance numbers; no load test.
- Email delivery of codes depends on Resend being configured in Admin → Email; if email fails, customers with 2FA on cannot sign in (support reset path exists).

## 6. Configuration

| Variable | Default | Meaning |
|---|---|---|
| `PS_LOGIN_HISTORY_DAYS` | 180 | sign-in history and ended sessions |
| `PS_AUDIT_RETENTION_DAYS` | 730 | audit log; 0 keeps everything |
| `config/pipstream.php` `legal_versions` | 2026-12-14 | bump a document's version to ask customers to accept it again |

Operations: the scheduler now also runs `pipstream:prune-security` daily. Run `php artisan pipstream:audit-verify` after deploys and from monitoring.
