<?php

namespace Tests\Feature;

use App\Pipstream\EngineHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EngineHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_shows_engine_up_down_and_older_code(): void
    {
        $admin = $this->customer(['role' => 'admin']);
        $site = EngineHealth::siteCode();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $site);
        $up = ['intake' => ['ok' => true, 'seconds_ago' => 2], 'risk' => ['ok' => true, 'seconds_ago' => 1], 'executor' => ['ok' => true, 'seconds_ago' => 3]];

        Http::fake(['*/health' => Http::sequence()
            ->push(['ok' => true, 'code' => $site, 'workers' => $up])
            ->push(['ok' => true, 'code' => 'abcdefabcdef', 'workers' => $up])
            ->push(['ok' => false, 'code' => $site, 'workers' => ['risk' => ['ok' => false, 'seconds_ago' => null]] + $up], 503)
            ->pushFailedConnection()]);
        $this->actingAs($admin)->getJson('/api/v1/admin/system')->assertOk()
            ->assertJsonPath('engine.ok', true)->assertJsonPath('engine.same_code', true);
        $this->getJson('/api/v1/admin/system')->assertJsonPath('engine.same_code', false);   // older engine code
        $this->getJson('/api/v1/admin/system')->assertJsonPath('engine.reachable', true)->assertJsonPath('engine.ok', false);
        $this->getJson('/api/v1/admin/system')->assertJsonPath('engine.reachable', false);
    }
}
