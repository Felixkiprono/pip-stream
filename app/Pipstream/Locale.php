<?php

namespace App\Pipstream;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * PipStream is international: everything is global by default (US dollars, card payments,
 * neutral examples). Local touches, such as a mobile money option or a local-currency
 * estimate, appear only when the customer's country makes them relevant. The country is the
 * one they chose in Settings, else the country of their IP, else unknown (global).
 */
class Locale
{
    /**
     * Local payment methods by country, shown after card. Only methods the payment provider
     * offers there; a country not listed gets card only.
     */
    private const LOCAL_METHODS = [
        'KE' => ['M-Pesa'],
        'GH' => ['Mobile Money'],
        'CI' => ['Mobile Money'],
        'NG' => ['bank transfer', 'USSD'],
        'ZA' => ['EFT'],
    ];

    /** The customer's country: the one chosen in Settings, else the request's IP country. */
    public static function country(Request $r): ?string
    {
        $u = $r->user();
        if ($u && self::valid($u->country ?? null)) {
            return strtoupper($u->country);
        }

        return Pricing::country($r);
    }

    /** For messages sent without a request (emails, bot): Settings, else where they last signed in. */
    public static function countryOf(?User $u): ?string
    {
        if (! $u) {
            return null;
        }
        if (self::valid($u->country ?? null)) {
            return strtoupper($u->country);
        }
        $c = rescue(fn () => DB::table('login_sessions')->where('user_id', $u->id)->whereNotNull('country')
            ->orderByDesc('last_seen_at')->value('country'), null, false);

        return self::valid($c) ? strtoupper($c) : null;
    }

    public static function valid(?string $c): bool
    {
        return is_string($c) && preg_match('/^[A-Za-z]{2}$/', $c) && ! in_array(strtoupper($c), ['XX', 'T1', 'ZZ'], true);
    }

    /** ["card", "M-Pesa"]: card always first, then any local methods for the country. */
    public static function paymentMethods(?string $country): array
    {
        return array_merge(['card'], self::LOCAL_METHODS[strtoupper((string) $country)] ?? []);
    }

    /** "card", "card or M-Pesa", "card, bank transfer or USSD". */
    public static function payPhrase(?string $country): string
    {
        $m = self::paymentMethods($country);
        $last = array_pop($m);

        return $m ? implode(', ', $m).' or '.$last : $last;
    }
}
