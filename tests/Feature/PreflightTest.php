<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PreflightTest extends TestCase
{
    use RefreshDatabase;

    public function test_preflight_fails_on_missing_settings_and_prints_no_secrets(): void
    {
        config(['pipstream.engine_url' => 'http://127.0.0.1:1', 'pipstream.bot_token' => null, 'pipstream.bot_webhook_secret' => null]);
        $this->artisan('pipstream:preflight')
            ->expectsOutputToContain('PASS  Database answers')
            ->expectsOutputToContain('FAIL  Bot token is set')
            ->doesntExpectOutputToContain((string) config('app.key'))
            ->assertExitCode(1);
    }
}
