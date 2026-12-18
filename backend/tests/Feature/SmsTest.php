<?php

namespace Tests\Feature;

use App\Models\MessengerConversation;
use App\Models\SmsNotice;
use App\Models\StoreApplication;
use App\Models\User;
use App\Models\WebOrder;
use App\Services\CrmSettings;
use App\Services\MessengerBot\BotPrompt;
use App\Services\MessengerBot\Conversations;
use App\Services\MessengerBot\StoreApplications;
use App\Services\Sms\SmsGatewayClient;
use App\Services\Sms\SmsOutreach;
use App\Services\Sms\SmsSettings;
use App\Services\Sms\SmsTexts;
use App\Services\TrialCheckIns;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/** Text messages (SMS): the phone sends and receives, the bot answers, and the system texts on its own. */
class SmsTest extends TestCase
{
    use RefreshDatabase;

    private const IMG = ['media_type' => 'image/jpeg', 'data' => 'ZmFrZS1pbWFnZS1ieXRlcw=='];

    private const NENA = '+639171234567';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // 10:00 in the morning, Manila time: far from the quiet hours.
        Carbon::setTestNow(Carbon::parse('2026-12-18 10:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A fake Claude that returns the queued replies in order. */
    private function fakeClaude(array $replies = []): object
    {
        $fake = new class
        {
            public array $calls = [];

            public array $replies = [];

            public bool $fail = false;

            public function send(string $system, array $tools, array $messages, array $options = []): array
            {
                if ($this->fail) {
                    throw new RuntimeException('Claude is busy.');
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

    /** A fake phone that records what was handed to it. */
    private function fakePhone(): object
    {
        $fake = new class
        {
            public array $sent = [];

            public array $hooks = [];

            public array $devices = [['id' => 'dev-1', 'name' => 'Samsung A05', 'seen_at' => '2026-12-18T01:58:00Z']];

            public bool $fail = false;

            public function devices(): array
            {
                if ($this->fail) {
                    throw new RuntimeException('The SMS server refused the username and password. Save them again in Settings > Text messages (SMS).');
                }

                return $this->devices;
            }

            public function send(string $phone, string $text, array $options = []): ?string
            {
                if ($this->fail) {
                    throw new RuntimeException('SMS server error: HTTP 503');
                }
                $this->sent[] = [$phone, $text, $options];

                return 'msg-'.count($this->sent);
            }

            public function webhooks(): array
            {
                return $this->hooks;
            }

            public function registerWebhook(string $url, string $event = 'sms:received', ?string $deviceId = null): ?string
            {
                $this->hooks[] = ['id' => 'hook-'.(count($this->hooks) + 1), 'url' => $url, 'event' => $event, 'device' => $deviceId];

                return end($this->hooks)['id'];
            }

            public function deleteWebhook(string $id): void
            {
                $this->hooks = array_values(array_filter($this->hooks, fn ($h) => $h['id'] !== $id));
            }
        };
        app()->instance('sms.client', $fake);

        return $fake;
    }

    /** The phone is connected and texts are switched on. Returns the code in the incoming address. */
    private function switchOn(): string
    {
        $settings = app(SmsSettings::class);
        $settings->setAccount('ABC123', 'app-password');
        $settings->setDevice('dev-1', 'Samsung A05', null);
        $token = $settings->newWebhookToken();
        $settings->setWebhookId('hook-1');
        $settings->setEnabled(true);

        return $token;
    }

    private function application(string $phone = '0917 123 4567', string $store = 'Aling Nena Store', string $owner = 'Nena Cruz'): StoreApplication
    {
        return app(StoreApplications::class)->create([
            'store_name' => $store, 'owner_name' => $owner, 'phone' => $phone, 'address' => 'Purok 2, Brgy. Kauswagan, Cagayan de Oro, Misamis Oriental',
        ], [self::IMG], self::IMG, 'messenger');
    }

    private function approve(StoreApplication $application): StoreApplication
    {
        return app(StoreApplications::class)->approve($application, 'small_sari_sari', null, User::factory()->create(['role' => User::SUPER_ADMIN])->id);
    }

    private function incoming(string $token, string $from, string $text, string $id = 'evt-1', array $headers = [])
    {
        return $this->postJson("/api/sms/incoming/{$token}", [
            'deviceId' => 'dev-1', 'event' => 'sms:received', 'id' => $id, 'webhookId' => 'hook-1',
            'payload' => ['messageId' => 'm-'.$id, 'message' => $text, 'sender' => $from, 'recipient' => null, 'simNumber' => 1, 'receivedAt' => '2026-12-18T10:00:00.000+08:00'],
        ], $headers);
    }

    private function texts(object $phone): array
    {
        return array_map(fn ($s) => $s[1], $phone->sent);
    }

    public function test_a_mobile_number_is_told_from_everything_else(): void
    {
        $this->assertSame(self::NENA, SmsTexts::mobile('0917 123 4567'));
        $this->assertSame(self::NENA, SmsTexts::mobile('+63 (917) 123-4567'));
        $this->assertSame(self::NENA, SmsTexts::mobile('639171234567'));
        $this->assertSame(self::NENA, SmsTexts::mobile('9171234567'));
        foreach (['8080', 'GLOBE', 'GCash', 'AutoLoadMAX', '+19162255887', '088 123 4567', '0917123456', '', null] as $not) {
            $this->assertNull(SmsTexts::mobile($not), (string) $not);
        }
    }

    public function test_a_text_goes_out_in_plain_letters_without_links(): void
    {
        $this->assertSame("Hello po! P68 lang per pack, 'di ba? Salamat po", SmsTexts::plain('Hello po! 😊 ₱68 lang **per pack**, ’di ba? Salamat po ☕🙏'));
        $this->assertSame('Apply po kayo dito:', SmsTexts::plain('Apply po kayo dito: https://bgecorpsales.com/apply/abc'));
        $this->assertSame('Señora Niña', SmsTexts::plain('Señora Niña'));
        $long = SmsTexts::plain(str_repeat('Masarap ang kape. ', 60));
        $this->assertLessThanOrEqual(600, strlen($long));
        $this->assertStringEndsWith('kape.', $long);
        // Counted in letters, and never cut in the middle of one.
        $enye = SmsTexts::plain(str_repeat('Niño', 400));
        $this->assertSame(600, mb_strlen($enye));
        $this->assertTrue(mb_check_encoding($enye, 'UTF-8'));

        foreach (['STOP', ' stop po. ', 'Stop na', 'Tigil', 'UNSUBSCRIBE'] as $word) {
            $this->assertTrue(SmsTexts::isStop($word), $word);
        }
        foreach (['Stop muna ako sa kape, magkano ulit?', 'Di pa po dumating', ''] as $word) {
            $this->assertFalse(SmsTexts::isStop($word), $word);
        }
    }

    public function test_the_sender_signs_in_and_can_scramble_the_text_and_the_number(): void
    {
        Http::fake(['api.sms-gate.app/*' => Http::response(['id' => 'abc', 'state' => 'Pending'], 202)]);

        $id = (new SmsGatewayClient('ABC123', 'app-password'))->send(self::NENA, 'Hello po', ['device_id' => 'dev-1', 'ttl' => 600, 'priority' => 10]);
        $this->assertSame('abc', $id);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.sms-gate.app/3rdparty/v1/messages'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('ABC123:app-password'))
            && $request->data() === ['textMessage' => ['text' => 'Hello po'], 'phoneNumbers' => [self::NENA], 'deviceId' => 'dev-1', 'ttl' => 600, 'priority' => 10]);

        $secret = new SmsGatewayClient('ABC123', 'app-password', 'tamang-passphrase');
        $secret->send(self::NENA, 'Hello po');
        $sent = Http::recorded()[1][0]->data();
        $this->assertTrue($sent['isEncrypted']);
        $this->assertStringStartsWith('$aes-256-cbc/pbkdf2-sha1$i=75000$', $sent['textMessage']['text']);
        $this->assertStringNotContainsString('Hello', json_encode($sent));
        $this->assertStringNotContainsString('9171234567', json_encode($sent));
        $this->assertSame('Hello po', $secret->decrypt($sent['textMessage']['text']));
        $this->assertSame(self::NENA, $secret->decrypt($sent['phoneNumbers'][0]));
    }

    public function test_the_sender_reads_the_phones_and_registers_where_texts_go(): void
    {
        Http::fake([
            'api.sms-gate.app/3rdparty/v1/devices' => Http::response([
                ['id' => 'old-phone', 'name' => 'Old phone', 'lastSeen' => '2026-12-01T00:00:00Z'],
                ['id' => 'gone', 'name' => 'Removed', 'lastSeen' => '2026-12-18T02:00:00Z', 'deletedAt' => '2026-12-18T03:00:00Z'],
                ['id' => 'off', 'name' => 'Switched off', 'lastSeen' => '2026-12-18T02:00:00Z', 'state' => 'Disabled'],
                ['id' => 'dev-1', 'name' => 'Samsung A05', 'lastSeen' => '2026-12-18T01:58:00Z', 'state' => 'Active'],
            ]),
            'api.sms-gate.app/3rdparty/v1/webhooks' => Http::response(['id' => 'hook-9', 'url' => 'https://bgecorpsales.com/api/sms/incoming/x', 'event' => 'sms:received'], 201),
        ]);
        $client = new SmsGatewayClient('ABC123', 'app-password');

        // The phone seen last comes first; removed and switched-off ones are left out.
        $this->assertSame(['dev-1', 'old-phone'], array_column($client->devices(), 'id'));
        $this->assertSame('hook-9', $client->registerWebhook('https://bgecorpsales.com/api/sms/incoming/x', 'sms:received', 'dev-1'));
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->data() === ['url' => 'https://bgecorpsales.com/api/sms/incoming/x', 'event' => 'sms:received', 'deviceId' => 'dev-1']);
    }

    public function test_the_sender_says_plainly_what_went_wrong(): void
    {
        Http::fake(['api.sms-gate.app/*' => Http::sequence()->push(['message' => 'Unauthorized'], 401)->push(['error' => 'QueueLimitExceeded', 'message' => 'queue limits exceeded: too old'], 503)]);
        $client = new SmsGatewayClient('ABC123', 'wrong');
        try {
            $client->devices();
            $this->fail('A refused sign-in must be an error.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('refused the username and password', $e->getMessage());
        }
        $this->expectExceptionMessage('SMS server error: queue limits exceeded: too old');
        $client->send(self::NENA, 'Hello');
    }

    public function test_the_owner_connects_the_phone_in_settings_and_nothing_secret_comes_back(): void
    {
        $phone = $this->fakePhone();
        $this->signIn();

        $this->getJson('/api/sms')->assertOk()->assertJson(['enabled' => false, 'has_account' => false, 'receiving' => false]);
        // Not before the phone is connected.
        $this->putJson('/api/sms', ['enabled' => true])->assertStatus(422);

        $phone->fail = true;
        $this->putJson('/api/sms', ['username' => 'ABC123', 'password' => 'wrong-password'])->assertStatus(422);
        $this->getJson('/api/sms')->assertJson(['has_account' => false]);
        $phone->fail = false;

        $saved = $this->putJson('/api/sms', ['username' => 'ABC123', 'password' => 'app-password'])->assertOk()
            ->assertJson(['has_account' => true, 'username' => 'ABC123', 'device_name' => 'Samsung A05', 'receiving' => false]);
        $this->assertStringNotContainsString('app-password', $saved->getContent());

        $this->postJson('/api/sms/connect')->assertOk()->assertJson(['receiving' => true]);
        $this->assertCount(1, $phone->hooks);
        $this->assertMatchesRegularExpression('#^https://bgecorpsales\.com/api/sms/incoming/[A-Za-z0-9]{40}$#', $phone->hooks[0]['url']);
        $this->assertSame(['sms:received', 'dev-1'], [$phone->hooks[0]['event'], $phone->hooks[0]['device']]);
        $first = $phone->hooks[0]['url'];
        // Connecting again replaces the address; the old one stops working.
        $this->postJson('/api/sms/connect')->assertOk();
        $this->assertCount(1, $phone->hooks);
        $this->assertNotSame($first, $phone->hooks[0]['url']);
        $this->incoming(basename($first), self::NENA, 'Hello')->assertStatus(401);

        $all = $this->putJson('/api/sms', ['passphrase' => 'tamang-passphrase', 'signing_key' => 'signing-key-123'])->assertOk()
            ->assertJson(['has_passphrase' => true, 'has_signing_key' => true])->getContent();
        $this->assertStringNotContainsString('tamang-passphrase', $all);
        $this->assertStringNotContainsString('signing-key-123', $all);
        // Stored scrambled, not as typed.
        foreach (['sms_password' => 'app-password', 'sms_passphrase' => 'tamang-passphrase', 'sms_signing_key' => 'signing-key-123'] as $key => $plain) {
            $this->assertStringNotContainsString($plain, (string) DB::table('settings')->where('key', $key)->value('value'));
        }
        $this->putJson('/api/sms', ['passphrase' => null])->assertOk()->assertJson(['has_passphrase' => false]);

        $this->putJson('/api/sms', ['enabled' => true])->assertOk()->assertJson(['enabled' => true]);

        $this->postJson('/api/sms/test', ['phone' => 'GLOBE'])->assertStatus(422);
        $this->postJson('/api/sms/test', ['phone' => '0917 123 4567'])->assertOk()->assertJson(['phone' => '09171234567']);
        $this->assertSame([self::NENA, config('sms.test_text')], array_slice($phone->sent[0], 0, 2));
    }

    public function test_only_a_super_admin_reaches_the_sms_settings(): void
    {
        $this->getJson('/api/sms')->assertStatus(401);
        $this->signIn(User::REPRESENTATIVE);
        $this->getJson('/api/sms')->assertStatus(403);
        $this->putJson('/api/sms', ['enabled' => true])->assertStatus(403);
        $this->postJson('/api/sms/test', ['phone' => '09171234567'])->assertStatus(403);
    }

    public function test_the_bot_answers_a_text_from_a_store_that_applied(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        $claude = $this->fakeClaude(['Opo, P68 po per pack ☕, minimum 12 packs. Ilan po ang gusto n’yo? https://bgecorpsales.com']);
        $application = $this->application();

        $this->incoming($token, '+639171234567', 'Magkano po ang isang pack?')->assertOk();

        $chat = MessengerConversation::where('channel', 'sms')->sole();
        $this->assertSame([self::NENA, $application->id, 'Nena Cruz'], [$chat->external_id, $chat->store_application_id, $chat->customer_name]);
        $this->assertSame('Aling Nena Store', $chat->details['store_name']);
        // Sent as a plain text: no emoji, no curly quote, no link; an answer leaves before the automatic texts.
        $this->assertSame([[self::NENA, "Opo, P68 po per pack, minimum 12 packs. Ilan po ang gusto n'yo?", ['device_id' => 'dev-1', 'ttl' => 21600, 'priority' => 10]]], $phone->sent);
        $this->assertSame("Opo, P68 po per pack, minimum 12 packs. Ilan po ang gusto n'yo?", $chat->messages()->where('sender', 'bot')->sole()->text);

        // The bot is told it is a text chat, knows the store, and has no tool a text cannot carry.
        $system = $claude->calls[0]['system'];
        $this->assertStringContainsString('This chat is by text message (SMS)', $system);
        $this->assertStringContainsString('store_name: Aling Nena Store', $system);
        $this->assertStringContainsString('- Mobile number: +639171234567', $system);
        $this->assertStringContainsString('received, waiting for the team to review', $system);
        $this->assertSame(['stop_follow_ups', 'save_details', 'ask_team'], array_column($claude->calls[0]['tools'], 'name'));

        // The phone repeats a text it thinks was not handed over: kept and answered once.
        $this->incoming($token, '+639171234567', 'Magkano po ang isang pack?')->assertOk();
        $this->assertSame(1, $chat->messages()->where('sender', 'customer')->count());
        $this->assertCount(1, $phone->sent);
    }

    public function test_texts_from_networks_and_strangers_get_no_reply_from_the_bot(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        $claude = $this->fakeClaude();

        $this->incoming('x'.substr($token, 1), self::NENA, 'Hello')->assertStatus(401);
        $this->incoming($token, 'GLOBE', 'Your promo expires today. Register again!', 'evt-a')->assertOk()->assertJson(['ignored' => 'not a mobile number']);
        $this->incoming($token, '8080', 'Load mo ay paubos na', 'evt-b')->assertOk();
        $this->assertSame(0, MessengerConversation::count());

        // A person's number, but nobody the CRM knows: saved for the team, the bot stays quiet.
        $this->incoming($token, '09181112222', 'Hi, magkano pa-deliver ng kape?', 'evt-c')->assertOk();
        $chat = MessengerConversation::where('channel', 'sms')->sole();
        $this->assertTrue($chat->bot_paused);
        $this->assertTrue($chat->needs_human);
        $this->assertSame('09181112222', $chat->customer_name);
        $this->assertNull($chat->answer_due_at);
        $this->assertSame([], $phone->sent);
        $this->assertSame([], $claude->calls);

        // The owner lets the bot answer strangers too.
        app(CrmSettings::class)->update(['sms_answer_unknown' => true]);
        $this->incoming($token, '09193334444', 'Hello po, ano po ito?', 'evt-d')->assertOk();
        $this->assertSame('+639193334444', $phone->sent[0][0]);
        $this->assertStringContainsString('this number is not on an application', $claude->calls[0]['system']);
    }

    public function test_a_stranger_who_texts_stop_gets_nothing_back_and_does_not_wake_the_bot(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        $claude = $this->fakeClaude();

        $this->incoming($token, '09181112222', 'STOP', 'evt-1')->assertOk();
        $chat = MessengerConversation::where('channel', 'sms')->sole();
        $this->assertTrue($chat->bot_paused);
        $this->assertTrue($chat->follow_ups_stopped);

        $this->incoming($token, '09181112222', 'Order 500 packs, ipadala sa Maynila', 'evt-2')->assertOk();
        $this->assertSame([], $phone->sent);
        $this->assertSame([], $claude->calls);
        $this->assertSame(0, WebOrder::count());
        $this->assertSame(2, $chat->messages()->where('sender', 'customer')->count());
    }

    public function test_a_store_whose_number_was_typed_with_dashes_is_still_recognised(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        $this->fakeClaude(['Opo, kami po ito.']);
        $application = $this->application('0917-123-45-67');

        $this->incoming($token, self::NENA, 'LongLife po ba ito?')->assertOk();

        $this->assertSame($application->id, MessengerConversation::where('channel', 'sms')->sole()->store_application_id);
        $this->assertSame('Opo, kami po ito.', $phone->sent[0][1]);
    }

    public function test_a_text_is_claimed_first_so_two_runs_cannot_send_it_twice(): void
    {
        $this->switchOn();
        $phone = $this->fakePhone();
        $application = $this->approve($this->application());
        // Another run is in the middle of sending this one.
        SmsNotice::create(['phone' => self::NENA, 'store_application_id' => $application->id, 'kind' => 'approved', 'status' => 'sending']);

        $this->assertSame(0, app(SmsOutreach::class)->run());
        $this->assertSame([], $phone->sent);
        // The database itself refuses a second row for the same text.
        $this->expectException(UniqueConstraintViolationException::class);
        SmsNotice::create(['phone' => self::NENA, 'store_application_id' => $application->id, 'kind' => 'approved', 'status' => 'sent']);
    }

    public function test_when_the_phone_cannot_be_reached_the_texts_wait_instead_of_being_lost(): void
    {
        $this->switchOn();
        $phone = $this->fakePhone();
        $outreach = app(SmsOutreach::class);
        $nena = $this->approve($this->application());
        $lita = $this->approve($this->application('0918 222 3333', 'Lita Mini Mart', 'Lita'));

        $phone->fail = true;
        $this->assertSame(0, $outreach->run());
        // One try, then the rest wait; nothing is written off and nothing is kept in the chat as if sent.
        $this->assertSame(0, SmsNotice::count());
        $this->assertSame(0, MessengerConversation::where('channel', 'sms')->sole()->messages()->count());

        // The phone is back, but the pause holds for a few minutes.
        $phone->fail = false;
        Carbon::setTestNow(now()->addMinutes(2));
        $this->assertSame(0, $outreach->run());
        $this->assertSame([], $phone->sent);

        Carbon::setTestNow(now()->addMinutes(4));
        $this->assertSame(2, $outreach->run());
        $this->assertSame(['+639171234567', '+639182223333'], array_column($phone->sent, 0));
        $this->assertSame(['sent', 'sent'], SmsNotice::orderBy('id')->pluck('status')->all());
        $this->assertSame(0, $outreach->run());

        // A number the phone never takes is given up after three tries, so it cannot hold up the others for good.
        $ana = $this->approve($this->application('0919 555 6666', 'Ana Store', 'Ana'));
        $phone->fail = true;
        foreach ([1, 2, 3] as $try) {
            Carbon::setTestNow(now()->addMinutes(6));
            $this->assertSame(0, $outreach->run());
        }
        $this->assertSame('failed', SmsNotice::where('store_application_id', $ana->id)->sole()->status);
        $this->assertNotNull($nena->id + $lita->id);
    }

    public function test_follow_ups_switched_on_later_never_start_a_store_in_the_middle(): void
    {
        $this->switchOn();
        $phone = $this->fakePhone();
        $claude = $this->fakeClaude(['Hi po! LongLife ito. Kumusta po ang benta?', 'LongLife ulit po! Order na po kayo?']);
        app(CrmSettings::class)->update(['sms_follow_up_days' => '6, 10, 15', 'sms_approved_on' => false, 'sms_received_on' => false]);
        $outreach = app(SmsOutreach::class);
        $early = $this->approve($this->application());
        Carbon::setTestNow(now()->addDays(8));
        $late = $this->approve($this->application('0918 222 3333', 'Lita Mini Mart', 'Lita'));

        // Day 12 for the first store, day 4 for the second: the owner switches follow-ups on.
        Carbon::setTestNow(now()->addDays(4));
        app(CrmSettings::class)->update(['sms_follow_ups' => true]);
        $this->assertSame(0, $outreach->run());

        // Day 15 for the first store: no "last goodbye" out of nowhere. Day 6 (and a bit) for the second: its first follow-up.
        Carbon::setTestNow(now()->addDays(2)->addHour());
        $this->assertSame(1, $outreach->run());
        Carbon::setTestNow(now()->addDay());
        $this->assertSame(0, $outreach->run());
        $this->assertSame(['+639182223333'], array_column($phone->sent, 0));
        $this->assertStringContainsString('follow-up text 1 of 3', collect(end($claude->calls[0]['messages'])['content'])->last()['text']);
        $this->assertSame(0, SmsNotice::where('store_application_id', $early->id)->count());
        $this->assertSame(['follow_up_1'], SmsNotice::where('store_application_id', $late->id)->pluck('kind')->all());
    }

    public function test_the_bot_stops_after_the_daily_texts_says_so_once_and_answers_again_after_midnight(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        $claude = $this->fakeClaude();
        $this->application();
        $this->incoming($token, self::NENA, 'Hello po', 'evt-0')->assertOk();
        $chat = MessengerConversation::where('channel', 'sms')->sole();
        // The other end answers every text at once (an automatic reply).
        foreach (range(1, config('sms.max_bot_replies_per_day') - 1) as $i) {
            $chat->messages()->create(['sender' => 'bot', 'text' => "Reply {$i}"]);
        }
        Carbon::setTestNow(now()->addMinutes(5));

        $this->incoming($token, self::NENA, 'Auto-reply: I am driving', 'evt-1')->assertOk();

        // The customer is told, without the AI, and the team sees the chat.
        $chat->refresh();
        $this->assertFalse($chat->bot_paused);
        $this->assertTrue($chat->needs_human);
        $this->assertNull($chat->answer_due_at);
        $this->assertStringContainsString('25 texts for today', $chat->human_reason);
        $this->assertCount(2, $phone->sent);
        $this->assertSame(config('sms.limit_reply'), $phone->sent[1][1]);
        $this->assertLessThanOrEqual(160, strlen(config('sms.limit_reply')));
        $this->assertCount(1, $claude->calls);

        // Told once a day only, right up to midnight.
        Carbon::setTestNow(Carbon::parse('2026-12-18 23:59:00', 'Asia/Manila'));
        $this->incoming($token, self::NENA, 'Auto-reply: I am driving', 'evt-2')->assertOk();
        $this->assertCount(2, $phone->sent);
        $this->assertCount(1, $claude->calls);

        // After midnight the bot answers again by itself, although less than 24 hours passed.
        Carbon::setTestNow(Carbon::parse('2026-12-19 00:01:00', 'Asia/Manila'));
        $this->incoming($token, self::NENA, 'Magkano po ulit?', 'evt-3')->assertOk();
        $this->assertCount(3, $phone->sent);
        $this->assertCount(2, $claude->calls);
    }

    public function test_staff_can_give_a_chat_more_bot_texts_for_the_day(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        $claude = $this->fakeClaude();
        $this->application();
        $this->incoming($token, self::NENA, 'Hello po', 'evt-0')->assertOk();
        $chat = MessengerConversation::where('channel', 'sms')->sole();
        $fill = fn (int $n) => collect(range(1, $n))->each(fn ($i) => $chat->messages()->create(['sender' => 'bot', 'text' => "Reply {$i}"]));
        $fill(24);
        Carbon::setTestNow(now()->addMinutes(5));
        $this->incoming($token, self::NENA, 'Magkano po ang 24 packs?', 'evt-1')->assertOk();
        $this->assertSame(config('sms.limit_reply'), $phone->sent[1][1]);
        $this->assertStringStartsWith(Conversations::SMS_LIMIT_START, config('sms.limit_reply'));

        // Not for just anybody.
        $this->putJson("/api/conversations/{$chat->id}", ['extend_sms_limit' => true])->assertUnauthorized();

        $this->actingAs(User::factory()->create(['role' => 'super_admin']), 'sanctum');
        $this->getJson("/api/conversations/{$chat->id}")->assertOk()->assertJsonPath('sms_replies', ['used' => 25, 'limit' => 25, 'more' => 25]);
        Carbon::setTestNow(now()->addMinute());
        $this->putJson("/api/conversations/{$chat->id}", ['extend_sms_limit' => true])->assertOk()
            ->assertJsonPath('sms_replies', ['used' => 25, 'limit' => 50, 'more' => 25])
            ->assertJsonPath('needs_human', false)
            ->assertJsonPath('answer_due_at', fn ($due) => $due !== null);

        // The question the limit cut off is answered, and the bot never sees the "limit reached" text.
        app(Conversations::class)->answerDue();
        $this->assertCount(3, $phone->sent);
        $this->assertCount(2, $claude->calls);
        $last = end($claude->calls[1]['messages']);
        $this->assertSame('user', $last['role']);
        $this->assertSame('Magkano po ang 24 packs?', collect($last['content'])->last()['text']);
        $this->assertStringNotContainsString('naabot na ang limit', json_encode($claude->calls[1]['messages']));

        // The extra texts run out too: the customer is told once more, and the reason names the new limit.
        $fill(24);
        Carbon::setTestNow(now()->addMinutes(5));
        $this->incoming($token, self::NENA, 'Sige po', 'evt-2')->assertOk();
        $this->incoming($token, self::NENA, 'Hello?', 'evt-3')->assertOk();
        $this->assertCount(4, $phone->sent);
        $this->assertSame(config('sms.limit_reply'), $phone->sent[3][1]);
        $this->assertStringContainsString('50 texts for today', $chat->refresh()->human_reason);

        // The next day the normal limit is back, and the bot answers by itself.
        Carbon::setTestNow(Carbon::parse('2026-12-19 08:00:00', 'Asia/Manila'));
        $this->getJson("/api/conversations/{$chat->id}")->assertJsonPath('sms_replies', ['used' => 0, 'limit' => 25, 'more' => 25]);
        $this->incoming($token, self::NENA, 'Good morning po', 'evt-4')->assertOk();
        $this->assertCount(5, $phone->sent);
    }

    public function test_more_texts_leave_a_paused_chat_and_other_team_notes_alone(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        $this->fakeClaude();
        $this->incoming($token, '+639190001111', 'Sino po ito?', 'evt-0')->assertOk();
        $chat = MessengerConversation::where('channel', 'sms')->sole();
        $this->assertTrue($chat->bot_paused);
        $this->actingAs(User::factory()->create(['role' => 'super_admin']), 'sanctum');

        $this->putJson("/api/conversations/{$chat->id}", ['extend_sms_limit' => true])->assertOk()
            ->assertJsonPath('bot_paused', true)->assertJsonPath('needs_human', true)->assertJsonPath('answer_due_at', null);
        $this->assertSame([], $phone->sent);

        // Messenger chats do not have this limit.
        $messenger = MessengerConversation::create(['channel' => 'manychat', 'external_id' => '123', 'customer_name' => 'Ana']);
        $this->putJson("/api/conversations/{$messenger->id}", ['extend_sms_limit' => true])->assertStatus(422);
        $this->getJson("/api/conversations/{$messenger->id}")->assertJsonPath('sms_replies', null);
    }

    public function test_the_team_keeps_notes_on_a_chat_that_the_bot_and_the_customer_never_see(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        $claude = $this->fakeClaude();
        $this->application();
        $this->incoming($token, self::NENA, 'Hello po', 'evt-0')->assertOk();
        $chat = MessengerConversation::where('channel', 'sms')->sole();
        $url = "/api/conversations/{$chat->id}/notes";
        $this->postJson($url, ['text' => 'x'])->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'representative']), 'sanctum');
        $this->postJson($url, ['text' => 'x'])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'super_admin', 'name' => 'Boss']), 'sanctum');
        $this->postJson($url, ['text' => '   '])->assertUnprocessable();
        $this->postJson($url, ['text' => 'Gusto ng delivery tuwing Sabado'])->assertCreated();
        $notes = $this->postJson($url, ['text' => 'Suki ni Aling Rosa'])->assertCreated()
            ->assertJsonPath('notes.0.text', 'Suki ni Aling Rosa')->assertJsonPath('notes.0.by', 'Boss')->assertJsonCount(2, 'notes')->json('notes');

        // Nothing was texted, and the bot's next answer knows nothing about them.
        $this->assertCount(1, $phone->sent);
        $this->incoming($token, self::NENA, 'Magkano po?', 'evt-1')->assertOk();
        $this->assertStringNotContainsString('Aling Rosa', json_encode($claude->calls, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('Sabado', json_encode($claude->calls, JSON_UNESCAPED_UNICODE));

        // A note is deleted through its own chat only, and goes when the chat goes.
        $other = MessengerConversation::create(['channel' => 'test', 'customer_name' => 'Ana']);
        $this->deleteJson("/api/conversations/{$other->id}/notes/{$notes[0]['id']}")->assertNotFound();
        $this->deleteJson("{$url}/{$notes[0]['id']}")->assertOk()->assertJsonCount(1, 'notes');
        $this->deleteJson("/api/conversations/{$chat->id}")->assertNoContent();
        $this->assertDatabaseCount('conversation_notes', 0);
    }

    public function test_an_order_summary_by_text_carries_plain_letters_only(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        app(CrmSettings::class)->update(['messenger_orders' => true]);
        $this->approve($this->application('0917 123 4567', 'Aling Nena’s Store 🏪', 'Nena “Neneng” Cruz 😊'));
        $this->fakeClaude([
            [['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'place_order', 'input' => ['packs' => 12, 'payment_method' => 'cod']]],
            'Salamat po! Nasa baba ang summary.',
        ]);

        $this->incoming($token, self::NENA, 'Order po ako 12 packs COD')->assertOk();

        $summary = $phone->sent[1][1];
        $this->assertStringStartsWith('LongLife ORDER ', $summary);
        $this->assertSame($summary, SmsTexts::plain($summary, 2000));
        $this->assertDoesNotMatchRegularExpression('/[^\x00-\x7F]/', $summary);
        // What is kept in the chat is what went out.
        $this->assertSame($summary, MessengerConversation::where('channel', 'sms')->sole()->messages()->reorder('id', 'desc')->first()->text);
    }

    public function test_a_saved_signing_key_is_checked_on_every_text_that_arrives(): void
    {
        $token = $this->switchOn();
        $this->fakePhone();
        $this->fakeClaude();
        $this->application();
        app(SmsSettings::class)->setSigningKey('signing-key-123');

        $body = ['deviceId' => 'dev-1', 'event' => 'sms:received', 'id' => 'evt-9', 'webhookId' => 'hook-1', 'payload' => ['message' => 'Hello po', 'sender' => self::NENA]];
        $raw = json_encode($body);
        $time = (string) now()->timestamp;
        $post = fn (array $headers) => $this->call('POST', "/api/sms/incoming/{$token}", [], [], [], $this->transformHeadersToServerVars($headers + ['Content-Type' => 'application/json', 'Accept' => 'application/json']), $raw);

        $post([])->assertStatus(401);
        $post(['X-Signature' => hash_hmac('sha256', $raw.$time, 'another-key'), 'X-Timestamp' => $time])->assertStatus(401);
        $old = (string) now()->subDays(5)->timestamp;
        $post(['X-Signature' => hash_hmac('sha256', $raw.$old, 'signing-key-123'), 'X-Timestamp' => $old])->assertStatus(401);
        $this->assertSame(0, MessengerConversation::count());

        $post(['X-Signature' => hash_hmac('sha256', $raw.$time, 'signing-key-123'), 'X-Timestamp' => $time])->assertOk();
        $this->assertSame(1, MessengerConversation::where('channel', 'sms')->count());
    }

    public function test_the_system_texts_a_store_that_applied_and_again_when_it_is_approved(): void
    {
        $outreach = app(SmsOutreach::class);
        // Applied before texts were switched on: no "we received it" text for this one.
        $old = $this->application('0918 000 0001', 'Lumang Tindahan', 'Ben');
        Carbon::setTestNow(now()->addMinutes(10));
        $this->switchOn();
        $phone = $this->fakePhone();
        $this->fakeClaude();

        $application = $this->application();
        // Too fresh: an application the AI check approves at once gets only the approved text.
        $this->assertSame(0, $outreach->run());
        Carbon::setTestNow(now()->addMinutes(4));
        $this->assertSame(1, $outreach->run());
        $this->assertSame([self::NENA, "Hi po Nena Cruz! LongLife Corn Coffee ito. Natanggap na namin ang application ng Aling Nena Store. Ire-review namin sa loob ng isang araw. Reply lang po dito kung may tanong. Reply STOP kung ayaw n'yo ng text."], array_slice($phone->sent[0], 0, 2));
        $this->assertSame(0, $phone->sent[0][2]['priority']);
        // Handed over at 10:14 am with quiet hours from 8 pm: a phone that is offline drops it at 8 pm instead of sending it at night.
        $this->assertSame(9 * 3600 + 46 * 60, $phone->sent[0][2]['ttl']);
        // Once only.
        $this->assertSame(0, $outreach->run());

        // The customer sends the form again with a better picture: that makes a new application, but no second text.
        app(StoreApplications::class)->delete($application);
        $again = $this->application();
        Carbon::setTestNow(now()->addMinutes(5));
        $this->assertSame(0, $outreach->run());
        $this->assertSame('skipped', SmsNotice::where('store_application_id', $again->id)->where('kind', 'received')->sole()->status);

        // Approvals from now on are told by text, also for a store that applied earlier.
        $this->approve($again);
        $this->approve($old);
        $this->assertSame(2, $outreach->run());
        $this->assertCount(3, $phone->sent);
        $this->assertSame(['+639180000001', "Good news po! Approved na ang Lumang Tindahan para sa free packs ng LongLife Corn Coffee. Ihahanda na namin at ipapadala sa address n'yo. Reply lang po dito kung may tanong. Salamat po! Reply STOP kung ayaw n'yo ng text."], array_slice($phone->sent[1], 0, 2));
        // The second text to Nena's number carries no STOP line anymore.
        $this->assertSame("Good news po! Approved na ang Aling Nena Store para sa free packs ng LongLife Corn Coffee. Ihahanda na namin at ipapadala sa address n'yo. Reply lang po dito kung may tanong. Salamat po!", $phone->sent[2][1]);
        $this->assertSame(0, $outreach->run());

        // Both texts are in the chat of that number, and the bot answers from what it knows.
        $chat = MessengerConversation::where('channel', 'sms')->where('external_id', self::NENA)->sole();
        $this->assertSame($again->id, $chat->store_application_id);
        $this->assertSame(2, $chat->messages()->where('sender', 'bot')->count());
        $this->assertStringContainsString('- Application: approved.', BotPrompt::smsState($chat->fresh()));
    }

    public function test_automatic_texts_respect_quiet_hours_the_daily_limit_and_stop(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        $this->fakeClaude();
        $outreach = app(SmsOutreach::class);
        $nena = $this->application();
        $lita = $this->application('0918 222 3333', 'Lita Mini Mart', 'Lita');
        $this->application('not a number', 'Walang Number Store', 'Jun');

        // 9 in the evening: nothing goes out, and the bot still answers a customer who texts.
        Carbon::setTestNow(Carbon::parse('2026-12-18 21:00:00', 'Asia/Manila'));
        $this->assertSame(0, $outreach->run());
        $this->incoming($token, '09182223333', 'Gising pa po ba kayo?', 'evt-night')->assertOk();
        $this->assertCount(1, $phone->sent);

        // Nena wants no texts at all.
        $this->incoming($token, self::NENA, 'STOP', 'evt-stop')->assertOk();
        $this->assertSame(config('sms.stop_reply'), $phone->sent[1][1]);
        $this->incoming($token, self::NENA, 'stop', 'evt-stop-2')->assertOk();
        $this->assertCount(2, $phone->sent); // confirmed once

        // Next morning the approvals come: only Lita is told.
        Carbon::setTestNow(Carbon::parse('2026-12-19 09:00:00', 'Asia/Manila'));
        $this->approve($nena);
        $this->approve($lita);
        app(CrmSettings::class)->update(['sms_daily_limit' => 1]);
        $this->assertSame(1, $outreach->run());
        $this->assertSame('+639182223333', $phone->sent[2][0]);
        $this->assertStringContainsString('Approved na ang Lita Mini Mart', $phone->sent[2][1]);
        // The day's limit is reached.
        $this->assertSame(0, $outreach->leftToday());
        $this->assertSame(0, $outreach->run());
        $this->assertSame('skipped', SmsNotice::where('store_application_id', $nena->id)->where('kind', 'approved')->sole()->status);

        // Switched off: nothing at all.
        app(CrmSettings::class)->update(['sms_daily_limit' => 200]);
        app(SmsSettings::class)->setEnabled(false);
        $this->approve($this->application('0919 555 6666', 'Bagong Store', 'Ana'));
        $this->assertSame(0, $outreach->run());
        $this->assertCount(3, $phone->sent);
    }

    public function test_applications_from_a_test_chat_are_never_texted(): void
    {
        $this->switchOn();
        $phone = $this->fakePhone();
        $chat = app(Conversations::class)->start('test', null, 'Test customer');
        $application = $this->application();
        $application->update(['external_id' => "conversation:{$chat->id}"]);
        Carbon::setTestNow(now()->addMinutes(5));

        $this->assertSame(0, app(SmsOutreach::class)->run());
        $this->assertSame([], $phone->sent);
        $this->assertSame('skipped', SmsNotice::sole()->status);
    }

    public function test_the_ai_writes_follow_up_texts_to_an_approved_store_that_has_not_ordered(): void
    {
        $this->switchOn();
        $phone = $this->fakePhone();
        $claude = $this->fakeClaude(['Hi po! LongLife ito. Kumusta po ang benta ng free packs sa Aling Nena Store? 😊', 'Uy suki! LongLife ulit. Gusto n’yo na bang mag-order? 12 packs lang po.']);
        app(CrmSettings::class)->update(['sms_follow_ups' => true, 'sms_follow_up_days' => '6, 10', 'sms_received_on' => false]);
        $outreach = app(SmsOutreach::class);
        $application = $this->approve($this->application());
        $this->assertSame(1, $outreach->run()); // the approved text
        $this->assertSame([], $claude->calls);

        // Day 5: not yet.
        Carbon::setTestNow(now()->addDays(5));
        $this->assertSame(0, $outreach->run());

        // Day 6: the first follow-up, written by the AI, sent plain, marked as a follow-up in the chat.
        Carbon::setTestNow(now()->addDay()->addMinutes(5));
        $this->assertSame(1, $outreach->run());
        $this->assertSame('Hi po! LongLife ito. Kumusta po ang benta ng free packs sa Aling Nena Store?', $phone->sent[1][1]);
        $chat = MessengerConversation::where('channel', 'sms')->sole();
        $this->assertTrue($chat->messages()->reorder('id', 'desc')->first()->follow_up);
        $note = collect(end($claude->calls[0]['messages'])['content'])->last()['text'];
        $this->assertStringContainsString('Write follow-up text 1 of 2: ask how the free packs are selling', $note);
        // The bot sees the approved text that went before, though the customer never wrote.
        $this->assertStringContainsString('Approved na ang Aling Nena Store', json_encode($claude->calls[0]['messages'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, $outreach->run());

        // Day 10: the second and last one.
        Carbon::setTestNow(now()->addDays(4));
        $this->assertSame(1, $outreach->run());
        $this->assertStringContainsString('follow-up text 2 of 2', collect(end($claude->calls[1]['messages'])['content'])->last()['text']);
        $this->assertStringContainsString('This is the last follow-up text', collect(end($claude->calls[1]['messages'])['content'])->last()['text']);
        Carbon::setTestNow(now()->addDays(30));
        $this->assertSame(0, $outreach->run());
        $this->assertCount(3, $phone->sent);
        $this->assertSame(['approved', 'follow_up_1', 'follow_up_2'], SmsNotice::where('store_application_id', $application->id)->orderBy('id')->pluck('kind')->all());
    }

    public function test_follow_up_texts_stop_for_a_store_that_ordered_and_wait_when_the_ai_is_busy(): void
    {
        $this->switchOn();
        $phone = $this->fakePhone();
        $claude = $this->fakeClaude(['Hi po! LongLife ito. Kumusta po ang benta?']);
        app(CrmSettings::class)->update(['sms_follow_ups' => true, 'sms_follow_up_days' => '6', 'sms_approved_on' => false, 'sms_received_on' => false]);
        $outreach = app(SmsOutreach::class);
        $ordered = $this->approve($this->application());
        $quiet = $this->approve($this->application('0918 222 3333', 'Lita Mini Mart', 'Lita'));
        WebOrder::create([
            'customer_name' => 'Nena Cruz', 'phone' => '09171234567', 'address' => 'Purok 2', 'city' => '', 'items' => [['name' => 'LongLife Corn Coffee', 'quantity' => 12, 'price' => 68, 'subtotal' => 816]],
            'total' => 816, 'payment_method' => 'cod', 'source' => 'messenger', 'store_id' => $ordered->store_id,
        ]);

        Carbon::setTestNow(now()->addDays(6)->addMinutes(5));
        $claude->fail = true;
        // The AI is busy: nothing goes out, and nothing is written off.
        $this->assertSame(0, $outreach->run());
        $this->assertSame(0, SmsNotice::where('store_application_id', $quiet->id)->count());
        $this->assertSame('skipped', SmsNotice::where('store_application_id', $ordered->id)->sole()->status);

        // It is tried again a little later, not every minute.
        $claude->fail = false;
        Carbon::setTestNow(now()->addMinutes(2));
        $this->assertSame(0, $outreach->run());
        Carbon::setTestNow(now()->addMinutes(20));
        $this->assertSame(1, $outreach->run());
        $this->assertSame(['+639182223333', 'Hi po! LongLife ito. Kumusta po ang benta?'], array_slice($phone->sent[0], 0, 2));
        $this->assertStringContainsString("end it with exactly: Reply STOP kung ayaw n'yo ng text.", collect(end($claude->calls[0]['messages'])['content'])->last()['text']);
    }

    public function test_the_bot_takes_an_order_by_text_and_sends_a_short_summary(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        app(CrmSettings::class)->update(['messenger_orders' => true]);
        $application = $this->approve($this->application());
        $this->fakeClaude([
            [['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'place_order', 'input' => ['packs' => 12, 'payment_method' => 'cod']]],
            'Salamat po! Nasa baba ang summary ng order n’yo. Iko-confirm ng LongLife team.',
        ]);

        $this->incoming($token, self::NENA, 'Order po ako 12 packs, COD, sa address ko pa rin')->assertOk();

        $order = WebOrder::sole();
        $this->assertSame(['sms', 816.0, $application->store_id, '09171234567'], [$order->source, (float) $order->total, $order->store_id, $order->phone]);
        $this->assertCount(2, $phone->sent);
        $summary = $phone->sent[1][1];
        $this->assertStringStartsWith("LongLife ORDER {$order->order_number}\n12 packs LongLife Corn Coffee, P816, COD, free shipping\n", $summary);
        $this->assertStringContainsString('Ipapadala sa: Purok 2, Brgy. Kauswagan', $summary);
        // Nothing in it that a plain text cannot carry.
        $this->assertSame($summary, SmsTexts::plain($summary, 2000));
    }

    public function test_a_staff_member_replies_by_text_from_the_conversations_page(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        $this->fakeClaude();
        $this->application();
        $this->incoming($token, self::NENA, 'Pwede po ba makausap ang tao?')->assertOk();
        $chat = MessengerConversation::where('channel', 'sms')->sole();
        $this->signIn();

        $this->postJson("/api/conversations/{$chat->id}/staff-message", ['text' => 'Hello po, si Ana ito ng LongLife 😊'])->assertOk();
        $this->assertSame([self::NENA, 'Hello po, si Ana ito ng LongLife'], array_slice(end($phone->sent), 0, 2));
        $this->assertSame('Hello po, si Ana ito ng LongLife', $chat->messages()->where('sender', 'staff')->sole()->text);

        $this->postJson("/api/conversations/{$chat->id}/staff-message", ['text' => str_repeat('a', 601)])->assertStatus(422);
        $this->getJson("/api/conversations/{$chat->id}")->assertOk()->assertJsonPath('mobile', '09171234567')->assertJsonMissingPath('external_id');

        // With texts switched off, a reply is not sent either, and the staff member is told why.
        app(SmsSettings::class)->setEnabled(false);
        $sent = count($phone->sent);
        $this->postJson("/api/conversations/{$chat->id}/staff-message", ['text' => 'Hello po ulit'])->assertStatus(422)
            ->assertJsonPath('message', 'Your reply was not sent. Text messages are switched off (Settings > Text messages (SMS)).');
        $this->assertCount($sent, $phone->sent);
        $this->getJson('/api/conversations')->assertOk()->assertJsonPath('conversations.0.channel', 'sms');
    }

    public function test_a_text_that_cannot_be_handed_to_the_phone_calls_a_person(): void
    {
        $token = $this->switchOn();
        $phone = $this->fakePhone();
        $this->fakeClaude(['Opo, meron po.']);
        $this->application();
        $phone->fail = true;

        $this->incoming($token, self::NENA, 'May stock pa po ba?')->assertOk();

        $chat = MessengerConversation::where('channel', 'sms')->sole();
        $this->assertTrue($chat->needs_human);
        $this->assertStringContainsString('could not be sent as a text', $chat->human_reason);
    }

    public function test_messenger_chats_keep_working_next_to_text_chats(): void
    {
        $this->switchOn();
        $this->fakePhone();
        $this->fakeClaude();
        $chat = app(Conversations::class)->start('manychat', '24680135791', 'Nena Cruz');
        $application = $this->application();
        $chat->update(['store_application_id' => $application->id, 'form_submitted_at' => now()]);
        Carbon::setTestNow(now()->addMinutes(5));
        $this->assertSame(1, app(SmsOutreach::class)->run());
        $this->approve($application);

        // Two chats now point at the application; the check-in still reads the Messenger one.
        $this->assertSame(2, MessengerConversation::where('store_application_id', $application->id)->count());
        $this->assertSame($chat->id, app(TrialCheckIns::class)->conversationFor($application->fresh()->store_id)->id);
    }
}
