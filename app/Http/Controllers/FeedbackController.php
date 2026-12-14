<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Notifications\FeedbackUpdate;
use App\Pipstream\Accounts;
use App\Pipstream\Ids;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** "Send feedback" for customers, and the team's triage queue (Admin → Feedback). */
class FeedbackController extends Controller
{
    public const CATEGORIES = ['onboarding', 'signals', 'execution', 'broker', 'usability', 'billing', 'other'];

    public const STATUSES = ['new', 'triaged', 'in_progress', 'resolved', 'closed'];

    public function store(Request $r)
    {
        $d = $r->validate([
            'category' => ['required', 'in:'.implode(',', self::CATEGORIES)], 'kind' => ['required', 'in:idea,problem,praise'],
            'message' => ['required', 'string', 'min:3', 'max:4000'], 'page' => ['nullable', 'string', 'max:200'],
            'include_diagnostics' => ['nullable', 'boolean'], 'signal_id' => ['nullable', 'string', 'max:40'],
        ]);
        $u = $r->user();
        $diag = null;
        if ($d['include_diagnostics'] ?? false) { // only what helps support, never credentials
            $diag = ['app' => 'web', 'browser' => implode(' · ', \App\Pipstream\Visitors::agent((string) $r->userAgent())),
                'onboarding' => app(Accounts::class)->onboarding($u), 'paused' => (bool) $u->kill_switch,
                'brokers' => DB::table('broker_accounts')->where('user_id', $u->id)->get(['connector', 'enabled'])->map(fn ($b) => (array) $b)->all(),
                'signal_id' => $d['signal_id'] ?? null,
                'trace_id' => ! empty($d['signal_id']) && \App\Pipstream\History::visible($u->id, $d['signal_id'])
                    ? DB::table('signals')->where('id', $d['signal_id'])->value('trace_id') : null];
        }
        $id = Ids::new('fb');
        DB::table('feedback')->insert(['id' => $id, 'user_id' => $u->id, 'category' => $d['category'], 'kind' => $d['kind'],
            'message' => $d['message'], 'page' => $d['page'] ?? null, 'diagnostics' => $diag ? json_encode($diag) : null,
            'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id, 'reference' => self::ref($id),
            'message' => 'Thanks, we got it. A person reads every message. You can follow its status under Settings → Your feedback, and we reply by email when there is news.'];
    }

    public function mine(Request $r)
    {
        return ['feedback' => DB::table('feedback')->where('user_id', $r->user()->id)->orderByDesc('created_at')->limit(50)
            ->get(['id', 'category', 'kind', 'message', 'status', 'reply', 'created_at', 'updated_at', 'resolved_at'])
            ->map(fn ($f) => (array) $f + ['reference' => self::ref($f->id)])];
    }

    // ------------------------------------------------------------ admin

    public function inbox(Request $r)
    {
        $d = $r->validate(['status' => ['nullable', 'in:open,'.implode(',', self::STATUSES)], 'category' => ['nullable', 'in:'.implode(',', self::CATEGORIES)]]);
        $q = DB::table('feedback')->join('users', 'users.id', '=', 'feedback.user_id')->orderByRaw("case feedback.priority when 'p0' then 0 when 'p1' then 1 when 'p2' then 2 when 'p3' then 3 else 4 end")
            ->orderByDesc('feedback.created_at');
        $status = $d['status'] ?? 'open';
        $status === 'open' ? $q->whereIn('feedback.status', ['new', 'triaged', 'in_progress']) : $q->where('feedback.status', $status);
        if (! empty($d['category'])) {
            $q->where('feedback.category', $d['category']);
        }

        return ['feedback' => $q->limit(200)->get(['feedback.*', 'users.email', 'users.name'])
            ->map(fn ($f) => (array) $f + ['reference' => self::ref($f->id), 'diagnostics' => json_decode($f->diagnostics ?? 'null', true)]),
            'counts' => DB::table('feedback')->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')];
    }

    public function update(Request $r, string $id)
    {
        $d = $r->validate(['status' => ['sometimes', 'in:'.implode(',', self::STATUSES)], 'priority' => ['sometimes', 'nullable', 'in:p0,p1,p2,p3'],
            'admin_note' => ['sometimes', 'nullable', 'string', 'max:4000'], 'reply' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'notify' => ['sometimes', 'boolean']]);
        $f = DB::table('feedback')->where('id', $id)->first();
        abort_unless($f, 404);
        $set = array_intersect_key($d, array_flip(['status', 'priority', 'admin_note', 'reply'])) + ['updated_at' => now(), 'handled_by' => $r->user()->id];
        if (in_array($d['status'] ?? null, ['resolved', 'closed'], true) && ! $f->resolved_at) {
            $set['resolved_at'] = now();
        }
        if ($d['notify'] ?? false) {
            abort_unless(trim((string) ($d['reply'] ?? $f->reply)) !== '', 422, 'Write a reply before notifying the customer.');
            $set['notified_at'] = now();
        }
        DB::table('feedback')->where('id', $id)->update($set);
        AuditLog::record($r->user()->id, 'feedback_updated', 'feedback', $id, array_diff_key($d, ['admin_note' => 1]), subject: $f->user_id);
        if ($d['notify'] ?? false) {
            $u = \App\Models\User::find($f->user_id);
            $fresh = DB::table('feedback')->where('id', $id)->first();
            Accounts::mailNow($u, new FeedbackUpdate(self::ref($id), $fresh->status, (string) $fresh->reply, mb_substr($f->message, 0, 200)));
        }

        return ['ok' => true];
    }

    public static function ref(string $id): string
    {
        return 'FB-'.substr($id, -6);
    }
}
