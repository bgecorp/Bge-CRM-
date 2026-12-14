<?php

namespace Tests\Feature;

use App\Models\MessengerConversation;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\User;
use App\Services\CrmSettings;
use App\Services\MessengerBot\Conversations;
use App\Services\MessengerBot\StoreApplications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Settings > Automatic approval: the AI check approves the applications it finds nothing wrong with. */
class AutoApprovalTest extends TestCase
{
    use RefreshDatabase;

    private const IMG = ['media_type' => 'image/jpeg', 'data' => 'ZmFrZS1pbWFnZS1ieXRlcw=='];

    private const CLEAN = [
        'store_type' => 'mini_grocery', 'confidence' => 'high', 'reason' => 'Walk-in store with aisles.', 'photo_concerns' => [],
        'permit' => ['readable' => true, 'business_name' => 'Aling Nena Store', 'expired' => true, 'concerns' => []],
        'needs_review' => false, 'summary' => 'Looks like a mini-grocery.',
    ];

    private int $subscriber = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function switchOn(int $limit = 20): void
    {
        app(CrmSettings::class)->update(['applications_auto_approve' => true, 'applications_auto_approve_daily_limit' => $limit]);
    }

    /** A chat whose application is waiting for its photo check. */
    private function applied(string $phone = '0917 123 4567', bool $permit = true, string $channel = 'manychat'): StoreApplication
    {
        $chat = app(Conversations::class)->start($channel, $channel === 'manychat' ? (string) ++$this->subscriber : null, 'Nena Cruz');
        $application = app(StoreApplications::class)->create([
            'store_name' => 'Aling Nena Store', 'owner_name' => 'Nena Cruz', 'phone' => $phone, 'address' => 'Purok 2, Kauswagan',
            'stated_category' => 'small_sari_sari', 'external_id' => "conversation:{$chat->id}",
        ], [self::IMG], $permit ? self::IMG : null, 'messenger');
        $chat->update(['store_application_id' => $application->id]);

        return $application;
    }

    private function check(array $answer = self::CLEAN): void
    {
        $fake = new class
        {
            public string $answer = '';

            public function send(string $system, array $tools, array $messages, array $options = []): array
            {
                return ['content' => [['type' => 'text', 'text' => $this->answer]], 'stop_reason' => 'end_turn'];
            }
        };
        $fake->answer = json_encode($answer);
        app()->instance('messenger_bot.client', $fake);
        app(Conversations::class)->runPendingChecks();
    }

    private function chatOf(StoreApplication $application): MessengerConversation
    {
        return MessengerConversation::where('store_application_id', $application->id)->firstOrFail();
    }

    public function test_it_is_off_until_the_owner_switches_it_on(): void
    {
        $application = $this->applied();
        $this->check();

        $application->refresh();
        $this->assertSame('new', $application->status);
        $this->assertFalse($application->check['needs_review']);
        $this->assertSame(0, Store::count());
        $this->assertFalse($this->chatOf($application)->needs_human);
    }

    public function test_a_clean_application_is_approved_with_the_store_type_the_check_chose(): void
    {
        $this->switchOn();
        $application = $this->applied();
        $this->check();

        $application->refresh();
        $this->assertSame(['approved', 'mini_grocery', true, null], [$application->status, $application->category, $application->auto_approved, $application->reviewed_by]);
        $this->assertTrue($application->reviewed_at->equalTo(now()));
        $this->assertStringStartsWith('Approved automatically: the AI check found nothing to review.', $application->review_notes);

        // The customer exists as a prospect, like after a person's approval.
        $store = Store::sole();
        $this->assertSame(['Aling Nena Store', 'prospect', 'mini_grocery', '0917 123 4567'], [$store->name, $store->status, $store->category, $store->phone]);
        $this->assertSame($store->id, $application->store_id);

        // Nobody approved it by hand, so the chat tells the team what is left to do.
        $chat = $this->chatOf($application);
        $this->assertTrue($chat->needs_human);
        $this->assertSame('Approved automatically by the AI check. Message the customer that they are approved and send the free packs.', $chat->human_reason);

        // The Applications page can tell it from a person's approval.
        $this->signIn();
        $this->getJson("/api/applications/{$application->id}")->assertOk()->assertJsonPath('auto_approved', true)->assertJsonPath('reviewer', null);
        $this->assertSame(0, app(Conversations::class)->runPendingChecks());
    }

    public function test_anything_the_check_is_unsure_about_waits_for_a_person(): void
    {
        $this->switchOn();
        $unsure = $this->applied('0917 000 0001');
        $this->check(['confidence' => 'medium'] + self::CLEAN);
        $concern = $this->applied('0917 000 0002');
        $this->check(['photo_concerns' => ['The photo looks like a screenshot.']] + self::CLEAN);
        $noPermit = $this->applied('0917 000 0003', permit: false);
        $this->check();
        $badPermit = $this->applied('0917 000 0004');
        $this->check(['permit' => ['readable' => true, 'concerns' => ['The business name does not fit the store.']]] + self::CLEAN);

        foreach ([$unsure, $concern, $noPermit, $badPermit] as $application) {
            $application->refresh();
            $this->assertSame('new', $application->status);
            $this->assertTrue($application->check['needs_review']);
            $this->assertArrayNotHasKey('auto_hold', $application->check);
        }
        $this->assertSame(0, Store::count());
    }

    public function test_a_mobile_number_we_already_know_waits_for_a_person(): void
    {
        $this->switchOn();
        Store::create(['name' => 'Nena Sari-Sari', 'phone' => '+63 917 123 4567', 'category' => 'small_sari_sari', 'status' => 'active']);
        $known = $this->applied('0917-123-4567');
        $this->check();
        $known->refresh();
        $this->assertSame('new', $known->status);
        $this->assertSame('Same mobile number as the customer "Nena Sari-Sari".', $known->check['auto_hold']);

        // The same number on an application the team rejected earlier.
        $rejected = $this->applied('0918 555 0000');
        app(StoreApplications::class)->reject($rejected, 'Not a store.', User::factory()->create()->id);
        $again = $this->applied('0918 555 0000');
        $this->check();
        $this->assertSame('new', $again->refresh()->status);
        $this->assertSame("Same mobile number as application #{$rejected->id} (Aling Nena Store), which the team rejected.", $again->check['auto_hold']);

        // No number to compare.
        $none = $this->applied('');
        $this->check();
        $this->assertSame('There is no complete mobile number to compare with earlier customers.', $none->refresh()->check['auto_hold']);
        $this->assertSame(1, Store::count());

        // The team sees the reason on the application.
        $this->signIn();
        $this->getJson("/api/applications/{$known->id}")->assertOk()->assertJsonPath('check.auto_hold', 'Same mobile number as the customer "Nena Sari-Sari".');
    }

    public function test_no_more_than_the_daily_limit_is_approved_in_one_day(): void
    {
        $this->switchOn(1);
        $first = $this->applied('0917 000 0001');
        $this->check();
        $second = $this->applied('0917 000 0002');
        $this->check();

        $this->assertSame('approved', $first->refresh()->status);
        $this->assertSame('new', $second->refresh()->status);
        $this->assertSame("Today's limit of 1 automatic approvals is reached.", $second->check['auto_hold']);

        // A new day (Manila time) starts a new count.
        Carbon::setTestNow(Carbon::parse('2026-12-15 00:05:00', 'Asia/Manila'));
        $third = $this->applied('0917 000 0003');
        $this->check();
        $this->assertSame('approved', $third->refresh()->status);
    }

    public function test_a_test_chat_is_never_approved_this_way(): void
    {
        $this->switchOn();
        $application = $this->applied(channel: 'test');
        $this->check();

        $this->assertSame('new', $application->refresh()->status);
        $this->assertSame(0, Store::count());
    }

    public function test_the_owner_switches_it_in_settings(): void
    {
        $this->signIn();
        $this->getJson('/api/settings')->assertOk()->assertJsonPath('applications_auto_approve', false)->assertJsonPath('applications_auto_approve_daily_limit', 20);
        $this->putJson('/api/settings', ['applications_auto_approve' => true, 'applications_auto_approve_daily_limit' => 5])->assertOk()
            ->assertJsonPath('applications_auto_approve', true)->assertJsonPath('applications_auto_approve_daily_limit', 5);
        $this->putJson('/api/settings', ['applications_auto_approve_daily_limit' => 0])->assertStatus(422);

        $this->signIn(User::REPRESENTATIVE);
        $this->putJson('/api/settings', ['applications_auto_approve' => false])->assertStatus(403);
    }
}
