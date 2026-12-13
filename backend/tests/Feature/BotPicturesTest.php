<?php

namespace Tests\Feature;

use App\Models\BotPicture;
use App\Models\MessengerConversation;
use App\Models\User;
use App\Services\MessengerBot\BotPrompt;
use App\Services\MessengerBot\Conversations;
use App\Services\MessengerBot\ManyChatSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Pictures the owner adds in Settings, and the bot sending them in a chat. */
class BotPicturesTest extends TestCase
{
    use RefreshDatabase;

    private const SUBSCRIBER = '24680135791';

    // A real 1x1 PNG: the site checks that an upload is truly a picture.
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $settings = app(ManyChatSettings::class);
        $settings->setApiKey('1234567:test-key-abcdef');
        $settings->setPage('106607937783996', 'Free Sample LongLife Corn Coffee');
        $this->secret = $settings->newSecret();
        $settings->setEnabled(true);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'super_admin']);
    }

    private function picture(string $name = 'Our celebrity models', string $when = 'When the customer asks who drinks LongLife'): BotPicture
    {
        $this->actingAs($this->admin())->postJson('/api/bot-pictures', ['name' => $name, 'send_when' => $when, 'image' => ['media_type' => 'image/png', 'data' => self::PNG]])->assertOk();

        return BotPicture::latest('id')->firstOrFail();
    }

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

    /** Records, in order, everything sent to Messenger. */
    private function fakeManyChat(): object
    {
        $fake = new class
        {
            public array $sent = [];

            public bool $refuseImages = false;

            public function sendText(string $subscriberId, string $text): void
            {
                $this->sent[] = ['text', $text];
            }

            public function sendImages(string $subscriberId, array $urls): void
            {
                if ($this->refuseImages) {
                    throw new \RuntimeException('ManyChat error: the picture could not be fetched.');
                }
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

    private function sendPictures(array $ids, string $callId = 'call_1'): array
    {
        return [['type' => 'tool_use', 'id' => $callId, 'name' => 'send_pictures', 'input' => ['pictures' => $ids]]];
    }

    public function test_the_owner_adds_changes_and_removes_a_picture(): void
    {
        $picture = $this->picture();

        $list = $this->getJson('/api/bot-pictures')->assertOk()->json();
        $this->assertSame(['id', 'name', 'send_when', 'created_at', 'updated_at', 'file'], array_keys($list['pictures'][0]));
        $this->assertSame('Our celebrity models', $list['pictures'][0]['name']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}\.png$/', $list['pictures'][0]['file']);
        $this->assertSame(3, $list['per_reply']);
        Storage::disk('local')->assertExists($picture->image_path);

        $this->putJson("/api/bot-pictures/{$picture->id}", ['name' => 'Mga artista', 'send_when' => 'When you mention the celebrity models'])
            ->assertOk()->assertJsonPath('pictures.0.name', 'Mga artista');
        $this->putJson("/api/bot-pictures/{$picture->id}", ['name' => '', 'send_when' => 'x'])->assertStatus(422);

        $this->deleteJson("/api/bot-pictures/{$picture->id}")->assertOk()->assertJsonCount(0, 'pictures');
        Storage::disk('local')->assertMissing($picture->image_path);
    }

    public function test_only_a_real_picture_is_accepted(): void
    {
        $this->actingAs($this->admin());
        $text = ['name' => 'A', 'send_when' => 'B'];

        // Says PNG, but it is not a picture.
        $this->postJson('/api/bot-pictures', $text + ['image' => ['media_type' => 'image/png', 'data' => base64_encode('<script>alert(1)</script>')]])
            ->assertStatus(422)->assertJsonPath('message', 'That file is not a JPG or PNG picture.');
        $this->postJson('/api/bot-pictures', $text + ['image' => ['media_type' => 'image/svg+xml', 'data' => self::PNG]])->assertStatus(422);
        $this->postJson('/api/bot-pictures', $text)->assertStatus(422);
        $this->postJson('/api/bot-pictures', ['image' => ['media_type' => 'image/png', 'data' => self::PNG]])->assertStatus(422);
        $this->assertSame(0, BotPicture::count());

        config(['messenger_bot.pictures.max' => 1]);
        $this->postJson('/api/bot-pictures', $text + ['image' => ['media_type' => 'image/png', 'data' => self::PNG]])->assertOk();
        $this->postJson('/api/bot-pictures', $text + ['image' => ['media_type' => 'image/png', 'data' => self::PNG]])->assertStatus(422);
        $this->assertSame(1, BotPicture::count());
    }

    public function test_only_the_super_admin_manages_pictures(): void
    {
        $picture = $this->picture();
        app('auth')->forgetGuards();
        $this->getJson('/api/bot-pictures')->assertStatus(401);

        $this->actingAs(User::factory()->create(['role' => 'representative']));
        $this->getJson('/api/bot-pictures')->assertStatus(403);
        $this->postJson('/api/bot-pictures', ['name' => 'A', 'send_when' => 'B', 'image' => ['media_type' => 'image/png', 'data' => self::PNG]])->assertStatus(403);
        $this->deleteJson("/api/bot-pictures/{$picture->id}")->assertStatus(403);
        $this->assertSame(1, BotPicture::count());
    }

    public function test_messenger_fetches_a_picture_without_signing_in(): void
    {
        $picture = $this->picture();
        app('auth')->forgetGuards();

        $response = $this->get("/api/bot-pictures/{$picture->file}")->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame(base64_decode(self::PNG), $response->getContent());
        $this->assertSame("https://bgecorpsales.com/api/bot-pictures/{$picture->file}", $picture->url());

        // A wrong code, the wrong kind, or the number instead of the code: nothing.
        $this->get('/api/bot-pictures/'.str_repeat('a', 40).'.png')->assertNotFound();
        $this->get('/api/bot-pictures/'.$picture->code.'.jpg')->assertNotFound();
        $this->get("/api/bot-pictures/{$picture->id}")->assertStatus(405);
    }

    public function test_the_bot_is_told_about_the_pictures_only_when_there_are_some(): void
    {
        $claude = $this->fakeClaude(['Hello po!', 'Opo.']);
        $this->fakeManyChat();

        $this->customerSays('Hello po');
        $this->assertNotContains('send_pictures', array_column($claude->calls[0]['tools'], 'name'));
        $this->assertStringNotContainsString('Pictures you can send', $claude->calls[0]['system']);

        $picture = $this->picture('Our celebrity models', "When the customer asks\nwho drinks LongLife");
        app('auth')->forgetGuards();
        $this->customerSays('Sino po ang umiinom nito?');
        $this->assertContains('send_pictures', array_column($claude->calls[1]['tools'], 'name'));
        $this->assertStringContainsString("Pictures you can send:\n", $claude->calls[1]['system']);
        $this->assertStringContainsString("- #{$picture->id} \"Our celebrity models\". When to send: When the customer asks who drinks LongLife\n", $claude->calls[1]['system']);
        $this->assertStringContainsString('Up to 3 can go with one reply.', $claude->calls[1]['system']);
    }

    public function test_the_bot_sends_a_picture_right_after_its_reply(): void
    {
        $artistas = $this->picture();
        $sales = $this->picture('TikTok sales', 'When you mention how many packs were sold');
        app('auth')->forgetGuards();
        $claude = $this->fakeClaude([$this->sendPictures([$artistas->id]), 'Sobrang sarap po! Ito po sila 👇', 'Opo, marami na po.']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Masarap ba?');

        // The tool's answer names the picture; the reply goes out first, then the picture, then the form buttons.
        $result = collect($claude->calls[1]['messages'])->last()['content'][0];
        $this->assertFalse($result['is_error']);
        $this->assertStringContainsString('These go out right after your reply: "Our celebrity models".', $result['content']);
        $this->assertSame(['text', 'Sobrang sarap po! Ito po sila 👇'], $manychat->sent[0]);
        $this->assertSame(['images', [$artistas->url()]], $manychat->sent[1]);
        $this->assertSame('choice', $manychat->sent[2][0]);
        $this->assertCount(3, $manychat->sent);

        // In the chat it is a bot message of its own that carries the picture's name.
        $conversation = MessengerConversation::firstOrFail();
        $rows = $conversation->messages()->where('sender', 'bot')->get();
        $this->assertSame(['Sobrang sarap po! Ito po sila 👇', null], $rows->pluck('text')->all());
        $this->assertSame([null, 'Our celebrity models'], $rows->pluck('image_label')->all());
        $this->assertTrue($rows[1]->has_image);
        $this->assertNull($conversation->bot_error);
        $this->actingAs($this->admin())->get("/api/conversations/{$conversation->id}/messages/{$rows[1]->id}/image")->assertOk();
        app('auth')->forgetGuards();

        // Next turn: the bot is told what it already sent, and the picture is not in the chat it reads.
        $this->customerSays('Marami na bang bumili?');
        $system = $claude->calls[2]['system'];
        $this->assertStringContainsString('- Pictures already sent in this chat: "Our celebrity models"', $system);
        $this->assertStringContainsString("- #{$sales->id} \"TikTok sales\".", $system);
        $read = json_encode($claude->calls[2]['messages']);
        $this->assertStringNotContainsString('Picture #', $read);
        $this->assertSame(['user', 'assistant', 'user'], array_column($claude->calls[2]['messages'], 'role'));
        $this->assertStringContainsString('- Pictures already sent in this chat: "Our celebrity models"', BotPrompt::state($conversation->fresh()));
    }

    public function test_a_wrong_number_is_refused_and_no_more_than_three_go_out(): void
    {
        $ids = collect(range(1, 4))->map(fn ($n) => $this->picture("Picture {$n}")->id)->all();
        app('auth')->forgetGuards();
        $claude = $this->fakeClaude([$this->sendPictures([999]), $this->sendPictures($ids, 'call_2'), 'Ito po 👇']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Patingin po ng mga picture');

        $first = collect($claude->calls[1]['messages'])->last()['content'][0];
        $this->assertTrue($first['is_error']);
        $this->assertStringContainsString('There is no picture #999.', $first['content']);
        $second = collect($claude->calls[2]['messages'])->last()['content'][0];
        $this->assertFalse($second['is_error']);
        $this->assertStringContainsString('Only 3 pictures can go with one reply, so these were left out: "Picture 4".', $second['content']);
        $this->assertSame(['images', BotPicture::orderBy('id')->take(3)->get()->map->url()->all()], $manychat->sent[1]);
    }

    public function test_the_reply_still_goes_out_when_messenger_refuses_the_picture(): void
    {
        $picture = $this->picture();
        app('auth')->forgetGuards();
        $this->fakeClaude([$this->sendPictures([$picture->id]), 'Ito po sila 👇']);
        $manychat = $this->fakeManyChat();
        $manychat->refuseImages = true;

        $this->customerSays('Sino ang mga artista?');

        // The text and the form buttons went out; the chat says why the picture did not, and no person is called.
        $this->assertSame(['text', 'choice'], array_column($manychat->sent, 0));
        $conversation = MessengerConversation::firstOrFail();
        $this->assertSame('The reply was sent, but its pictures were not. ManyChat error: the picture could not be fetched.', $conversation->bot_error);
        $this->assertFalse($conversation->needs_human);
    }

    public function test_a_test_chat_shows_the_picture_without_sending_anything(): void
    {
        $picture = $this->picture();
        $this->fakeClaude([$this->sendPictures([$picture->id]), 'Ito po sila 👇']);
        $manychat = $this->fakeManyChat();

        $conversation = app(Conversations::class)->start('test', null, 'Test customer');
        $this->postJson("/api/conversations/{$conversation->id}/customer-message", ['text' => 'Sino ang mga artista?'])->assertOk();
        $messages = $this->postJson("/api/conversations/{$conversation->id}/answer")->assertOk()->json('messages');

        $this->assertSame([], $manychat->sent);
        $last = end($messages);
        $this->assertSame('bot', $last['sender']);
        $this->assertSame('Our celebrity models', $last['image_label']);
        $this->assertTrue($last['has_image']);
    }
}
