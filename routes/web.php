<?php

use App\Http\Controllers\EaController;
use App\Http\Controllers\SpaController;
use Illuminate\Support\Facades\Route;

// .mq4/.mq5: the source with this site's address; .ex4/.ex5: ready-built, 404 when we don't have one (never the app's HTML).
Route::get('/ea/PipStream.{ext}', [EaController::class, 'download'])->whereIn('ext', ['mq4', 'mq5', 'ex4', 'ex5']);
// One-click setup scripts (the one-line commands on the Brokers page)
Route::get('/ea/install/{token}.{ext}', [EaController::class, 'installScript'])->where('token', 'pst_[A-Za-z0-9]{40}')->whereIn('ext', ['sh', 'ps1'])->middleware('throttle:ea-install');

// Sign in with Google (to Google and back). The API part is in app-api.php.
Route::get('/auth/google', [\App\Http\Controllers\GoogleSignInController::class, 'start'])->middleware('throttle:20,1');
Route::get('/auth/google/callback', [\App\Http\Controllers\GoogleSignInController::class, 'callback'])->middleware('throttle:20,1');

// The admin console at its hidden path (PS_ADMIN_PATH); the obvious paths answer a plain 404.
Route::get('/'.\App\Pipstream\AdminPath::segment().'/{path?}', [SpaController::class, 'admin'])->where('path', '.*');
Route::any('/{hidden}/{path?}', fn () => abort(404))->where('hidden', 'admin|superadmin|administrator|wp-admin|dashboard')->where('path', '.*');

// Everything that isn't /api, /webhooks or /up is the React app (public/spa), like NanoDeploi.
Route::get('/{path?}', SpaController::class)->where('path', '^(?!api/|webhooks/|up$).*$');
