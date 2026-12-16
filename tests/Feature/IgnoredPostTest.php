<?php

namespace Tests\Feature;

use App\Pipstream\IgnoredPost;
use Tests\TestCase;

/** Why a post wasn't copied, in customer words (raw codes stay for admins). */
class IgnoredPostTest extends TestCase
{
    public function test_every_parser_reason_has_a_friendly_title(): void
    {
        $codes = ['empty', 'media_only', 'ignored_pattern', 'info_update', 'noise_prefilter', 'no_symbol', 'conflicting_sides',
            'missing_sl', 'unclassified', 'low_confidence:long_text', 'photo_no_text', 'photo_followup', 'photo_levels_to_follow',
            'photo_missing_sl', 'photo_missing_tp', 'photo_low_confidence', 'photo:noise_prefilter', 'missing_sl:from_photo'];
        foreach ($codes as $c) {
            $e = IgnoredPost::explain($c);
            $this->assertNotSame('Not copied', $e['title'], $c);
            $this->assertStringNotContainsString('_', $e['title'].$e['why'].$e['tip'], $c);
            $this->assertSame($c, $e['code']);
        }
    }

    public function test_noise_reads_as_not_a_trade(): void
    {
        $e = IgnoredPost::explain('noise_prefilter');
        $this->assertSame('Not a trade signal', $e['title']);
        $this->assertTrue($e['not_a_trade']);
        $this->assertFalse(IgnoredPost::explain('missing_sl')['not_a_trade']);
    }

    public function test_the_admin_example_from_a_photo_lists_each_problem(): void
    {
        $e = IgnoredPost::explain('photo:low_confidence:missing_sl,implicit_pips,tp_wrong_side,long_text');
        $this->assertSame('No stop loss given', $e['title']);
        $this->assertTrue($e['from_photo']);
        $this->assertStringStartsWith('The signal was in a picture.', $e['why']);
        $this->assertStringContainsString('no stop loss, a level looked like pips rather than a price, a take profit was on the wrong side of the entry and the post was very long', $e['why']);
        $this->assertStringContainsString('Report', $e['tip']);
    }

    public function test_an_unknown_code_is_still_polite(): void
    {
        $e = IgnoredPost::explain('something_new');
        $this->assertSame('Not copied', $e['title']);
        $this->assertStringNotContainsString('something', $e['why']);
        $this->assertSame('Not copied. We couldn\'t read this post as a trade we could copy safely.', IgnoredPost::line(''));
    }
}
