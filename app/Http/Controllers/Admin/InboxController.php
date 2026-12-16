<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SendInboxCampaign;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\InboxMessage;
use App\Pipstream\Inbox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** Admin → Inbox (superadmin): write a message into customers' in-app Inbox. */
class InboxController extends Controller
{
    public function index()
    {
        $campaigns = DB::table('inbox_campaigns as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->orderByDesc('c.id')->limit(30)->get(['c.*', 'u.email as user_email']);
        $ids = $campaigns->pluck('id')->map(fn ($i) => (string) $i)->all();
        $read = $ids ? DB::table('notifications')->where('type', InboxMessage::class)->whereNotNull('read_at')
            ->whereIn(DB::raw("data::jsonb->>'campaign_id'"), $ids)
            ->selectRaw("data::jsonb->>'campaign_id' as cid, count(*) n")->groupBy('cid')->pluck('n', 'cid') : collect();

        return [
            'audiences' => collect(Inbox::AUDIENCES)->map(fn ($label, $id) => ['id' => $id, 'label' => $label, 'count' => Inbox::audience($id)->count()])->values(),
            'campaigns' => $campaigns->map(fn ($c) => (array) $c + ['read' => (int) ($read[(string) $c->id] ?? 0)]),
        ];
    }

    public function store(Request $r)
    {
        $d = $r->validate([
            'audience' => ['required', 'in:one,'.implode(',', array_keys(Inbox::AUDIENCES))],
            'user' => ['required_if:audience,one', 'nullable', 'string', 'max:200'],
            'title' => ['required', 'string', 'min:3', 'max:120'],
            'body' => ['required', 'string', 'min:3', 'max:4000'],
            'link_url' => ['nullable', 'string', 'max:500', 'regex:#^(/|https://)#'],
            'link_label' => ['nullable', 'string', 'max:40'],
            'telegram' => ['sometimes', 'boolean'],
            'test' => ['sometimes', 'boolean'],
        ], ['link_url.regex' => 'Links start with / (a page in the app) or https://.']);

        if (! empty($d['test'])) { // preview: only to the admin's own Inbox
            $r->user()->notify(new InboxMessage($d['title'], $d['body'], $d['link_url'] ?? null, $d['link_label'] ?? null, (bool) ($d['telegram'] ?? false)));

            return ['ok' => true, 'test' => true];
        }

        $userId = null;
        if ($d['audience'] === 'one') {
            $who = trim($d['user']);
            $userId = User::where('id', $who)->orWhereRaw('lower(email) = ?', [strtolower($who)])->value('id');
            abort_unless($userId, 422, 'No customer with that email.');
        }
        $total = Inbox::audience($d['audience'], $userId)->count();
        abort_if($total === 0, 422, 'Nobody is in that group yet.');
        abort_unless(RateLimiter::attempt('inbox-campaign', 10, fn () => true, 3600), 429, 'That\'s a lot of messages. Try again in an hour.');

        $id = DB::table('inbox_campaigns')->insertGetId(['admin_id' => $r->user()->id, 'audience' => $d['audience'], 'user_id' => $userId,
            'title' => $d['title'], 'body' => $d['body'], 'link_url' => $d['link_url'] ?? null, 'link_label' => $d['link_label'] ?? null,
            'telegram' => (bool) ($d['telegram'] ?? false), 'total' => $total, 'created_at' => now()]);
        AuditLog::record($r->user()->id, 'inbox_message', 'inbox_campaign', (string) $id, ['audience' => $d['audience'], 'user_id' => $userId, 'total' => $total]);
        SendInboxCampaign::dispatch($id);

        return ['ok' => true, 'campaign' => DB::table('inbox_campaigns')->find($id)];
    }
}
