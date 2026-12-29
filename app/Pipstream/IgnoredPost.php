<?php

namespace App\Pipstream;

/**
 * Why a channel post was not copied, in words a customer can act on.
 *
 * The parser stores a short code on every rejected post (signals.reason), for example
 * "noise_prefilter", "missing_sl", "low_confidence:missing_sl,implicit_pips" or, for a
 * signal sent as a picture, "photo:low_confidence:tp_wrong_side" and "photo_missing_sl".
 * Customers see the friendly title, a calm line on why, and (when there is one) what they
 * can do. Admins keep seeing the raw code next to it.
 *
 * Tone: calm, never blaming the channel or the customer; plain global English.
 */
class IgnoredPost
{
    /** Codes that mean the post was not a trade at all (chat, promos, results). */
    public const NOT_A_TRADE = ['empty', 'media_only', 'ignored_pattern', 'info_update', 'noise_prefilter'];

    /** Main reasons: [title, why, what you can do (or null)]. */
    private const REASONS = [
        'empty' => ['Empty post', 'The post had no text to read.', null],
        'media_only' => ['Picture with no text', 'The post was only a picture or file, with no text we could read as a trade.', null],
        'ignored_pattern' => ['Matched this channel\'s skip list', 'Posts like this (adverts, promos, links) are skipped for this channel on purpose.', null],
        'info_update' => ['Update, not a new trade', 'This looks like news or a result update (for example "TP1 hit" or "+50 pips"), not an instruction to trade.', null],
        'noise_prefilter' => ['Not a trade signal', 'This looks like chat, a promo or a result post. There was no buy or sell with a price, so there was nothing to copy.', null],
        'levels_only' => ['Stop loss and targets only', 'The post gave a stop loss and take profits but no buy or sell. PipStream uses them when they come within 3 minutes of a "BUY NOW" or "SELL NOW" post in the same channel.', null],
        'no_symbol' => ['No instrument named', 'It says buy or sell, but we couldn\'t tell which instrument (like XAUUSD or EURUSD).', 'If the channel uses its own name for a pair, tell us and we\'ll teach PipStream to read it.'],
        'conflicting_sides' => ['Both buy and sell in one post', 'The post mentions both buy and sell, so the direction wasn\'t clear. We don\'t guess a direction with your money.', null],
        'missing_sl' => ['No stop loss given', 'The post had no stop loss, so we didn\'t copy it, to protect your account from an open-ended loss.', 'If the channel sends the stop loss in a later post, the next signal with one will be copied as usual.'],
        'unclassified' => ['Not clear enough to copy', 'We couldn\'t read this post clearly enough to trade it safely, so we left it alone.', 'If it was a real signal, tap "Report" and our team will teach PipStream this format.'],
        'low_confidence' => ['Not clear enough to copy', 'Parts of this signal didn\'t add up, so we didn\'t copy it rather than risk a wrong trade.', 'If it was a real signal, tap "Report" and our team will check it.'],
        'conditional_close' => ['A plan for later', 'The post says to close only if something happens first (like "if price breaks..."), so your trades were left open.', 'When the channel says to close, PipStream follows it.'],
        'photo_no_text' => ['Picture we couldn\'t read', 'The signal was in a picture and we couldn\'t read any text from it.', 'Signals sent as text are always the most reliable.'],
        'photo_followup' => ['Update in a picture', 'Changes like "close half" or "move SL" are only followed from text posts. Charts and screenshots often show those words too.', null],
        'photo_levels_to_follow' => ['Picture without SL or TP', 'The picture said buy or sell but gave no stop loss or take profit yet, so we waited.', null],
        'photo_missing_sl' => ['No stop loss in the picture', 'We read the picture but found no stop loss, so we didn\'t copy it, to protect your account.', null],
        'photo_missing_tp' => ['No take profit in the picture', 'We read the picture but found no take profit, so we didn\'t copy it.', null],
        'photo_low_confidence' => ['Picture not sharp enough', 'We couldn\'t read the numbers in the picture clearly enough. A misread digit could mean a wrong trade, so we didn\'t copy it.', 'Signals sent as text are always the most reliable.'],
    ];

    /** The small details behind "Not clear enough to copy", as short phrases. */
    private const ISSUES = [
        'missing_sl' => 'no stop loss',
        'missing_tp' => 'no take profit',
        'sl_too_far' => 'the stop loss was so far from the entry that it looks like a typing mistake',
        'sl_unreadable' => 'the stop loss couldn\'t be read',
        'implicit_pips' => 'a level looked like pips rather than a price',
        'sl_wrong_side' => 'the stop loss was on the wrong side of the entry',
        'tp_wrong_side' => 'a take profit was on the wrong side of the entry',
        'sl_tp_inverted' => 'the stop loss and take profit looked swapped',
        'long_text' => 'the post was very long',
        'multiple_symbols' => 'more than one instrument was named',
        'no_entry_price' => 'no entry price was given',
        'no_reply_anchor' => 'it wasn\'t a reply to the trade it updates',
        'options_on_non_synthetic' => 'an options trade on an instrument that doesn\'t support it',
        'side_from_levels' => 'there was no buy or sell word, so the direction had to be guessed from the levels',
        'levels_to_follow' => 'the stop loss and take profit were still to follow',
    ];

    /** Every stored code that means "not a trade" (also when read from a picture), for SQL filters. */
    public static function chatterCodes(): array
    {
        return [...self::NOT_A_TRADE, ...array_map(fn ($c) => 'photo:'.$c, self::NOT_A_TRADE)];
    }

    /** The main code without "photo:" or the details: "photo:low_confidence:x,y" -> "low_confidence". */
    public static function base(?string $code): string
    {
        $c = (string) $code;
        if (str_starts_with($c, 'photo:')) {
            $c = substr($c, 6);
        }
        if (str_ends_with($c, ':from_photo')) {
            $c = substr($c, 0, -11);
        }

        return explode(':', $c, 2)[0];
    }

    /**
     * @return array{title: string, why: string, tip: ?string, code: string, not_a_trade: bool, from_photo: bool}
     */
    public static function explain(?string $code): array
    {
        $code = trim((string) $code);
        $photo = false;
        $base = $code;
        if (str_starts_with($base, 'photo:')) {        // the parser turned down text read from a picture
            $photo = true;
            $base = substr($base, 6);
        } elseif (str_ends_with($base, ':from_photo')) {
            $photo = true;
            $base = substr($base, 0, -11);
        }
        $details = [];
        if (str_contains($base, ':')) {                // "low_confidence:missing_sl,implicit_pips"
            [$base, $list] = explode(':', $base, 2);
            $details = array_values(array_filter(array_map('trim', explode(',', $list))));
        }
        if (str_starts_with($base, 'photo_')) {
            $photo = true;
        }

        [$title, $why, $tip] = self::REASONS[$base] ?? ['Not copied', 'We couldn\'t read this post as a trade we could copy safely.', null];

        if ($base === 'low_confidence' && $details) {
            $phrases = array_values(array_unique(array_filter(array_map(fn ($d) => self::ISSUES[$d] ?? null, $details))));
            if (in_array('missing_sl', $details, true)) {
                $title = 'No stop loss given';
            }
            if ($phrases) {
                $why = 'We didn\'t copy it rather than risk a wrong trade: '.self::join($phrases).'.';
            }
        }
        if ($photo && ! str_starts_with($base, 'photo_')) {
            $why = 'The signal was in a picture. '.$why;
            $tip ??= 'Signals sent as text are always the most reliable.';
        }

        return ['title' => $title, 'why' => $why, 'tip' => $tip, 'code' => $code,
            'not_a_trade' => in_array($base, self::NOT_A_TRADE, true), 'from_photo' => $photo];
    }

    /** One line: "Title. Why. Tip" for places with room for a single string (the bot, exports). */
    public static function line(?string $code): string
    {
        $e = self::explain($code);

        return trim($e['title'].'. '.$e['why'].($e['tip'] ? ' '.$e['tip'] : ''));
    }

    private static function join(array $parts): string
    {
        if (count($parts) < 2) {
            return $parts[0] ?? '';
        }
        $last = array_pop($parts);

        return implode(', ', $parts).' and '.$last;
    }
}
