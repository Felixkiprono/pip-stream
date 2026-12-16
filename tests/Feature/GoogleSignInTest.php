<?php

namespace Tests\Feature;

use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\SecurityCode;
use App\Notifications\SecurityNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** "Continue with Google": PKCE round trip, safe account linking, consent, two-step sign-in. */
class GoogleSignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.client_id' => 'cid.apps.googleusercontent.com', 'services.google.client_secret' => 'shh', 'app.url' => 'https://pips.stream']);
        Notification::fake();
        Http::fake(['oauth2.googleapis.com/*' => fn () => Http::response(['id_token' => $this->idToken, 'access_token' => 'x'])]);
    }

    private string $idToken = '';

    /** Goes to Google and comes back as the given person. */
    private function viaGoogle(array $claims, string $start = '/auth/google'): \Illuminate\Testing\TestResponse
    {
        $to = $this->get($start)->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $to);
        parse_str(parse_url($to, PHP_URL_QUERY), $q);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame('https://pips.stream/auth/google/callback', $q['redirect_uri']);
        $payload = $claims + ['iss' => 'https://accounts.google.com', 'aud' => 'cid.apps.googleusercontent.com', 'exp' => time() + 300,
            'nonce' => $q['nonce'], 'email_verified' => true, 'name' => 'Amina W'];
        $b64 = fn ($a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');
        $this->idToken = $b64(['alg' => 'RS256']).'.'.$b64($payload).'.sig';

        return $this->get('/auth/google/callback?'.http_build_query(['state' => $q['state'], 'code' => 'c0de']));
    }

    public function test_new_customer_from_signup_with_terms_gets_an_account_and_is_signed_in(): void
    {
        $this->viaGoogle(['sub' => 'g-1', 'email' => 'New.Person@gmail.com'], '/auth/google?terms=1')->assertRedirect('/app');
        $u = User::where('email', 'new.person@gmail.com')->firstOrFail();
        $this->assertAuthenticatedAs($u);
        $this->assertFalse($u->has_password);
        $this->assertNotNull($u->email_verified_at);
        $this->assertSame('g-1', $u->socialAccounts()->value('provider_id'));
        $this->assertTrue(DB::table('legal_acceptances')->where('user_id', $u->id)->exists());
        $this->assertTrue($u->brokerAccounts()->where('connector', 'paper')->exists());
        $this->assertSame('google', DB::table('login_sessions')->where('user_id', $u->id)->value('how'));
    }

    public function test_new_customer_without_ticked_terms_must_accept_them_first(): void
    {
        $this->viaGoogle(['sub' => 'g-2', 'email' => 'amina@gmail.com'])->assertRedirect('/signup?google=terms');
        $this->assertGuest();
        $this->assertSame(0, User::count());
        $this->getJson('/api/v1/auth/google/pending')->assertJsonPath('google.email', 'amina@gmail.com');
        $this->postJson('/api/v1/auth/google/complete', [])->assertStatus(422)->assertJsonValidationErrors('accept_terms');
        $this->postJson('/api/v1/auth/google/complete', ['accept_terms' => true])->assertOk()->assertJsonPath('user.email', 'amina@gmail.com');
        $this->assertAuthenticated();
    }

    public function test_company_address_never_verified_needs_the_password_once(): void
    {
        $u = $this->customer(['email' => 'amina@example.com']);
        $this->viaGoogle(['sub' => 'g-3', 'email' => 'amina@example.com'])->assertRedirect('/login?google=password');
        $this->assertGuest();
        $this->assertSame(0, SocialAccount::count());
        // the password once links it
        $this->postJson('/api/v1/auth/login', ['email' => 'amina@example.com', 'password' => 'secret-pass-1'])->assertOk();
        $this->assertSame('g-3', $u->socialAccounts()->value('provider_id'));
        Notification::assertSentTo($u, SecurityNotice::class, fn ($n) => $n->kind === 'google_linked');
        // from now on Google alone signs in
        $this->postJson('/api/v1/auth/logout');
        $this->viaGoogle(['sub' => 'g-3', 'email' => 'amina@example.com'])->assertRedirect('/app');
        $this->assertAuthenticatedAs($u);
    }

    public function test_verified_company_address_links_straight_away(): void
    {
        $u = $this->customer(['email' => 'amina@example.com']);
        $u->forceFill(['email_verified_at' => now()])->save();
        $this->viaGoogle(['sub' => 'g-9', 'email' => 'amina@example.com'])->assertRedirect('/app');
        $this->assertAuthenticatedAs($u);
    }

    public function test_gmail_opens_the_existing_account_and_signs_out_unproven_sessions(): void
    {
        $u = $this->customer(['email' => 'amina@gmail.com']);
        // someone already signed in with the password on another device
        $this->postJson('/api/v1/auth/login', ['email' => 'amina@gmail.com', 'password' => 'secret-pass-1'])->assertOk();
        $other = DB::table('login_sessions')->where('user_id', $u->id)->value('id');
        $this->postJson('/api/v1/auth/logout');
        DB::table('login_sessions')->where('id', $other)->update(['ended_at' => null, 'end_reason' => null]);

        $this->viaGoogle(['sub' => 'g-4', 'email' => 'amina@gmail.com'])->assertRedirect('/app');
        $this->assertAuthenticatedAs($u);
        $this->assertNotNull($u->fresh()->email_verified_at);
        $this->assertSame('g-4', $u->socialAccounts()->value('provider_id'));
        $this->assertNotNull(DB::table('login_sessions')->where('id', $other)->value('ended_at'));
        $this->assertNull(DB::table('login_sessions')->where('user_id', $u->id)->where('how', 'google')->value('ended_at'));
    }

    public function test_two_step_sign_in_still_asks_for_the_code(): void
    {
        $u = $this->customer(['email' => 'amina@example.com']);
        $u->forceFill(['two_factor_email_at' => now()])->save();
        SocialAccount::create(['user_id' => $u->id, 'provider' => 'google', 'provider_id' => 'g-5', 'email' => 'amina@example.com']);
        $this->viaGoogle(['sub' => 'g-5', 'email' => 'amina@example.com'])->assertRedirect('/login?step=code');
        $this->assertGuest();
        $this->getJson('/api/v1/auth/2fa/pending')->assertJsonPath('two_factor.minutes', 10);
        $code = null;
        Notification::assertSentTo($u, SecurityCode::class, function ($n) use (&$code) { $code = $n->code; return true; });
        $this->postJson('/api/v1/auth/2fa', ['code' => $code])->assertOk();
        $this->assertAuthenticatedAs($u);
        $this->assertSame('google_two_factor', DB::table('login_sessions')->where('user_id', $u->id)->value('how'));
    }

    public function test_bad_state_wrong_audience_and_unverified_email_are_refused(): void
    {
        $this->get('/auth/google/callback?state=nope&code=x')->assertRedirect('/login?google=expired');
        $this->viaGoogle(['sub' => 'g-6', 'email' => 'x@gmail.com', 'aud' => 'someone-else'], '/auth/google?terms=1')->assertRedirect('/login?google=failed');
        $this->viaGoogle(['sub' => 'g-6', 'email' => 'x@gmail.com', 'email_verified' => false], '/auth/google?terms=1')->assertRedirect('/login?google=unverified');
        $this->assertSame(0, User::count());
        $this->assertGuest();
    }

    public function test_suspended_accounts_cannot_sign_in_with_google(): void
    {
        $u = $this->customer(['email' => 'amina@example.com']);
        $u->forceFill(['status' => 'suspended'])->save();
        SocialAccount::create(['user_id' => $u->id, 'provider' => 'google', 'provider_id' => 'g-7', 'email' => 'amina@example.com']);
        $this->viaGoogle(['sub' => 'g-7', 'email' => 'amina@example.com'])->assertRedirect('/login?google=suspended');
        $this->assertGuest();
    }

    public function test_connect_and_disconnect_from_security(): void
    {
        $u = $this->customer(['email' => 'amina@example.com']);
        $this->actingAs($u);
        $url = $this->postJson('/api/v1/security/google')->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $b64 = fn ($a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');
        $this->idToken = ('h.'.$b64(['iss' => 'accounts.google.com', 'aud' => 'cid.apps.googleusercontent.com',
            'exp' => time() + 300, 'nonce' => $q['nonce'], 'sub' => 'g-8', 'email' => 'other@gmail.com', 'email_verified' => true]).'.s');
        $this->get('/auth/google/callback?'.http_build_query(['state' => $q['state'], 'code' => 'c']))->assertRedirect('/app/security?google=connected');
        $this->getJson('/api/v1/security')->assertJsonPath('google.email', 'other@gmail.com')->assertJsonPath('google.linked', true);
        $this->deleteJson('/api/v1/security/google')->assertOk()->assertJsonPath('google.linked', false);
        Notification::assertSentTo($u, SecurityNotice::class, fn ($n) => $n->kind === 'google_unlinked');

        $g = $this->customer(['email' => 'g@example.com']);
        $g->forceFill(['has_password' => false])->save();
        $this->actingAs($g)->deleteJson('/api/v1/security/google')->assertStatus(422);
    }

    public function test_superadmin_sets_the_client_and_secret_is_never_shown(): void
    {
        config(['services.google.client_id' => null, 'services.google.client_secret' => null]);
        $this->getJson('/api/v1/auth/google/enabled')->assertJsonPath('enabled', false);
        $this->get('/auth/google')->assertRedirect('/login?google=off');
        $admin = $this->customer(['email' => 'boss@example.com']);
        $admin->forceFill(['role' => 'superadmin'])->save();
        $this->actingAs($admin)->putJson('/api/v1/ops-test-console-path/google-signin', ['client_id' => 'abc.apps.googleusercontent.com', 'client_secret' => 'GOCSPX-secret1234'])
            ->assertOk()->assertJsonPath('configured', true)->assertJsonPath('secret_hint', '••••1234')->assertJsonMissing(['client_secret' => 'GOCSPX-secret1234']);
        $this->getJson('/api/v1/auth/google/enabled')->assertJsonPath('enabled', true);
    }
}
