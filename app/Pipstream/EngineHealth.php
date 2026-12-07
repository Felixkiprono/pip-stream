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
