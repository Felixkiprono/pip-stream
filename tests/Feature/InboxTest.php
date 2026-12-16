<?php

namespace Tests\Feature;

use App\Notifications\InboxMessage;
use App\Notifications\TradeAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The customer Inbox: team messages, system notices and alerts, with an unread badge. */
class InboxTest extends TestCase
{
    use RefreshDatabase;

    protected bool $keepWelcome = true;

    public function test_new_customers_get_the_welcome_guide_in_their_inbox(): void
    {
        $u = $this->customer();
        $this->actingAs($u)->getJson('/api/v1/alerts?filter=messages')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('alerts.0.kind', 'notice')
            ->assertJsonPath('alerts.0.link_url', '/app/guide')->assertJsonPath('unread_by.messages', 1);
        $this->getJson('/api/v1/home')->assertJsonPath('unread', 1);
    }

    public function test_seeing_the_list_reads_alerts_but_messages_wait_until_opened(): void
    {
        $u = $this->customer();
        $u->notify(new TradeAlert('trade_failed', 'Order failed', 'The broker said no'));
        $u->notify(new TradeAlert('trade_opened', 'BUY XAUUSD', '0.10 lots'));
        $this->actingAs($u);

        $r = $this->getJson('/api/v1/alerts')->assertOk()->assertJsonPath('unread', 3);
        $this->assertSame(['messages' => 1, 'problems' => 1, 'trades' => 1], $r->json('unread_by'));
        $this->getJson('/api/v1/alerts?filter=problems')->assertJsonPath('total', 1)->assertJsonPath('alerts.0.kind', 'trade_failed');
        $this->getJson('/api/v1/alerts?filter=trades')->assertJsonPath('total', 1)->assertJsonPath('alerts.0.kind', 'trade_opened');

        $this->postJson('/api/v1/alerts/read', ['scope' => 'alerts'])->assertJsonPath('unread', 1);

        $id = $this->getJson('/api/v1/alerts?filter=messages')->json('alerts.0.id');
        $this->getJson("/api/v1/alerts/{$id}")->assertOk()->assertJsonPath('alert.title', 'Welcome to PipStream');
        $this->getJson('/api/v1/home')->assertJsonPath('unread', 0);
    }

    public function test_superadmin_writes_to_one_customer_a_group_or_everyone(): void
    {
        $a = $this->customer();
        $b = $this->customer();
        $admin = $this->customer(['role' => 'admin']);
        $this->actingAs($admin)->getJson('/api/v1/ops-test-console-path/inbox')->assertForbidden();

        $boss = $this->customer(['role' => 'superadmin']);
        $this->actingAs($boss);
        $this->getJson('/api/v1/ops-test-console-path/inbox')->assertOk()->assertJsonPath('audiences.0.id', 'all');

        $this->postJson('/api/v1/ops-test-console-path/inbox', ['audience' => 'one', 'user' => strtoupper($a->email), 'title' => 'Your MetaTrader',
            'body' => 'It went quiet last night, here is how to check.', 'link_url' => '/app/brokers', 'link_label' => 'Check it'])->assertOk();
        $this->postJson('/api/v1/ops-test-console-path/inbox', ['audience' => 'all', 'title' => 'Sending simple guide',
            'body' => 'A two-minute guide to your first copied trade.', 'link_url' => 'javascript:alert(1)'])->assertUnprocessable();
        $this->postJson('/api/v1/ops-test-console-path/inbox', ['audience' => 'one', 'user' => 'nobody@example.com', 'title' => 'Hi there', 'body' => 'Hello'])->assertStatus(422);
        $this->postJson('/api/v1/ops-test-console-path/inbox', ['audience' => 'all', 'title' => 'Sending simple guide',
            'body' => 'A two-minute guide to your first copied trade.', 'link_url' => '/app/guide'])->assertOk();

        $msgs = fn ($u) => $u->notifications()->where('type', InboxMessage::class)->get()->pluck('data.title')->sort()->values()->all();
        $this->assertSame(['Sending simple guide', 'Welcome to PipStream', 'Your MetaTrader'], $msgs($a));
        $this->assertSame(['Sending simple guide', 'Welcome to PipStream'], $msgs($b));
        $this->assertSame(2, DB::table('inbox_campaigns')->whereNotNull('finished_at')->count());
        $this->assertSame(2, DB::table('audit_log')->where('action', 'inbox_message')->count());

        // read counts come back to the admin
        $this->actingAs($a);
        $id = $a->notifications()->where('data->title', 'Your MetaTrader')->value('id');
        $this->getJson("/api/v1/alerts/{$id}")->assertJsonPath('alert.from', 'PipStream team')->assertJsonPath('alert.link_url', '/app/brokers');
        $this->actingAs($boss);
        $c = collect($this->getJson('/api/v1/ops-test-console-path/inbox')->json('campaigns'))->firstWhere('title', 'Your MetaTrader');
        $this->assertSame(1, $c['read']);
        $this->assertSame(1, $c['delivered']);

        // a preview goes only to the superadmin's own inbox
        $before = DB::table('notifications')->count();
        $this->postJson('/api/v1/ops-test-console-path/inbox', ['audience' => 'all', 'title' => 'Draft', 'body' => 'Testing this', 'test' => true])->assertJsonPath('test', true);
        $this->assertSame($before + 1, DB::table('notifications')->count());
        $this->assertSame(1, $boss->notifications()->where('data->title', 'Draft')->count());
    }
}
