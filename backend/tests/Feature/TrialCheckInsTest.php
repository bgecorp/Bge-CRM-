<?php

namespace Tests\Feature;

use App\Models\FollowUp;
use App\Models\MessengerConversation;
use App\Models\Order;
use App\Models\Product;
use App\Models\StoreApplication;
use App\Models\User;
use App\Services\MessengerBot\BotPrompt;
use App\Services\MessengerBot\ManyChatSettings;
use App\Services\TrialCheckIns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The reminder to ask, some days after the form, how the free packs are selling. */
class TrialCheckInsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00', 'Asia/Manila'));
        $this->admin = User::factory()->create(['role' => 'super_admin']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** An application from a Messenger chat whose form was filled in now, in the given province. */
    private function application(string $provinceCode, string $address, ?string $customerType = 'sari_sari'): StoreApplication
    {
        $application = StoreApplication::create(['source' => 'messenger', 'status' => 'new', 'store_name' => 'Aling Nena Store', 'owner_name' => 'Nena Cruz', 'phone' => '09171234567', 'address' => $address]);
        MessengerConversation::create([
            'channel' => 'manychat', 'external_id' => 'sub-'.$application->id, 'customer_name' => 'Nena Cruz', 'customer_type' => $customerType,
            'details' => ['store_name' => 'Aling Nena Store', 'province_code' => $provinceCode], 'form_submitted_at' => now(), 'last_customer_at' => now(),
            'store_application_id' => $application->id,
        ]);

        return $application;
    }

    private function approve(StoreApplication $application): StoreApplication
    {
        $this->actingAs($this->admin)->postJson("/api/applications/{$application->id}/decide", ['decision' => 'approve', 'category' => 'regular_sari_sari'])->assertOk();

        return $application->refresh();
    }

    public function test_every_island_is_checked_after_6_days_and_visayas_and_mindanao_have_their_own_setting(): void
    {
        $luzon = $this->approve($this->application('035400000', 'Purok 1, San Jose, Pampanga'));
        $visayas = $this->approve($this->application('072200000', 'Lahug, Cebu City, Cebu'));
        $mindanao = $this->approve($this->application('112400000', 'Toril, Davao City, Davao del Sur'));

        $due = fn (StoreApplication $a) => FollowUp::where('store_id', $a->store_id)->where('type', 'trial_check_in')->sole();
        $this->assertSame('2026-12-20', $due($luzon)->due_date->toDateString());
        $this->assertSame('2026-12-20', $due($visayas)->due_date->toDateString());
        $this->assertSame('2026-12-20', $due($mindanao)->due_date->toDateString());
        $this->assertStringContainsString('Luzon: 6 days after the form of Dec 14', $due($luzon)->reason);
        $this->assertStringContainsString('Mindanao: 6 days after the form of Dec 14', $due($mindanao)->reason);
        $this->assertStringContainsString('order at least 12 packs, free shipping', $due($mindanao)->reason);
        $this->assertSame('pending', $due($luzon)->status);

        // Visayas and Mindanao can be given more time without moving Luzon.
        $this->actingAs($this->admin)->putJson('/api/settings', ['trial_check_in_days_vismin' => 10])->assertOk();
        $this->assertSame('2026-12-20', $due($luzon)->due_date->toDateString());
        $this->assertSame('2026-12-24', $due($visayas)->due_date->toDateString());
        $this->assertSame('2026-12-24', $due($mindanao)->due_date->toDateString());
        $this->assertStringContainsString('Visayas: 10 days after the form of Dec 14', $due($visayas)->reason);
    }

    public function test_a_typed_address_is_read_for_its_province_and_an_unknown_one_uses_the_visayas_and_mindanao_days(): void
    {
        $checkIns = app(TrialCheckIns::class);
        $make = fn (string $address) => StoreApplication::create(['source' => 'manual', 'status' => 'new', 'store_name' => 'Tindahan', 'owner_name' => 'Ana', 'address' => $address]);

        $this->assertSame('luzon', $checkIns->island($make('12 Rizal St, Quezon City, Metro Manila')));
        $this->assertSame('visayas', $checkIns->island($make('Brgy. Mabini, Iloilo City, Iloilo')));
        // "Davao del Sur", not the shorter names inside it.
        $this->assertSame('mindanao', $checkIns->island($make('Digos, Davao del Sur')));
        $this->assertNull($checkIns->island($make('Purok 2, Kauswagan')));

        $unknown = $this->approve($make('Purok 2, Kauswagan'));
        $this->assertSame('2026-12-20', FollowUp::where('store_id', $unknown->store_id)->sole()->due_date->toDateString());
    }

    public function test_changing_the_days_in_settings_moves_open_reminders_only(): void
    {
        $open = $this->approve($this->application('035400000', 'San Jose, Pampanga'));
        $closed = $this->approve($this->application('035400000', 'Angeles, Pampanga'));
        FollowUp::where('store_id', $closed->store_id)->update(['status' => 'completed', 'completed_at' => now()]);

        $this->actingAs($this->admin)->putJson('/api/settings', ['trial_check_in_days_luzon' => 5])->assertOk()->assertJsonPath('trial_check_in_days_luzon', 5);

        $this->assertSame('2026-12-19', FollowUp::where('store_id', $open->store_id)->sole()->due_date->toDateString());
        // The one a person closed keeps its date and is not made again.
        $this->assertSame('2026-12-20', FollowUp::where('store_id', $closed->store_id)->sole()->due_date->toDateString());
        $this->assertSame(2, FollowUp::count());
    }

    public function test_the_hourly_job_adds_the_ones_approved_before_and_never_doubles(): void
    {
        $application = $this->approve($this->application('035400000', 'San Jose, Pampanga'));
        FollowUp::query()->delete();

        $this->artisan('crm:trial-check-ins')->assertSuccessful();
        $this->artisan('crm:trial-check-ins')->assertSuccessful();
        $this->assertSame(1, FollowUp::where('store_id', $application->store_id)->count());

        // A form filled in long ago gets no new reminder.
        FollowUp::query()->delete();
        MessengerConversation::where('store_application_id', $application->id)->update(['form_submitted_at' => now()->subDays(30)]);
        $this->artisan('crm:trial-check-ins')->assertSuccessful();
        $this->assertSame(0, FollowUp::count());
    }

    public function test_rejected_applications_get_none_and_a_chat_tagged_agent_still_gets_one(): void
    {
        $rejected = $this->application('035400000', 'Angeles, Pampanga');
        $this->actingAs($this->admin)->postJson("/api/applications/{$rejected->id}/decide", ['decision' => 'reject'])->assertOk();
        app(TrialCheckIns::class)->syncRecent();
        $this->assertSame(0, FollowUp::count());

        // The store form was filled in and approved; the chat's "agent" tag does not take the reminder away.
        $tagged = $this->approve($this->application('035400000', 'San Jose, Pampanga', 'agent'));
        $this->assertSame(1, FollowUp::where('store_id', $tagged->store_id)->where('type', 'trial_check_in')->count());
    }

    public function test_the_follow_ups_page_says_until_when_a_person_may_message(): void
    {
        $application = $this->approve($this->application('035400000', 'San Jose, Pampanga'));

        app(ManyChatSettings::class)->setPage('123456789012345', 'Free Sample LongLife Corn Coffee');
        $response = $this->actingAs($this->admin)->getJson('/api/follow-ups?bucket=upcoming')->assertOk()
            ->assertJsonPath('inbox_url', 'https://business.facebook.com/latest/inbox/all?asset_id=123456789012345');
        $item = $response->json('items.0');
        $this->assertSame('Nena Cruz', $item['messenger_name']);
        $this->assertSame('trial_check_in', $item['type']);
        $this->assertSame($application->store_id, $item['store']['id']);
        // 7 days after the customer's last message.
        $this->assertTrue(Carbon::parse($item['messenger_reply_until'])->equalTo(now()->addDays(7)));
    }

    public function test_an_order_before_the_day_closes_it_and_the_bot_stays_quiet(): void
    {
        $application = $this->approve($this->application('035400000', 'San Jose, Pampanga'));
        $product = Product::create(['name' => 'LongLife Corn Coffee', 'price' => 68]);
        $checkIn = fn () => FollowUp::where('store_id', $application->store_id)->where('type', 'trial_check_in')->sole();

        // The free packs themselves, recorded at no charge, are not an order.
        $this->actingAs($this->admin)->postJson("/api/stores/{$application->store_id}/orders", ['product_id' => $product->id, 'delivered_at' => now()->toDateString(), 'quantity' => 8, 'unit_price' => 0])->assertCreated();
        $this->assertSame('pending', $checkIn()->status);

        // Day 4: the customer orders 12 packs.
        Carbon::setTestNow(now()->addDays(4));
        $this->actingAs($this->admin)->postJson("/api/stores/{$application->store_id}/orders", ['product_id' => $product->id, 'delivered_at' => now()->toDateString(), 'quantity' => 12])->assertCreated();
        $this->assertSame('cancelled', $checkIn()->status);
        $this->assertStringContainsString('the customer already ordered (Dec 18)', $checkIn()->outcome_notes);

        // Day 8: nothing is due, the hourly job does not bring it back, and the bot does not ask.
        Carbon::setTestNow(now()->addDays(4));
        $this->artisan('crm:trial-check-ins')->assertSuccessful();
        $this->assertSame(1, FollowUp::where('store_id', $application->store_id)->where('type', 'trial_check_in')->count());
        $this->assertSame(0, FollowUp::where('type', 'trial_check_in')->where('status', 'pending')->count());
        $conversation = MessengerConversation::where('store_application_id', $application->id)->sole();
        $this->assertStringNotContainsString('Free-trial check-in', BotPrompt::state($conversation));
    }

    public function test_an_application_approved_after_the_customer_ordered_gets_none(): void
    {
        $application = $this->approve($this->application('035400000', 'San Jose, Pampanga'));
        FollowUp::query()->delete();
        $product = Product::create(['name' => 'LongLife Corn Coffee', 'price' => 68]);
        Order::create(['store_id' => $application->store_id, 'product_id' => $product->id, 'delivered_at' => now()->toDateString(), 'quantity' => 12, 'unit_price' => 68, 'amount' => 816]);

        $this->artisan('crm:trial-check-ins')->assertSuccessful();
        $this->assertSame(0, FollowUp::where('type', 'trial_check_in')->count());
    }

    public function test_a_message_sent_in_business_suite_is_pasted_into_the_chat_without_being_sent(): void
    {
        Http::fake();
        $application = $this->approve($this->application('035400000', 'San Jose, Pampanga'));
        $followUp = FollowUp::where('store_id', $application->store_id)->sole();
        $conversation = MessengerConversation::where('store_application_id', $application->id)->sole();

        $this->actingAs($this->admin)->postJson("/api/follow-ups/{$followUp->id}/sent-message", ['text' => ' Kumusta po ang benta ng free packs? '])
            ->assertOk()->assertJsonPath('saved', true);

        $message = $conversation->messages()->get()->last();
        $this->assertSame('staff', $message->sender);
        $this->assertSame('Kumusta po ang benta ng free packs?', $message->text);
        // Saved only: nothing goes out to ManyChat or to the customer.
        Http::assertNothingSent();
        // The bot now knows a person is in this chat, and the page shows when it was saved.
        $this->assertNotNull($conversation->fresh()->last_staff_at);
        $item = $this->actingAs($this->admin)->getJson('/api/follow-ups?bucket=upcoming')->json('items.0');
        $this->assertNotNull($item['messenger_staff_at']);

        $this->actingAs($this->admin)->postJson("/api/follow-ups/{$followUp->id}/sent-message", ['text' => ''])->assertStatus(422);
    }

    public function test_pasting_is_refused_when_no_messenger_chat_is_linked(): void
    {
        $application = StoreApplication::create(['source' => 'manual', 'status' => 'new', 'store_name' => 'Tindahan', 'owner_name' => 'Ana', 'address' => 'Digos, Davao del Sur']);
        $this->approve($application);
        $followUp = FollowUp::where('store_id', $application->refresh()->store_id)->sole();

        $this->actingAs($this->admin)->postJson("/api/follow-ups/{$followUp->id}/sent-message", ['text' => 'Kumusta po?'])->assertStatus(422);
    }

    public function test_the_reminder_carries_a_ready_message_in_the_owners_wording(): void
    {
        $this->approve($this->application('035400000', 'San Jose, Pampanga'));

        $ready = fn () => $this->actingAs($this->admin)->getJson('/api/follow-ups?bucket=upcoming')->json('items.0.ready_message');
        $this->assertStringContainsString('free packs ng LongLife Corn Coffee sa Aling Nena Store?', $ready());
        $this->assertStringContainsString('12 packs pataas, free shipping', $ready());

        $this->actingAs($this->admin)->putJson('/api/settings', ['trial_check_in_message' => 'Hi {name}! Kumusta po ang benta sa {store}?'])->assertOk();
        $this->assertSame('Hi Nena Cruz! Kumusta po ang benta sa Aling Nena Store?', $ready());

        // A missing name leaves no gap, and an empty message is refused.
        $this->assertSame("Hi! Kumusta po ang benta sa tindahan n'yo?", app(TrialCheckIns::class)->readyMessage(null, null));
        $this->actingAs($this->admin)->putJson('/api/settings', ['trial_check_in_message' => ''])->assertStatus(422);
    }

    public function test_the_bot_raises_it_when_the_customer_writes_on_or_after_the_day(): void
    {
        $application = $this->approve($this->application('035400000', 'San Jose, Pampanga'));
        $conversation = MessengerConversation::where('store_application_id', $application->id)->sole();

        $this->assertStringNotContainsString('Free-trial check-in', BotPrompt::state($conversation));

        Carbon::setTestNow(now()->addDays(8));
        $state = BotPrompt::state($conversation->fresh());
        $this->assertStringContainsString('Free-trial check-in: this customer filled in the form 8 days ago', $state);
        $this->assertStringContainsString('order at least 12 packs with free shipping', $state);

        // Once a person has closed the reminder, the bot stops raising it.
        FollowUp::where('store_id', $application->store_id)->update(['status' => 'completed']);
        $this->assertStringNotContainsString('Free-trial check-in', BotPrompt::state($conversation->fresh()));
    }
}
