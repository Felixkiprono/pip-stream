<?php

namespace Tests\Feature;

use App\Pipstream\Locale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Global by default (USD, card); local touches only for the customer's country (Settings, else IP). */
class InternationalDefaultsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pipstream.paystack_secret' => null, 'pipstream.geo_provider' => '', 'pipstream.fx_url' => 'https://open.er-api.com/v6/latest/USD']);
        Cache::flush();
        Http::fake(['open.er-api.com/*' => Http::response(['result' => 'success', 'base_code' => 'USD',
            'rates' => ['USD' => 1, 'KES' => 129, 'EUR' => 0.92, 'GBP' => 0.79, 'NGN' => 1500]])]);
    }

    public function test_payment_methods_are_card_first_and_local_only_where_relevant(): void
    {
        $this->assertSame(['card'], Locale::paymentMethods(null));
        $this->assertSame(['card'], Locale::paymentMethods('DE'));
        $this->assertSame(['card', 'M-Pesa'], Locale::paymentMethods('KE'));
        $this->assertSame('card', Locale::payPhrase('US'));
        $this->assertSame('card or M-Pesa', Locale::payPhrase('ke'));
        $this->assertSame('card, bank transfer or USSD', Locale::payPhrase('NG'));
    }

    public function test_unknown_visitors_get_a_global_page(): void
    {
        $this->getJson('/api/v1/pricing')->assertOk()
            ->assertJsonPath('country', null)->assertJsonPath('suggested_currency', null)
            ->assertJsonPath('payment_methods', ['card'])->assertJsonPath('display_currency', 'USD');
        $this->getJson('/api/v1/pricing', ['CF-IPCountry' => 'GB'])
            ->assertJsonPath('suggested_currency', 'GBP')->assertJsonPath('payment_methods', ['card']);
        $this->getJson('/api/v1/pricing', ['CF-IPCountry' => 'KE'])
            ->assertJsonPath('suggested_currency', 'KES')->assertJsonPath('payment_methods', ['card', 'M-Pesa']);
    }

    public function test_the_country_chosen_in_settings_wins_over_the_ip(): void
    {
        $u = $this->customer();
        $this->actingAs($u);
        $this->putJson('/api/v1/settings', ['country' => 'de'])->assertOk()->assertJsonPath('country', 'DE');
        $this->getJson('/api/v1/pricing', ['CF-IPCountry' => 'KE'])
            ->assertJsonPath('country', 'DE')->assertJsonPath('suggested_currency', 'EUR')->assertJsonPath('payment_methods', ['card']);
        $this->getJson('/api/v1/auth/me', ['CF-IPCountry' => 'KE'])->assertJsonPath('user.country', 'DE')->assertJsonPath('user.country_chosen', true);

        // back to automatic: the IP decides again
        $this->putJson('/api/v1/settings', ['country' => null])->assertOk()->assertJsonPath('country', null);
        $this->getJson('/api/v1/auth/me', ['CF-IPCountry' => 'NG'])->assertJsonPath('user.country', 'NG')->assertJsonPath('user.country_chosen', false);
        $this->putJson('/api/v1/settings', ['country' => 'Kenya'])->assertStatus(422);
    }

    public function test_phone_validation_does_not_suggest_one_country(): void
    {
        $this->actingAs($this->customer());
        $msg = $this->postJson('/api/v1/telegram/phone', ['phone' => '0712'])->assertStatus(422)->json('errors.phone.0');
        $this->assertStringNotContainsString('+254', $msg);
    }
}
