<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Cookie choices from the banner, kept as a record (categories, policy version, time). The choice
 * itself lives in the browser; this is the proof of it. Separate from accepting the Terms.
 * No IP or browser details are stored with it.
 */
class ConsentController extends Controller
{
    public function store(Request $r)
    {
        $d = $r->validate([
            'consent_id' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{16,64}$/'],
            'action' => ['required', 'in:accept_all,reject_optional,custom,withdraw'],
            'categories' => ['required', 'array'],
            'categories.analytics' => ['required', 'boolean'],
            'categories.marketing' => ['required', 'boolean'],
            'version' => ['required', 'string', 'max:20'],
        ]);
        abort_unless($d['version'] === config('pipstream.legal_versions.cookies'), 409, 'The cookie policy changed. Reload the page.');
        DB::table('cookie_consents')->insert([
            'consent_id' => $d['consent_id'], 'user_id' => Auth::id(), 'action' => $d['action'], 'version' => $d['version'],
            'categories' => json_encode(['necessary' => true, 'analytics' => (bool) $d['categories']['analytics'], 'marketing' => (bool) $d['categories']['marketing']]),
            'created_at' => now(),
        ]);

        return response()->noContent();
    }
}
