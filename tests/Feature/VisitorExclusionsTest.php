<?php

namespace Tests\Feature;

use App\Models\User;
use App\Pipstream\Visitors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The team's own browsing (staff accounts, their browsers, listed IPs) never shows up as visitors. */
class VisitorExclusionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(); // no IP lookups
    }

    private const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';

    private function visit(string $ip, array $cookies = []): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => self::UA])->withCredentials()->withCookies($cookies)
            ->postJson('/api/v1/visit', ['path' => '/'])->assertNoContent();
        $this->flushSession();
    }

    private function row(string $vid, string $ip, ?string $user = null): void
    {
        DB::table('landing_visits')->insert(['visitor_id' => $vid, 'ip' => $ip, 'user_id' => $user, 'path' => '/', 'device' => 'desktop', 'created_at' => now()]);
    }

    public function test_listed_ips_and_marked_browsers_are_not_recorded_and_past_staff_visits_are_hidden(): void
    {
        $sa = User::forceCreate(['name' => 'S', 'email' => 's@example.com', 'password' => 'secret-pass-1', 'role' => 'superadmin']);
        $this->actingAs($sa)->putJson('/api/v1/ops-test-console-path/visitors/exclusions', ['ips' => ['41.90.1.2', '102.68.0.0/16', 'nope']])->assertUnprocessable();
        $this->putJson('/api/v1/ops-test-console-path/visitors/exclusions', ['ips' => ['41.90.1.2', ' 102.68.0.0/16 ', '']])->assertOk()
            ->assertJsonPath('ips', ['41.90.1.2', '102.68.0.0/16']);
        $this->assertDatabaseHas('audit_log', ['action' => 'visitor_exclusions_updated', 'actor' => $sa->id]);
        $this->app['auth']->forgetGuards();

        $this->visit('41.90.1.2');                                    // listed IP
        $this->visit('102.68.44.9');                                  // inside a listed range
        $this->visit('197.1.1.1');                                    // a real visitor
        $this->visit('197.1.1.1', [Visitors::NO_TRACK_COOKIE => '1']); // "don't count this browser"
        $this->assertSame(['197.1.1.1'], DB::table('landing_visits')->pluck('ip')->all());

        // visits recorded before: an excluded IP, and a browser session that later signed in as staff
        $this->row('old-ip', '41.90.1.2');
        $this->row('staff-browser', '196.2.2.2');
        $this->row('staff-browser', '196.2.2.2', $sa->id);
        $this->row('customer', '105.3.3.3');
        $this->defaultCookies = [];
        $this->actingAs($sa)->getJson('/api/v1/ops-test-console-path/visitors?days=7')->assertOk()
            ->assertJsonPath('summary.visitors', 2)->assertJsonPath('summary.all_time', 2)->assertJsonCount(2, 'rows')
            ->assertJsonPath('exclusions.ips', ['41.90.1.2', '102.68.0.0/16'])->assertJsonPath('exclusions.browser', false);

        // the toggle sets and clears the cookie
        $this->putJson('/api/v1/ops-test-console-path/visitors/exclusions/browser', ['excluded' => true])->assertOk()
            ->assertJsonPath('browser', true)->assertCookie(Visitors::NO_TRACK_COOKIE, '1');
        Cookie::unqueue(Visitors::NO_TRACK_COOKIE); // queued by the staff session start above; a fresh request in real life
        $this->putJson('/api/v1/ops-test-console-path/visitors/exclusions/browser', ['excluded' => false])->assertOk()
            ->assertJsonPath('browser', false)->assertCookieExpired(Visitors::NO_TRACK_COOKIE);

        // only the superadmin manages this
        $admin = User::forceCreate(['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-pass-1', 'role' => 'admin']);
        $this->actingAs($admin)->putJson('/api/v1/ops-test-console-path/visitors/exclusions', ['ips' => []])->assertForbidden();
    }

    public function test_a_staff_sign_in_marks_the_browser_and_claims_its_earlier_visits(): void
    {
        User::forceCreate(['name' => 'S', 'email' => 's@example.com', 'password' => 'secret-pass-1', 'role' => 'superadmin']);
        $server = ['REMOTE_ADDR' => '196.2.2.2', 'HTTP_USER_AGENT' => self::UA];
        $this->withServerVariables($server)->postJson('/api/v1/visit', ['path' => '/'])->assertNoContent();
        $this->assertSame(1, DB::table('landing_visits')->count());

        $this->withServerVariables($server)->postJson('/api/v1/ops-test-console-path/login', ['email' => 's@example.com', 'password' => 'secret-pass-1'])
            ->assertOk()->assertCookie(Visitors::NO_TRACK_COOKIE, '1');
        $this->assertNotNull(DB::table('landing_visits')->value('user_id'));

        // customers signing in are still counted as usual
        User::forceCreate(['name' => 'C', 'email' => 'c@example.com', 'password' => 'secret-pass-1', 'role' => 'customer']);
        $this->postJson('/api/v1/auth/logout');
        Cookie::unqueue(Visitors::NO_TRACK_COOKIE); // a fresh request in real life; the test app keeps its cookie queue
        $this->withServerVariables($server)->postJson('/api/v1/auth/login', ['email' => 'c@example.com', 'password' => 'secret-pass-1'])
            ->assertOk()->assertCookieMissing(Visitors::NO_TRACK_COOKIE);
    }
}
