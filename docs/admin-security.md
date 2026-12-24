# Admin console security

## Where it is
The console lives at a hidden path set by `PS_ADMIN_PATH` (16+ letters, digits, dashes), e.g.
`https://pips.stream/<PS_ADMIN_PATH>/login`. Its API is `/api/v1/<PS_ADMIN_PATH>/...`.
`/admin`, `/superadmin`, `/administrator`, `/wp-admin` and `/dashboard` answer 404, and the public
JavaScript never contains the path (the server adds it in a `<meta name="ps-admin">` on the console's
own pages, and `auth/me` tells signed-in staff). Not set: a path derived from `APP_KEY`.

    php artisan pipstream:admin-url        # prints the sign-in address

Change it in `.env`, then `php artisan config:cache && php artisan route:cache` (if cached).

## Signing in
- Staff sign in only at `<path>/login`; customers only at `/login`. The wrong door answers like a
  wrong password. Google sign-in is for customers only.
- Every staff account needs an authenticator app (TOTP). The first visit after sign-in shows a QR
  code; confirming it shows 10 recovery codes once. After that each sign-in is password + code.
- A browser signed in some other way (remember-me, from before 2FA) must enter a code before the
  console opens.

## Roles
| Role | Can |
|---|---|
| viewer | See the console (customers, channels, signals, support, system). Change nothing. |
| support | + answer feedback and the support inbox; pause, ping or sign out a customer. |
| admin | + kill switch, channels, parser, tests, suspend customers, trials. |
| superadmin | + Team, My profile, audit log, member activity, plans, insights, email, bot, roles. |

The server enforces this (`EnsureAdmin`, `role:admin`, `superadmin` middleware).

## Locked out
Lost the phone and the recovery codes:

    php artisan pipstream:staff-2fa-reset felixkiprono@yahoo.com

removes the authenticator and signs every device out; the next sign-in sets up a new one.
Forgot the superadmin password too: `php artisan pipstream:superadmin --seed` resets it to
`PS_SUPERADMIN_PASSWORD`. Other staff: the superadmin uses Team → Reset 2FA.
