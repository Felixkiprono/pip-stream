<?php

namespace App\Http\Controllers;

/** Serves the built React app (web/ -> public/spa). Laravel only adds the session cookie. */
class SpaController extends Controller
{
    public function __invoke()
    {
        $index = public_path('spa/index.html');
        abort_unless(is_file($index), 503, 'The web app is not built yet: run `npm ci && npm run build`.');

        return response()->file($index, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-cache']);
    }

    /**
     * The admin console at its hidden path: the same app, told where the console is by a meta tag
     * (so the path is never in the public JavaScript), and kept out of search engines and caches.
     */
    public function admin()
    {
        $index = public_path('spa/index.html');
        abort_unless(is_file($index), 503, 'The web app is not built yet: run `npm ci && npm run build`.');
        $meta = '<meta name="ps-admin" content="'.e(\App\Pipstream\AdminPath::path()).'"><meta name="robots" content="noindex, nofollow">';
        $html = preg_replace('~</head>~i', $meta.'</head>', (string) file_get_contents($index), 1);

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer']);
    }
}
