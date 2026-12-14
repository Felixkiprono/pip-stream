<?php

namespace App\Pipstream;

use App\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Prices are in US dollars, and that is what's billed. On request a price is also shown as an
 * estimate in another currency ("≈ EUR 18"), using live rates from config('pipstream.fx_url').
 * If the rates can't be had, everything shows in USD: an estimate is never required.
 */
class Pricing
{
    public const BASE = 'USD';

    /** Currencies offered in the picker, with names. Shown only when the rate source has them. */
    public const CURRENCIES = [
        'USD' => 'US dollar', 'KES' => 'Kenyan shilling', 'UGX' => 'Ugandan shilling', 'TZS' => 'Tanzanian shilling',
        'RWF' => 'Rwandan franc', 'ETB' => 'Ethiopian birr', 'NGN' => 'Nigerian naira', 'GHS' => 'Ghanaian cedi',
        'ZAR' => 'South African rand', 'ZMW' => 'Zambian kwacha', 'BWP' => 'Botswana pula', 'MWK' => 'Malawian kwacha',
        'EGP' => 'Egyptian pound', 'MAD' => 'Moroccan dirham', 'XOF' => 'West African CFA franc', 'XAF' => 'Central African CFA franc',
        'EUR' => 'Euro', 'GBP' => 'British pound', 'CHF' => 'Swiss franc', 'CAD' => 'Canadian dollar', 'AUD' => 'Australian dollar',
        'NZD' => 'New Zealand dollar', 'AED' => 'UAE dirham', 'SAR' => 'Saudi riyal', 'QAR' => 'Qatari riyal', 'INR' => 'Indian rupee',
        'PKR' => 'Pakistani rupee', 'BDT' => 'Bangladeshi taka', 'LKR' => 'Sri Lankan rupee', 'MYR' => 'Malaysian ringgit',
        'SGD' => 'Singapore dollar', 'IDR' => 'Indonesian rupiah', 'PHP' => 'Philippine peso', 'THB' => 'Thai baht',
        'VND' => 'Vietnamese dong', 'JPY' => 'Japanese yen', 'CNY' => 'Chinese yuan', 'HKD' => 'Hong Kong dollar', 'TRY' => 'Turkish lira',
        'BRL' => 'Brazilian real', 'MXN' => 'Mexican peso', 'COP' => 'Colombian peso', 'ARS' => 'Argentine peso', 'CLP' => 'Chilean peso',
        'PEN' => 'Peruvian sol', 'SEK' => 'Swedish krona', 'NOK' => 'Norwegian krone', 'DKK' => 'Danish krone', 'PLN' => 'Polish zloty',
    ];

    /** Country (from the IP) to the currency suggested first. Anything not here suggests nothing. */
    private const COUNTRY = [
        'KE' => 'KES', 'UG' => 'UGX', 'TZ' => 'TZS', 'RW' => 'RWF', 'ET' => 'ETB', 'NG' => 'NGN', 'GH' => 'GHS', 'ZA' => 'ZAR',
        'ZM' => 'ZMW', 'BW' => 'BWP', 'MW' => 'MWK', 'EG' => 'EGP', 'MA' => 'MAD',
        'SN' => 'XOF', 'CI' => 'XOF', 'BJ' => 'XOF', 'BF' => 'XOF', 'ML' => 'XOF', 'NE' => 'XOF', 'TG' => 'XOF', 'GW' => 'XOF',
        'CM' => 'XAF', 'GA' => 'XAF', 'CG' => 'XAF', 'TD' => 'XAF', 'CF' => 'XAF', 'GQ' => 'XAF',
        'GB' => 'GBP', 'CH' => 'CHF', 'CA' => 'CAD', 'AU' => 'AUD', 'NZ' => 'NZD', 'AE' => 'AED', 'SA' => 'SAR', 'QA' => 'QAR',
        'IN' => 'INR', 'PK' => 'PKR', 'BD' => 'BDT', 'LK' => 'LKR', 'MY' => 'MYR', 'SG' => 'SGD', 'ID' => 'IDR', 'PH' => 'PHP',
        'TH' => 'THB', 'VN' => 'VND', 'JP' => 'JPY', 'CN' => 'CNY', 'HK' => 'HKD', 'TR' => 'TRY', 'BR' => 'BRL', 'MX' => 'MXN',
        'CO' => 'COP', 'AR' => 'ARS', 'CL' => 'CLP', 'PE' => 'PEN', 'SE' => 'SEK', 'NO' => 'NOK', 'DK' => 'DKK', 'PL' => 'PLN',
        'US' => 'USD', 'EC' => 'USD', 'SV' => 'USD', 'PA' => 'USD', 'ZW' => 'USD',
        'DE' => 'EUR', 'FR' => 'EUR', 'IT' => 'EUR', 'ES' => 'EUR', 'NL' => 'EUR', 'BE' => 'EUR', 'AT' => 'EUR', 'IE' => 'EUR',
        'PT' => 'EUR', 'FI' => 'EUR', 'GR' => 'EUR', 'LU' => 'EUR', 'SK' => 'EUR', 'SI' => 'EUR', 'EE' => 'EUR', 'LV' => 'EUR',
        'LT' => 'EUR', 'MT' => 'EUR', 'CY' => 'EUR', 'HR' => 'EUR',
    ];

    /** The visitor's country from the IP: Cloudflare's header, else the cached IP lookup. Null if unknown. */
    public static function country(Request $r): ?string
    {
        $cf = strtoupper((string) $r->header('CF-IPCountry'));
        if (preg_match('/^[A-Z]{2}$/', $cf) && ! in_array($cf, ['XX', 'T1'], true)) {
            return $cf;
        }
        $geo = Visitors::geo((string) $r->ip());

        return $geo['country'] ?? null;
    }

    public static function currencyFor(?string $country): ?string
    {
        return $country ? (self::COUNTRY[$country] ?? null) : null;
    }

    /** Live rates per 1 USD, or null when there are none fresh enough. Cached; a failure keeps the last good set for a while. */
    public static function rates(): ?array
    {
        $fresh = Cache::get('fx:usd');
        if (is_array($fresh)) {
            return $fresh['rates'];
        }
        $got = self::fetch();
        if ($got) {
            Cache::put('fx:usd', $got, now()->addMinutes(max(1, (int) config('pipstream.fx_cache_minutes'))));
            Cache::put('fx:usd:last', $got, now()->addDays(max(1, (int) config('pipstream.fx_stale_days'))));

            return $got['rates'];
        }
        // the API is down: use the last good set if we have one, and don't ask again for 10 minutes
        $last = Cache::get('fx:usd:last');
        Cache::put('fx:usd', $last ?: ['rates' => null, 'as_of' => null], now()->addMinutes(10));

        return $last['rates'] ?? null;
    }

    public static function asOf(): ?string
    {
        return Cache::get('fx:usd')['as_of'] ?? Cache::get('fx:usd:last')['as_of'] ?? null;
    }

    private static function fetch(): ?array
    {
        $url = config('pipstream.fx_url');
        if (! $url) {
            return null;
        }
        try {
            $j = Http::timeout(4)->get($url)->throw()->json();
        } catch (Throwable) {
            return null;
        }
        $rates = $j['rates'] ?? $j['conversion_rates'] ?? null;
        if (! is_array($rates) || ($j['result'] ?? 'success') !== 'success' || (($j['base_code'] ?? $j['base'] ?? 'USD') !== 'USD')) {
            return null;
        }
        $clean = [];
        foreach (self::CURRENCIES as $code => $_) {
            if (isset($rates[$code]) && is_numeric($rates[$code]) && $rates[$code] > 0) {
                $clean[$code] = (float) $rates[$code];
            }
        }
        $clean['USD'] = 1.0;
        $at = isset($j['time_last_update_unix']) ? date(DATE_ATOM, (int) $j['time_last_update_unix']) : now()->toAtomString();

        return count($clean) > 1 ? ['rates' => $clean, 'as_of' => $at] : null;
    }

    /** A USD amount in another currency, rounded the way a person would quote it. Null when there's no rate. */
    public static function convert(float $usd, string $currency, ?array $rates = null): ?float
    {
        $rates ??= self::rates();
        $rate = $rates[$currency] ?? null;
        if (! $rate || $currency === self::BASE) {
            return null;
        }
        $v = $usd * $rate;
        $step = $v >= 100000 ? 1000 : ($v >= 10000 ? 100 : ($v >= 1000 ? 10 : ($v >= 100 ? 1 : 0.5)));

        return round($v / $step) * $step;
    }

    /**
     * Plans for display, always in USD, plus an estimate in `$want` when asked and a rate exists.
     * `local` says which currency the visitor's country suggests, for the picker.
     */
    public static function present(Request $r, ?string $want): array
    {
        $country = Locale::country($r); // the country chosen in Settings, else the IP's
        $rates = self::rates();
        $want = $want && $want !== self::BASE && isset(self::CURRENCIES[$want]) && isset($rates[$want]) ? $want : null;
        $suggested = self::currencyFor($country);

        // what's listed and at what price is set in Admin → Plans & pricing
        $plans = Plan::where('id', '!=', 'lifetime')->where('public', true)->orderBy('sort_order')->orderBy('price_cents')->get()->map(fn ($p) => [
            'id' => $p->id, 'name' => $p->name, 'price' => $p->price_cents / 100, 'currency' => $p->currency,
            'interval' => $p->interval, 'description' => $p->description,
            'live' => $p->allow_live, 'brokers' => $p->max_accounts, 'channels' => $p->max_channels, 'hosted_mt' => $p->hosted_mt,
            'demo_accounts' => $p->max_demo_accounts, 'live_accounts' => $p->max_live_accounts, 'orders_month' => $p->max_orders_month,
            'features' => array_values($p->features ?? []),
            'local' => $want && $p->price_cents > 0 && $p->currency === self::BASE
                ? ['currency' => $want, 'amount' => self::convert($p->price_cents / 100, $want, $rates)] : null,
        ])->all();

        return [
            'plans' => $plans,
            'display_currency' => $want ?? self::BASE,
            'country' => $country,
            'payment_methods' => Locale::paymentMethods($country),
            'suggested_currency' => $suggested && isset($rates[$suggested]) ? $suggested : null,
            'currencies' => $rates ? collect(self::CURRENCIES)->filter(fn ($_, $c) => isset($rates[$c]))->map(fn ($n, $c) => ['code' => $c, 'name' => $n])->values()->all() : [['code' => 'USD', 'name' => 'US dollar']],
            'rates_as_of' => $rates ? self::asOf() : null,
            'rates_source' => $rates ? 'ExchangeRate-API' : null,
        ];
    }
}
