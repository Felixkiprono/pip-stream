<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Plan;
use App\Pipstream\Accounts;
use App\Pipstream\Ids;
use App\Pipstream\Pricing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Public prices, and "Get early access" for a paid plan while paid plans aren't open to new
 * members. A request is a plan and an email: no card, no charge, no reserved price. The
 * superadmin works through them in Admin → Early access.
 */
class AccessRequestController extends Controller
{
    public const STATUSES = ['pending', 'contacted', 'invited', 'declined', 'withdrawn'];

    public const OPEN = ['pending', 'contacted', 'invited'];

    /** Public: plans in USD, with an estimate in `currency` when asked. */
    public function pricing(Request $r)
    {
        $want = strtoupper((string) $r->query('currency', ''));

        return Pricing::present($r, $want ?: null) + ['early_access' => ! app(\App\Pipstream\Billing\BillingService::class)->checkoutAvailable()];
    }

    public function store(Request $r)
    {
        $u = $r->user();
        $d = $r->validate([
            'plan' => ['required', 'string', 'max:40'],
            'email' => [$u ? 'nullable' : 'required', 'email', 'max:190'],
            'note' => ['nullable', 'string', 'max:1000'],
            'currency' => ['nullable', 'string', 'size:3'],
        ]);
        $plan = Plan::find($d['plan']);
        abort_unless($plan && $plan->id !== 'lifetime' && $plan->price_cents > 0, 422, 'Pick a paid plan.');
        abort_if($u && Accounts::isLifetime($u), 422, 'You are a founding member: every Pro feature is already yours, free. There is nothing to request.');
        $email = strtolower(trim($u?->email ?? $d['email']));

        // Asking twice changes nothing and says the same thing (no hint whether an email is already listed).
        $open = DB::table('access_requests')->where('email', $email)->where('plan_id', $plan->id)->whereIn('status', self::OPEN)->first();
        if (! $open) {
            $id = Ids::new('ar');
            $cur = strtoupper((string) ($d['currency'] ?? ''));
            DB::table('access_requests')->insert(['id' => $id, 'plan_id' => $plan->id, 'user_id' => $u?->id, 'email' => $email,
                'note' => isset($d['note']) ? trim($d['note']) ?: null : null, 'country' => Pricing::country($r),
                'currency' => isset(Pricing::CURRENCIES[$cur]) ? $cur : 'USD', 'price_cents' => $plan->price_cents, 'ip' => $r->ip(),
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            AuditLog::record($u?->id ?? 'visitor', 'access_requested', 'access_request', $id, ['plan' => $plan->id, 'signed_in' => (bool) $u]);
        }

        return ['request' => $u ? $this->latest($u->id) : null,
            'message' => "You're on the early access list for {$plan->name}. We'll email {$email} when your place opens. Nothing is charged until you choose to start."];
    }

    public function withdraw(Request $r)
    {
        $u = $r->user();
        $req = DB::table('access_requests')->where('user_id', $u->id)->whereIn('status', self::OPEN)->orderByDesc('created_at')->first();
        abort_unless($req, 404, 'You have no open request.');
        DB::table('access_requests')->where('id', $req->id)->update(['status' => 'withdrawn', 'updated_at' => now()]);
        AuditLog::record($u->id, 'access_withdrawn', 'access_request', $req->id, ['from' => $req->status]);

        return ['request' => $this->latest($u->id)];
    }

    /** The customer's latest request (signed in, or one made earlier from the landing page with the same email). */
    public static function latest(string $uid): ?array
    {
        $email = DB::table('users')->where('id', $uid)->value('email');
        $req = DB::table('access_requests')->where(fn ($q) => $q->where('user_id', $uid)->orWhere('email', strtolower((string) $email)))
            ->orderByDesc('created_at')->first(['id', 'plan_id', 'email', 'status', 'created_at', 'updated_at']);

        return $req ? (array) $req : null;
    }

    // ------------------------------------------------------------ superadmin

    public function index(Request $r)
    {
        $d = $r->validate(['status' => ['nullable', 'in:all,open,'.implode(',', self::STATUSES)]]);
        $q = DB::table('access_requests as a')->leftJoin('users', 'users.id', '=', 'a.user_id')->orderBy('a.created_at');
        $status = $d['status'] ?? 'open';
        if ($status === 'open') {
            $q->whereIn('a.status', self::OPEN);
        } elseif ($status !== 'all') {
            $q->where('a.status', $status);
        }

        return ['requests' => $q->limit(500)->get(['a.*', 'users.name', 'users.founding_number']),
            'counts' => DB::table('access_requests')->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')];
    }

    public function update(Request $r, string $id)
    {
        $d = $r->validate(['status' => ['sometimes', 'in:'.implode(',', self::STATUSES)], 'admin_note' => ['sometimes', 'nullable', 'string', 'max:4000']]);
        $req = DB::table('access_requests')->where('id', $id)->first();
        abort_unless($req, 404);
        DB::table('access_requests')->where('id', $id)->update(array_intersect_key($d, array_flip(['status', 'admin_note']))
            + ['updated_at' => now(), 'handled_by' => $r->user()->id]);
        $detail = isset($d['status']) && $d['status'] !== $req->status ? ['from' => $req->status, 'to' => $d['status']] : [];
        if (array_key_exists('admin_note', $d)) {
            $detail['note_changed'] = true;
        }
        AuditLog::record($r->user()->id, isset($detail['to']) ? 'access_status_changed' : 'access_request_updated', 'access_request', $id, $detail, subject: $req->user_id);

        return ['ok' => true];
    }
}
