<?php

namespace App\Pipstream;

use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * The engine is its own service (its own container and deploy). This asks it how it is:
 * GET {engine_url}/health answers every worker's heartbeat and a hash of the code it runs,
 * which is compared with the engine code shipped with this website, so a deploy that rebuilt
 * the site but not the engine shows up as "older code".
 */
class EngineHealth
{
    /** @return array{reachable: bool, ok: bool, code: ?string, site_code: ?string, same_code: ?bool, workers: array, error: ?string} */
    public static function check(): array
    {
        $site = self::siteCode();
        try {
            $res = Http::timeout(3)->get(rtrim(config('pipstream.engine_url'), '/').'/health');
            $j = $res->json() ?: [];
            $code = $j['code'] ?? null;

            return ['reachable' => true, 'ok' => $res->successful() && ($j['ok'] ?? true), 'code' => $code, 'site_code' => $site,
                'same_code' => $code && $site ? $code === $site : null, 'workers' => $j['workers'] ?? [], 'error' => null];
        } catch (Throwable $e) {
            return ['reachable' => false, 'ok' => false, 'code' => null, 'site_code' => $site, 'same_code' => null,
                'workers' => [], 'error' => 'not reachable at '.config('pipstream.engine_url')];
        }
    }

    /**
     * The admin "Test engine" button: every step from "can we find the engine" to "does it parse a
     * signal", each ok/fail with the reason in plain words, plus what the engine's supervisor last
     * wrote to Redis (a crashing worker's last log lines), which shows even when HTTP is down.
     *
     * @param  mixed  $redis  a Redis client (get), or null
     * @return array{ok: bool, summary: string, steps: array, last_error: ?array, supervisor: ?array}
     */
    public static function test($redis = null): array
    {
        $steps = [];
        $step = function (string $name, string $state, string $detail) use (&$steps) {
            $steps[] = compact('name', 'state', 'detail'); // ok | warn | fail | skip
        };
        $url = rtrim((string) config('pipstream.engine_url'), '/');
        $host = parse_url($url, PHP_URL_HOST) ?: $url;
        $port = parse_url($url, PHP_URL_PORT) ?: 80;

        // 1 · supervisor (Redis): is the engine container alive at all, and what did it last say?
        $p = config('pipstream.stream_prefix');
        $sup = $lastError = null;
        $beat = null;
        try {
            $beat = $redis?->get("{$p}:health:engine");
            $sup = json_decode((string) ($redis?->get("{$p}:health:engine:status") ?? ''), true) ?: null;
            $lastError = json_decode((string) ($redis?->get("{$p}:health:engine:lasterror") ?? ''), true) ?: null;
        } catch (Throwable $e) {
            $step('Redis', 'fail', 'The website can\'t read Redis, so it can\'t see the engine\'s reports.');
        }
        $age = $beat ? microtime(true) - (float) $beat : null;
        $workerBeats = [];
        foreach (['intake', 'risk', 'executor'] as $w) {
            try {
                $b = $redis?->get("{$p}:health:{$w}");
            } catch (Throwable $e) {
                $b = null;
            }
            if ($b && microtime(true) - (float) $b < 30) {
                $workerBeats[] = $w;
            }
        }
        if ($age !== null && $age < 60) {
            $restarts = collect($sup['workers'] ?? [])->map(fn ($w, $n) => ($w['restarts'] ?? 0) ? "{$n} restarted {$w['restarts']}×" : null)->filter()->implode(', ');
            $step('Engine container', $restarts ? 'warn' : 'ok', 'running'.(isset($sup['started_at']) ? ' for '.self::ago(microtime(true) - $sup['started_at']) : '')
                .($restarts ? " · {$restarts}" : ''));
        } elseif ($workerBeats) {
            $step('Engine container', 'warn', 'running ('.implode(', ', $workerBeats).' reporting), but its supervisor doesn\'t report crash details: '
                .'set PS_REDIS_APPLY_ACL=1 on the engine, or redeploy it if it runs older code.');
        } else {
            $step('Engine container', 'fail', $beat ? 'stopped reporting '.self::ago($age).' ago: the container stopped or was removed.'
                : 'has never reported: the engine container isn\'t running, or runs code from before this check. In NanoDeploi open the site → Services → Extra services → engine: deploy it and open its logs.');
        }
        if (! empty($sup['database'])) {
            $wait = (string) ($sup['waiting'] ?? '');
            $step('Postgres', str_contains($wait, 'Postgres') ? 'fail' : 'ok', str_contains($wait, 'Postgres')
                ? 'waiting: '.collect(explode('; ', $wait))->first(fn ($x) => str_starts_with($x, 'Postgres')) : $sup['database']);
            $step('Redis', str_contains($wait, 'Redis') ? 'fail' : 'ok', str_contains($wait, 'Redis')
                ? 'waiting: '.collect(explode('; ', $wait))->first(fn ($x) => str_starts_with($x, 'Redis')) : $sup['redis']);
            foreach ($sup['notes'] ?? [] as $note) {
                $step('Engine settings', 'warn', $note);
            }
        }
        if (! empty($sup['acl_error'])) {
            $step('Redis users', 'fail', 'The engine couldn\'t create its Redis users: '.$sup['acl_error']);
        }

        // 2 · name lookup: is there a service called "engine" on the site's network?
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if ($ip === $host && ! filter_var($host, FILTER_VALIDATE_IP)) {
            $step('Find the engine', 'fail', "No service named \"{$host}\" on the site's network. The engine service isn't running, or has another name (PS_ENGINE_URL is {$url}).");
            $http = null;
        } else {
            $step('Find the engine', 'ok', "{$host} → {$ip}");
            // 3 · HTTP health
            $http = null;
            try {
                $res = Http::timeout(4)->get($url.'/health');
                $http = $res->json() ?: [];
                $step('Engine answers', 'ok', "{$url}/health answered {$res->status()}");
            } catch (Throwable $e) {
                $m = $e->getMessage();
                $why = match (true) {
                    str_contains($m, 'refused') => "The container is there but nothing listens on port {$port}: it is starting, or the intake worker (which serves this port) keeps crashing.",
                    str_contains($m, 'timed out') || str_contains($m, 'cURL error 28') => 'No answer within 4 seconds: the engine is stuck or overloaded.',
                    default => 'Error: '.mb_substr($m, 0, 200),
                };
                $step('Engine answers', 'fail', $why);
            }
        }

        // 4 · workers + code
        if ($http !== null) {
            foreach (['intake', 'risk', 'executor'] as $w) {
                $wk = $http['workers'][$w] ?? null;
                $step(ucfirst($w).' worker', ($wk['ok'] ?? false) ? 'ok' : 'fail', ($wk['ok'] ?? false)
                    ? 'heartbeat '.$wk['seconds_ago'].'s ago'
                    : ($wk && $wk['seconds_ago'] !== null ? 'last heartbeat '.self::ago($wk['seconds_ago']).' ago' : 'no heartbeat: it crashes on start or can\'t log in to Redis'));
            }
            $site = self::siteCode();
            $code = $http['code'] ?? null;
            if ($code && $site) {
                $step('Same code as the website', $code === $site ? 'ok' : 'warn', $code === $site ? $code : "engine {$code}, website {$site}: redeploy the engine service");
            }
            // 5 · a real parse, end to end through the intake worker
            try {
                $r = Http::timeout(5)->post($url.'/parse-preview', ['text' => "XAUUSD BUY 2350\nSL 2340\nTP 2360"])->throw()->json();
                $sig = $r['signal'] ?? null;
                $step('Parse a test signal', ($r['status'] ?? '') === 'parsed' ? 'ok' : 'fail', ($r['status'] ?? '') === 'parsed'
                    ? 'XAUUSD BUY 2350 SL 2340 TP 2360 → '.strtoupper((string) ($sig['side'] ?? '')).' '.($sig['symbol'] ?? '').' parsed'
                    : 'rejected: '.($r['reason'] ?? 'unknown'));
            } catch (Throwable $e) {
                $step('Parse a test signal', 'fail', 'The parser didn\'t answer: '.mb_substr($e->getMessage(), 0, 160));
            }
        } else {
            $step('Workers and parser', 'skip', 'skipped: the engine isn\'t answering');
        }

        $fail = collect($steps)->firstWhere('state', 'fail');
        $warn = collect($steps)->firstWhere('state', 'warn');
        $summary = $fail ? "{$fail['name']}: {$fail['detail']}" : ($warn ? "Working, with a warning: {$warn['name']}: {$warn['detail']}" : 'The engine is up and parsed a test signal.');
        if ($lastError) {
            $lastError['ago'] = isset($lastError['at']) ? self::ago(microtime(true) - $lastError['at']) : null;
        }

        return ['ok' => ! $fail, 'summary' => $summary, 'steps' => $steps, 'last_error' => $lastError, 'supervisor' => $sup];
    }

    private static function ago(float $s): string
    {
        return match (true) {
            $s < 90 => round($s).' s',
            $s < 5400 => round($s / 60).' min',
            $s < 172800 => round($s / 3600).' h',
            default => round($s / 86400).' days',
        };
    }

    /** Same hash as pipstream.common.version.code_version(): sorted relative paths + bytes of every .py file. */
    public static function siteCode(): ?string
    {
        return Cache::remember('pipstream:engine-site-code', 300, function () {
            $root = base_path('engine/src/pipstream');
            if (! is_dir($root)) {
                return null;
            }
            $files = [];
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
                $path = str_replace('\\', '/', $f->getPathname());
                if ($f->isFile() && str_ends_with($path, '.py') && ! str_contains($path, '/__pycache__/')) {
                    $files[] = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
                }
            }
            sort($files, SORT_STRING);
            $h = hash_init('sha256');
            foreach ($files as $rel) {
                hash_update($h, $rel."\0".file_get_contents($root.'/'.$rel)."\0");
            }

            return substr(hash_final($h), 0, 12);
        });
    }
}
