<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Pipstream\Ids;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Hosted MetaTrader waitlist. Hosting isn't built yet: a customer asks for it and accepts the
 * hosting terms, and the superadmin sorts the list (Admin → Hosting requests). No MetaTrader
 * login or password is collected here.
 */
class HostingController extends Controller
{
    public const STATUSES = ['pending', 'waitlist', 'contacted', 'invited', 'declined', 'withdrawn'];

    /** A request in one of these is still open: the customer can't file a second one. */
    public const OPEN = ['pending', 'waitlist', 'contacted', 'invited'];

    public function show(Request $r)
    {
        return ['terms_version' => config('pipstream.hosting_terms_version'), 'request' => $this->latest($r->user()->id)];
    }

    public function store(Request $r)
    {
        $d = $r->validate([
            'accept_terms' => ['accepted'], 'terms_version' => ['required', 'string', 'max:20'],
            'platform' => ['nullable', 'in:mt4,mt5,either'], 'broker' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $version = config('pipstream.hosting_terms_version');
        abort_unless($d['terms_version'] === $version, 409, 'The hosting terms changed while the page was open. Reload the page and read them again.');
        $u = $r->user();
        abort_if(DB::table('hosting_requests')->where('user_id', $u->id)->whereIn('status', self::OPEN)->exists(), 409,
            'You are already on the list. We will email you when hosting is ready.');

        $id = Ids::new('hr');
        DB::table('hosting_requests')->insert(['id' => $id, 'user_id' => $u->id, 'platform' => $d['platform'] ?? null,
            'broker' => isset($d['broker']) ? trim($d['broker']) ?: null : null, 'note' => isset($d['note']) ? trim($d['note']) ?: null : null,
            'terms_version' => $version, 'terms_accepted_at' => now(), 'terms_ip' => $r->ip(),
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('legal_acceptances')->insertOrIgnore(['user_id' => $u->id, 'document' => 'hosting', 'version' => $version,
            'ip' => $r->ip(), 'via' => 'hosting', 'accepted_at' => now()]);
        AuditLog::record($u->id, 'hosting_requested', 'hosting_request', $id, ['terms_version' => $version, 'platform' => $d['platform'] ?? null]);

        return ['request' => $this->latest($u->id),
            'message' => "You're on the waiting list. Hosting isn't available yet and we can't promise a date. We'll email you before anything changes."];
    }

    public function withdraw(Request $r)
    {
        $u = $r->user();
        $req = DB::table('hosting_requests')->where('user_id', $u->id)->whereIn('status', self::OPEN)->orderByDesc('created_at')->first();
        abort_unless($req, 404, 'You have no open request.');
        DB::table('hosting_requests')->where('id', $req->id)->update(['status' => 'withdrawn', 'updated_at' => now()]);
        AuditLog::record($u->id, 'hosting_withdrawn', 'hosting_request', $req->id, ['from' => $req->status]);

        return ['request' => $this->latest($u->id)];
    }

    private function latest(string $uid): ?array
    {
        $req = DB::table('hosting_requests')->where('user_id', $uid)->orderByDesc('created_at')
            ->first(['id', 'platform', 'broker', 'note', 'status', 'terms_version', 'terms_accepted_at', 'created_at', 'updated_at']);

        return $req ? (array) $req : null;
    }

    // ------------------------------------------------------------ superadmin

    public function index(Request $r)
    {
        $d = $r->validate(['status' => ['nullable', 'in:all,open,'.implode(',', self::STATUSES)]]);
        $q = DB::table('hosting_requests as h')->join('users', 'users.id', '=', 'h.user_id')->orderBy('h.created_at');
        $status = $d['status'] ?? 'open';
        if ($status === 'open') {
            $q->whereIn('h.status', self::OPEN);
        } elseif ($status !== 'all') {
            $q->where('h.status', $status);
        }

        return ['requests' => $q->limit(500)->get(['h.*', 'users.email', 'users.name']),
            'counts' => DB::table('hosting_requests')->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status'),
            'terms_version' => config('pipstream.hosting_terms_version')];
    }

    public function update(Request $r, string $id)
    {
        $d = $r->validate(['status' => ['sometimes', 'in:'.implode(',', self::STATUSES)], 'admin_note' => ['sometimes', 'nullable', 'string', 'max:4000']]);
        $req = DB::table('hosting_requests')->where('id', $id)->first();
        abort_unless($req, 404);
        DB::table('hosting_requests')->where('id', $id)->update(array_intersect_key($d, array_flip(['status', 'admin_note']))
            + ['updated_at' => now(), 'handled_by' => $r->user()->id]);
        $detail = isset($d['status']) && $d['status'] !== $req->status ? ['from' => $req->status, 'to' => $d['status']] : [];
        if (array_key_exists('admin_note', $d)) {
            $detail['note_changed'] = true; // the note itself stays out of the audit log
        }
        AuditLog::record($r->user()->id, isset($detail['to']) ? 'hosting_status_changed' : 'hosting_request_updated', 'hosting_request', $id, $detail, subject: $req->user_id);

        return ['ok' => true];
    }
}
