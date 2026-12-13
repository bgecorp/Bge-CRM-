<?php

namespace Tests\Feature;

use App\Models\MessengerConversation;
use App\Models\StoreApplication;
use App\Models\User;
use App\Services\MessengerBot\IncomingPictures;
use App\Services\MessengerBot\ManyChatClient;
use App\Services\MessengerBot\ManyChatSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ManyChatTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/manychat/incoming';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** A fake Claude that returns the queued replies in order. */
    private function fakeClaude(array $replies): object
    {
        $fake = new class
        {
            public array $calls = [];

            public array $replies = [];

            public function send(string $system, array $tools, array $messages, array $options = []): array
            {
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

    /** A fake ManyChat that records what was sent to customers. */
    private function fakeManyChat(bool $fail = false): object
    {
        $fake = new class
        {
            public array $sent = [];

            public array $buttons = [];

            public bool $fail = false;

            public function page(): array
            {
                if ($this->fail) {
                    throw new RuntimeException('ManyChat refused the API key. Save a new key in Settings > ManyChat connection.');
                }

                return ['id' => '106607937783996', 'name' => 'Free Sample LongLife Corn Coffee'];
            }

            public function sendText(string $subscriberId, string $text): void
            {
                if ($this->fail) {
                    throw new RuntimeException('ManyChat error: Subscriber does not exist');
                }
                $this->sent[] = [$subscriberId, $text];
            }

            public function sendButton(string $subscriberId, string $text, string $caption, string $url): void
            {
                if ($this->fail) {
                    throw new RuntimeException('ManyChat error: Subscriber does not exist');
                }
                $this->buttons[] = [$subscriberId, $caption, $url];
            }

            /** The three "who are you" buttons, kept in the same list as the form button. */
            public function sendChoice(string $subscriberId, string $text, string $url, array $buttons): void
            {
                $this->buttons[] = [$subscriberId, $buttons[0]['caption'], $url];
            }
        };
        $fake->fail = $fail;
        app()->instance('manychat.client', $fake);

        return $fake;
    }

    /** Connects ManyChat the way the owner does in Settings, and returns the secret. */
    private function connect(bool $enabled = true): string
    {
        $settings = app(ManyChatSettings::class);
        $settings->setApiKey('1234567:test-key-abcdef');
        $settings->setPage('106607937783996', 'Free Sample LongLife Corn Coffee');
        $secret = $settings->newSecret();
        $settings->setEnabled($enabled);

        return $secret;
    }

    private function incoming(string $secret, array $body)
    {
        $response = $this->postJson(self::URL, $body, ['X-BGE-Secret' => $secret]);
        // The reply is written after the response has gone back to ManyChat.
        app()->terminate();

        return $response;
    }

    private function picture(): string
    {
        $image = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($image);

        return ob_get_clean();
    }

    public function test_a_customer_message_from_manychat_is_answered_by_the_bot_through_manychat(): void
    {
        $secret = $this->connect();
        $claude = $this->fakeClaude(['Opo, libre po ang trial!']);
        $manychat = $this->fakeManyChat();

        $this->incoming($secret, ['subscriber_id' => '24680135791', 'name' => 'Nena Cruz', 'text' => 'Libre ba talaga?'])
            ->assertOk()->assertExactJson(['ok' => true]);

        $chat = MessengerConversation::sole();
        $this->assertSame('manychat', $chat->channel);
        $this->assertSame('Nena Cruz', $chat->customer_name);
        $this->assertSame(['customer', 'bot'], $chat->messages->pluck('sender')->all());
        $this->assertSame([['24680135791', 'Opo, libre po ang trial!']], $manychat->sent);
        $this->assertNull($chat->answer_due_at);
        $this->assertCount(1, $claude->calls);

        // The same customer writing again continues the same chat.
        $this->incoming($secret, ['subscriber_id' => '24680135791', 'name' => 'Nena Cruz', 'text' => 'Salamat po'])->assertOk();
        $this->assertSame(1, MessengerConversation::count());
        $this->assertCount(4, $chat->fresh()->messages);
    }

    public function test_the_chat_links_are_saved_and_carried_to_the_application_and_the_store(): void
    {
        $secret = $this->connect();
        $this->fakeManyChat();
        $this->fakeClaude([
            [['type' => 'tool_use', 'id' => 'c1', 'name' => 'save_details', 'input' => ['store_name' => 'Nena Store']]],
            'Salamat po! Pakisend po ng litrato ng tindahan.',
        ]);
        Http::fake(['scontent.xx.fbcdn.net/*' => Http::response($this->picture(), 200, ['Content-Type' => 'image/jpeg'])]);

        $this->incoming($secret, ['subscriber_id' => '24680135791', 'name' => 'Nena Cruz', 'text' => 'Nena Store po', 'live_chat_url' => 'https://app.manychat.com/fb106607937783996/chat/24680135791']);
        $chat = MessengerConversation::sole();
        $this->assertSame('https://app.manychat.com/fb106607937783996/chat/24680135791', $chat->chat_url);

        // ManyChat hands over a picture as a link in the text.
        $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => 'https://scontent.xx.fbcdn.net/v/t1/photo.jpg?oh=abc']);
        $picture = $chat->fresh()->messages->firstWhere('image_path', '!=', null);
        $this->assertNotNull($picture);
        $this->assertNull($picture->text);

        $this->fakeClaude([
            [['type' => 'tool_use', 'id' => 'c2', 'name' => 'submit_application', 'input' => ['store_pictures' => [$picture->id]]]],
            'Natanggap na po namin ang application ninyo.',
        ]);
        $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => 'Ayan po']);

        $application = StoreApplication::sole();
        $this->assertSame($chat->chat_url, $application->messenger_url);

        $this->actingAs(User::factory()->create(['role' => User::SUPER_ADMIN]));
        $this->postJson("/api/applications/{$application->id}/decide", ['decision' => 'approve', 'category' => 'regular_sari_sari'])->assertOk();
        $this->assertSame($chat->chat_url, DB::table('stores')->value('messenger_url'));
    }

    public function test_manychats_full_contact_data_shape_is_understood(): void
    {
        $secret = $this->connect();
        $this->fakeClaude(['Opo!']);
        $manychat = $this->fakeManyChat();

        $this->incoming($secret, [
            'id' => '24680135791', 'key' => 'user:24680135791', 'page_id' => '106607937783996', 'status' => 'active',
            'first_name' => 'Nena', 'last_name' => 'Cruz', 'name' => 'Nena Cruz', 'gender' => 'female',
            'live_chat_url' => 'https://manychat.com/fb106607937783996/chat/24680135791',
            'last_input_text' => 'Paano mag-apply?', 'custom_fields' => ['x' => 1],
        ])->assertOk();

        $chat = MessengerConversation::sole();
        $this->assertSame('Nena Cruz', $chat->customer_name);
        $this->assertSame('https://manychat.com/fb106607937783996/chat/24680135791', $chat->chat_url);
        $this->assertSame('Paano mag-apply?', $chat->messages->first()->text);
        $this->assertSame('24680135791', $manychat->sent[0][0]);

        // A message that belongs to another Page is refused.
        $this->incoming($secret, ['id' => '555555', 'page_id' => '999999999', 'last_input_text' => 'Hi'])->assertStatus(401);
        $this->assertSame(1, MessengerConversation::count());
    }

    public function test_requests_without_the_right_secret_are_refused(): void
    {
        $secret = $this->connect();
        $this->fakeClaude([]);
        $body = ['subscriber_id' => '24680135791', 'text' => 'Hello'];

        $this->postJson(self::URL, $body)->assertStatus(401);
        $this->postJson(self::URL, $body, ['X-BGE-Secret' => 'wrong'])->assertStatus(401);
        $this->postJson(self::URL, $body, ['X-BGE-Secret' => ''])->assertStatus(401);
        $this->assertSame(0, MessengerConversation::count());

        // A new secret makes the old one useless.
        app(ManyChatSettings::class)->newSecret();
        $this->postJson(self::URL, $body, ['X-BGE-Secret' => $secret])->assertStatus(401);
    }

    public function test_nothing_is_accepted_before_a_secret_exists(): void
    {
        $this->postJson(self::URL, ['subscriber_id' => '24680135791', 'text' => 'Hello'], ['X-BGE-Secret' => ''])->assertStatus(401);
        $this->postJson(self::URL, ['subscriber_id' => '24680135791', 'text' => 'Hello'])->assertStatus(401);
    }

    public function test_while_the_bot_is_off_messages_are_saved_but_not_answered(): void
    {
        $secret = $this->connect(enabled: false);
        $claude = $this->fakeClaude(['Hindi dapat ito lumabas.']);
        $manychat = $this->fakeManyChat();

        $this->incoming($secret, ['subscriber_id' => '24680135791', 'name' => 'Nena', 'text' => 'Hello po'])->assertOk();

        $chat = MessengerConversation::sole();
        $this->assertSame(['customer'], $chat->messages->pluck('sender')->all());
        $this->assertNull($chat->answer_due_at);
        $this->assertSame([], $manychat->sent);
        $this->assertSame([], $claude->calls);
    }

    public function test_if_manychat_cannot_deliver_the_reply_staff_are_alerted(): void
    {
        $secret = $this->connect();
        $this->fakeClaude(['Opo!']);
        $this->fakeManyChat(fail: true);

        $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => 'Hello'])->assertOk();

        $chat = MessengerConversation::sole();
        $this->assertTrue($chat->needs_human);
        $this->assertStringContainsString('could not be sent through ManyChat', $chat->human_reason);
        $this->assertStringContainsString('Subscriber does not exist', $chat->bot_error);
    }

    public function test_picture_links_from_other_sites_are_never_fetched(): void
    {
        $secret = $this->connect();
        $this->fakeClaude(['Ano po iyon?']);
        $this->fakeManyChat();
        Http::fake();

        foreach (['http://scontent.xx.fbcdn.net/a.jpg', 'https://evil.example/a.jpg', 'https://fbcdn.net.evil.example/a.jpg', 'https://127.0.0.1/a.jpg', 'https://user@scontent.xx.fbcdn.net/a.jpg', 'https://scontent.xx.fbcdn.net:8443/a.jpg'] as $url) {
            $this->assertFalse(IncomingPictures::allowed($url), $url);
        }
        $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => 'Tingnan mo', 'image_url' => 'https://evil.example/a.jpg'])->assertOk();
        // A link to another site sent as the message stays plain text.
        $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => 'https://evil.example/a.jpg'])->assertOk();

        Http::assertNothingSent();
        $this->assertSame(0, MessengerConversation::sole()->messages()->whereNotNull('image_path')->count());
    }

    public function test_a_file_that_is_not_a_picture_is_not_saved_and_the_bot_is_told(): void
    {
        $secret = $this->connect();
        $claude = $this->fakeClaude(['Pakisend po ulit ng litrato.']);
        $this->fakeManyChat();
        Http::fake(['scontent.xx.fbcdn.net/*' => Http::response('<html>not a picture</html>', 200, ['Content-Type' => 'image/jpeg'])]);

        $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => 'https://scontent.xx.fbcdn.net/v/file.jpg'])->assertOk();

        $message = MessengerConversation::sole()->messages()->where('sender', 'customer')->sole();
        $this->assertNull($message->image_path);
        $this->assertStringContainsString('could not be opened', $message->text);
        $this->assertCount(1, $claude->calls);
    }

    public function test_bad_or_empty_messages_and_repeats_are_ignored(): void
    {
        $secret = $this->connect();
        $this->fakeClaude(['Opo!', 'Opo ulit!']);
        $manychat = $this->fakeManyChat();

        $this->incoming($secret, ['subscriber_id' => 'abc; DROP TABLE', 'text' => 'Hello'])->assertStatus(422);
        $this->incoming($secret, ['text' => 'Hello'])->assertStatus(422);
        $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => '{{last_input_text}}'])->assertOk()->assertJsonPath('ignored', 'empty message');
        $this->assertSame(0, MessengerConversation::count());

        $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => 'Hello'])->assertOk();
        $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => 'Hello'])->assertOk()->assertJsonPath('ignored', 'repeat');
        $this->assertCount(1, $manychat->sent);

        // A flood from one customer stops being read.
        config(['messenger_bot.manychat.max_messages_per_minute' => 3]);
        $this->incoming($secret, ['subscriber_id' => '99999', 'text' => 'a'])->assertOk()->assertJsonMissingPath('ignored');
        $this->incoming($secret, ['subscriber_id' => '99999', 'text' => 'b']);
        $this->incoming($secret, ['subscriber_id' => '99999', 'text' => 'c']);
        $this->incoming($secret, ['subscriber_id' => '99999', 'text' => 'd'])->assertOk()->assertJsonPath('ignored', 'too many messages');
    }

    public function test_the_bot_stops_and_asks_for_a_person_after_too_many_replies_in_a_day(): void
    {
        config(['messenger_bot.manychat.max_bot_replies_per_day' => 2]);
        $secret = $this->connect();
        $this->fakeClaude(['Isa', 'Dalawa', 'Tatlo']);
        $manychat = $this->fakeManyChat();

        foreach (['una', 'pangalawa', 'pangatlo'] as $text) {
            $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => $text])->assertOk();
        }

        $chat = MessengerConversation::sole();
        $this->assertCount(2, $manychat->sent);
        $this->assertTrue($chat->needs_human);
        $this->assertNull($chat->answer_due_at);
    }

    public function test_the_owner_connects_manychat_in_settings_and_the_key_never_comes_back(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::REPRESENTATIVE]));
        $this->getJson('/api/manychat')->assertForbidden();
        $this->putJson('/api/manychat', ['enabled' => true])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => User::SUPER_ADMIN]));
        $this->getJson('/api/manychat')->assertOk()->assertJson(['enabled' => false, 'has_api_key' => false, 'has_secret' => false]);
        // It cannot be switched on before the key and the secret exist.
        $this->putJson('/api/manychat', ['enabled' => true])->assertStatus(422);

        // A key ManyChat refuses is not saved.
        $this->fakeManyChat(fail: true);
        $this->putJson('/api/manychat', ['api_key' => '1234567:bad-key-abcdef'])->assertStatus(422)->assertJsonValidationErrors('api_key');
        $this->assertFalse(app(ManyChatSettings::class)->status()['has_api_key']);

        $this->fakeManyChat();
        $saved = $this->putJson('/api/manychat', ['api_key' => '1234567:real-key-abcdef'])->assertOk()
            ->assertJson(['has_api_key' => true, 'page_name' => 'Free Sample LongLife Corn Coffee']);
        $this->assertStringNotContainsString('real-key', $saved->getContent());
        // It is stored encrypted, not as plain text.
        $this->assertStringNotContainsString('real-key', (string) DB::table('settings')->where('key', 'manychat_api_key')->value('value'));
        $this->assertSame('1234567:real-key-abcdef', app(ManyChatSettings::class)->apiKey());

        $secret = $this->postJson('/api/manychat/secret')->assertOk()->json('secret');
        $this->assertSame(48, strlen($secret));
        $this->assertStringNotContainsString($secret, $this->getJson('/api/manychat')->getContent());
        $this->assertStringNotContainsString($secret, (string) DB::table('settings')->where('key', 'manychat_secret')->value('value'));

        $this->putJson('/api/manychat', ['enabled' => true])->assertOk()->assertJson(['enabled' => true]);
        $this->getJson('/api/settings')->assertOk()->assertJsonMissingPath('manychat_api_key')->assertJsonMissingPath('manychat_secret');
    }

    public function test_staff_can_reply_to_a_real_chat_from_the_crm_and_the_bot_then_waits_for_them(): void
    {
        $secret = $this->connect();
        $this->fakeClaude(['Opo!', 'Sagot ng bot.']);
        $manychat = $this->fakeManyChat();
        $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => 'Hello'])->assertOk();
        $chat = MessengerConversation::sole();

        $this->actingAs(User::factory()->create(['role' => User::REPRESENTATIVE]));
        $this->postJson("/api/conversations/{$chat->id}/staff-message", ['text' => 'Hi'])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => User::SUPER_ADMIN]));
        $this->postJson("/api/conversations/{$chat->id}/staff-message", ['text' => 'Si Ana po ito ng LongLife.'])->assertOk()
            ->assertJsonPath('messages.2.sender', 'staff');
        $this->assertSame(['24680135791', 'Si Ana po ito ng LongLife.'], $manychat->sent[1]);
        // Nobody can type as the customer in a real chat.
        $this->postJson("/api/conversations/{$chat->id}/customer-message", ['text' => 'x'])->assertStatus(422);

        // The customer writes again: the bot gives the staff member a minute before answering.
        $this->incoming($secret, ['subscriber_id' => '24680135791', 'text' => 'Magkano po?'])->assertOk();
        $this->assertCount(2, $manychat->sent);
        $this->assertTrue($chat->fresh()->answer_due_at->isFuture());
        $this->travel(61)->seconds();
        $this->artisan('messenger:tick --once');
        $this->assertSame(['24680135791', 'Sagot ng bot.'], $manychat->sent[2]);

        // A reply ManyChat could not send is not recorded as sent.
        $this->fakeManyChat(fail: true);
        $this->postJson("/api/conversations/{$chat->id}/staff-message", ['text' => 'Hello ulit'])->assertStatus(422)
            ->assertJsonPath('message', 'Your reply was not sent. ManyChat error: Subscriber does not exist');
        $this->assertSame(0, $chat->messages()->where('text', 'Hello ulit')->count());
    }

    public function test_long_replies_are_split_into_pieces_messenger_accepts(): void
    {
        $long = str_repeat('Salamat po sa inyong mensahe. ', 150);
        $parts = ManyChatClient::split($long);
        $this->assertGreaterThan(1, count($parts));
        foreach ($parts as $part) {
            $this->assertLessThanOrEqual(2000, mb_strlen($part));
        }
        $this->assertSame(preg_replace('/\s+/', ' ', trim($long)), preg_replace('/\s+/', ' ', implode(' ', $parts)));
        $this->assertSame(['Maikli lang.'], ManyChatClient::split('Maikli lang.'));

        Http::fake(['api.manychat.com/*' => Http::response(['status' => 'success', 'data' => []])]);
        (new ManyChatClient('1234567:test-key-abcdef'))->sendText('24680135791', 'Hello po');
        Http::assertSent(fn ($request) => $request->url() === 'https://api.manychat.com/fb/sending/sendContent'
            && $request->hasHeader('Authorization', 'Bearer 1234567:test-key-abcdef')
            && $request['subscriber_id'] === 24680135791
            && ! isset($request['data']['content']['type'])
            && $request['data']['content']['messages'][0] === ['type' => 'text', 'text' => 'Hello po']);
    }
}
