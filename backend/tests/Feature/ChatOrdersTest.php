<?php

namespace Tests\Feature;

use App\Models\FollowUp;
use App\Models\MessengerConversation;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\User;
use App\Models\WebOrder;
use App\Services\CrmSettings;
use App\Services\MessengerBot\BotPrompt;
use App\Services\MessengerBot\ChatOrders;
use App\Services\MessengerBot\Conversations;
use App\Services\MessengerBot\ManyChatSettings;
use App\Services\MessengerBot\OrderSummaryPicture;
use App\Services\TrialCheckIns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Orders the bot takes in a chat: they land on Web Orders, at the owner's price. */
class ChatOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        app(CrmSettings::class)->update(['messenger_orders' => true]);
    }

    private function fakeClaude(array $replies): object
    {
        $fake = new class
        {
            public array $calls = [];

            public array $replies = [];

            public function send(string $system, array $tools, array $messages, array $options = []): array
            {
                $this->calls[] = compact('system', 'tools', 'messages');
                $next = array_shift($this->replies) ?? 'OK po.';
                $content = is_string($next) ? [['type' => 'text', 'text' => $next]] : $next;

                return ['content' => $content, 'stop_reason' => collect($content)->contains('type', 'tool_use') ? 'tool_use' : 'end_turn'];
            }
        };
        $fake->replies = $replies;
        app()->instance('messenger_bot.client', $fake);

        return $fake;
    }

    private function chat(array $attributes = []): MessengerConversation
    {
        $chat = app(Conversations::class)->start('test', null, 'King Baco');
        $chat->update($attributes + ['customer_type' => 'sari_sari', 'form_sent_at' => now(), 'form_submitted_at' => now(), 'details' => [
            'store_name' => 'King Store', 'owner_name' => 'King Mark Baco', 'phone' => '09170000000', 'city' => 'Quezon City',
            'address' => '12B, Mabuhay St, Brgy. Central, Quezon City, Metro Manila (Landmark: Sari)',
        ]]);

        return $chat->fresh();
    }

    /** The customer writes, the bot calls place_order with this input and then answers. Returns what the tool told the bot. */
    private function order(MessengerConversation $chat, array $input, string $says = 'COD po, tama ang address'): array
    {
        $claude = $this->fakeClaude([[['type' => 'tool_use', 'id' => 'c1', 'name' => 'place_order', 'input' => $input]], 'Salamat po!']);
        app(Conversations::class)->customerMessage($chat->fresh(), $says);
        app(Conversations::class)->answer($chat->fresh());

        return collect(end($claude->calls[1]['messages'])['content'])->firstWhere('type', 'tool_result');
    }

    public function test_an_order_lands_on_web_orders_at_the_price_in_settings(): void
    {
        $chat = $this->chat();
        // A price the bot or the customer makes up is ignored.
        $result = $this->order($chat, ['packs' => 16, 'payment_method' => 'cod', 'price' => 1, 'total' => 5]);

        $order = WebOrder::sole();
        $this->assertFalse($result['is_error']);
        $this->assertStringContainsString($order->order_number, $result['content']);
        $this->assertStringContainsString('₱1,088', $result['content']);
        $this->assertSame(['King Mark Baco', '09170000000', 'Quezon City', 'cod', 'new', '1088.00', 'test_chat'],
            [$order->customer_name, $order->phone, $order->city, $order->payment_method, $order->status, $order->total, $order->source]);
        $this->assertStringContainsString('Mabuhay St', $order->address);
        $this->assertSame('Store: King Store', $order->notes);
        $this->assertSame(16, $order->items[0]['quantity']);
        $this->assertSame(68, $order->items[0]['price']);

        // The team sees it on Web Orders and in the chat; the bot sees it in its saved lines.
        $this->signIn();
        $this->getJson('/api/web-orders?status=new')->assertOk()->assertJsonPath('orders.0.messenger_conversation_id', $chat->id)->assertJsonPath('counts.new', 1);
        $this->getJson("/api/conversations/{$chat->id}")->assertOk()->assertJsonPath('orders.0.packs', 16);
        $this->assertStringContainsString("order {$order->order_number}", BotPrompt::state($chat->fresh()));
        $this->assertStringContainsString('waiting for the team to confirm', BotPrompt::state($chat->fresh()));
    }

    public function test_a_change_before_the_team_confirms_replaces_the_order_and_keeps_the_typed_address(): void
    {
        $chat = $this->chat();
        $this->order($chat, ['packs' => 12, 'payment_method' => 'cod', 'address' => 'Purok 2, Oroquieta City', 'note' => 'Call first']);
        app(CrmSettings::class)->update(['messenger_order_payments' => ['cod', 'gcash']]);
        $this->order($chat, ['packs' => 20, 'payment_method' => 'gcash'], '20 na lang po, GCash');

        $order = WebOrder::sole();
        $this->assertSame([20, '1360.00', 'gcash', 'Purok 2, Oroquieta City', ''], [$order->items[0]['quantity'], $order->total, $order->payment_method, $order->address, $order->city]);
        $this->assertSame('Store: King Store · Call first', $order->notes);

        // Confirmed by the team: the bot cannot change it, but it can take one more order.
        $order->update(['status' => 'confirmed']);
        $result = $this->order($chat, ['packs' => 30, 'payment_method' => 'cod']);
        $this->assertTrue($result['is_error']);
        $this->assertSame(1, WebOrder::count());
        $this->order($chat, ['packs' => 12, 'payment_method' => 'cod', 'another_order' => true]);
        $this->assertSame(2, WebOrder::count());
        $this->assertSame(20, $order->fresh()->items[0]['quantity']);

        // Once the earlier ones are on their way, the next order is simply a new one.
        WebOrder::query()->update(['status' => 'delivered']);
        $this->order($chat, ['packs' => 15, 'payment_method' => 'cod']);
        $this->assertSame(3, WebOrder::count());
    }

    public function test_the_bot_takes_only_the_ways_to_pay_ticked_in_settings(): void
    {
        $chat = $this->chat();
        $prompt = fn () => BotPrompt::live(config('messenger_bot.draft'), $chat->fresh());
        $enum = fn () => array_column(Conversations::tools(false, false, true, array_keys(app(ChatOrders::class)->payments())), null, 'name')['place_order']['inputSchema']['properties']['payment_method']['enum'];

        // Cash on delivery only, from the start: the bot does not ask, and another way is not saved.
        $this->assertSame(['cod'], $enum());
        $this->assertStringContainsString('The only way to pay for now is Cash on delivery', $prompt());
        $this->assertStringNotContainsString('tulad ng GCash', $prompt());
        $this->assertStringContainsString('Do not call place_order until they agree', $prompt());
        $this->assertStringContainsString('only way to pay for now is Cash on delivery', $this->order($chat, ['packs' => 12, 'payment_method' => 'gcash'])['content']);
        $this->assertSame(0, WebOrder::count());

        app(CrmSettings::class)->update(['messenger_order_payments' => ['cod', 'gcash']]);
        $this->assertSame(['cod', 'gcash'], $enum());
        $this->assertStringContainsString('COD po ba o online, tulad ng GCash?', $prompt());
        $this->order($chat, ['packs' => 12, 'payment_method' => 'gcash']);
        $this->assertSame('gcash', WebOrder::sole()->payment_method);
    }

    public function test_the_customer_gets_an_order_summary_written_by_the_system(): void
    {
        $sender = new class
        {
            public array $sent = [];

            public function sendText(string $subscriberId, string $text): void
            {
                $this->sent[] = $text;
            }
        };
        app()->instance('manychat.client', $sender);
        app(ManyChatSettings::class)->setEnabled(true);
        $chat = $this->chat(['channel' => 'manychat', 'external_id' => 'sub-1']);

        $this->order($chat, ['packs' => 18, 'payment_method' => 'cod']);
        $order = WebOrder::sole();
        $this->assertSame('Salamat po!', $sender->sent[0]);
        foreach (['📋 ORDER SUMMARY', "Order No.: {$order->order_number}", 'Name: King Mark Baco', 'Contact No.: 09170000000', 'Deliver to: 12B, Mabuhay St', 'Quantity: 18 packs', 'Price: ₱68 per pack', 'TOTAL: ₱1,224', 'Payment: Cash on delivery (COD)'] as $line) {
            $this->assertStringContainsString($line, $sender->sent[1]);
        }
        $this->assertStringNotContainsString('BGE', $sender->sent[1]);
        $this->assertSame($sender->sent[1], $chat->messages()->get()->last()->text);

        // A change sends the new one, the bot does not read the old one as its own words, and other replies carry none.
        $this->order($chat, ['packs' => 20, 'payment_method' => 'cod'], '20 na lang po');
        $this->assertStringContainsString('ORDER SUMMARY (UPDATED)', $sender->sent[3]);
        $this->assertStringContainsString('TOTAL: ₱1,360', $sender->sent[3]);
        $claude = $this->fakeClaude(['Sige po.']);
        app(Conversations::class)->customerMessage($chat->fresh(), 'Salamat');
        app(Conversations::class)->answer($chat->fresh());
        $this->assertStringNotContainsString('ORDER SUMMARY', json_encode($claude->calls[0]['messages'], JSON_UNESCAPED_UNICODE));
        $this->assertCount(5, $sender->sent);

        // An order that was not saved sends no summary.
        $this->order($chat, ['packs' => 2, 'payment_method' => 'cod'], '2 packs na lang');
        $this->assertCount(6, $sender->sent);
    }

    public function test_the_order_summary_goes_out_as_a_picture_that_expires(): void
    {
        Storage::fake('local');
        $sender = new class
        {
            public array $sent = [];

            public function sendText(string $subscriberId, string $text): void
            {
                $this->sent[] = ['text', $text];
            }

            public function sendImages(string $subscriberId, array $urls): void
            {
                $this->sent[] = ['picture', ...$urls];
            }
        };
        app()->instance('manychat.client', $sender);
        app(ManyChatSettings::class)->setEnabled(true);
        $chat = $this->chat(['channel' => 'manychat', 'external_id' => 'sub-1']);
        $this->order($chat, ['packs' => 18, 'payment_method' => 'cod']);

        // The reply, then the picture; the team reads the same summary as text in the chat.
        $this->assertSame(['text', 'picture'], array_column($sender->sent, 0));
        $this->assertStringContainsString('TOTAL: ₱1,224', $chat->messages()->get()->last()->text);
        $this->assertMatchesRegularExpression('#^https://bgecorpsales\.com/api/order-summaries/[A-Za-z0-9]{40}\.jpg$#', $sender->sent[1][1]);
        $path = '/api/order-summaries/'.basename($sender->sent[1][1]);
        $picture = $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent();
        $this->assertSame([1080, 'image/jpeg'], [getimagesizefromstring($picture)[0], getimagesizefromstring($picture)['mime']]);
        $this->get('/api/order-summaries/'.str_repeat('a', 40).'.jpg')->assertNotFound();

        // A long address makes it taller, and after a day the address stops working and the file is cleared.
        $this->travel(25)->hours();
        $this->get($path)->assertNotFound();
        $order = WebOrder::sole();
        $order->update(['address' => str_repeat('Purok 5 Barangay San Isidro Labrador ', 8).'🏠', 'customer_name' => str_repeat('Napakahabangpangalan', 5)]);
        $taller = app(OrderSummaryPicture::class)->jpeg($order, true);
        $this->assertGreaterThan(getimagesizefromstring($picture)[1], getimagesizefromstring($taller)[1]);
        app(OrderSummaryPicture::class)->url($order);
        $this->assertCount(1, Storage::disk('local')->files('order-summaries'));
    }

    public function test_the_customer_gets_the_summary_again_when_they_ask(): void
    {
        $sender = new class
        {
            public array $sent = [];

            public function sendText(string $subscriberId, string $text): void
            {
                $this->sent[] = ['text', $text];
            }

            public function sendImages(string $subscriberId, array $urls): void
            {
                $this->sent[] = ['picture', ...$urls];
            }
        };
        app()->instance('manychat.client', $sender);
        app(ManyChatSettings::class)->setEnabled(true);
        $chat = $this->chat(['channel' => 'manychat', 'external_id' => 'sub-1']);
        $ask = function (array $input = []) use ($chat, $sender) {
            $sender->sent = [];
            $claude = $this->fakeClaude([[['type' => 'tool_use', 'id' => 'c1', 'name' => 'send_order_summary', 'input' => $input]], 'Nasa baba po.']);
            app(Conversations::class)->customerMessage($chat->fresh(), 'Saan summary');
            app(Conversations::class)->answer($chat->fresh());

            return collect(end($claude->calls[1]['messages'])['content'])->firstWhere('type', 'tool_result');
        };

        // Nothing ordered yet: nothing is sent but the reply. Another customer's order is never shown.
        $this->order($this->chat(), ['packs' => 12, 'payment_method' => 'cod']);
        $strange = WebOrder::sole()->order_number;
        $this->assertTrue($ask()['is_error']);
        $this->assertTrue($ask(['order_number' => $strange])['is_error']);
        $this->assertSame(['text'], array_column($sender->sent, 0));

        // The picture goes out again, with the order as it is now.
        $this->order($chat, ['packs' => 18, 'payment_method' => 'cod']);
        $first = WebOrder::latest('id')->first();
        $this->assertFalse($ask()['is_error']);
        $this->assertSame(['text', 'picture'], array_column($sender->sent, 0));
        $this->assertStringContainsString('Status: For confirmation', $chat->messages()->get()->last()->text);
        $first->update(['status' => 'confirmed']);
        $ask();
        $this->assertStringContainsString('Status: Confirmed na', $chat->messages()->get()->last()->text);
        $this->assertStringNotContainsString('UPDATED', $chat->messages()->get()->last()->text);

        // With two orders: the latest, or the one they name. A cancelled one has no summary.
        $this->order($chat, ['packs' => 30, 'payment_method' => 'cod', 'another_order' => true]);
        $ask();
        $this->assertStringContainsString('Quantity: 30 packs', $chat->messages()->get()->last()->text);
        $ask(['order_number' => '#'.$first->order_number]);
        $this->assertStringContainsString('Quantity: 18 packs', $chat->messages()->get()->last()->text);
        WebOrder::latest('id')->first()->update(['status' => 'cancelled']);
        $ask();
        $this->assertStringContainsString('Quantity: 18 packs', $chat->messages()->get()->last()->text);
        $first->update(['status' => 'cancelled']);
        $this->assertTrue($ask()['is_error']);
        $this->assertSame(['text'], array_column($sender->sent, 0));
    }

    public function test_a_summary_that_could_not_be_sent_never_reaches_another_customer(): void
    {
        $sender = new class
        {
            public array $sent = [];

            public bool $refuse = true;

            public function sendText(string $subscriberId, string $text): void
            {
                if ($this->refuse) {
                    throw new \RuntimeException('ManyChat is down.');
                }
                $this->sent[] = [$subscriberId, $text];
            }
        };
        app()->instance('manychat.client', $sender);
        app(ManyChatSettings::class)->setEnabled(true);
        $service = app(Conversations::class);
        app()->instance(Conversations::class, $service); // one service for both customers, as in the every-minute job
        $this->order($this->chat(['channel' => 'manychat', 'external_id' => 'sub-1']), ['packs' => 12, 'payment_method' => 'cod']);
        $this->assertSame(1, WebOrder::count());

        $sender->refuse = false;
        $other = $this->chat(['channel' => 'manychat', 'external_id' => 'sub-2']);
        (new \ReflectionMethod($service, 'deliver'))->invoke($service, $other, 'Good news po!');
        $this->assertSame([['sub-2', 'Good news po!']], $sender->sent);
    }

    public function test_the_customer_cancels_before_the_team_confirms_but_not_after(): void
    {
        $chat = $this->chat();
        $cancel = function () use ($chat) {
            $claude = $this->fakeClaude([[['type' => 'tool_use', 'id' => 'c1', 'name' => 'cancel_order', 'input' => []]], 'Sige po.']);
            app(Conversations::class)->customerMessage($chat->fresh(), 'Cancel na lang po');
            app(Conversations::class)->answer($chat->fresh());

            return collect(end($claude->calls[1]['messages'])['content'])->firstWhere('type', 'tool_result');
        };
        $this->assertTrue($cancel()['is_error']);

        $this->order($chat, ['packs' => 12, 'payment_method' => 'cod']);
        $this->assertFalse($cancel()['is_error']);
        $this->assertSame(['cancelled', 'Cancelled by the customer in the chat.'], [WebOrder::sole()->status, WebOrder::sole()->admin_notes]);

        // A new order after that is a new one, and once confirmed only the team can cancel it.
        $this->order($chat, ['packs' => 12, 'payment_method' => 'cod']);
        $latest = WebOrder::latest('id')->first();
        $latest->update(['status' => 'confirmed']);
        $this->assertTrue($cancel()['is_error']);
        $this->assertSame('confirmed', $latest->fresh()->status);
        $this->assertSame(2, WebOrder::count());
    }

    public function test_orders_below_the_minimum_or_with_something_missing_are_not_saved(): void
    {
        $chat = $this->chat();
        $this->assertStringContainsString('minimum order is 12 packs (₱816)', $this->order($chat, ['packs' => 5, 'payment_method' => 'cod'])['content']);
        $this->assertTrue($this->order($chat, ['packs' => 5000, 'payment_method' => 'cod'])['is_error']);
        $this->assertTrue($this->order($chat, ['packs' => 12, 'payment_method' => 'utang'])['is_error']);
        $this->assertTrue($this->order($chat, ['packs' => 12])['is_error']);

        // Someone who never filled in the form is asked for the details in the chat.
        $new = $this->chat(['details' => [], 'form_submitted_at' => null]);
        $this->assertStringContainsString('contact number, complete delivery address', $this->order($new, ['packs' => 12, 'payment_method' => 'cod'])['content']);
        $this->assertSame(0, WebOrder::count());
        $this->order($new, ['packs' => 12, 'payment_method' => 'cod', 'customer_name' => 'Ana Cruz', 'phone' => '0918 111 2222', 'address' => 'Purok 1, Jimenez, Misamis Occidental']);
        $this->assertSame('Ana Cruz', WebOrder::sole()->customer_name);
    }

    public function test_the_owner_changes_the_price_and_the_minimum_in_settings(): void
    {
        $this->signIn();
        $this->putJson('/api/settings', ['messenger_order_pack_price' => 0])->assertStatus(422);
        $this->putJson('/api/settings', ['messenger_order_pack_price' => 70, 'messenger_order_min_packs' => 10])->assertOk()->assertJsonPath('messenger_order_pack_price', 70);

        $chat = $this->chat();
        $this->assertStringContainsString('₱70 per pack and the minimum is 10 packs (₱700)', BotPrompt::live(config('messenger_bot.draft'), $chat));
        $this->order($chat, ['packs' => 10, 'payment_method' => 'cod']);
        $this->assertSame('700.00', WebOrder::sole()->total);
    }

    public function test_switched_off_only_a_test_chat_can_order(): void
    {
        app(CrmSettings::class)->update(['messenger_orders' => false]);
        $this->assertStringContainsString('Taking an order', BotPrompt::live(config('messenger_bot.draft'), $this->chat()));

        $chat = $this->chat(['channel' => 'manychat', 'external_id' => 'sub-1']);
        app()->instance('manychat.client', new class
        {
            public function __call($name, $arguments) {}
        });
        app(ManyChatSettings::class)->setEnabled(true);
        $claude = $this->fakeClaude(['Opo.']);
        app(Conversations::class)->customerMessage($chat, '16 packs po');
        app(Conversations::class)->answer($chat->fresh());

        $this->assertNotContains('place_order', array_column($claude->calls[0]['tools'], 'name'));
        $this->assertStringNotContainsString('Taking an order', $claude->calls[0]['system']);
        $this->assertTrue($this->order($chat, ['packs' => 12, 'payment_method' => 'cod'])['is_error']);
        $this->assertSame(0, WebOrder::count());
    }

    public function test_an_agent_orders_only_once_the_team_made_them_a_customer(): void
    {
        $agent = $this->chat(['customer_type' => 'agent']);
        $this->assertStringNotContainsString('Taking an order', BotPrompt::live(config('messenger_bot.draft'), $agent));

        $agent->update(['store_application_id' => $this->approved()->id]);
        $this->assertStringContainsString('Taking an order', BotPrompt::live(config('messenger_bot.draft'), $agent->fresh()));
    }

    public function test_an_order_closes_the_free_trial_check_in_and_stays_closed(): void
    {
        $application = $this->approved();
        app(TrialCheckIns::class)->sync($application);
        $reminder = FollowUp::where('type', TrialCheckIns::TYPE)->sole();
        $this->assertSame('pending', $reminder->status);

        $this->order($this->chat(['store_application_id' => $application->id]), ['packs' => 12, 'payment_method' => 'cod']);

        $this->assertSame($application->store_id, WebOrder::sole()->store_id);
        $this->assertSame('cancelled', $reminder->fresh()->status);
        app(TrialCheckIns::class)->sync($application->fresh());
        $this->assertSame(1, FollowUp::count());
    }

    private function approved(): StoreApplication
    {
        $store = Store::create(['name' => 'King Store', 'category' => 'regular_sari_sari']);

        return StoreApplication::create(['source' => 'messenger', 'status' => 'approved', 'store_name' => 'King Store', 'owner_name' => 'King Mark Baco', 'address' => 'Quezon City, Metro Manila', 'store_id' => $store->id, 'reviewed_at' => now()]);
    }

    /** A fake ManyChat that keeps everything it was asked to send, in order. */
    private function fakeMessenger(bool $refuseButtons = false): object
    {
        $sender = new class
        {
            public array $sent = [];

            public bool $refuseButtons = false;

            public function sendText(string $subscriberId, string $text): void
            {
                $this->sent[] = ['text', $text];
            }

            public function sendImages(string $subscriberId, array $urls): void
            {
                $this->sent[] = ['images', $urls];
            }

            public function sendChoice(string $subscriberId, string $text, string $url, array $buttons): void
            {
                if ($this->refuseButtons) {
                    throw new \RuntimeException('ManyChat said no.');
                }
                $this->sent[] = ['buttons', $text, $url, $buttons];
            }
        };
        $sender->refuseButtons = $refuseButtons;
        app()->instance('manychat.client', $sender);
        app(ManyChatSettings::class)->setEnabled(true);
        app(CrmSettings::class)->update(['messenger_order_buttons' => true]);

        return $sender;
    }

    private function buttonsCall(string $kind, string $reply): array
    {
        return [[['type' => 'tool_use', 'id' => 't1', 'name' => 'send_order_buttons', 'input' => ['kind' => $kind]]], $reply];
    }

    public function test_the_bot_asks_how_many_packs_with_buttons_and_a_tap_is_the_customers_answer(): void
    {
        $sender = $this->fakeMessenger();
        $chat = $this->chat(['channel' => 'manychat', 'external_id' => '555001']);
        $service = app(Conversations::class);

        // The bot is told about the buttons, and has the tool for them.
        $claude = $this->fakeClaude($this->buttonsCall('packs', 'Ilang packs po? Pindutin lang sa baba, o i-type kung iba.'));
        $service->customerMessage($chat, 'Order po ako');
        $service->answer($chat->fresh());
        $this->assertContains('send_order_buttons', array_column($claude->calls[0]['tools'], 'name'));
        $this->assertStringContainsString('send_order_buttons with kind "packs"', $claude->calls[0]['system']);
        $this->assertStringContainsString('Ask one thing per message', $claude->calls[0]['system']);
        $this->assertStringContainsString('"12 packs ₱816", "24 packs ₱1,632", "36 packs ₱2,448"', collect($claude->calls[1]['messages'])->last()['content'][0]['content']);

        // One message: the bot's own words with the three buttons on it. The numbers are the owner's.
        // Right under it, the owner's line that a number can be typed too.
        $this->assertCount(2, $sender->sent);
        $this->assertSame(['text', 'Pwede i-type kung ilang packs.'], $sender->sent[1]);
        [$kind, $text, $url, $buttons] = $sender->sent[0];
        $code = $chat->fresh()->form_token;
        $this->assertSame(['buttons', 'Ilang packs po? Pindutin lang sa baba, o i-type kung iba.', config('messenger_bot.form.choice_url')], [$kind, $text, $url]);
        $this->assertSame(40, strlen($code));
        $this->assertSame([
            ['caption' => '12 packs ₱816', 'payload' => ['code' => $code, 'order' => 'packs:12']],
            ['caption' => '24 packs ₱1,632', 'payload' => ['code' => $code, 'order' => 'packs:24']],
            ['caption' => '36 packs ₱2,448', 'payload' => ['code' => $code, 'order' => 'packs:36']],
        ], $buttons);
        $this->assertSame(['12 packs ₱816', '24 packs ₱1,632', '36 packs ₱2,448'], array_column($chat->messages()->get()->last()->buttons, 'caption'));

        // A tap: nothing is sent back by ManyChat itself, the tap is the customer's message, and the bot answers it.
        $claude = $this->fakeClaude($this->buttonsCall('address', 'Ayos, 24 packs po, ₱1,632 lahat! Ipapadala po ba natin sa 12B, Mabuhay St?'));
        $this->postJson('/api/manychat/choice', ['code' => $code, 'order' => 'packs:24'])
            ->assertOk()->assertExactJson(['version' => 'v2', 'content' => ['messages' => [], 'actions' => [], 'quick_replies' => []]]);
        $service->answer($chat->fresh()); // In a test the reply may already be out; then this does nothing.
        $this->assertSame('[The customer tapped the button: 24 packs ₱1,632]', $chat->messages()->where('sender', 'customer')->get()->last()->text);
        $this->assertStringContainsString('[The customer tapped the button: 24 packs ₱1,632]', json_encode($claude->calls[0]['messages'], JSON_UNESCAPED_UNICODE));
        // The total goes out first, then the address question as its own message with the buttons.
        $this->assertCount(4, $sender->sent);
        $this->assertSame(['text', 'Ayos, 24 packs po, ₱1,632 lahat!'], $sender->sent[2]);
        $this->assertSame('Ipapadala po ba natin sa 12B, Mabuhay St?', $sender->sent[3][1]);
        $this->assertSame(['Tama ang address', 'Iba ang address'], array_column($sender->sent[3][3], 'caption'));
        $this->assertSame(['address:same', 'address:other'], array_column(array_column($sender->sent[3][3], 'payload'), 'order'));

        // ManyChat's other shape (the values inside "payload") works too. The order is saved, and that reply carries no buttons.
        $this->fakeClaude([
            [['type' => 'tool_use', 'id' => 't1', 'name' => 'send_order_buttons', 'input' => ['kind' => 'packs']], ['type' => 'tool_use', 'id' => 't2', 'name' => 'place_order', 'input' => ['packs' => 24, 'payment_method' => 'cod']]],
            'Salamat po, naka-save na ang order niyo!',
        ]);
        $this->postJson('/api/manychat/choice', ['payload' => ['code' => $code, 'order' => 'address:same']])->assertOk();
        $service->answer($chat->fresh());
        $order = WebOrder::sole();
        $this->assertSame([24, 1632.0, 'cod', 'messenger'], [$order->items[0]['quantity'], (float) $order->total, $order->payment_method, $order->source]);
        $this->assertStringStartsWith('12B, Mabuhay St', $order->address);
        $this->assertSame(['text', 'Salamat po, naka-save na ang order niyo!'], $sender->sent[4]);
        $this->assertNull($chat->messages()->where('text', 'Salamat po, naka-save na ang order niyo!')->sole()->buttons);
    }

    public function test_taps_that_are_not_ours_are_refused_and_a_double_tap_counts_once(): void
    {
        $this->fakeMessenger();
        $this->fakeClaude(['Sige po.', 'Sige po.', 'Sige po.']);
        $chat = $this->chat(['channel' => 'manychat', 'external_id' => '555002', 'form_token' => str_repeat('a', 40)]);
        $before = $chat->messages()->count();

        foreach ([['code' => str_repeat('b', 40), 'order' => 'packs:24'], ['code' => 'short', 'order' => 'packs:24'], ['code' => str_repeat('a', 40), 'order' => 'packs:0'],
            ['code' => str_repeat('a', 40), 'order' => 'packs:99999'], ['code' => str_repeat('a', 40), 'order' => 'free:1'], ['code' => str_repeat('a', 40), 'order' => ['packs:24']]] as $bad) {
            $this->postJson('/api/manychat/choice', $bad)->assertNotFound();
        }
        $this->assertSame($before, $chat->messages()->count());

        // The same button twice in a row is one answer; the code of a test chat or a text chat opens nothing here.
        $this->postJson('/api/manychat/choice', ['code' => str_repeat('a', 40), 'order' => 'packs:12'])->assertOk();
        MessengerConversation::whereKey($chat->id)->update(['answer_due_at' => null]);
        $chat->messages()->where('sender', 'bot')->where('id', '>', 0)->where('text', 'Sige po.')->delete();
        $this->postJson('/api/manychat/choice', ['code' => str_repeat('a', 40), 'order' => 'packs:12'])->assertOk();
        $this->assertSame(1, $chat->messages()->where('text', '[The customer tapped the button: 12 packs ₱816]')->count());
        $test = $this->chat(['form_token' => str_repeat('c', 40)]);
        $this->postJson('/api/manychat/choice', ['code' => str_repeat('c', 40), 'order' => 'packs:12'])->assertNotFound();
        $this->assertSame(0, $test->messages()->count());

        // While the bot is paused the tap is still kept for the team, and nobody is answered by the bot.
        $chat->update(['bot_paused' => true]);
        $this->postJson('/api/manychat/choice', ['code' => str_repeat('a', 40), 'order' => 'address:other'])->assertOk();
        $this->assertSame('[The customer tapped the button: Iba ang address]', $chat->messages()->get()->last()->text);
        $this->assertNull($chat->fresh()->answer_due_at);
    }

    public function test_buttons_follow_a_long_reply_and_a_reply_still_goes_out_when_manychat_refuses_them(): void
    {
        $sender = $this->fakeMessenger();
        $chat = $this->chat(['channel' => 'manychat', 'external_id' => '555003']);
        $service = app(Conversations::class);

        // Messenger puts buttons on at most 640 characters: a longer reply goes first, the buttons after it.
        $long = str_repeat('Masarap po ang kape namin. ', 30);
        $this->fakeClaude($this->buttonsCall('packs', $long));
        $service->customerMessage($chat, 'Kwento ka muna, tapos order ako');
        $service->answer($chat->fresh());
        $this->assertSame(['text', trim($long)], $sender->sent[0]);
        $this->assertSame(['buttons', config('messenger_bot.order_buttons_text')], array_slice($sender->sent[1], 0, 2));
        $this->assertCount(3, $sender->sent[1][3]);

        // ManyChat refuses buttons: the customer still gets the bot's words, once, and nobody is called in.
        $sender = $this->fakeMessenger(true);
        $this->fakeClaude($this->buttonsCall('packs', 'Ilang packs po?'));
        $service->customerMessage($chat->fresh(), 'Order ulit');
        $service->answer($chat->fresh());
        $this->assertSame([['text', 'Ilang packs po?']], $sender->sent);
        $this->assertFalse((bool) $chat->fresh()->needs_human);

        // With no address saved there is nothing to confirm by button: the bot is told to ask for it.
        $sender = $this->fakeMessenger();
        $chat->update(['details' => ['store_name' => 'King Store', 'owner_name' => 'King Mark Baco', 'phone' => '09170000000']]);
        $claude = $this->fakeClaude($this->buttonsCall('address', 'Saan po namin ipapadala? Paki-type po ang kumpletong address.'));
        $service->customerMessage($chat->fresh(), '12 packs po');
        $service->answer($chat->fresh());
        $result = collect($claude->calls[1]['messages'])->last()['content'][0];
        $this->assertTrue($result['is_error']);
        $this->assertStringContainsString('no delivery address is saved', $result['content']);
        $this->assertSame([['text', 'Saan po namin ipapadala? Paki-type po ang kumpletong address.']], $sender->sent);
    }

    public function test_order_buttons_follow_the_owners_price_and_stay_out_of_text_messages_and_closed_chats(): void
    {
        $orders = app(ChatOrders::class);
        $chat = $this->chat();

        // The numbers on the buttons are the owner's minimum and price, whatever they are set to.
        app(CrmSettings::class)->update(['messenger_order_pack_price' => 75, 'messenger_order_min_packs' => 10]);
        $this->assertSame(['10 packs ₱750', '20 packs ₱1,500', '30 packs ₱2,250'], array_column($orders->buttons($chat, 'packs'), 'caption'));
        $this->assertSame('24 packs ₱1,800', $orders->tapCaption('packs:24'));
        // Messenger shows 20 characters on a button.
        app(CrmSettings::class)->update(['messenger_order_pack_price' => 99999, 'messenger_order_min_packs' => 500]);
        foreach ($orders->buttons($chat, 'packs') as $button) {
            $this->assertLessThanOrEqual(20, mb_strlen($button['caption']));
        }
        app(CrmSettings::class)->update(['messenger_order_pack_price' => 68, 'messenger_order_min_packs' => 12]);

        // A text message carries no buttons: the bot has no such tool there and is not told about them.
        $sms = $this->chat(['channel' => 'sms', 'external_id' => '+639170000000']);
        $this->assertStringNotContainsString('send_order_buttons', BotPrompt::sms([], $sms));
        $this->assertStringContainsString('send_order_buttons', BotPrompt::live([], $chat, false));

        // The owner's switch is off: a real chat has no buttons, and the bot is neither told about them nor given the tool.
        // A test chat has them all the same, so the owner can try them first.
        app(ManyChatSettings::class)->setEnabled(true);
        $real = $this->chat(['channel' => 'manychat', 'external_id' => '555004']);
        $this->assertFalse($orders->buttonsFor($real));
        $this->assertTrue($orders->buttonsFor($chat));
        $this->assertStringNotContainsString('send_order_buttons', BotPrompt::live([], $real, false));
        $claude = $this->fakeClaude(['Ilang packs po?']);
        app()->instance('manychat.client', new class
        {
            public function sendText(string $subscriberId, string $text): void {}
        });
        app(Conversations::class)->customerMessage($real, 'Order po');
        app(Conversations::class)->answer($real->fresh());
        $this->assertContains('place_order', array_column($claude->calls[0]['tools'], 'name'));
        $this->assertNotContains('send_order_buttons', array_column($claude->calls[0]['tools'], 'name'));
        app(CrmSettings::class)->update(['messenger_order_buttons' => true]);
        $this->assertTrue($orders->buttonsFor($real));
        $this->assertStringContainsString('send_order_buttons', BotPrompt::live([], $real, false));

        // Orders switched off: no buttons for a real chat either way.
        app(CrmSettings::class)->update(['messenger_orders' => false]);
        $this->assertStringNotContainsString('send_order_buttons', BotPrompt::live([], $real, false));
        $this->assertNotContains('send_order_buttons', array_column(Conversations::tools(true, true, false), 'name'));
        $this->expectException(\RuntimeException::class);
        $orders->buttons($real, 'packs');
    }

    public function test_the_owner_can_tap_order_buttons_in_a_test_chat(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'super_admin']), 'sanctum');
        $chat = $this->chat();
        $this->fakeClaude($this->buttonsCall('packs', 'Ilang packs po?'));
        app(Conversations::class)->customerMessage($chat, 'Order po');
        app(Conversations::class)->answer($chat->fresh());

        $shown = $this->getJson("/api/conversations/{$chat->id}")->assertOk()->json('messages');
        $this->assertSame(['packs:12', 'packs:24', 'packs:36'], array_column(end($shown)['buttons'], 'value'));

        $this->postJson("/api/conversations/{$chat->id}/choose", ['order_button' => 'packs:36'])->assertOk()
            ->assertJsonPath('messages.'.count($shown).'.text', '[The customer tapped the button: 36 packs ₱2,448]');
        $this->assertNotNull($chat->fresh()->answer_due_at);
        $this->postJson("/api/conversations/{$chat->id}/choose", ['order_button' => 'nonsense'])->assertStatus(422);
        $this->postJson("/api/conversations/{$chat->id}/choose", [])->assertStatus(422);

        // The buttons of a real chat cannot be tapped from the CRM: only the customer taps those.
        $real = $this->chat(['channel' => 'manychat', 'external_id' => '555005']);
        $this->postJson("/api/conversations/{$real->id}/choose", ['order_button' => 'packs:12'])->assertStatus(422);
    }

    public function test_the_address_question_goes_out_as_its_own_message_with_the_buttons_on_it(): void
    {
        $total = 'Sige po, 50 packs, ₱3,400 lahat, libre ang shipping at COD!';
        $question = 'Sa 12B, Mabuhay St pa rin po ba ipapadala? I-tap lang po sa baba 😊';
        $sender = $this->fakeMessenger();
        $chat = $this->chat(['channel' => 'manychat', 'external_id' => '555006']);
        $service = app(Conversations::class);

        $claude = $this->fakeClaude($this->buttonsCall('address', "{$total}\n\n{$question}"));
        $service->customerMessage($chat, '50 pcs');
        $service->answer($chat->fresh());
        $this->assertStringContainsString('Write two paragraphs', collect($claude->calls[1]['messages'])->last()['content'][0]['content']);
        $this->assertSame(['text', $total], $sender->sent[0]);
        $this->assertSame(['buttons', $question], array_slice($sender->sent[1], 0, 2));
        $this->assertSame(['Tama ang address', 'Iba ang address'], array_column($sender->sent[1][3], 'caption'));
        $this->assertCount(2, $sender->sent);
        // The team sees it as the one reply it is.
        $this->assertSame("{$total}\n\n{$question}", $chat->messages()->get()->last()->text);

        // ManyChat refuses the buttons: both parts still arrive, each once.
        $sender = $this->fakeMessenger(true);
        $this->fakeClaude($this->buttonsCall('address', "{$total}\n\n{$question}"));
        $service->customerMessage($chat->fresh(), '50 pcs po ulit');
        $service->answer($chat->fresh());
        $this->assertSame([['text', $total], ['text', $question]], $sender->sent);
    }

    public function test_the_address_question_is_cut_off_even_when_the_bot_writes_one_paragraph(): void
    {
        $sender = $this->fakeMessenger();
        $chat = $this->chat(['channel' => 'manychat', 'external_id' => '555007']);
        $service = app(Conversations::class);
        $send = function (string $reply, string $kind = 'address') use ($service, $chat, $sender): array {
            $sender->sent = [];
            $this->fakeClaude($this->buttonsCall($kind, $reply));
            $service->customerMessage($chat->fresh(), '50 pcs');
            $service->answer($chat->fresh());

            return array_column($sender->sent, 1);
        };

        // The reply of 2026-12-18, word for word.
        $total = 'Sige po, 50 packs, ₱3,400 lahat, libre ang shipping at COD, kaya pagdating na kayo magbabayad!';
        $question = 'Sa 12B, Mabuhay St, Brgy. Central, Quezon City, Metro Manila (Landmark: Sari) pa rin po ba ipapadala? I-tap lang po sa baba 😊';
        $this->assertSame([$total, $question], $send("{$total} {$question}"));
        $this->assertSame('buttons', $sender->sent[1][0]);

        // The address written a little differently, and an emoji at the end of the first sentence.
        $this->assertSame(['Ayos! 12 packs po, ₱816 lahat. 😊', 'Ipapadala po ba natin sa 12B Mabuhay St, Brgy. Central?'], $send('Ayos! 12 packs po, ₱816 lahat. 😊 Ipapadala po ba natin sa 12B Mabuhay St, Brgy. Central?'));

        // Nothing before the question, or the address is not there as saved: one message, as written.
        $this->assertSame([$question], $send($question));
        $this->assertSame(['Sige po! Sa dati pa rin po ba ipapadala?'], $send('Sige po! Sa dati pa rin po ba ipapadala?'));
        // The question about the packs stays one message.
        $this->assertSame(['Sige po! Ilang packs po?', 'Pwede i-type kung ilang packs.'], $send('Sige po! Ilang packs po?', 'packs'));
    }
}
