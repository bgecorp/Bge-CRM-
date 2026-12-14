<?php

namespace Tests\Feature;

use App\Models\BotInstructionVersion;
use App\Models\User;
use App\Services\Assistant\ClaudeClient;
use App\Services\MessengerBot\BotInstructions;
use App\Services\MessengerBot\BotPrompt;
use App\Services\MessengerBot\Conversations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessengerBotTest extends TestCase
{
    use RefreshDatabase;

    private function instructions(array $overrides = []): array
    {
        return array_merge(array_fill_keys(BotInstructions::keys(), ''), $overrides);
    }

    public function test_shows_the_first_draft_before_anything_is_saved(): void
    {
        $this->signIn();

        $this->getJson('/api/messenger-bot')
            ->assertOk()
            ->assertJsonPath('is_draft', true)
            ->assertJsonPath('versions', [])
            ->assertJsonPath('instructions.offer', trim(config('messenger_bot.draft.offer')));
    }

    public function test_saving_adds_a_version_and_unchanged_saves_do_not(): void
    {
        $user = $this->signIn();
        $body = $this->instructions(['tone' => 'Taglish', 'detailed' => str_repeat('Long rule. ', 2000)]);

        $this->putJson('/api/messenger-bot', $body)
            ->assertOk()
            ->assertJsonPath('is_draft', false)
            ->assertJsonPath('instructions.tone', 'Taglish')
            ->assertJsonPath('versions.0.saved_by', $user->name);

        $this->putJson('/api/messenger-bot', $body)->assertOk();
        $this->assertSame(1, BotInstructionVersion::count());

        $this->putJson('/api/messenger-bot', $this->instructions(['tone' => 'English']))->assertOk();
        $this->assertSame(2, BotInstructionVersion::count());
    }

    public function test_restoring_an_old_version_makes_it_current_again(): void
    {
        $this->signIn();
        $this->putJson('/api/messenger-bot', $this->instructions(['tone' => 'First']));
        $first = BotInstructionVersion::first();
        $this->putJson('/api/messenger-bot', $this->instructions(['tone' => 'Second']));

        $this->postJson("/api/messenger-bot/versions/{$first->id}/restore")
            ->assertOk()
            ->assertJsonPath('instructions.tone', 'First')
            ->assertJsonPath('versions.0.restored_from', $first->id);
        $this->assertSame(3, BotInstructionVersion::count());
    }

    public function test_long_fields_have_limits(): void
    {
        $this->signIn();
        $tooLong = str_repeat('a', config('messenger_bot.section_max_chars') + 1);
        $this->putJson('/api/messenger-bot', $this->instructions(['tone' => $tooLong]))->assertStatus(422)->assertJsonValidationErrors('tone');

        $detailedOk = str_repeat('a', config('messenger_bot.detailed_max_chars'));
        $this->putJson('/api/messenger-bot', $this->instructions(['detailed' => $detailedOk]))->assertOk();
    }

    public function test_only_super_admins_can_see_or_change_it(): void
    {
        $this->signIn(User::REPRESENTATIVE);

        $this->getJson('/api/messenger-bot')->assertStatus(403);
        $this->putJson('/api/messenger-bot', $this->instructions())->assertStatus(403);
        $this->postJson('/api/messenger-bot/test', [])->assertStatus(403);
    }

    public function test_test_chat_uses_the_instructions_on_screen(): void
    {
        $this->signIn();
        $fake = new class
        {
            public array $calls = [];

            public function send(string $system, array $tools, array $messages, array $options = []): array
            {
                $this->calls[] = compact('system', 'tools', 'messages', 'options');

                return ['content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => 'Opo, libre po!']], 'stop_reason' => 'end_turn'];
            }
        };
        app()->instance('messenger_bot.client', $fake);

        $this->postJson('/api/messenger-bot/test', [
            'instructions' => $this->instructions(['offer' => '12 free packs', 'detailed' => 'Step one: greet.']),
            'messages' => [['role' => 'user', 'text' => 'Libre ba?']],
        ])->assertOk()->assertJsonPath('reply', 'Opo, libre po!');

        $call = $fake->calls[0];
        $this->assertStringContainsString('12 free packs', $call['system']);
        $this->assertStringContainsString('Step one: greet.', $call['system']);
        $this->assertSame([], $call['tools']);
        $this->assertSame([['role' => 'user', 'content' => 'Libre ba?']], $call['messages']);
        $this->assertSame(config('messenger_bot.model'), $call['options']['model']);
        $this->assertSame(0, BotInstructionVersion::count(), 'testing does not save');
    }

    public function test_test_chat_must_end_with_a_customer_message(): void
    {
        $this->signIn();

        $this->postJson('/api/messenger-bot/test', [
            'instructions' => $this->instructions(),
            'messages' => [['role' => 'user', 'text' => 'Hi'], ['role' => 'assistant', 'text' => 'Hello po']],
        ])->assertStatus(422);
    }

    private function fakePhotoClient(string $answer): object
    {
        $fake = new class
        {
            public array $calls = [];

            public string $answer = '';

            public function send(string $system, array $tools, array $messages, array $options = []): array
            {
                $this->calls[] = compact('system', 'tools', 'messages', 'options');

                return ['content' => [['type' => 'text', 'text' => $this->answer]], 'stop_reason' => 'end_turn'];
            }
        };
        $fake->answer = $answer;
        app()->instance('messenger_bot.client', $fake);

        return $fake;
    }

    public function test_photo_check_sends_the_pictures_and_returns_a_clean_result(): void
    {
        $this->signIn();
        $fake = $this->fakePhotoClient('Here you go: '.json_encode([
            'store_type' => 'mini_grocery', 'confidence' => 'high', 'reason' => 'Walk-in, three aisles, one counter.',
            'photo_concerns' => [], 'kit' => 'Large tarp', 'needs_review' => false, 'summary' => 'Looks like a mini-grocery.',
            'permit' => ['readable' => true, 'document_type' => 'Mayor\'s permit', 'business_name' => 'Almira Store', 'owner_name' => null,
                'address' => 'Kauswagan, CDO', 'valid_until_or_year' => '2025', 'expired' => true, 'issued_by' => 'City of CDO', 'concerns' => []],
        ]));
        $img = ['media_type' => 'image/jpeg', 'data' => base64_encode('fake-image')];

        $this->postJson('/api/messenger-bot/photo-check', [
            'instructions' => $this->instructions(['store_types' => 'Mini-grocery: walk-in store.', 'kits' => 'Mini-grocery: Large tarp']),
            'store_photos' => [$img, $img],
            'permit' => $img,
        ])->assertOk()
            ->assertJsonPath('store_type', 'mini_grocery')
            ->assertJsonPath('store_type_label', 'Mini-Grocery')
            ->assertJsonPath('needs_review', false)
            ->assertJsonPath('permit.expired', true)
            ->assertJsonPath('permit.owner_name', null)
            ->assertJsonPath('kit', 'Large tarp');

        $call = $fake->calls[0];
        $this->assertStringContainsString('Mini-grocery: walk-in store.', $call['system']);
        $this->assertSame(config('messenger_bot.photo_check.effort'), $call['options']['effort']);
        $images = array_values(array_filter($call['messages'][0]['content'], fn ($b) => $b['type'] === 'image'));
        $this->assertCount(3, $images);
        $this->assertSame('image/jpeg', $images[0]['source']['media_type']);
    }

    public function test_photo_check_always_asks_for_review_when_unsure_or_without_a_permit(): void
    {
        $this->signIn();
        $img = ['media_type' => 'image/png', 'data' => base64_encode('x')];
        $body = ['instructions' => $this->instructions(), 'store_photos' => [$img]];

        // The model says no review is needed, but no permit was sent.
        $this->fakePhotoClient(json_encode(['store_type' => 'small_sari_sari', 'confidence' => 'high', 'reason' => 'Window counter.', 'needs_review' => false, 'permit' => null]));
        $this->postJson('/api/messenger-bot/photo-check', $body)->assertOk()->assertJsonPath('needs_review', true)->assertJsonPath('permit_sent', false);

        // An unknown store type becomes "unclear" and loses its kit.
        $this->fakePhotoClient(json_encode(['store_type' => 'supermarket', 'confidence' => 'certain', 'kit' => 'Huge tarp', 'needs_review' => false]));
        $this->postJson('/api/messenger-bot/photo-check', $body)->assertOk()
            ->assertJsonPath('store_type', 'unclear')->assertJsonPath('confidence', 'low')->assertJsonPath('kit', null)->assertJsonPath('needs_review', true);

        // An answer that is not JSON is reported, not guessed.
        $this->fakePhotoClient('Sorry, I cannot tell.');
        $this->postJson('/api/messenger-bot/photo-check', $body)->assertStatus(503);
    }

    public function test_photo_check_rejects_bad_uploads(): void
    {
        $this->signIn();
        $img = ['media_type' => 'image/jpeg', 'data' => base64_encode('x')];

        $this->postJson('/api/messenger-bot/photo-check', ['instructions' => $this->instructions(), 'store_photos' => []])->assertStatus(422);
        $this->postJson('/api/messenger-bot/photo-check', ['instructions' => $this->instructions(), 'store_photos' => array_fill(0, 5, $img)])->assertStatus(422);
        $this->postJson('/api/messenger-bot/photo-check', ['instructions' => $this->instructions(), 'store_photos' => [['media_type' => 'application/pdf', 'data' => 'abcd']]])->assertStatus(422);
        $this->postJson('/api/messenger-bot/photo-check', ['instructions' => $this->instructions(), 'store_photos' => [['media_type' => 'image/jpeg', 'data' => 'not base64!']]])->assertStatus(422);

        $this->signIn(User::REPRESENTATIVE);
        $this->postJson('/api/messenger-bot/photo-check', ['instructions' => $this->instructions(), 'store_photos' => [$img]])->assertStatus(403);
    }

    public function test_the_bot_says_review_is_within_a_day_and_that_a_picture_needs_no_form(): void
    {
        $prompt = BotPrompt::live(config('messenger_bot.draft'), app(Conversations::class)->start('test', null, 'Nena Cruz'));
        // After the form or the application: received, reviewed within a day, a message once approved.
        $received = 'say it was received, that the team will review it within a day, and that once it is approved we will message them here in Messenger about sending their free packs';
        $this->assertSame(2, substr_count($prompt, $received));
        $this->assertStringContainsString('never say it is approved', $prompt);
        // Asking for a picture after the form: it comes in the chat, the form is not needed again.
        $this->assertStringContainsString('tell them to send it right here in the chat and that they do not need to fill in the form again', $prompt);
        $this->assertStringContainsString("hindi n'yo na kailangang sagutan ulit ang form", $prompt);
        // The default instructions no longer say the opposite.
        $this->assertStringNotContainsString('Do not say when it will be approved', json_encode(config('messenger_bot')));
    }

    public function test_after_the_form_a_store_owner_is_asked_for_the_store_picture_and_the_permit(): void
    {
        $chats = app(Conversations::class);
        $owner = $chats->start('test', null, 'Nena Cruz');
        $prompt = BotPrompt::live(config('messenger_bot.draft'), $owner);
        $this->assertStringContainsString('ask only for what is still missing: the picture of the store, the picture of the business permit, or both together. Say that an expired permit will do.', $prompt);
        // Before the form there is nothing to remind about yet.
        $this->assertStringContainsString("- Application: not sent to the team yet\n", $prompt."\n");

        $owner->update(['form_submitted_at' => now(), 'customer_type' => 'sari_sari', 'details' => ['store_name' => 'Nena Store']]);
        $this->assertStringContainsString(
            '- Application: not sent to the team yet. Still needed from the customer: a picture of the store and a picture of the business permit (an expired one will do)',
            BotPrompt::live(config('messenger_bot.draft'), $owner->fresh()),
        );

        // An agent of a distributor is never asked for them.
        $agent = $chats->start('test', null, 'Juan Cruz');
        $agent->update(['form_submitted_at' => now(), 'customer_type' => 'agent']);
        $prompt = BotPrompt::live(config('messenger_bot.draft'), $agent->fresh());
        $this->assertStringContainsString("- Application: not sent to the team yet\n", $prompt."\n");
        $this->assertStringContainsString('Never ask an agent for store pictures or a permit', $prompt);
    }

    public function test_the_bot_answers_all_the_time_and_speaks_of_a_person_only_when_asked(): void
    {
        $prompt = BotPrompt::build(config('messenger_bot.draft'));
        $this->assertStringContainsString('You answer every message yourself, all the time.', $prompt);
        $this->assertStringContainsString('The only exception is when the customer themself asks to talk to a person', $prompt);
        // The old starting text told the bot to pass chats on and stop answering.
        $this->assertStringNotContainsString('ipapasa ko po kayo', $prompt);
        $this->assertStringNotContainsString('stop answering', $prompt);
        $this->assertStringNotContainsString('hand over to a person', $prompt);

        // The saved "hand over" section is brought in line, unless somebody rewrote it.
        $old = (require database_path('migrations/2026_12_13_000020_bot_answers_all_the_time.php'))::OLD;
        $service = app(BotInstructions::class);
        $this->assertFalse($service->replaceUnchangedSection('handover', $old, 'NEW'));
        $service->save($this->instructions(['handover' => "  {$old}\n"]), null);
        $this->assertTrue($service->replaceUnchangedSection('handover', $old, config('messenger_bot.draft.handover')));
        $this->assertSame(config('messenger_bot.draft.handover'), $service->current()['handover']);
        $this->assertSame(2, BotInstructionVersion::count());

        $service->save($this->instructions(['handover' => 'My own rule about handing over.']), null);
        $this->assertFalse($service->replaceUnchangedSection('handover', $old, 'NEW'));
        $this->assertSame('My own rule about handing over.', $service->current()['handover']);
    }

    public function test_the_company_name_is_taken_out_of_the_saved_instructions_as_a_new_version(): void
    {
        $service = app(BotInstructions::class);
        // Nothing saved yet: nothing to rewrite.
        $this->assertFalse($service->removeCompanyName());

        $service->save($this->instructions([
            'faqs' => "Q: Sino kayo?\nA: BGE Corporation, a distributor of beverages since 2018.",
            'offer' => 'Free packs from BGE. Order at https://bgecorpsales.com/order',
        ]), null);
        $this->assertTrue($service->removeCompanyName());

        $this->assertSame(2, BotInstructionVersion::count());
        $now = $service->current();
        $this->assertSame("Q: Sino kayo?\nA: LongLife, a distributor of beverages since 2018.", $now['faqs']);
        $this->assertSame('Free packs from LongLife. Order at https://bgecorpsales.com/order', $now['offer']);
        // The earlier wording is still in the history.
        $this->assertStringContainsString('BGE Corporation', BotInstructionVersion::first()->content['faqs']);
        // A second run changes nothing.
        $this->assertFalse($service->removeCompanyName());
        $this->assertSame(2, BotInstructionVersion::count());
    }

    public function test_fixed_rules_come_first_and_empty_sections_are_left_out(): void
    {
        $prompt = BotPrompt::build($this->instructions(['never_say' => 'No health claims.']));

        $this->assertStringStartsWith('You are the Messenger assistant of LongLife Corn Coffee', $prompt);
        // The owner's rule: the company's name is never given to a customer.
        $this->assertStringContainsString('Never name the company behind LongLife', $prompt);
        $this->assertStringNotContainsString('BGE', implode("\n", config('messenger_bot.draft')));
        $this->assertStringContainsString("## Never say or do\n\nNo health claims.", $prompt);
        $this->assertStringNotContainsString('## Tone and language', $prompt);
        $this->assertLessThan(strpos($prompt, 'No health claims.'), strpos($prompt, 'Fixed rules.'));
        // The owner's decision (2026-12-14): health benefits are theirs to write; no built-in rule forbids them.
        $this->assertStringNotContainsString('Never make health or medical claims', $prompt);
        $this->assertStringContainsString("give the benefits written in the owner's instructions below, in the owner's own words, in full", $prompt);
        // The owner's decision (2026-12-14): the bot may answer general questions from its own knowledge when
        // the instructions say so; only facts about LongLife itself are limited to the instructions.
        $this->assertStringContainsString("Facts about LongLife itself come only from the owner's instructions below", $prompt);
        $this->assertStringContainsString('do not reply that you have no details or do not want to guess', $prompt);
        $this->assertStringNotContainsString("Use only the facts in the owner's instructions below", $prompt);
        // A general answer is given straight, in the owner's tone, with no label on where it comes from.
        $this->assertStringContainsString('Never announce where the answer comes from: no openers such as "as general knowledge", "bilang general na kaalaman" or "in general".', $prompt);
        $this->assertStringNotContainsString('Give such an answer as general knowledge', $prompt);
    }

    public function test_thinking_blocks_can_be_taken_out_of_a_request_for_the_one_retry(): void
    {
        $messages = [
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Agent po pala ako']]],
            ['role' => 'assistant', 'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'abc'],
                ['type' => 'redacted_thinking', 'data' => 'xyz'],
                ['type' => 'text', 'text' => 'Sandali po.'],
                ['type' => 'tool_use', 'id' => 'c1', 'name' => 'save_details', 'input' => ['customer_type' => 'agent']],
            ]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'c1', 'content' => 'Saved.']]],
            ['role' => 'user', 'content' => 'plain text stays as it is'],
        ];

        $out = ClaudeClient::withoutThinking($messages);

        $this->assertSame(['text', 'tool_use'], array_column($out[1]['content'], 'type'));
        $this->assertSame('assistant', $out[1]['role']);
        $this->assertSame([$messages[0], $messages[2], $messages[3]], [$out[0], $out[2], $out[3]]);
        // Nothing to take out: the same messages come back, so no second request is made for nothing.
        $this->assertSame($out, ClaudeClient::withoutThinking($out));
    }
}
