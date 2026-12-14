<?php

namespace Tests\Feature;

use App\Models\MessengerConversation;
use App\Models\User;
use App\Services\CrmSettings;
use App\Services\MessengerBot\Conversations;
use App\Services\MessengerBot\ManyChatSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Follow-up messages: the bot writes again to a customer who went quiet without filling in the form. */
class BotFollowUpsTest extends TestCase
{
    use RefreshDatabase;

    private const SUBSCRIBER = '24680135791';

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // 10:00 in the morning, Manila time: far from the quiet hours.
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00', 'Asia/Manila'));
        $settings = app(ManyChatSettings::class);
        $settings->setApiKey('1234567:test-key-abcdef');
        $settings->setPage('106607937783996', 'Free Sample LongLife Corn Coffee');
        $this->secret = $settings->newSecret();
        $settings->setEnabled(true);
        app(CrmSettings::class)->update(['messenger_follow_ups' => true, 'messenger_follow_up_minutes' => '10, 30, 60']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fakeClaude(array $replies): object
    {
        $fake = new class
        {
            public array $calls = [];

            public array $replies = [];

            public bool $fail = false;

            public function send(string $system, array $tools, array $messages, array $options = []): array
            {
                if ($this->fail) {
                    throw new \RuntimeException('Claude is busy.');
                }
                $this->calls[] = compact('system', 'tools', 'messages', 'options');
                $next = array_shift($this->replies) ?? 'OK po.';
                $content = is_string($next) ? [['type' => 'text', 'text' => $next]] : $next;

                return ['content' => $content, 'stop_reason' => collect($content)->contains('type', 'tool_use') ? 'tool_use' : 'end_turn'];
            }
        };
        $fake->replies = $replies;
        app()->instance('messenger_bot.client', $fake);

        return $fake;
    }

    /** Records, in order, everything sent to Messenger. */
    private function fakeManyChat(): object
    {
        $fake = new class
        {
            public array $sent = [];

            public bool $refuse = false;

            public function sendText(string $subscriberId, string $text): void
            {
                if ($this->refuse) {
                    throw new \RuntimeException('ManyChat error: outside the messaging window.');
                }
                $this->sent[] = ['text', $text];
            }

            public function sendImages(string $subscriberId, array $urls): void
            {
                $this->sent[] = ['images', $urls];
            }

            public function sendChoice(string $subscriberId, string $text, string $url, array $buttons): void
            {
                $this->sent[] = ['choice', $text];
            }

            public function sendButton(string $subscriberId, string $text, string $caption, string $url): void
            {
                $this->sent[] = ['button', $text];
            }
        };
        app()->instance('manychat.client', $fake);

        return $fake;
    }

    private function customerSays(string $text): void
    {
        $this->postJson('/api/manychat/incoming', ['subscriber_id' => self::SUBSCRIBER, 'name' => 'Nena Cruz', 'text' => $text], ['X-BGE-Secret' => $this->secret])->assertOk();
        app()->terminate();
    }

    private function chat(): MessengerConversation
    {
        return MessengerConversation::where('external_id', self::SUBSCRIBER)->firstOrFail();
    }

    private function tick(): int
    {
        return app(Conversations::class)->followUpDue();
    }

    /** The bot's own messages, without the form buttons that go with the first reply. */
    private function texts(object $manychat): array
    {
        return array_values(array_column(array_filter($manychat->sent, fn ($m) => $m[0] === 'text'), 1));
    }

    public function test_a_quiet_customer_gets_the_follow_ups_one_after_the_other(): void
    {
        $claude = $this->fakeClaude(['Hello po! Libre po ang 8 packs.', 'Nandiyan pa po ba kayo?', 'Sayang naman po ang libre!', 'Sige po, dito lang ako.']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Magkano?');
        $chat = $this->chat();
        $this->assertSame(0, $chat->follow_ups_sent);
        $this->assertTrue($chat->follow_up_due_at->equalTo(now()->addMinutes(10)));

        // Not yet time: nothing goes out.
        Carbon::setTestNow(now()->addMinutes(9));
        $this->assertSame(0, $this->tick());

        Carbon::setTestNow(now()->addMinutes(1));
        $this->assertSame(1, $this->tick());
        $chat->refresh();
        $this->assertSame(1, $chat->follow_ups_sent);
        $this->assertTrue($chat->follow_up_due_at->equalTo(now()->addMinutes(30)));
        $this->assertTrue($chat->messages()->get()->last()->follow_up);

        // The bot was told it is a follow-up, in place of a customer message, with the same instructions as any reply.
        $call = end($claude->calls);
        $last = end($call['messages']);
        $this->assertSame('user', $last['role']);
        $this->assertStringContainsString('Write follow-up message 1 of 3', end($last['content'])['text']);
        $this->assertStringContainsString('about 10 minutes', end($last['content'])['text']);
        $this->assertContains('stop_follow_ups', array_column($call['tools'], 'name'));

        Carbon::setTestNow(now()->addMinutes(30));
        $this->assertSame(1, $this->tick());
        Carbon::setTestNow(now()->addMinutes(60));
        $this->assertSame(1, $this->tick());
        $this->assertStringContainsString('This is the last follow-up', end(end($claude->calls)['messages'])['content'][0]['text']);

        // Three were asked for, three went out, and no fourth is planned.
        $chat->refresh();
        $this->assertSame(3, $chat->follow_ups_sent);
        $this->assertNull($chat->follow_up_due_at);
        Carbon::setTestNow(now()->addHours(3));
        $this->assertSame(0, $this->tick());
        $this->assertSame(['Hello po! Libre po ang 8 packs.', 'Nandiyan pa po ba kayo?', 'Sayang naman po ang libre!', 'Sige po, dito lang ako.'], $this->texts($manychat));
        // The follow-ups never call a person.
        $this->assertFalse($chat->needs_human);
    }

    public function test_a_reply_from_the_customer_starts_the_round_again(): void
    {
        $this->fakeClaude(['Hello po!', 'Nandiyan pa po ba kayo?', 'Opo, libre po talaga.']);
        $this->fakeManyChat();

        $this->customerSays('Magkano?');
        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertSame(1, $this->tick());
        $this->assertSame(1, $this->chat()->follow_ups_sent);

        Carbon::setTestNow(now()->addMinutes(5));
        $this->customerSays('Libre talaga?');
        $chat = $this->chat();
        $this->assertSame(0, $chat->follow_ups_sent);
        $this->assertTrue($chat->follow_up_due_at->equalTo(now()->addMinutes(10)));
    }

    public function test_no_follow_up_once_the_form_is_filled_in(): void
    {
        $claude = $this->fakeClaude(['Hello po!']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Magkano?');
        $this->chat()->update(['form_submitted_at' => now()]);

        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertSame(0, $this->tick());
        $this->assertNull($this->chat()->follow_up_due_at);
        $this->assertCount(1, $claude->calls);
        $this->assertSame(['Hello po!'], $this->texts($manychat));
    }

    public function test_nothing_is_planned_while_the_owner_has_follow_ups_off(): void
    {
        app(CrmSettings::class)->update(['messenger_follow_ups' => false]);
        $claude = $this->fakeClaude(['Hello po!']);
        $this->fakeManyChat();

        $this->customerSays('Magkano?');
        $this->assertNull($this->chat()->follow_up_due_at);
        // The bot is not offered the stop tool either.
        $this->assertNotContains('stop_follow_ups', array_column($claude->calls[0]['tools'], 'name'));
    }

    public function test_switching_follow_ups_off_cancels_the_ones_already_planned(): void
    {
        $claude = $this->fakeClaude(['Hello po!']);
        $this->fakeManyChat();

        $this->customerSays('Magkano?');
        app(CrmSettings::class)->update(['messenger_follow_ups' => false]);

        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertSame(0, $this->tick());
        $this->assertNull($this->chat()->follow_up_due_at);
        $this->assertCount(1, $claude->calls);
    }

    public function test_the_bot_stops_them_when_the_customer_is_not_interested(): void
    {
        $stop = [['type' => 'tool_use', 'id' => 'call_1', 'name' => 'stop_follow_ups', 'input' => []]];
        $this->fakeClaude([$stop, 'Sige po, salamat po!']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Hindi ako interesado, wag na kayo mag-message.');
        $chat = $this->chat();
        $this->assertTrue($chat->follow_ups_stopped);
        $this->assertNull($chat->follow_up_due_at);
        $this->assertSame(['Sige po, salamat po!'], $this->texts($manychat));

        // Later messages from the customer are still answered, but no follow-up comes back.
        $this->fakeClaude(['Opo, nandito lang po kami.']);
        Carbon::setTestNow(now()->addHour());
        $this->customerSays('Sige, salamat');
        $this->assertNull($this->chat()->follow_up_due_at);
    }

    public function test_a_follow_up_the_bot_cancels_is_not_sent(): void
    {
        $stop = [['type' => 'tool_use', 'id' => 'call_1', 'name' => 'stop_follow_ups', 'input' => []]];
        $this->fakeClaude(['Sige po, ingat po!', $stop, 'OK']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Ayoko na, busy ako.');
        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertSame(0, $this->tick());

        $chat = $this->chat();
        $this->assertTrue($chat->follow_ups_stopped);
        $this->assertNull($chat->follow_up_due_at);
        $this->assertSame(['Sige po, ingat po!'], $this->texts($manychat));
        $this->assertSame(0, $chat->messages()->where('follow_up', true)->count());
    }

    public function test_none_goes_out_in_the_quiet_hours(): void
    {
        // 8:55 in the evening: ten minutes later is inside the quiet hours (9 pm to 7 am).
        Carbon::setTestNow(Carbon::parse('2026-12-14 20:55:00', 'Asia/Manila'));
        $this->fakeClaude(['Hello po!', 'Good morning po!']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Magkano?');
        $due = $this->chat()->follow_up_due_at->copy()->setTimezone('Asia/Manila');
        $this->assertSame('2026-12-15 07:00', $due->format('Y-m-d H:i'));

        Carbon::setTestNow(Carbon::parse('2026-12-14 23:30:00', 'Asia/Manila'));
        $this->assertSame(0, $this->tick());
        Carbon::setTestNow(Carbon::parse('2026-12-15 07:00:30', 'Asia/Manila'));
        $this->assertSame(1, $this->tick());
        $this->assertSame(['Hello po!', 'Good morning po!'], $this->texts($manychat));
    }

    public function test_none_is_planned_past_messengers_24_hour_window(): void
    {
        app(CrmSettings::class)->update(['messenger_follow_up_minutes' => '600, 600, 600']);
        $this->fakeClaude(['Hello po!', 'Kumusta po?']);
        $this->fakeManyChat();

        // 7:00 am: +10 h = 5 pm (sent), +10 h more = 3 am -> moved to 7 am next day = 24 h after the customer wrote.
        Carbon::setTestNow(Carbon::parse('2026-12-14 07:00:00', 'Asia/Manila'));
        $this->customerSays('Magkano?');
        Carbon::setTestNow(now()->addHours(10));
        $this->assertSame(1, $this->tick());
        $this->assertNull($this->chat()->follow_up_due_at);
    }

    public function test_a_chat_with_a_note_for_the_team_still_gets_them_but_a_paused_chat_gets_none(): void
    {
        $claude = $this->fakeClaude(['Hello po!', 'Nandiyan pa po ba kayo?']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Magkano?');
        $this->chat()->update(['needs_human' => true, 'human_reason' => 'Asks if an extra tarp can be bought.']);
        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertSame(1, $this->tick());
        $this->assertSame(['Hello po!', 'Nandiyan pa po ba kayo?'], $this->texts($manychat));
        // The note stays for the team, and the next follow-up is planned.
        $this->assertTrue($this->chat()->needs_human);
        $this->assertTrue($this->chat()->follow_up_due_at->equalTo(now()->addMinutes(30)));

        // Only a chat the team paused gets none.
        $this->chat()->update(['bot_paused' => true, 'follow_up_due_at' => now()]);
        $this->assertSame(0, $this->tick());
        $this->assertCount(2, $claude->calls);
    }

    public function test_the_bots_own_note_for_the_team_does_not_stop_them(): void
    {
        $note = [['type' => 'tool_use', 'id' => 'call_1', 'name' => 'ask_team', 'input' => ['reason' => 'Asks if an extra tarp can be bought, and how much.']]];
        $this->fakeClaude([$note, 'Wala pa po akong info diyan, ang team po ang magko-confirm.', 'Nandiyan pa po ba kayo?']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Pwede bumili extra tarp?');
        $chat = $this->chat();
        $this->assertTrue($chat->needs_human);
        $this->assertSame('Asks if an extra tarp can be bought, and how much.', $chat->human_reason);
        $this->assertTrue($chat->follow_up_due_at->equalTo(now()->addMinutes(10)));

        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertSame(1, $this->tick());
        $this->assertSame('Nandiyan pa po ba kayo?', last($this->texts($manychat)));
    }

    public function test_a_reply_from_the_team_does_not_stop_them(): void
    {
        $this->fakeClaude(['Hello po!', 'Nandiyan pa po ba kayo?']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Magkano?');
        Carbon::setTestNow(now()->addMinutes(4));
        app(Conversations::class)->staffMessage($this->chat(), 'Hello po, ₱68 po kada pack.');
        // The next follow-up is counted from the team's reply.
        $this->assertTrue($this->chat()->follow_up_due_at->equalTo(now()->addMinutes(10)));

        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertSame(1, $this->tick());
        $this->assertSame('Nandiyan pa po ba kayo?', last($this->texts($manychat)));
    }

    public function test_a_follow_up_that_cannot_be_written_is_skipped_quietly(): void
    {
        $claude = $this->fakeClaude(['Hello po!']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Magkano?');
        $claude->fail = true;
        Carbon::setTestNow(now()->addMinutes(10));
        $this->assertSame(0, $this->tick());

        $chat = $this->chat();
        $this->assertFalse($chat->needs_human);
        $this->assertNull($chat->bot_error);
        $this->assertSame(['Hello po!'], $this->texts($manychat));
        // The first one was skipped; the second still gets its turn.
        $this->assertSame(1, $chat->follow_ups_sent);
        $this->assertTrue($chat->follow_up_due_at->equalTo(now()->addMinutes(30)));
    }

    public function test_a_follow_up_messenger_refuses_ends_the_round_without_calling_a_person(): void
    {
        $this->fakeClaude(['Hello po!', 'Nandiyan pa po ba kayo?']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Magkano?');
        $manychat->refuse = true;
        Carbon::setTestNow(now()->addMinutes(10));
        $this->tick();

        $chat = $this->chat();
        $this->assertFalse($chat->needs_human);
        $this->assertNull($chat->follow_up_due_at);
        $this->assertStringContainsString('A follow-up message could not be sent.', $chat->bot_error);
    }

    public function test_test_chats_get_no_follow_ups(): void
    {
        $this->fakeClaude(['Hello po!']);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $id = $this->actingAs($admin)->postJson('/api/conversations/test', [])->assertCreated()->json('id');
        $this->actingAs($admin)->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Magkano?'])->assertOk();
        $this->actingAs($admin)->postJson("/api/conversations/{$id}/answer")->assertOk();

        $this->assertNull(MessengerConversation::findOrFail($id)->follow_up_due_at);
    }

    public function test_the_owner_sets_the_times_in_settings(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($admin)->putJson('/api/settings', ['messenger_follow_ups' => true, 'messenger_follow_up_minutes' => '5, 15,45', 'messenger_follow_up_quiet_from' => 22, 'messenger_follow_up_quiet_to' => 6])
            ->assertOk()->assertJsonPath('messenger_follow_up_minutes', '5, 15,45')->assertJsonPath('messenger_follow_up_quiet_from', 22);

        foreach (['0, 10', '10, abc', '10, 2000', '', '1,2,3,4,5,6,7,8,9,10,11'] as $bad) {
            $this->actingAs($admin)->putJson('/api/settings', ['messenger_follow_up_minutes' => $bad])->assertStatus(422);
        }
        $this->actingAs($admin)->putJson('/api/settings', ['messenger_follow_up_quiet_from' => 24])->assertStatus(422);
    }
}
