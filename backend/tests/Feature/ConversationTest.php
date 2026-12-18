<?php

namespace Tests\Feature;

use App\Models\MessengerConversation;
use App\Models\StoreApplication;
use App\Models\User;
use App\Services\MessengerBot\BotPrompt;
use App\Services\MessengerBot\Conversations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ConversationTest extends TestCase
{
    use RefreshDatabase;

    private const IMG = ['media_type' => 'image/jpeg', 'data' => 'ZmFrZS1pbWFnZQ=='];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** A fake Claude that returns the queued replies in order. Each is text, or a list of content blocks. */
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
                    throw new RuntimeException('Could not reach the Claude API.');
                }
                $this->calls[] = compact('system', 'tools', 'messages', 'options');
                $next = array_shift($this->replies) ?? 'OK po.';
                $content = is_string($next) ? [['type' => 'text', 'text' => $next]] : $next;
                $usesTool = collect($content)->contains('type', 'tool_use');

                return ['content' => $content, 'stop_reason' => $usesTool ? 'tool_use' : 'end_turn'];
            }
        };
        $fake->replies = $replies;
        app()->instance('messenger_bot.client', $fake);

        return $fake;
    }

    private function tool(string $name, array $input, string $id = 'call_1'): array
    {
        return ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input];
    }

    private function chat(): int
    {
        return $this->postJson('/api/conversations/test')->assertCreated()->json('id');
    }

    public function test_the_bot_answers_a_customer_straight_away_when_no_staff_member_is_in_the_chat(): void
    {
        $this->signIn();
        $claude = $this->fakeClaude(['Opo, libre po ang trial!']);
        $id = $this->chat();

        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Libre ba talaga?'])->assertOk()
            ->assertJsonCount(1, 'messages');
        $res = $this->postJson("/api/conversations/{$id}/answer")->assertOk()->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.1.sender', 'bot')->assertJsonPath('messages.1.text', 'Opo, libre po ang trial!')
            ->assertJsonPath('answer_due_at', null);

        $this->assertStringContainsString('Fixed rules', $claude->calls[0]['system']);
        $this->assertStringContainsString('# This conversation', $claude->calls[0]['system']);
        $this->assertSame('claude-opus-5-5', $claude->calls[0]['options']['model']);
        // A test chat can always try orders and their tap buttons, even while the owner's switches are off.
        $this->assertSame(['place_order', 'cancel_order', 'send_order_summary', 'send_order_buttons', 'save_details', 'submit_application', 'send_form', 'ask_team'], array_column($claude->calls[0]['tools'], 'name'));
        $this->assertNull($res->json('bot_error'));
    }

    public function test_the_bot_waits_for_a_staff_member_who_is_in_the_chat_then_answers_if_they_do_not(): void
    {
        $this->signIn();
        $claude = $this->fakeClaude(['Sagot ng bot.']);
        $id = $this->chat();
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Hello'])->assertOk();
        $this->postJson("/api/conversations/{$id}/staff-message", ['text' => 'Hi po, si Ana ito.'])->assertOk()
            ->assertJsonPath('answer_due_at', null);

        // The customer writes again while the staff member is in the chat: the bot holds for 60 seconds.
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Magkano po ang reorder?'])->assertOk();
        $this->postJson("/api/conversations/{$id}/answer")->assertOk()->assertJsonCount(3, 'messages');
        $this->assertSame([], $claude->calls);
        $this->travel(30)->seconds();
        $this->assertSame(0, app(Conversations::class)->answerDue());

        // Nobody replied within the minute, so the bot answers. The customer is not left waiting.
        $this->travel(31)->seconds();
        $this->assertSame(1, app(Conversations::class)->answerDue());
        $this->getJson("/api/conversations/{$id}")->assertJsonCount(4, 'messages')->assertJsonPath('messages.3.sender', 'bot');

        // The staff reply reached Claude as one of the Page's own replies.
        $this->assertSame(['user', 'assistant', 'user'], array_column($claude->calls[0]['messages'], 'role'));
    }

    public function test_a_staff_reply_within_the_wait_keeps_the_bot_quiet(): void
    {
        $this->signIn();
        $claude = $this->fakeClaude([]);
        $id = $this->chat();
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Hello'])->assertOk();
        $this->postJson("/api/conversations/{$id}/staff-message", ['text' => 'Hi po.'])->assertOk();
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'May tanong ako'])->assertOk();
        $this->travel(20)->seconds();
        $this->postJson("/api/conversations/{$id}/staff-message", ['text' => 'Ano po iyon?'])->assertOk();

        $this->travel(5)->minutes();
        $this->assertSame(0, app(Conversations::class)->answerDue());
        $this->assertSame([], $claude->calls);
    }

    public function test_the_wait_follows_the_setting_and_ends_once_staff_have_left_the_chat(): void
    {
        $this->signIn();
        $this->fakeClaude([]);
        $this->putJson('/api/settings', ['messenger_staff_wait_seconds' => 10])->assertOk();
        $id = $this->chat();
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Hello'])->assertOk();
        $this->postJson("/api/conversations/{$id}/staff-message", ['text' => 'Hi po.'])->assertOk();

        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Isa pa'])->assertOk()->assertJsonPath('staff_wait_seconds', 10);
        $this->travel(11)->seconds();
        $this->assertSame(1, app(Conversations::class)->answerDue());

        // Twenty minutes later the staff member is no longer in the chat: no wait at all.
        $this->travel(20)->minutes();
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Nandiyan pa po ba?'])->assertOk();
        $this->assertSame(1, app(Conversations::class)->answerDue());
    }

    public function test_the_bot_saves_details_and_sends_the_application_with_the_pictures(): void
    {
        $this->signIn();
        $id = $this->chat();
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Nena Store po, Purok 2 Kauswagan', 'image' => self::IMG])->assertOk();
        $this->postJson("/api/conversations/{$id}/customer-message", ['image' => self::IMG])->assertOk();
        $messages = MessengerConversation::find($id)->messages;
        [$photo, $permit] = [$messages[0]->id, $messages[1]->id];

        $claude = $this->fakeClaude([
            [$this->tool('save_details', ['store_name' => 'Nena Store', 'address' => 'Purok 2 Kauswagan'])],
            [$this->tool('submit_application', ['store_pictures' => [$photo], 'permit_picture' => $permit], 'call_2')],
            'Natanggap na po ang application ninyo. Ire-review po ng team.',
            // The photo check, which runs after the reply has gone out.
            json_encode(['store_type' => 'small_sari_sari', 'confidence' => 'high', 'reason' => 'Window store.', 'photo_concerns' => [], 'permit' => ['readable' => true, 'concerns' => []], 'needs_review' => false, 'summary' => 'Looks fine.']),
        ]);
        $this->postJson("/api/conversations/{$id}/answer")->assertOk()
            ->assertJsonPath('messages.2.text', 'Natanggap na po ang application ninyo. Ire-review po ng team.')
            ->assertJsonPath('details.store_name', 'Nena Store')->assertJsonPath('application.status', 'new');

        $app = StoreApplication::sole();
        $this->assertSame(['messenger', 'Nena Store', 'Purok 2 Kauswagan'], [$app->source, $app->store_name, $app->address]);
        $this->assertSame(['store_photo', 'permit'], $app->files->pluck('kind')->all());
        $this->assertCount(2, Storage::disk('local')->allFiles("applications/{$app->id}"));

        // Claude saw both pictures, each with its number, and the saved details on the next step.
        $first = json_encode($claude->calls[0]['messages']);
        $this->assertStringContainsString("[Picture #{$photo} from the customer:]", $first);
        $this->assertSame(2, substr_count($first, '"type":"image"'));
        // The instructions are the same for every step of one reply: Claude rejects a step whose
        // instructions differ from the ones its earlier thinking was made with ("The block is bound
        // to a different conversation"). What the tools saved reaches it as a note after their result.
        $this->assertSame($claude->calls[0]['system'], $claude->calls[1]['system']);
        $this->assertSame($claude->calls[0]['system'], $claude->calls[2]['system']);
        $this->assertStringNotContainsString('store_name: Nena Store', $claude->calls[2]['system']);
        $note = fn (int $call) => collect(end($claude->calls[$call]['messages'])['content'])->firstWhere('type', 'text')['text'] ?? '';
        $this->assertStringContainsString('[Note from the system, not from the customer.', $note(1));
        $this->assertStringContainsString('store_name: Nena Store', $note(1));
        $this->assertStringContainsString('- Application: sent, waiting for the team to review', $note(2));
        // Each step only adds to what the step before it was sent; nothing earlier is rewritten.
        $this->assertSame($claude->calls[1]['messages'], array_slice($claude->calls[2]['messages'], 0, count($claude->calls[1]['messages'])));
        $this->assertSame('tool_result', end($claude->calls[2]['messages'])['content'][0]['type']);

        // The check ran after the reply was sent, and is not run twice.
        $this->assertCount(4, $claude->calls);
        $this->assertSame('small_sari_sari', $app->fresh()->check['store_type']);
        $this->assertSame(0, app(Conversations::class)->runPendingChecks());
    }

    public function test_the_bot_cannot_use_another_customers_picture_or_submit_without_a_store_name(): void
    {
        $this->signIn();
        $other = $this->chat();
        $this->postJson("/api/conversations/{$other}/customer-message", ['image' => self::IMG])->assertOk();
        $foreign = MessengerConversation::find($other)->messages[0]->id;

        $id = $this->chat();
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Apply po ako'])->assertOk();
        $claude = $this->fakeClaude([
            [$this->tool('submit_application', ['store_pictures' => [$foreign]])],
            [$this->tool('save_details', ['store_name' => 'Tindahan'], 'call_2'), $this->tool('submit_application', ['store_pictures' => [$foreign]], 'call_3')],
            'Paki-send po ng picture ng tindahan.',
        ]);
        $this->postJson("/api/conversations/{$id}/answer")->assertOk();

        $this->assertSame(0, StoreApplication::count());
        $results = collect($claude->calls[2]['messages'])->flatMap(fn ($m) => is_array($m['content']) ? $m['content'] : [])->where('type', 'tool_result')->values();
        $this->assertTrue($results[0]['is_error']);
        $this->assertStringContainsString('store name', $results[0]['content']);
        $this->assertTrue($results[2]['is_error']);
        $this->assertStringContainsString('not one of this customer', $results[2]['content']);
    }

    public function test_asking_the_team_flags_the_chat_but_the_bot_keeps_answering(): void
    {
        $this->signIn();
        $this->fakeClaude([
            [$this->tool('ask_team', ['reason' => 'Wants a bulk discount.'])],
            'Ipapasa ko po sa team; may sasagot po sa inyo dito.',
            'Opo, libre po ang shipping.',
        ]);
        $id = $this->chat();
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Pwede discount sa 100 packs?'])->assertOk();
        $this->postJson("/api/conversations/{$id}/answer")->assertOk()
            ->assertJsonPath('needs_human', true)->assertJsonPath('human_reason', 'Wants a bulk discount.')->assertJsonPath('messages.1.sender', 'bot');
        $this->getJson('/api/conversations?filter=needs_human')->assertJsonPath('counts.needs_human', 1)->assertJsonCount(1, 'conversations');

        // Flagged for a person, yet the next question still gets an answer.
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Libre shipping?'])->assertOk();
        $this->postJson("/api/conversations/{$id}/answer")->assertOk()->assertJsonPath('messages.3.text', 'Opo, libre po ang shipping.');

        // A staff reply clears the flag.
        $this->postJson("/api/conversations/{$id}/staff-message", ['text' => 'Hello po, tungkol sa discount...'])->assertOk()->assertJsonPath('needs_human', false);
    }

    public function test_every_question_the_bot_leaves_for_the_team_is_kept(): void
    {
        $this->signIn();
        $this->fakeClaude([
            [$this->tool('ask_team', ['reason' => 'Asks the suggested price to resell at.'])],
            'Wala pa po akong info diyan, ang team po ang magko-confirm.',
            [$this->tool('ask_team', ['reason' => 'Asks if an extra tarp can be bought.'])],
            'Ang team po ang magko-confirm niyan.',
            [$this->tool('ask_team', ['reason' => 'Asks if an extra tarp can be bought.'])],
            'Opo, ang team po ang magko-confirm.',
        ]);
        $id = $this->chat();
        // The bot is told to leave the question for the team whenever it says the team will confirm.
        $prompt = BotPrompt::live(config('messenger_bot.draft'), MessengerConversation::findOrFail($id));
        $this->assertStringContainsString('every time you tell a customer that the team will confirm something, or that you do not have a detail about LongLife yet', $prompt);
        $this->assertStringNotContainsString('- Notes already left for the team:', $prompt);

        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Magkano pag ibebenta?'])->assertOk();
        $this->postJson("/api/conversations/{$id}/answer")->assertOk()->assertJsonPath('human_reason', 'Asks the suggested price to resell at.');
        // A second question is added in front of the first; the same one again is not added twice.
        foreach (['Pwede bumili extra tarp?', 'Yung tarp po?'] as $text) {
            $this->postJson("/api/conversations/{$id}/customer-message", ['text' => $text])->assertOk();
            $this->postJson("/api/conversations/{$id}/answer")->assertOk()
                ->assertJsonPath('human_reason', 'Asks if an extra tarp can be bought. | Asks the suggested price to resell at.');
        }
        // The bot sees what it already left, so it does not leave it again.
        $this->assertStringContainsString(
            '- Notes already left for the team: Asks if an extra tarp can be bought. | Asks the suggested price to resell at.',
            BotPrompt::live(config('messenger_bot.draft'), MessengerConversation::findOrFail($id)),
        );
    }

    public function test_if_claude_is_down_the_customer_still_gets_a_holding_message_and_staff_are_alerted(): void
    {
        $this->signIn();
        $claude = $this->fakeClaude([]);
        $claude->fail = true;
        $id = $this->chat();
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Hello'])->assertOk();

        $this->postJson("/api/conversations/{$id}/answer")->assertOk()
            ->assertJsonPath('messages.1.sender', 'bot')->assertJsonPath('messages.1.text', config('messenger_bot.conversation.fallback_reply'))
            ->assertJsonPath('needs_human', true)->assertJsonPath('bot_error', 'Could not reach the Claude API.')->assertJsonPath('answer_due_at', null);
    }

    public function test_pausing_stops_the_bot_and_resuming_answers_what_was_missed(): void
    {
        $this->signIn();
        $claude = $this->fakeClaude(['Narito na po ulit ako.']);
        $id = $this->chat();
        $this->putJson("/api/conversations/{$id}", ['bot_paused' => true])->assertOk()->assertJsonPath('bot_paused', true);
        $this->postJson("/api/conversations/{$id}/customer-message", ['text' => 'Hello?'])->assertOk()->assertJsonPath('answer_due_at', null);
        $this->assertSame(0, app(Conversations::class)->answerDue());
        $this->assertSame([], $claude->calls);

        $this->putJson("/api/conversations/{$id}", ['bot_paused' => false])->assertOk();
        $this->assertSame(1, app(Conversations::class)->answerDue());
        $this->getJson("/api/conversations/{$id}")->assertJsonPath('messages.1.text', 'Narito na po ulit ako.');
    }

    public function test_pictures_are_private_and_deleting_a_chat_removes_them(): void
    {
        $this->signIn();
        $id = $this->chat();
        $res = $this->postJson("/api/conversations/{$id}/customer-message", ['image' => self::IMG])->assertOk()
            ->assertJsonPath('messages.0.has_image', true)->assertJsonMissingPath('messages.0.image_path');
        $messageId = $res->json('messages.0.id');
        $this->assertSame('fake-image', $this->get("/api/conversations/{$id}/messages/{$messageId}/image")->assertOk()->getContent());

        $other = $this->chat();
        $this->get("/api/conversations/{$other}/messages/{$messageId}/image")->assertNotFound();

        $this->deleteJson("/api/conversations/{$id}")->assertNoContent();
        $this->assertSame([], Storage::disk('local')->allFiles("conversations/{$id}"));
    }

    public function test_only_the_super_admin_can_see_conversations_and_real_chats_cannot_be_typed_into(): void
    {
        $this->signIn(User::REPRESENTATIVE);
        $this->getJson('/api/conversations')->assertForbidden();
        $this->postJson('/api/conversations/test')->assertForbidden();

        $this->signIn();
        $real = app(Conversations::class)->start('messenger', 'psid-1', 'Real Customer');
        $this->postJson("/api/conversations/{$real->id}/customer-message", ['text' => 'x'])->assertStatus(422);
        $this->postJson("/api/conversations/{$real->id}/staff-message", ['text' => 'x'])->assertStatus(422);
        $this->assertSame($real->id, app(Conversations::class)->start('messenger', 'psid-1', 'Real Customer')->id);
    }

    public function test_one_customers_chats_stay_together_in_the_list_whatever_they_wrote_on(): void
    {
        $this->signIn();
        $service = app(Conversations::class);
        $application = StoreApplication::create(['source' => 'messenger', 'status' => 'approved', 'store_name' => 'King Store', 'phone' => '0917 111 2222']);
        $chat = function (string $channel, string $id, array $attributes, int $minutesAgo) use ($service) {
            $chat = $service->start($channel, $id, 'Someone');
            MessengerConversation::whereKey($chat->id)->update(['updated_at' => now()->subMinutes($minutesAgo)]);
            $chat->forceFill($attributes)->saveQuietly(['timestamps' => false]);
            MessengerConversation::whereKey($chat->id)->update(['updated_at' => now()->subMinutes($minutesAgo)]);

            return $chat->id;
        };

        // King Store wrote in Messenger an hour ago and by text just now; three other customers wrote in between.
        $kingMessenger = $chat('manychat', 'sub-king', ['store_application_id' => $application->id, 'details' => ['store_name' => 'King Store', 'phone' => '09171112222']], 60);
        $anne = $chat('manychat', 'sub-anne', ['details' => ['store_name' => 'Anne Store', 'phone' => '0918-333-4444']], 50);
        $noNumber = $chat('manychat', 'sub-new', [], 40);
        // Anne's number texts too, with no application on it: the number alone ties the two chats.
        $anneText = $chat('sms', '+639183334444', [], 30);
        $other = $chat('manychat', 'sub-other', ['details' => ['phone' => '09170000009']], 20);
        $kingText = $chat('sms', '+639171112222', ['store_application_id' => $application->id], 10);
        // A test chat with King Store's own number is not a customer: it stays where its time puts it.
        $test = $chat('test', 'x', ['details' => ['store_name' => 'King Store', 'phone' => '09171112222']], 5);

        $list = $this->getJson('/api/conversations')->assertOk()->json('conversations');
        $this->assertSame([$test, $kingText, $kingMessenger, $other, $anneText, $anne, $noNumber], array_column($list, 'id'));
        $this->assertSame([null, 1, 1, null, 2, 2, null], array_column($list, 'customer_group'));

        // Under a filter the customer's chats that are listed still sit together.
        MessengerConversation::whereKey([$kingMessenger, $kingText, $other])->update(['needs_human' => true, 'updated_at' => now()->subMinutes(3)]);
        MessengerConversation::whereKey($other)->update(['updated_at' => now()->subMinutes(2)]);
        MessengerConversation::whereKey($kingMessenger)->update(['updated_at' => now()->subMinute()]);
        $list = $this->getJson('/api/conversations?filter=needs_human')->assertOk()->json('conversations');
        $this->assertSame([$kingMessenger, $kingText, $other], array_column($list, 'id'));
        $this->assertSame([1, 1, null], array_column($list, 'customer_group'));

        // A chat that ties two groups (one by its application, one by its number) makes them one customer.
        MessengerConversation::whereKey($anneText)->update(['store_application_id' => $application->id, 'updated_at' => now()->subHours(3)]);
        $list = collect($this->getJson('/api/conversations')->assertOk()->json('conversations'));
        $this->assertSame([$kingMessenger, $kingText, $anne, $anneText], $list->where('customer_group', 1)->pluck('id')->all());
        $this->assertSame([$kingMessenger, $kingText, $anne, $anneText], $list->pluck('id')->slice($list->search(fn ($c) => $c['id'] === $kingMessenger), 4)->values()->all());
    }
}
