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
        'province' => '130000000', 'city' => 'Quezon City', 'barangay' => 'Bagong Pag-asa',
        'house' => 'Lot 5 Blk 2 Villa Rosa Subd.', 'street' => 'Mabini St.', 'landmark' => 'Tapat ng chapel',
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

            public array $choices = [];

            /** One entry per form button: its text, caption and the form's address. */
            public function sendButton(string $subscriberId, string $text, string $caption, string $url): void
            {
                $this->buttons[] = compact('subscriberId', 'text', 'caption', 'url');
            }

            /** One entry per "who are you" message: its text, where a tap is posted, and the three buttons. */
            public bool $refuseChoice = false;

            public function sendChoice(string $subscriberId, string $text, string $url, array $buttons): void
            {
                if ($this->refuseChoice) {
                    throw new \RuntimeException('ManyChat: wrong button type.');
                }
                $this->choices[] = compact('subscriberId', 'text', 'url', 'buttons');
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

    /** A chat whose first reply (with the three "who are you" buttons) has gone out. Returns the form's address. */
    private function chatWithForm(object $manychat): string
    {
        $this->customerSays('Hello po');
        $this->assertCount(1, $manychat->choices);

        return '/api/apply/'.MessengerConversation::sole()->form_token;
    }

    /** The customer taps one of the three buttons in Messenger: ManyChat posts the button's payload. */
    private function tap(object $manychat, string $type)
    {
        $button = collect($manychat->choices[0]['buttons'])->firstWhere('payload.type', $type);

        return $this->postJson('/api/manychat/choice', $button['payload']);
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
        // One message with three buttons the customer taps inside Messenger: no page opens, and no form button yet.
        $this->assertSame([], $manychat->buttons);
        $this->assertCount(1, $manychat->choices);
        $this->assertSame(self::SUBSCRIBER, $manychat->choices[0]['subscriberId']);
        $this->assertSame('📝 Sino po kayo? Pindutin po ang tugma sa inyo. 👇', $manychat->choices[0]['text']);
        $this->assertSame('https://bgecorpsales.com/api/manychat/choice', $manychat->choices[0]['url']);
        $this->assertSame([
            ['caption' => 'Sarisari Store Owner', 'payload' => ['code' => $chat->form_token, 'type' => 'sari_sari']],
            ['caption' => 'Grocery Store Owner', 'payload' => ['code' => $chat->form_token, 'type' => 'grocery']],
            ['caption' => 'Distributor Agent', 'payload' => ['code' => $chat->form_token, 'type' => 'agent']],
        ], $manychat->choices[0]['buttons']);
        foreach ($manychat->choices[0]['buttons'] as $button) {
            $this->assertLessThanOrEqual(20, mb_strlen($button['caption']), 'Messenger allows 20 characters on a button');
        }
        $this->assertTrue($chat->messages->last()->has_choice);
        $this->assertFalse($chat->messages->last()->has_form);
        $this->assertStringContainsString('a message with three buttons ("Sarisari Store Owner", "Grocery Store Owner", "Distributor Agent")', $claude->calls[0]['system']);
        $this->assertStringContainsString('Kind of customer: not known yet', $claude->calls[0]['system']);
        $this->assertSame(40, strlen($chat->form_token));
        $this->assertNotNull($chat->form_sent_at);
        // Claude was told the button goes out with this reply, and not to ask the details one by one.
        $this->assertStringContainsString('is sent right under your reply', $claude->calls[0]['system']);
        $this->assertStringContainsString('Do not ask for these one by one', $claude->calls[0]['system']);

        // Later replies do not repeat the buttons; the bot is told the customer has not tapped yet.
        $this->customerSays('Libre po ba?');
        $this->assertCount(1, $manychat->choices);
        $this->assertSame([], $manychat->buttons);
        $this->assertFalse($chat->fresh()->messages->last()->has_choice);
        $this->assertStringContainsString('has not tapped one yet', $claude->calls[1]['system']);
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

    public function test_the_form_page_arrives_with_this_customers_details_already_inside(): void
    {
        $this->fakeClaude([]);
        $token = substr($this->chatWithForm($this->fakeManyChat()), strlen('/api/apply/'));
        $file = tempnam(sys_get_temp_dir(), 'apply');
        file_put_contents($file, '<!doctype html><html><head><title>Form</title><script>/* the page asks the server here */</script></head><body><div id="root"></div></body></html>');
        config(['messenger_bot.form.page_file' => $file]);

        $page = $this->get('/apply/'.$token.'?as=agent')->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8');
        // Never kept anywhere, and no cookie comes with it.
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertSame([], $page->headers->getCookies());
        $html = $page->getContent();
        // The answer sits in front of the page's own script.
        $this->assertTrue(strpos($html, 'window.__applyInfo=') < strpos($html, '/* the page asks the server here */'));
        preg_match('/window\.__applyInfo=Promise\.resolve\((.*?)\);<\/script>/s', $html, $found);
        $info = json_decode($found[1], true);
        $this->assertTrue($info['ok']);
        $this->assertSame(200, $info['status']);
        // The same answer the form would otherwise have to ask for.
        $this->assertSame($this->getJson('/api/apply/'.$token)->json(), $info['data']);

        // Sent squeezed to a browser that can read it.
        $squeezed = $this->withHeaders(['Accept-Encoding' => 'gzip'])->get('/apply/'.$token)->assertOk()->assertHeader('Content-Encoding', 'gzip');
        $this->assertStringContainsString('window.__applyInfo=', gzdecode($squeezed->getContent()));
        $this->flushHeaders();

        // A made-up link: the page still opens and already knows there is no such form.
        $html = $this->get('/apply/'.str_repeat('a', 40))->assertOk()->getContent();
        preg_match('/window\.__applyInfo=Promise\.resolve\((.*?)\);<\/script>/s', $html, $found);
        $this->assertSame(404, json_decode($found[1], true)['status']);
        unlink($file);
    }

    public function test_what_a_customer_typed_cannot_break_out_of_the_form_page(): void
    {
        $this->fakeClaude([]);
        $manychat = $this->fakeManyChat();
        $path = $this->chatWithForm($manychat);
        $this->tap($manychat, 'sari_sari')->assertOk();
        $this->submit($path, ['landmark' => '</script><script>alert(1)</script> & "Aling Nena\'s"'])->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'apply');
        file_put_contents($file, '<html><head><script>1</script></head><body></body></html>');
        config(['messenger_bot.form.page_file' => $file]);

        $html = $this->get('/apply/'.substr($path, strlen('/api/apply/')))->assertOk()->getContent();
        $this->assertStringNotContainsString('alert(1)</script>', $html);
        $this->assertSame(2, substr_count($html, '</script>'));
        preg_match('/window\.__applyInfo=Promise\.resolve\((.*?)\);<\/script>/s', $html, $found);
        $this->assertSame('</script><script>alert(1)</script> & "Aling Nena\'s"', json_decode($found[1], true)['data']['filled']['landmark']);
        unlink($file);
    }

    public function test_the_forms_data_is_sent_squeezed_to_browsers_that_can_read_it(): void
    {
        $plain = $this->getJson('/api/apply/places/130000000')->assertOk();
        $this->assertFalse($plain->headers->has('Content-Encoding'));

        $squeezed = $this->withHeaders(['Accept-Encoding' => 'gzip, deflate, br'])->getJson('/api/apply/places/130000000')->assertOk()
            ->assertHeader('Content-Encoding', 'gzip');
        $this->assertStringContainsString('Accept-Encoding', $squeezed->headers->get('Vary'));
        $this->assertSame($plain->getContent(), gzdecode($squeezed->getContent()));
        // About five times smaller.
        $this->assertLessThan(strlen($plain->getContent()) / 3, strlen($squeezed->getContent()));
        // A tiny answer is left as it is (with the error details a developer's computer adds switched off).
        config(['app.debug' => false]);
        $this->assertFalse($this->withHeaders(['Accept-Encoding' => 'gzip'])->getJson('/api/apply/places/999999999')->assertNotFound()->headers->has('Content-Encoding'));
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
        $this->assertSame('Lot 5 Blk 2 Villa Rosa Subd., Mabini St., Brgy. Bagong Pag-asa, Quezon City, Metro Manila (Landmark: Tapat ng chapel)', $chat->details['address']);
        $this->assertSame(['Lot 5 Blk 2 Villa Rosa Subd.', 'Mabini St.'], [$chat->details['house'], $chat->details['street']]);
        // A Regular Sari-Sari store makes them a sari-sari store owner, whichever button they tapped.
        $this->assertSame('sari_sari', $chat->customer_type);
        $this->assertSame(['Metro Manila', 'Quezon City', 'Bagong Pag-asa'], [$chat->details['province'], $chat->details['city'], $chat->details['barangay']]);

        // Staff see what was filled in, and the bot answers it in Messenger without a second button.
        $this->assertSame(['customer', 'bot', 'customer', 'bot'], $chat->messages->pluck('sender')->all());
        $this->assertStringContainsString("[The customer filled in the application form]\nStore: Nena Store\nType of store: Regular Sari-Sari", $chat->messages[2]->text);
        $this->assertStringContainsString('Contact number: 09171234567', $chat->messages[2]->text);
        $this->assertSame('Salamat po! Pakisend po ng picture ng tindahan.', end($manychat->sent));
        $this->assertCount(1, $manychat->choices);
        $this->assertSame([], $manychat->buttons);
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
        $this->submit($path, ['house' => ''])->assertStatus(422)
            ->assertJsonPath('errors.house.0', 'Ilagay po ang unit, house o lot number, o ang building, subdivision o purok.');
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
        $this->assertSame('Lot 5 Blk 2 Villa Rosa Subd., Mabini St., Brgy. Bagong Pag-asa, Quezon City, Metro Manila (Landmark: Tapat ng chapel)', $application->address);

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

        // Still nobody knows who they are, so the three buttons go out again.
        $this->assertCount(2, $manychat->choices);
        $this->assertSame($manychat->choices[0]['buttons'], $manychat->choices[1]['buttons']);
        $this->assertSame([], $manychat->buttons);
        $this->assertTrue(MessengerConversation::sole()->messages->last()->has_choice);
    }

    public function test_tapping_a_button_saves_who_the_customer_is_and_later_only_their_form_is_sent(): void
    {
        $claude = $this->fakeClaude([
            'Hello po! Pakisagutan po ang form.',
            [['type' => 'tool_use', 'id' => 'c1', 'name' => 'send_form', 'input' => []]],
            'Ito po ulit ang form.',
        ]);
        $manychat = $this->fakeManyChat();
        $path = $this->chatWithForm($manychat);

        $chat = MessengerConversation::sole();
        $form = 'https://bgecorpsales.com/apply/'.$chat->form_token.'?as=grocery';

        // ManyChat posts the tap here, and sends the customer what this answers: the button for their form.
        $this->tap($manychat, 'grocery')->assertOk()->assertExactJson(['version' => 'v2', 'content' => [
            'messages' => [[
                'type' => 'text', 'text' => '📝 Pindutin po ang button sa ibaba para sagutan ang form. 👇',
                'buttons' => [['type' => 'url', 'caption' => 'Sagutan ang Form', 'url' => $form, 'webview_size' => 'full']],
            ]],
            'actions' => [], 'quick_replies' => [],
        ]]);
        $this->assertSame('grocery', $chat->fresh()->customer_type);
        $this->getJson($path)->assertOk()->assertJsonPath('customer_type', 'grocery');
        // Staff see the tap and the button in the chat; the bot was not asked, so nothing waits for it.
        $messages = $chat->fresh()->messages;
        $this->assertSame(['customer', 'bot', 'customer', 'bot'], $messages->pluck('sender')->all());
        $this->assertSame('[The customer tapped the button: Grocery Store Owner]', $messages[2]->text);
        $this->assertTrue($messages[3]->has_form);
        $this->assertNull($chat->fresh()->answer_due_at);
        $this->assertCount(1, $claude->calls);
        // A second tap on the same button answers the same, without writing it down twice.
        $this->tap($manychat, 'grocery')->assertOk();
        $this->assertCount(4, $chat->fresh()->messages);

        // Anything else is refused: an unknown kind, a made-up code, a body without the code.
        $this->postJson('/api/manychat/choice', ['code' => $chat->form_token, 'type' => 'owner'])->assertNotFound();
        $this->postJson('/api/manychat/choice', ['code' => str_repeat('a', 40), 'type' => 'grocery'])->assertNotFound();
        // The flow's "typing…" step ends on this address: it must answer "nothing to send", whatever it is sent.
        $nothing = ['version' => 'v2', 'content' => ['messages' => [], 'actions' => [], 'quick_replies' => []]];
        $this->postJson('/api/manychat/typing', ['id' => '123', 'last_input_text' => 'Hello'])->assertOk()->assertExactJson($nothing);
        $this->getJson('/api/manychat/typing')->assertOk()->assertExactJson($nothing);
        $this->postJson('/api/manychat/choice', ['type' => 'agent'])->assertNotFound();
        $this->assertSame('grocery', $chat->fresh()->customer_type);

        // Later, the bot sends only the one button for their form.
        $this->customerSays('Nawala po yung form');
        $this->assertCount(1, $manychat->choices);
        $this->assertSame([['subscriberId' => self::SUBSCRIBER, 'text' => '📝 Pindutin po ang button sa ibaba para sagutan ang form. 👇', 'caption' => 'Sagutan ang Form', 'url' => $form]], $manychat->buttons);
        $this->assertStringContainsString('Kind of customer: Grocery store owner (their own answer)', $claude->calls[1]['system']);
        $this->assertStringContainsString('[The customer tapped the button: Grocery Store Owner]', json_encode($claude->calls[1]['messages']));
    }

    public function test_the_plain_form_button_goes_out_if_manychat_refuses_the_three_buttons(): void
    {
        $this->fakeClaude(['Hello po!']);
        $manychat = $this->fakeManyChat();
        $manychat->refuseChoice = true;
        $this->customerSays('Hello po');

        $chat = MessengerConversation::sole();
        $this->assertSame([], $manychat->choices);
        $this->assertSame([['subscriberId' => self::SUBSCRIBER, 'text' => '📝 Pindutin po ang button sa ibaba para sagutan ang form. 👇', 'caption' => 'Sagutan ang Form', 'url' => 'https://bgecorpsales.com/apply/'.$chat->form_token]], $manychat->buttons);
        $this->assertFalse($chat->needs_human);
    }

    public function test_a_failed_reply_is_tried_again_before_the_customer_is_told_anything(): void
    {
        $manychat = $this->fakeManyChat();
        $down = new class
        {
            public function send(): array
            {
                throw new \RuntimeException('Claude is busy or your usage limit was reached. Wait a minute and try again.');
            }
        };
        app()->instance('messenger_bot.client', $down);
        $this->customerSays('Hello po');

        // Nothing is sent yet: the message keeps waiting, and the reason is kept for staff.
        $chat = MessengerConversation::sole();
        $this->assertSame([], $manychat->sent);
        $this->assertNotNull($chat->answer_due_at);
        $this->assertNull($chat->answering_at);
        $this->assertStringContainsString('Claude is busy', $chat->bot_error);
        $this->assertFalse($chat->needs_human);

        // A minute later Claude is back: the customer simply gets the answer.
        $this->fakeClaude(['Hello po! Pasensya sa paghihintay.']);
        $this->travel(60)->seconds();
        $this->assertSame(1, app(Conversations::class)->answerDue());
        $this->assertSame(['Hello po! Pasensya sa paghihintay.'], $manychat->sent);
        $chat->refresh();
        $this->assertNull($chat->bot_error);
        $this->assertNull($chat->answer_due_at);
        $this->assertFalse($chat->needs_human);

        // If it keeps failing, the customer is told after a while, without being passed to a person.
        app()->instance('messenger_bot.client', $down);
        $this->customerSays('Libre po ba?');
        $this->assertCount(1, $manychat->sent);
        $this->travel(60)->seconds();
        app(Conversations::class)->answerDue();
        $this->assertCount(1, $manychat->sent);
        $this->travel(60)->seconds();
        app(Conversations::class)->answerDue();
        $this->assertSame('Pasensya na po, nagka-aberya sandali ang system namin. Paki-send po ulit ng mensahe ninyo pagkalipas ng ilang minuto. Salamat po!', end($manychat->sent));
        $this->assertStringNotContainsString('team', end($manychat->sent));
        $chat->refresh();
        $this->assertTrue($chat->needs_human);
        $this->assertNull($chat->answer_due_at);
    }

    /** A small real picture, the way the form sends one. */
    private function picture(int $shade = 120): array
    {
        $image = imagecreatetruecolor(40, 30);
        imagefill($image, 0, 0, imagecolorallocate($image, $shade, $shade, $shade));
        ob_start();
        imagejpeg($image);

        return ['media_type' => 'image/jpeg', 'data' => base64_encode(ob_get_clean())];
    }

    public function test_pictures_uploaded_with_the_form_reach_the_chat_and_the_team_without_the_bot(): void
    {
        $manychat = $this->fakeManyChat();
        $claude = $this->fakeClaude(['Hello po!', 'Salamat po! Natanggap na po.', 'Na-update na po.', 'Salamat po sa permit.']);
        $path = $this->chatWithForm($manychat);
        $this->getJson($path)->assertOk()->assertJsonPath('pictures', ['store_photo' => false, 'permit' => false]);

        // The store picture only: the application goes to the team at once, with no permit yet.
        $this->submit($path, ['store_photo' => $this->picture()])->assertOk();
        $chat = MessengerConversation::sole();
        $messages = $chat->messages()->get();
        $this->assertStringContainsString("Picture of the store: uploaded with this form (it follows this message)\nPicture of the business permit: not uploaded", $messages[2]->text);
        $this->assertSame('[Uploaded with the application form: picture of the store]', $messages[3]->text);
        $this->assertSame('customer', $messages[3]->sender);
        Storage::disk('local')->assertExists($messages[3]->image_path);
        $this->assertSame($messages[3]->id, $chat->details['form_store_picture']);

        $application = StoreApplication::sole();
        $this->assertSame(['messenger', 'new', 'Nena Store', '09171234567'], [$application->source, $application->status, $application->store_name, $application->phone]);
        $this->assertSame(['store_photo'], $application->files->pluck('kind')->all());
        $this->assertSame($application->id, $chat->store_application_id);
        // The bot was shown the picture and told the application is in, and that the permit is still missing.
        // (The photo check that runs afterwards also calls Claude, so the bot's own call is picked out.)
        $prompt = collect($claude->calls)->pluck('system')->last(fn ($system) => str_contains($system, '# This conversation'));
        $this->assertStringContainsString('- Application: sent, waiting for the team to review. It has no permit picture yet', $prompt);
        $this->assertStringNotContainsString('form_store_picture', $prompt);
        $this->getJson($path)->assertOk()->assertJsonPath('pictures', ['store_photo' => true, 'permit' => false])
            ->assertJsonMissingPath('filled.form_store_picture');

        // A corrected form without new pictures keeps the application and its picture.
        $this->submit($path, ['phone' => '09181234567'])->assertOk();
        $this->assertSame([$application->id, '09181234567'], [StoreApplication::sole()->id, StoreApplication::sole()->phone]);
        $this->assertStringContainsString('Picture of the store: uploaded with the form earlier', $chat->messages()->get()->where('sender', 'customer')->last()->text);

        // The permit alone, later: the application is sent again with both pictures.
        $this->submit($path, ['phone' => '09181234567', 'permit' => $this->picture(200)])->assertOk();
        $again = StoreApplication::sole();
        $this->assertNotSame($application->id, $again->id);
        $this->assertSame(['store_photo', 'permit'], $again->files->pluck('kind')->all());
        $this->assertSame('09181234567', $again->phone);
        $this->assertSame($again->id, $chat->fresh()->store_application_id);
        $this->getJson($path)->assertOk()->assertJsonPath('pictures', ['store_photo' => true, 'permit' => true]);
    }

    public function test_a_file_that_is_not_a_picture_is_refused_and_a_form_without_pictures_still_goes_through(): void
    {
        $manychat = $this->fakeManyChat();
        $this->fakeClaude(['Hello po!', 'Salamat po!']);
        $path = $this->chatWithForm($manychat);

        $this->submit($path, ['store_photo' => ['media_type' => 'image/jpeg', 'data' => base64_encode('<?php echo 1;')]])->assertStatus(422)
            ->assertJsonPath('errors.store_photo.0', 'Hindi po mabasa ang picture na ito. Pakisubukan ang iba.');
        $this->submit($path, ['store_photo' => $this->picture(), 'permit' => 'not a picture'])->assertStatus(422)->assertJsonValidationErrors('permit');
        $this->assertNull(MessengerConversation::sole()->form_submitted_at);
        $this->assertSame(0, StoreApplication::count());

        // An older copy of the form has no upload boxes: it is still accepted, and the bot asks for the pictures.
        $this->submit($path)->assertOk();
        $this->assertSame(0, StoreApplication::count());
        $this->assertStringContainsString("Picture of the store: not uploaded\nPicture of the business permit: not uploaded", MessengerConversation::sole()->messages[2]->text);
    }

    public function test_a_store_with_no_street_name_can_leave_it_empty(): void
    {
        $manychat = $this->fakeManyChat();
        $this->fakeClaude(['Hello po!', 'Salamat po!']);
        $path = $this->chatWithForm($manychat);

        $this->submit($path, ['house' => '  Purok  3 ', 'street' => ''])->assertOk();

        $chat = MessengerConversation::sole();
        $this->assertSame('Purok 3, Brgy. Bagong Pag-asa, Quezon City, Metro Manila (Landmark: Tapat ng chapel)', $chat->details['address']);
        $this->assertSame('', $chat->details['street']);
        // The form shows their answers again when they reopen it.
        $this->getJson($path)->assertOk()->assertJsonPath('filled.house', 'Purok 3')->assertJsonPath('filled.street', '');
    }

    public function test_a_tap_after_the_team_decided_does_not_reopen_the_form(): void
    {
        $this->fakeClaude([]);
        $manychat = $this->fakeManyChat();
        $this->chatWithForm($manychat);
        $chat = MessengerConversation::sole();
        $application = StoreApplication::create(['source' => 'messenger', 'status' => 'approved', 'store_name' => 'Nena Store']);
        $chat->update(['store_application_id' => $application->id]);

        $this->tap($manychat, 'agent')->assertOk()
            ->assertJsonPath('content.messages.0.text', 'Na-review na po ng team ang application na ito. I-message po kami dito kung may babaguhin.')
            ->assertJsonMissingPath('content.messages.0.buttons');
        $this->assertNull($chat->fresh()->customer_type);
    }

    public function test_the_bot_saves_who_the_customer_is_when_they_say_it_in_the_chat(): void
    {
        $this->fakeClaude([
            'Hello po! Pakisagutan po ang form.',
            [['type' => 'tool_use', 'id' => 'c1', 'name' => 'save_details', 'input' => ['customer_type' => 'agent']], ['type' => 'tool_use', 'id' => 'c2', 'name' => 'send_form', 'input' => []]],
            'Salamat po! Pakisagutan po ang form para sa agent.',
        ]);
        $manychat = $this->fakeManyChat();
        $this->customerSays('Hello po');
        $this->customerSays('Agent po ako ng isang distributor');

        $chat = MessengerConversation::sole();
        $this->assertSame('agent', $chat->customer_type);
        $this->assertCount(1, $manychat->buttons);
        $this->assertSame('https://bgecorpsales.com/apply/'.$chat->form_token.'?as=agent', $manychat->buttons[0]['url']);
    }

    public function test_an_agent_fills_in_the_shorter_form_and_a_person_is_asked_to_take_over(): void
    {
        $claude = $this->fakeClaude(['Hello po! Pakisagutan po ang form.', 'Salamat po! Natanggap na po namin ang detalye ninyo.']);
        $manychat = $this->fakeManyChat();
        $path = $this->chatWithForm($manychat);
        $agent = ['customer_type' => 'agent', 'owner_name' => '  Ramon   Santos ', 'company' => 'RS Trading', 'phone' => '0918-765-4321', 'area' => 'Quezon City at Caloocan'];

        // It insists on complete answers and a correct number, like the store form.
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->postJson($path, ['customer_type' => 'agent'])->assertStatus(422)->assertJsonValidationErrors(['owner_name', 'company', 'phone', 'area']);
        $this->postJson($path, ['phone' => '0918765432'] + $agent)->assertStatus(422)->assertJsonValidationErrors(['phone']);
        $this->postJson($path, ['owner_name' => 'Ramon'] + $agent)->assertStatus(422)->assertJsonValidationErrors(['owner_name']);
        $this->assertNull(MessengerConversation::sole()->form_submitted_at);

        $this->postJson($path, $agent)->assertOk()->assertExactJson(['ok' => true]);
        app()->terminate();

        $chat = MessengerConversation::sole();
        $this->assertSame('agent', $chat->customer_type);
        $this->assertNotNull($chat->form_submitted_at);
        $this->assertSame(['Ramon Santos', '09187654321', 'RS Trading', 'Quezon City at Caloocan'], [$chat->details['owner_name'], $chat->details['phone'], $chat->details['agent_company'], $chat->details['agent_area']]);
        // An agent is not a free-packs application: nothing goes to Applications, the team gets a note, the bot stays.
        $this->assertNull($chat->application);
        $this->assertSame(0, StoreApplication::count());
        $this->assertTrue($chat->needs_human);
        $this->assertSame('A distributor agent filled in the form. Their details are in this chat; the bot keeps answering them.', $chat->human_reason);
        $this->assertSame("[The customer filled in the agent form]\nFull name: Ramon Santos\nCompany: RS Trading\nContact number: 09187654321\nArea covered: Quezon City at Caloocan", $chat->messages[2]->text);
        // The bot still answers, told how to treat an agent.
        $this->assertSame('Salamat po! Natanggap na po namin ang detalye ninyo.', end($manychat->sent));
        $this->assertStringContainsString('Kind of customer: Distributor agent (their own answer)', $claude->calls[1]['system']);
        $this->assertStringContainsString('Agents of a distributor do not apply for the free packs', $claude->calls[1]['system']);

        // A tap on another button afterwards offers that form, but changes nothing until it is sent.
        $this->tap($manychat, 'grocery')->assertOk()->assertJsonPath('content.messages.0.buttons.0.url', 'https://bgecorpsales.com/apply/'.$chat->form_token.'?as=grocery');
        $this->assertSame('agent', $chat->fresh()->customer_type);

        // Opening the form again shows the agent's own answers.
        $this->getJson($path)->assertOk()->assertJsonPath('customer_type', 'agent')
            ->assertJsonPath('filled', ['owner_name' => 'Ramon Santos', 'phone' => '09187654321', 'company' => 'RS Trading', 'area' => 'Quezon City at Caloocan']);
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
