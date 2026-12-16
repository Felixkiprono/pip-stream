<?php

namespace Tests;

use App\Models\User;
use App\Pipstream\Accounts;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Redis;

abstract class TestCase extends BaseTestCase
{
    /** A sealed-box keypair standing in for the engine's executor key. */
    protected string $executorSecret;

    protected function setUp(): void
    {
        parent::setUp();
        $kp = sodium_crypto_box_keypair();
        $this->executorSecret = $kp;
        config(['pipstream.executor_public_key' => base64_encode(sodium_crypto_box_publickey($kp))]);
        // isolate streams per test run
        config(['pipstream.stream_prefix' => 'pstest'.getmypid()]);
        $r = Redis::connection('streams')->client();
        foreach ($r->keys('pstest'.getmypid().':*') as $k) {
            $r->del($k);
        }
    }

    /**
     * Signed in as this user. Staff also get an authenticator and a browser that passed its code,
     * as after a real admin sign-in (tests of the code step itself sign in through the API).
     */
    public function actingAs(\Illuminate\Contracts\Auth\Authenticatable $user, $guard = null)
    {
        if ($user instanceof User && $user->isStaff() && ! $this->keepTwoFactorOff) {
            if (! \App\Pipstream\Security\StaffTwoFactor::enabled($user)) {
                $user->forceFill(['totp_secret' => \App\Pipstream\Security\Totp::secret(), 'totp_confirmed_at' => now()])->save();
            }
            $this->withSession([\App\Pipstream\Security\StaffTwoFactor::SESSION => now()->timestamp]);
        }

        return parent::actingAs($user, $guard);
    }

    /** Set in a test to sign staff in without the authenticator step done. */
    protected bool $keepTwoFactorOff = false;

    /** New accounts get a welcome notice in their Inbox; tests about alerts start with an empty one. */
    protected bool $keepWelcome = false;

    protected function customer(array $attrs = []): User
    {
        $u = User::create($attrs + ['name' => 'Wanjiru', 'email' => 'w'.uniqid().'@example.com', 'password' => 'secret-pass-1']);
        app(Accounts::class)->onboard($u);
        if (! $this->keepWelcome) {
            $u->notifications()->delete();
        }

        return $u;
    }

    protected function streamEvents(string $topic): array
    {
        $r = Redis::connection('streams')->client();
        $out = [];
        foreach ($r->xRange(config('pipstream.stream_prefix').':stream:'.$topic, '-', '+') ?: [] as $f) {
            $out[] = json_decode($f['e'], true);
        }

        return $out;
    }
}
