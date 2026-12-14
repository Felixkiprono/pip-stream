<?php

namespace App\Pipstream\Security\Google;

use App\Models\PlatformSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Talks to Google to learn who somebody is (OpenID Connect, authorization code + PKCE). Only
 * "openid email profile" is asked for, and the access token is dropped straight away.
 * Adapted from NanoDeploi's SignInProviders.
 */
class GoogleClient
{
    public const SETTING = 'signin_google';

    /** @return array{id: string, secret: string, source: ?string} env first, then Admin → Email & sign-in */
    public function client(): array
    {
        $env = (array) config('services.google');
        if (filled($env['client_id'] ?? null) && filled($env['client_secret'] ?? null)) {
            return ['id' => (string) $env['client_id'], 'secret' => (string) $env['client_secret'], 'source' => 'env'];
        }
        $saved = PlatformSetting::read(self::SETTING) ?? [];

        return ['id' => (string) ($saved['client_id'] ?? ''), 'secret' => (string) ($saved['client_secret'] ?? ''), 'source' => $saved === [] ? null : 'admin'];
    }

    public function configured(): bool
    {
        $c = $this->client();

        return $c['id'] !== '' && $c['secret'] !== '';
    }

    /** From APP_URL, never the request's Host header: it is where Google sends the code. */
    public static function callbackUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/auth/google/callback';
    }

    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public function authUrl(string $state, string $verifier, string $nonce): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $this->client()['id'], 'redirect_uri' => self::callbackUrl(), 'response_type' => 'code',
            'scope' => 'openid email profile', 'state' => $state, 'nonce' => $nonce,
            'code_challenge' => self::challenge($verifier), 'code_challenge_method' => 'S256', 'prompt' => 'select_account',
        ]);
    }

    public function identify(string $code, string $verifier, string $nonce): Identity
    {
        $client = $this->client();
        $res = $this->ok(Http::asForm()->acceptJson()->timeout(15)->post('https://oauth2.googleapis.com/token', [
            'client_id' => $client['id'], 'client_secret' => $client['secret'], 'code' => $code, 'code_verifier' => $verifier,
            'redirect_uri' => self::callbackUrl(), 'grant_type' => 'authorization_code',
        ]));
        // The ID token comes straight from Google over TLS, so its signature needs no second check.
        $token = $res->json('id_token');
        $part = is_string($token) ? (explode('.', $token)[1] ?? '') : '';
        $claims = json_decode((string) base64_decode(strtr($part, '-_', '+/')), true);
        $expected = is_array($claims)
            && in_array($claims['iss'] ?? null, ['https://accounts.google.com', 'accounts.google.com'], true)
            && ($claims['aud'] ?? null) === $client['id']
            && is_int($claims['exp'] ?? null) && $claims['exp'] > now()->getTimestamp() - 60
            && is_string($claims['nonce'] ?? null) && hash_equals($nonce, $claims['nonce'])
            && is_string($claims['sub'] ?? null) && $claims['sub'] !== '' && strlen($claims['sub']) <= 100;
        if (! $expected) {
            throw new SignInRefused('failed');
        }
        if (($claims['email_verified'] ?? null) !== true) {
            throw new SignInRefused('unverified');
        }
        $email = is_string($claims['email'] ?? null) ? mb_strtolower(trim($claims['email'])) : '';
        if (strlen($email) > 190 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new SignInRefused('unverified');
        }
        $name = is_string($claims['name'] ?? null) ? trim((string) preg_replace('/[\p{C}<>]+/u', ' ', $claims['name'])) : '';

        return new Identity($claims['sub'], $email, $name !== '' ? mb_substr($name, 0, 80) : explode('@', $email)[0]);
    }

    /** Only the status is reported: bodies here hold codes and tokens. */
    private function ok(Response $response): Response
    {
        $error = $response->json('error');
        if (! $response->successful() || is_string($error)) {
            report(new \RuntimeException('Google sign-in answered '.$response->status().(is_string($error) && preg_match('/^[a-z_]{1,60}$/', $error) ? " ({$error})" : '')));
            throw new SignInRefused('failed');
        }

        return $response;
    }
}
