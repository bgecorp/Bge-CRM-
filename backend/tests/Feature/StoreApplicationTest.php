<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StoreApplicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function body(array $overrides = []): array
    {
        $img = ['media_type' => 'image/jpeg', 'data' => base64_encode('fake-image-bytes')];

        return array_merge([
            'store_name' => 'Aling Nena Store', 'owner_name' => 'Nena Cruz', 'phone' => '0917 123 4567',
            'address' => 'Purok 2, Kauswagan, Cagayan de Oro', 'store_photos' => [$img, $img], 'permit' => $img,
        ], $overrides);
    }

    private function fakeClaude(array $answer): object
    {
        $fake = new class
        {
            public array $calls = [];

            public string $answer = '';

            public function send(string $system, array $tools, array $messages, array $options = []): array
            {
                $this->calls[] = compact('system', 'messages');

                return ['content' => [['type' => 'text', 'text' => $this->answer]], 'stop_reason' => 'end_turn'];
            }
        };
        $fake->answer = json_encode($answer);
        app()->instance('messenger_bot.client', $fake);

        return $fake;
    }

    public function test_an_application_is_saved_with_its_pictures_kept_private(): void
    {
        $this->signIn();

        $res = $this->postJson('/api/applications', $this->body())->assertCreated()
            ->assertJsonPath('status', 'new')->assertJsonPath('source', 'manual')->assertJsonCount(3, 'files')
            ->assertJsonMissingPath('files.0.path');

        $app = StoreApplication::sole();
        $this->assertCount(3, Storage::disk('local')->allFiles("applications/{$app->id}"));

        $fileId = $res->json('files.0.id');
        $this->get("/api/applications/{$app->id}/files/{$fileId}")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame('fake-image-bytes', $this->get("/api/applications/{$app->id}/files/{$fileId}")->getContent());

        $this->getJson('/api/applications?status=new')->assertOk()->assertJsonPath('counts.new', 1)->assertJsonCount(1, 'applications');
    }

    public function test_the_check_is_stored_and_a_failed_check_is_reported(): void
    {
        $this->signIn();
        $id = $this->postJson('/api/applications', $this->body())->json('id');

        $fake = $this->fakeClaude(['store_type' => 'mini_grocery', 'confidence' => 'high', 'reason' => 'Walk-in, aisles.', 'needs_review' => false,
            'permit' => ['readable' => true, 'business_name' => 'Aling Nena Store', 'expired' => true, 'concerns' => []]]);
        $this->postJson("/api/applications/{$id}/check")->assertOk()
            ->assertJsonPath('check.store_type', 'mini_grocery')->assertJsonPath('check.permit.expired', true)->assertJsonPath('check_error', null);
        $images = array_filter($fake->calls[0]['messages'][0]['content'], fn ($b) => $b['type'] === 'image');
        $this->assertCount(3, $images);

        $bad = $this->fakeClaude([]);
        $bad->answer = 'I cannot tell.';
        $this->postJson("/api/applications/{$id}/check")->assertOk()
            ->assertJsonPath('check.store_type', 'mini_grocery')   // the earlier result is kept
            ->assertJsonPath('check_error', 'Claude’s answer could not be read. Try again.');
    }

    public function test_approving_creates_a_prospect_customer_once(): void
    {
        $admin = $this->signIn();
        $id = $this->postJson('/api/applications', $this->body(['messenger_url' => 'https://business.facebook.com/latest/inbox/x']))->json('id');

        $this->postJson("/api/applications/{$id}/decide", ['decision' => 'approve'])->assertStatus(422)->assertJsonValidationErrors('category');
        $this->postJson("/api/applications/{$id}/decide", ['decision' => 'approve', 'category' => 'supermarket'])->assertStatus(422);

        $this->postJson("/api/applications/{$id}/decide", ['decision' => 'approve', 'category' => 'regular_sari_sari', 'review_notes' => 'Called owner'])
            ->assertOk()->assertJsonPath('status', 'approved')->assertJsonPath('reviewer.id', $admin->id)->assertJsonPath('store.name', 'Aling Nena Store');

        $store = Store::sole();
        $this->assertSame(['prospect', 'regular_sari_sari', 'Nena Cruz', '0917 123 4567'], [$store->status, $store->category, $store->contact_person, $store->phone]);
        $this->assertSame('https://business.facebook.com/latest/inbox/x', $store->messenger_url);

        $this->postJson("/api/applications/{$id}/decide", ['decision' => 'approve', 'category' => 'mini_grocery'])->assertStatus(422);
        $this->postJson("/api/applications/{$id}/decide", ['decision' => 'reject'])->assertStatus(422);
        $this->assertSame(1, Store::count());
    }

    public function test_rejecting_creates_no_customer_and_deleting_removes_the_pictures(): void
    {
        $this->signIn();
        $id = $this->postJson('/api/applications', $this->body())->json('id');

        $this->postJson("/api/applications/{$id}/decide", ['decision' => 'reject', 'review_notes' => 'Not a store'])
            ->assertOk()->assertJsonPath('status', 'rejected');
        $this->assertSame(0, Store::count());

        $this->deleteJson("/api/applications/{$id}")->assertNoContent();
        $this->assertSame(0, StoreApplication::count());
        $this->assertSame([], Storage::disk('local')->allFiles("applications/{$id}"));
    }

    public function test_only_super_admins_can_use_applications_and_bad_input_is_refused(): void
    {
        $this->signIn();
        $this->postJson('/api/applications', $this->body(['store_photos' => []]))->assertStatus(422);
        $this->postJson('/api/applications', $this->body(['store_name' => '']))->assertStatus(422);
        $res = $this->postJson('/api/applications', $this->body());
        $id = $res->json('id');
        $fileId = $res->json('files.0.id');
        $other = $this->postJson('/api/applications', $this->body())->json('id');
        $this->get("/api/applications/{$other}/files/{$fileId}")->assertNotFound();

        $this->signIn(User::REPRESENTATIVE);
        $this->getJson('/api/applications')->assertStatus(403);
        $this->get("/api/applications/{$id}/files/{$fileId}")->assertStatus(403);
        $this->postJson("/api/applications/{$id}/decide", ['decision' => 'approve', 'category' => 'mini_grocery'])->assertStatus(403);
    }
}
