<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Plan;
use App\Pipstream\Billing\BillingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Admin → Plans & pricing (superadmin). Prices are in US dollars. Editing a plan changes what the
 * pricing page shows straight away; nobody is charged unless BILLING_ENABLED=true and a provider is set up.
 * Every change is in the audit log with the old and new values. Plans are hidden, never deleted,
 * because subscriptions and payments point at them.
 */
class PlanController extends Controller
{
    private const FIXED_FREE = ['trial', 'lifetime'];

    public function index(BillingService $billing)
    {
        $counts = DB::table('billing_subscriptions')->selectRaw('plan_id, status, count(*) n')->groupBy('plan_id', 'status')->get()
            ->groupBy('plan_id')->map(fn ($g) => $g->pluck('n', 'status'));

        return [
            'billing_enabled' => $billing->enabled(),
            'provider' => config('billing.provider'),
            'provider_ready' => (bool) $billing->provider()?->configured(),
            'plans' => Plan::orderBy('sort_order')->orderBy('price_cents')->get()->map(fn (Plan $p) => $this->present($p) + [
                'subscribers' => $counts[$p->id] ?? (object) [],
            ]),
        ];
    }

    public function store(Request $r)
    {
        $d = $this->validated($r, null);
        $p = new Plan(['id' => $d['id']]);
        $this->fill($p, $d)->save();
        AuditLog::record($r->user()->id, 'plan_created', 'plan', $p->id, $this->present($p));

        return ['plan' => $this->present($p)];
    }

    public function update(Request $r, string $id)
    {
        $p = Plan::findOrFail($id);
        $d = $this->validated($r, $p);
        $before = $this->present($p);
        $this->fill($p, $d)->save();
        $after = $this->present($p);
        $changes = collect($after)->filter(fn ($v, $k) => $before[$k] !== $v)->map(fn ($v, $k) => ['from' => $before[$k], 'to' => $v])->all();
        if ($changes) {
            AuditLog::record($r->user()->id, 'plan_updated', 'plan', $p->id, $changes, reason: $d['reason'] ?? null);
        }

        return ['plan' => $after];
    }

    private function validated(Request $r, ?Plan $p): array
    {
        $d = $r->validate([
            'id' => $p ? ['prohibited'] : ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,30}$/', Rule::unique('plans', 'id')],
            'name' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:300'],
            'price' => ['required', 'numeric', 'min:0', 'max:100000'],
            'interval' => ['required', 'in:month,year'],
            'max_demo_accounts' => ['required', 'integer', 'min:0', 'max:100'],
            'max_live_accounts' => ['required', 'integer', 'min:0', 'max:100'],
            'max_channels' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'max_orders_month' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'features' => ['nullable', 'array', 'max:12'],
            'features.*' => ['nullable', 'string', 'max:140'],
            'allow_live' => ['required', 'boolean'],
            'hosted_mt' => ['required', 'boolean'],
            'public' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'provider_prices' => ['nullable', 'array', 'max:5'],
            'provider_prices.*' => ['nullable', 'string', 'max:120'],
            'reason' => ['nullable', 'string', 'max:300'],
        ]);
        if ($p && in_array($p->id, self::FIXED_FREE, true) && (float) $d['price'] > 0) {
            abort(422, "The {$p->name} plan is free by definition. Create a new plan for a paid tier.");
        }
        foreach (array_keys($d['provider_prices'] ?? []) as $k) {
            abort_unless(preg_match('/^[a-z]{2,20}$/', (string) $k), 422, 'Provider names are lowercase letters, e.g. paddle.');
        }

        return $d;
    }

    private function fill(Plan $p, array $d): Plan
    {
        return $p->forceFill([
            'name' => $d['name'], 'description' => $d['description'] ?? null,
            'price_cents' => (int) round(((float) $d['price']) * 100), 'currency' => 'USD', 'interval' => $d['interval'],
            // the total that can be connected is demo + live
            'max_demo_accounts' => $d['max_demo_accounts'], 'max_live_accounts' => $d['max_live_accounts'],
            'max_accounts' => max(1, $d['max_demo_accounts'] + $d['max_live_accounts']),
            'max_channels' => $d['max_channels'] ?? null, 'max_orders_month' => $d['max_orders_month'] ?? null,
            'features' => array_values(array_filter(array_map(fn ($f) => trim((string) $f), $d['features'] ?? []))),
            'allow_live' => $d['allow_live'], 'hosted_mt' => $d['hosted_mt'], 'public' => $p->id === 'lifetime' ? false : $d['public'],
            'sort_order' => $d['sort_order'] ?? $p->sort_order ?? 0,
            'provider_prices' => array_filter($d['provider_prices'] ?? [], fn ($v) => $v !== null && $v !== ''),
            'updated_at' => now(),
        ]);
    }

    private function present(Plan $p): array
    {
        return ['id' => $p->id, 'name' => $p->name, 'description' => $p->description, 'price' => $p->price_cents / 100, 'currency' => $p->currency,
            'interval' => $p->interval ?? 'month', 'max_accounts' => (int) $p->max_accounts, 'max_channels' => $p->max_channels !== null ? (int) $p->max_channels : null,
            'max_demo_accounts' => (int) ($p->max_demo_accounts ?? $p->max_accounts), 'max_live_accounts' => (int) ($p->max_live_accounts ?? 0),
            'max_orders_month' => $p->max_orders_month !== null ? (int) $p->max_orders_month : null, 'features' => array_values($p->features ?? []),
            'allow_live' => (bool) $p->allow_live, 'hosted_mt' => (bool) $p->hosted_mt, 'public' => (bool) $p->public, 'sort_order' => (int) $p->sort_order,
            'provider_prices' => (object) ($p->provider_prices ?? []), 'fixed_free' => in_array($p->id, self::FIXED_FREE, true)];
    }
}
