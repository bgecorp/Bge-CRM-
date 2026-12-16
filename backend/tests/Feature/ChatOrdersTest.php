<?php

namespace Tests\Feature;

use App\Models\FollowUp;
use App\Models\MessengerConversation;
use App\Models\Store;
use App\Models\StoreApplication;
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
}
