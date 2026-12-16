<?php

namespace Tests\Feature;

use App\Models\User;
use App\Pipstream\Visitors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LandingVisitorsTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    public function test_visits_are_recorded_located_linked_to_signup_and_listed_for_the_superadmin(): void
    {
        Http::fake(['ipinfo.io/*' => Http::response(['ip' => '41.90.1.2', 'city' => 'Nairobi', 'region' => 'Nairobi County', 'country' => 'KE', 'org' => 'AS33771 Safaricom'])]);
        $server = ['REMOTE_ADDR' => '41.90.1.2', 'HTTP_USER_AGENT' => self::PHONE];

        $this->withServerVariables($server)->postJson('/api/v1/visit', ['path' => '/', 'referrer' => 'https://www.facebook.com/x', 'utm_source' => 'fb'])->assertNoContent();
        $this->withServerVariables($server)->postJson('/api/v1/visit', ['path' => '/'])->assertNoContent();
        // bots are not counted
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8', 'HTTP_USER_AGENT' => 'Googlebot/2.1'])->postJson('/api/v1/visit', ['path' => '/'])->assertNoContent();

        $v = DB::table('landing_visits')->orderBy('id')->get();
        $this->assertCount(2, $v);
        $this->assertSame($v[0]->visitor_id, $v[1]->visitor_id);
        $this->assertSame('mobile', $v[0]->device);
        $this->assertSame('Safari', $v[0]->browser);
        $this->assertSame('facebook.com', $v[0]->referrer_host);

        app(Visitors::class)->locate($v[0]->id);
        app(Visitors::class)->locate($v[1]->id); // reuses the first lookup
        Http::assertSentCount(1);
        $this->assertSame('Nairobi', DB::table('landing_visits')->find($v[1]->id)->city);

        // signing up links the visitor's visits to the account
        $this->withServerVariables($server)->postJson('/api/v1/auth/register', ['name' => 'Wanjiku', 'email' => 'wanjiku@example.com', 'password' => 'long-enough-1', 'accept_terms' => true])->assertOk();
        $uid = User::where('email', 'wanjiku@example.com')->value('id');
        $this->assertSame(2, DB::table('landing_visits')->where('user_id', $uid)->count());
        $this->postJson('/api/v1/auth/logout');

        $admin = User::forceCreate(['name' => 'A', 'email' => 'a@example.com', 'password' => 'secret-pass-1', 'role' => 'admin']);
        $this->actingAs($admin)->getJson('/api/v1/ops-test-console-path/visitors')->assertForbidden();
        $sa = User::forceCreate(['name' => 'S', 'email' => 's@example.com', 'password' => 'secret-pass-1', 'role' => 'superadmin']);
        $r = $this->actingAs($sa)->getJson('/api/v1/ops-test-console-path/visitors?days=7')->assertOk()
            ->assertJsonPath('summary.visitors', 1)->assertJsonPath('summary.views', 2)->assertJsonPath('summary.signed_up', 1)
            ->assertJsonPath('rows.0.ip', '41.90.1.2')->assertJsonPath('rows.0.city', 'Nairobi')->assertJsonPath('rows.0.country', 'KE')
            ->assertJsonPath('rows.0.email', 'wanjiku@example.com')->assertJsonPath('rows.0.views', 2)->assertJsonPath('rows.0.referrer', 'facebook.com')
            ->assertJsonPath('countries.0.key', 'KE');
        $this->getJson('/api/v1/ops-test-console-path/visitors?q=nairobi')->assertJsonCount(1, 'rows');
        $this->getJson('/api/v1/ops-test-console-path/visitors?country=US')->assertJsonCount(0, 'rows');
    }

    public function test_metrics_filters_and_pages(): void
    {
        $row = fn (string $vid, string $ip, array $x = []) => DB::table('landing_visits')->insert($x + [
            'visitor_id' => $vid, 'ip' => $ip, 'device' => 'mobile', 'browser' => 'Chrome', 'os' => 'Android', 'path' => '/', 'created_at' => now()->subHour(),
        ]);
        // 60 people from Kenya, one of them came back after an earlier visit and clicked through to /pricing
        for ($i = 0; $i < 60; $i++) {
            $row("p{$i}", "41.90.0.{$i}", ['country' => 'KE', 'city' => 'Nairobi', 'org' => 'AS33771 Safaricom', 'referrer_host' => $i < 10 ? 'facebook.com' : null]);
        }
        $row('old', '41.90.0.1', ['country' => 'KE', 'created_at' => now()->subDays(20)]);
        $row('p1', '41.90.0.1', ['path' => '/pricing', 'country' => 'KE', 'created_at' => now()->subMinutes(30)]);
        // 3 cloud servers
        for ($i = 0; $i < 3; $i++) {
            $row("c{$i}", "34.1.1.{$i}", ['country' => 'US', 'city' => 'Council Bluffs', 'org' => 'AS15169 Google LLC', 'device' => 'desktop']);
        }
        // last week, for the comparison
        $row('w', '41.90.9.9', ['country' => 'KE', 'created_at' => now()->subDays(9)]);

        $sa = User::forceCreate(['name' => 'S', 'email' => 's@example.com', 'password' => 'secret-pass-1', 'role' => 'superadmin']);
        $r = $this->actingAs($sa)->getJson('/api/v1/ops-test-console-path/visitors?days=7')->assertOk()
            ->assertJsonPath('summary.visitors', 63)->assertJsonPath('summary.views', 64)->assertJsonPath('summary.hosting', 3)
            ->assertJsonPath('summary.returning', 1)->assertJsonPath('summary.bounces', 62)
            ->assertJsonPath('previous.visitors', 1)
            ->assertJsonPath('total', 63)->assertJsonPath('page', 1)->assertJsonCount(50, 'rows')
            ->assertJsonPath('countries.0.key', 'KE')->assertJsonPath('referrers.0.key', '')->assertJsonPath('referrers.1.key', 'facebook.com')
            ->assertJsonPath('landing.0.key', '/')->assertJsonPath('networks.0.hosting', false)->assertJsonPath('networks.1.hosting', true);
        $this->assertSame(64, array_sum(array_column($r->json('series'), 'views')));
        $this->assertGreaterThanOrEqual(63, array_sum($r->json('hours')));

        $this->getJson('/api/v1/ops-test-console-path/visitors?days=7&page=2')->assertJsonCount(13, 'rows')->assertJsonPath('page', 2);
        $this->getJson('/api/v1/ops-test-console-path/visitors?days=7&page=9')->assertJsonPath('page', 2); // past the end shows the last page
        $this->getJson('/api/v1/ops-test-console-path/visitors?days=7&traffic=people')->assertJsonPath('summary.visitors', 60)->assertJsonPath('summary.hosting', 0);
        $this->getJson('/api/v1/ops-test-console-path/visitors?days=7&traffic=hosting')->assertJsonPath('total', 3)->assertJsonPath('rows.0.hosting', true);
        $this->getJson('/api/v1/ops-test-console-path/visitors?days=7&source=facebook.com')->assertJsonPath('summary.visitors', 10);
        $this->getJson('/api/v1/ops-test-console-path/visitors?days=7&source=direct&device=desktop')->assertJsonPath('summary.visitors', 3);
        $this->getJson('/api/v1/ops-test-console-path/visitors?days=1')->assertJsonPath('unit', 'hour')->assertJsonCount(25, 'series');
    }
}
