<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StatusPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_working_when_nothing_is_open(): void
    {
        $this->getJson('/api/v1/status')->assertOk()->assertJsonPath('overall', 'ok')
            ->assertJsonPath('components.0.state', 'ok')->assertJsonCount(4, 'components');
    }

    public function test_platform_incidents_show_without_customer_alerts_or_details(): void
    {
        $u = $this->customer();
        DB::table('system_alerts')->insert([
            ['key' => 'engine:risk', 'severity' => 'error', 'title' => 'Engine risk worker down', 'detail' => 'internal detail', 'user_id' => null, 'started_at' => now()->subMinutes(5), 'resolved_at' => null],
            ['key' => 'worker:queue', 'severity' => 'error', 'title' => 'Queue down', 'detail' => null, 'user_id' => null, 'started_at' => now()->subDays(2), 'resolved_at' => now()->subDays(2)->addMinutes(9)],
            ['key' => "ea:ba_1", 'severity' => 'warn', 'title' => 'MetaTrader offline: Exness 1234', 'detail' => 'secret', 'user_id' => $u->id, 'started_at' => now(), 'resolved_at' => null],
        ]);
        Cache::forget('public-status');
        $r = $this->getJson('/api/v1/status')->assertOk();
        $r->assertJsonPath('overall', 'down');
        $states = collect($r->json('components'))->pluck('state', 'id');
        $this->assertSame('down', $states['trades']);
        $this->assertSame('ok', $states['alerts']); // resolved two days ago
        $this->assertCount(2, $r->json('incidents'));
        $body = $r->getContent();
        foreach (['internal detail', 'Exness', 'secret', 'engine:risk', $u->id] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    public function test_pages_carry_security_headers(): void
    {
        $this->get('/status')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeaderMissing('Strict-Transport-Security'); // only over https in production
    }
}
