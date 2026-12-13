<?php

namespace Tests\Feature;

use App\Http\Controllers\ApplyFormController;
use App\Models\MessengerConversation;
use App\Models\StoreApplication;
use App\Services\MessengerBot\Conversations;
use App\Services\MessengerBot\ManyChatSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The application form the bot sends as a button, and what happens when the customer fills it in. */
class ApplyFormTest extends TestCase
{
    use RefreshDatabase;

    private const SUBSCRIBER = '24680135791';

    // Real places from the list: Metro Manila > Quezon City > Bagong Pag-asa.
    private const GOOD = [
        'store_name' => 'Nena Store', 'store_type' => 'regular_sari_sari', 'owner_name' => 'Nena Cruz', 'phone' => '0917 123 4567',
        'province' => '130000000', 'city' => 'Quezon City', 'barangay' => 'Bagong Pag-asa', 'landmark' => 'Tapat ng chapel',
    ];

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

    private function fakeManyChat(): object
    {
        $fake = new class
        {
            public array $sent = [];

            public array $buttons = [];

            public function sendText(string $subscriberId, string $text): void
            {
                $this->sent[] = $text;
            }

            public function sendButton(string $subscriberId, string $text, string $caption, string $url): void
            {
                $this->buttons[] = compact('subscriberId', 'text', 'caption', 'url');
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

    /** A chat whose first reply (with the form button) has gone out. Returns the form's address. */
    private function chatWithForm(object $manychat): string
    {
        $this->customerSays('Hello po');
        $url = $manychat->buttons[0]['url'];
        $this->assertStringStartsWith('https://bgecorpsales.com/apply/', $url);

        return '/api/apply/'.basename($url);
    }

    private function submit(string $path, array $changes = [])
    {
        $response = $this->postJson($path, array_merge(self::GOOD, $changes));
        app()->terminate();

        return $response;
    }

    public function test_the_company_name_never_reaches_a_customer(): void
    {
        $this->fakeClaude(['Kami po ang BGE Corporation. Salamat po sa BGE! Form: https://bgecorpsales.com/apply/abc']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Sino po kayo?');
        $sent = 'Kami po ang LongLife. Salamat po sa LongLife! Form: https://bgecorpsales.com/apply/abc';
        $this->assertSame([$sent], $manychat->sent);
        $this->assertSame($sent, MessengerConversation::sole()->messages->last()->text);
    }

    public function test_the_first_reply_to_a_customer_carries_the_form_button_and_later_replies_do_not(): void
    {
        $claude = $this->fakeClaude(['Hello po! Pakisagutan po ang form.', 'Opo, libre po.']);
        $manychat = $this->fakeManyChat();

        $this->customerSays('Hello po');
        $chat = MessengerConversation::sole();
        $this->assertSame(['Hello po! Pakisagutan po ang form.'], $manychat->sent);
        $this->assertCount(1, $manychat->buttons);
        $this->assertSame(self::SUBSCRIBER, $manychat->buttons[0]['subscriberId']);
        $this->assertSame('Sagutan ang Form', $manychat->buttons[0]['caption']);
        $this->assertSame('https://bgecorpsales.com/apply/'.$chat->form_token, $manychat->buttons[0]['url']);
        $this->assertSame(40, strlen($chat->form_token));
        $this->assertNotNull($chat->form_sent_at);
        $this->assertTrue($chat->messages->last()->has_form);
        // Claude was told the button goes out with this reply, and not to ask the details one by one.
        $this->assertStringContainsString('is sent right under your reply', $claude->calls[0]['system']);
        $this->assertStringContainsString('Do not ask for these one by one', $claude->calls[0]['system']);

        $this->customerSays('Libre po ba?');
        $this->assertCount(1, $manychat->buttons);
        $this->assertFalse($chat->fresh()->messages->last()->has_form);
        $this->assertStringContainsString('has not filled it in yet', $claude->calls[1]['system']);
    }

    public function test_the_form_page_gets_the_store_types_and_the_place_lists(): void
    {
        $this->fakeClaude([]);
        $path = $this->chatWithForm($this->fakeManyChat());

        $this->getJson($path)->assertOk()
            ->assertJsonPath('open', true)->assertJsonPath('submitted', false)->assertJsonPath('filled', null)
            ->assertJsonPath('store_types', [
                ['value' => 'small_sari_sari', 'label' => 'Small Sari-Sari'], ['value' => 'regular_sari_sari', 'label' => 'Regular Sari-Sari'],
                ['value' => 'mini_grocery', 'label' => 'Mini-Grocery'], ['value' => 'regular_grocery', 'label' => 'Regular Grocery'],
            ])
            ->assertJsonCount(82, 'provinces')
            ->assertJsonFragment(['code' => '130000000', 'name' => 'Metro Manila']);

        $places = $this->getJson('/api/apply/places/130000000')->assertOk()->assertJsonPath('name', 'Metro Manila')->assertJsonCount(17, 'cities')->json('cities');
        $quezonCity = collect($places)->firstWhere('name', 'Quezon City');
        $this->assertContains('Bagong Pag-asa', $quezonCity['barangays']);
        $this->assertCount(897, collect($places)->firstWhere('name', 'Manila')['barangays']);

        $this->getJson('/api/apply/places/999999999')->assertNotFound();
        $this->getJson('/api/apply/places/..%2Fprovinces')->assertNotFound();
        // A made-up or mistyped link opens nothing.
        $this->getJson('/api/apply/'.str_repeat('a', 40))->assertNotFound();
        $this->getJson('/api/apply/short')->assertNotFound();
        $this->postJson('/api/apply/'.str_repeat('a', 40), self::GOOD)->assertNotFound();
    }

    public function test_a_filled_form_saves_the_details_and_the_bot_carries_on_in_messenger(): void
    {
        $claude = $this->fakeClaude(['Hello po! Pakisagutan po ang form.', 'Salamat po! Pakisend po ng picture ng tindahan.']);
        $manychat = $this->fakeManyChat();
        $path = $this->chatWithForm($manychat);

        $this->submit($path, ['store_name' => '  Nena   Store ', 'phone' => '+63 917-123-4567'])->assertOk()->assertExactJson(['ok' => true]);

        $chat = MessengerConversation::sole();
        $this->assertNotNull($chat->form_submitted_at);
        $this->assertSame('Nena Store', $chat->details['store_name']);
        $this->assertSame('regular_sari_sari', $chat->details['store_type']);
        $this->assertSame('Nena Cruz', $chat->details['owner_name']);
        $this->assertSame('09171234567', $chat->details['phone']);
        $this->assertSame('Tapat ng chapel, Brgy. Bagong Pag-asa, Quezon City, Metro Manila', $chat->details['address']);
        $this->assertSame(['Metro Manila', 'Quezon City', 'Bagong Pag-asa'], [$chat->details['province'], $chat->details['city'], $chat->details['barangay']]);

        // Staff see what was filled in, and the bot answers it in Messenger without a second button.
        $this->assertSame(['customer', 'bot', 'customer', 'bot'], $chat->messages->pluck('sender')->all());
        $this->assertStringContainsString("[The customer filled in the application form]\nStore: Nena Store\nType of store: Regular Sari-Sari", $chat->messages[2]->text);
        $this->assertStringContainsString('Contact number: 09171234567', $chat->messages[2]->text);
        $this->assertSame('Salamat po! Pakisend po ng picture ng tindahan.', end($manychat->sent));
        $this->assertCount(1, $manychat->buttons);
        $system = $claude->calls[1]['system'];
        $this->assertStringContainsString('the customer filled it in', $system);
        $this->assertStringContainsString('store_type: Regular Sari-Sari (picked by the customer; the team confirms it)', $system);
        $this->assertStringNotContainsString('province_code', $system);

        // Opening the form again shows what they typed, so they can correct it.
        $this->getJson($path)->assertOk()->assertJsonPath('submitted', true)
            ->assertJsonPath('filled.province', '130000000')->assertJsonPath('filled.city', 'Quezon City')
            ->assertJsonPath('filled.barangay', 'Bagong Pag-asa')->assertJsonPath('filled.phone', '09171234567');
    }

    public function test_the_form_insists_on_a_correct_mobile_number_and_complete_answers(): void
    {
        $this->fakeClaude([]);
        $path = $this->chatWithForm($this->fakeManyChat());
        // This test sends more wrong forms in a row than one phone is allowed in a minute.
        $this->withoutMiddleware(ThrottleRequests::class);

        foreach (['12345', '0917123456', '091712345678', '08171234567', '9171234567', '+1 917 123 4567', '0917-ABC-4567', 'wala'] as $wrong) {
            $this->submit($path, ['phone' => $wrong])->assertStatus(422)
                ->assertJsonPath('errors.phone.0', 'Ilagay po ang tamang cellphone number: 11 numero na nagsisimula sa 09 (halimbawa 09171234567).');
        }
        $this->submit($path, ['store_name' => ''])->assertStatus(422)->assertJsonValidationErrors('store_name');
        $this->submit($path, ['store_type' => 'supermarket'])->assertStatus(422)->assertJsonValidationErrors('store_type');
        $this->submit($path, ['owner_name' => 'Nena'])->assertStatus(422)->assertJsonValidationErrors('owner_name');
        $this->submit($path, ['landmark' => ''])->assertStatus(422)->assertJsonValidationErrors('landmark');
        // The three places must belong together and come from the list.
        $this->submit($path, ['barangay' => 'Hindi Totoo'])->assertStatus(422)->assertJsonValidationErrors('barangay');
        $this->submit($path, ['city' => 'Cebu City'])->assertStatus(422)->assertJsonValidationErrors('barangay');
        $this->submit($path, ['province' => '999999999'])->assertStatus(422)->assertJsonValidationErrors('barangay');

        $chat = MessengerConversation::sole();
        $this->assertNull($chat->form_submitted_at);
        $this->assertNull($chat->details);
        $this->assertCount(2, $chat->messages);
    }

    public function test_one_address_cannot_send_the_form_without_limit(): void
    {
        $this->fakeClaude([]);
        $path = $this->chatWithForm($this->fakeManyChat());
        for ($i = 0; $i < 30; $i++) {
            $this->postJson($path, ['phone' => 'wala'])->assertStatus(422);
        }
        $this->postJson($path, self::GOOD)->assertStatus(429);
    }

    public function test_mobile_numbers_are_read_the_ways_people_type_them(): void
    {
        foreach (['09171234567', '0917 123 4567', '0917-123-4567', '(0917) 123 4567', '+639171234567', '+63 917 123 4567', '639171234567'] as $typed) {
            $this->assertSame('09171234567', ApplyFormController::mobile($typed), $typed);
        }
        foreach (['', '9171234567', '0917123456', '091712345678', '02 8123 4567', '+19171234567', '0917x234567', '639171234567890'] as $typed) {
            $this->assertNull(ApplyFormController::mobile($typed), $typed);
        }
    }

    public function test_the_store_type_reaches_the_application_and_a_corrected_form_updates_it_until_the_team_decides(): void
    {
        $this->fakeClaude([
            'Hello po! Pakisagutan po ang form.',
            'Salamat po! Pakisend po ng picture ng tindahan.',
            [['type' => 'tool_use', 'id' => 'c1', 'name' => 'submit_application', 'input' => ['store_pictures' => [5]]]],
            'Natanggap na po, ire-review ng team.',
            'Na-update na po.',
        ]);
        $manychat = $this->fakeManyChat();
        $path = $this->chatWithForm($manychat);
        $this->submit($path)->assertOk();

        $image = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($image);
        Http::fake(['scontent.xx.fbcdn.net/*' => Http::response(ob_get_clean(), 200, ['Content-Type' => 'image/jpeg'])]);
        $this->customerSays('https://scontent.xx.fbcdn.net/v/store.jpg');

        $application = StoreApplication::sole();
        $this->assertSame('regular_sari_sari', $application->stated_category);
        $this->assertNull($application->category);
        $this->assertSame('09171234567', $application->phone);
        $this->assertSame('Tapat ng chapel, Brgy. Bagong Pag-asa, Quezon City, Metro Manila', $application->address);

        // The customer corrects the form while the team has not decided yet.
        $this->submit($path, ['store_type' => 'mini_grocery', 'phone' => '09181234567'])->assertOk();
        $application->refresh();
        $this->assertSame('mini_grocery', $application->stated_category);
        $this->assertSame('09181234567', $application->phone);

        // Once the team has decided, the form is closed.
        $application->update(['status' => 'approved']);
        $this->getJson($path)->assertOk()->assertJsonPath('open', false);
        $this->submit($path, ['phone' => '09191234567'])->assertStatus(422);
        $this->assertSame('09181234567', $application->fresh()->phone);
    }

    public function test_the_bot_can_send_the_button_again_when_the_customer_asks(): void
    {
        $this->fakeClaude([
            'Hello po! Pakisagutan po ang form.',
            [['type' => 'tool_use', 'id' => 'c1', 'name' => 'send_form', 'input' => []]],
            'Ito po ulit ang form.',
        ]);
        $manychat = $this->fakeManyChat();
        $this->customerSays('Hello po');
        $this->customerSays('Nawala po yung form');

        $this->assertCount(2, $manychat->buttons);
        $this->assertSame($manychat->buttons[0]['url'], $manychat->buttons[1]['url']);
        $this->assertTrue(MessengerConversation::sole()->messages->last()->has_form);
    }

    public function test_no_button_when_the_details_are_already_in_or_the_bot_could_not_reply(): void
    {
        $manychat = $this->fakeManyChat();
        $this->fakeClaude(['Salamat po.']);
        $chat = app(Conversations::class)->start('manychat', self::SUBSCRIBER, 'Nena Cruz');
        $chat->update(['details' => ['store_name' => 'Nena Store', 'owner_name' => 'Nena Cruz', 'phone' => '09171234567', 'address' => 'Quezon City']]);
        $this->customerSays('Hello po');
        $this->assertSame(['Salamat po.'], $manychat->sent);
        $this->assertSame([], $manychat->buttons);

        // A failed reply sends the holding message alone; the button waits for the next real reply.
        $chat->update(['details' => null]);
        app()->instance('messenger_bot.client', new class
        {
            public function send(): array
            {
                throw new \RuntimeException('Claude is down.');
            }
        });
        $this->travel(10)->seconds();
        $this->customerSays('Hello po ulit');
        $this->assertSame([], $manychat->buttons);
        $this->assertNull($chat->fresh()->form_sent_at);
    }
}
