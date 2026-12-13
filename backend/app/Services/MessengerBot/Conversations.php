<?php

namespace App\Services\MessengerBot;

use App\Models\MessengerConversation;
use App\Models\MessengerMessage;
use App\Models\StoreApplication;
use App\Services\Assistant\ClaudeClient;
use App\Services\CrmSettings;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The live Messenger conversations. The rule that shapes everything here: a customer is
 * never left with silence. Every customer message is answered, by a staff member or by
 * the bot. When a staff member is in the chat, the bot gives them a short head start
 * (Settings: messenger_staff_wait_seconds) and answers itself if they have not replied.
 *
 * This class does not know how messages travel. A channel (the test chat now, Messenger
 * later) calls customerMessage() and staffMessage(), and deliver() hands replies back.
 */
class Conversations
{
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const DETAIL_KEYS = ['store_name', 'owner_name', 'phone', 'address'];

    public function __construct(private BotInstructions $instructions, private StoreApplications $applications, private CrmSettings $settings, private ManyChatSettings $manychat) {}

    public function start(string $channel, ?string $externalId, ?string $name): MessengerConversation
    {
        if ($externalId !== null) {
            return MessengerConversation::firstOrCreate(['channel' => $channel, 'external_id' => $externalId], ['customer_name' => $name]);
        }

        return MessengerConversation::create(['channel' => $channel, 'customer_name' => $name]);
    }

    /**
     * Saves what the customer sent and decides when the bot should answer it.
     *
     * @param  array{media_type: string, data: string}|null  $image  base64 picture
     */
    public function customerMessage(MessengerConversation $conversation, ?string $text, ?array $image = null, ?string $externalId = null): ?MessengerMessage
    {
        if ($externalId !== null && MessengerMessage::where('external_id', $externalId)->exists()) {
            return null; // The channel delivered the same message twice.
        }

        $message = $this->store($conversation, 'customer', $text, $image, $externalId);
        $now = now();

        $due = $conversation->answer_due_at;
        if (! $conversation->bot_paused && $this->botAnswers($conversation)) {
            // A staff member in the chat gets a head start; otherwise the bot answers at once.
            $staffActive = $conversation->last_staff_at
                && $conversation->last_staff_at->gt($now->copy()->subMinutes(config('messenger_bot.conversation.staff_active_minutes')));
            $candidate = $staffActive ? $now->copy()->addSeconds((int) $this->settings->get('messenger_staff_wait_seconds')) : $now;
            // An earlier message already waiting keeps its (earlier) time.
            $due = $due && $due->lt($candidate) ? $due : $candidate;
        }
        $conversation->update(['last_customer_at' => $now, 'answer_due_at' => $due]);

        return $message;
    }

    /** A staff member replied (from Business Suite, or the test chat). The bot steps back. */
    public function staffMessage(MessengerConversation $conversation, string $text, ?string $externalId = null): ?MessengerMessage
    {
        if ($externalId !== null && MessengerMessage::where('external_id', $externalId)->exists()) {
            return null;
        }

        $message = $this->store($conversation, 'staff', $text, null, $externalId);
        // The waiting message has been answered by a person, and a person has now seen the chat.
        $conversation->update(['last_staff_at' => now(), 'answer_due_at' => null, 'needs_human' => false, 'human_reason' => null]);

        return $message;
    }

    /** Test chats are always answered. Real chats only while the owner has the bot switched on. */
    private function botAnswers(MessengerConversation $conversation): bool
    {
        return $conversation->channel === 'test' || ($conversation->channel === 'manychat' && $this->manychat->enabled());
    }

    private function overDailyLimit(MessengerConversation $conversation): bool
    {
        return $conversation->channel !== 'test'
            && $conversation->messages()->where('sender', 'bot')->where('created_at', '>', now()->subDay())->count() >= config('messenger_bot.manychat.max_bot_replies_per_day');
    }

    /**
     * A staff member replies to a real chat from the Conversations page. It is sent to the
     * customer first; only a reply that really went out counts as "staff are in this chat".
     */
    public function staffReply(MessengerConversation $conversation, string $text): ?MessengerMessage
    {
        if ($conversation->channel === 'manychat') {
            $this->manyChatClient()->sendText((string) $conversation->external_id, $text);
        }

        return $this->staffMessage($conversation, $text);
    }

    public function setPaused(MessengerConversation $conversation, bool $paused): void
    {
        $waiting = $conversation->messages()->where('sender', 'customer')
            ->where('id', '>', (int) $conversation->messages()->where('sender', '!=', 'customer')->max('id'))->exists();
        $conversation->update([
            'bot_paused' => $paused,
            // Resuming answers anything the customer said while the bot was off.
            'answer_due_at' => $paused ? null : ($waiting ? now() : null),
        ]);
    }

    /** Answers every chat whose waiting time is over. Returns how many were answered. */
    public function answerDue(): int
    {
        $count = 0;
        $ids = MessengerConversation::whereNotNull('answer_due_at')->where('answer_due_at', '<=', now())
            ->where('bot_paused', false)->orderBy('answer_due_at')->limit(20)->pluck('id');
        foreach ($ids as $id) {
            $count += $this->answer(MessengerConversation::find($id)) ? 1 : 0;
        }

        return $count;
    }

    /** Writes and sends the bot's reply to the waiting customer message(s). */
    public function answer(MessengerConversation $conversation): bool
    {
        if ($conversation->bot_paused || $conversation->answer_due_at === null || $conversation->answer_due_at->isFuture()) {
            return false;
        }
        if (! $this->botAnswers($conversation)) {
            // The owner turned the bot off for real chats: staff answer, nothing stays queued.
            $conversation->update(['answer_due_at' => null]);

            return false;
        }
        if ($this->overDailyLimit($conversation)) {
            $conversation->update(['answer_due_at' => null, 'needs_human' => true, 'human_reason' => 'The bot has answered this customer very many times today, so it stopped. Please take over this chat.']);

            return false;
        }
        // Claim the chat so a second process (the scheduler and a web request) cannot answer it too.
        $claimed = MessengerConversation::whereKey($conversation->id)
            ->where(fn ($q) => $q->whereNull('answering_at')->orWhere('answering_at', '<', now()->subMinutes(3)))
            ->update(['answering_at' => now()]);
        if (! $claimed) {
            return false;
        }

        $lastSeen = (int) $conversation->messages()->max('id');
        $error = null;
        try {
            $reply = $this->reply($conversation);
        } catch (RuntimeException $e) {
            Log::warning('Messenger bot could not reply', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
            $error = mb_substr($e->getMessage(), 0, 500);
            $reply = config('messenger_bot.conversation.fallback_reply');
        }

        $conversation->refresh();
        $this->store($conversation, 'bot', $reply);
        $newer = $conversation->messages()->where('sender', 'customer')->where('id', '>', $lastSeen)->exists();
        $conversation->update(array_merge([
            'last_bot_at' => now(),
            'answering_at' => null,
            // The customer wrote again while the reply was being written: answer that next.
            'answer_due_at' => $newer && ! $error ? now() : null,
            'bot_error' => $error,
        ], $error ? ['needs_human' => true, 'human_reason' => 'The bot could not reply, so it sent the standard holding message.'] : []));

        $this->deliver($conversation, $reply);

        return true;
    }

    /** Runs Claude's photo and permit check for Messenger applications that have none yet. */
    public function runPendingChecks(int $limit = 3): int
    {
        $pending = StoreApplication::where('source', 'messenger')->where('status', 'new')
            ->whereNull('checked_at')->whereNull('check_error')->with('files')->limit($limit)->get();
        foreach ($pending as $application) {
            $this->applications->check($application, $this->client());
        }

        return $pending->count();
    }

    public function delete(MessengerConversation $conversation): void
    {
        Storage::disk('local')->deleteDirectory("conversations/{$conversation->id}");
        $conversation->delete();
    }

    /** Hands a reply to the channel. The test chat only shows it on screen. */
    private function deliver(MessengerConversation $conversation, string $text): void
    {
        if ($conversation->channel === 'test') {
            return;
        }
        if ($conversation->channel !== 'manychat') {
            Log::info('Messenger reply not delivered: no connection for this channel', ['conversation' => $conversation->id, 'channel' => $conversation->channel]);

            return;
        }
        try {
            $this->manyChatClient()->sendText((string) $conversation->external_id, $text);
        } catch (RuntimeException $e) {
            // The reply is saved here but the customer did not get it: a person must step in.
            Log::warning('ManyChat could not deliver the reply', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
            $conversation->update([
                'bot_error' => mb_substr($e->getMessage(), 0, 500),
                'needs_human' => true,
                'human_reason' => 'The bot\'s reply could not be sent through ManyChat, so the customer has not received it. Please reply to them yourself.',
            ]);
        }
    }

    private function manyChatClient(): object
    {
        // Tests bind a fake sender here.
        if (app()->bound('manychat.client')) {
            return app('manychat.client');
        }
        $key = $this->manychat->apiKey();
        if (! $key) {
            throw new RuntimeException('No ManyChat API key is saved (Settings > ManyChat connection).');
        }

        return new ManyChatClient($key);
    }

    private function store(MessengerConversation $conversation, string $sender, ?string $text, ?array $image = null, ?string $externalId = null): MessengerMessage
    {
        $text = $text !== null && trim($text) !== '' ? mb_substr(trim($text), 0, 5000) : null;
        $path = null;
        if ($image) {
            $bytes = base64_decode($image['data'], true);
            if ($bytes === false || $bytes === '') {
                throw new RuntimeException('A picture could not be read.');
            }
            $path = "conversations/{$conversation->id}/".Str::random(24).'.'.self::EXTENSIONS[$image['media_type']];
            Storage::disk('local')->put($path, $bytes);
        }
        if ($text === null && $path === null) {
            throw new RuntimeException('The message is empty.');
        }

        return $conversation->messages()->create([
            'sender' => $sender, 'text' => $text, 'image_path' => $path,
            'image_media_type' => $image['media_type'] ?? null, 'external_id' => $externalId,
        ]);
    }

    /** One turn of the bot: Claude reads the chat, may use its tools, and writes the reply. */
    private function reply(MessengerConversation $conversation): string
    {
        $client = $this->client();
        $cfg = config('messenger_bot.conversation');
        $messages = $this->history($conversation);
        if ($messages === []) {
            throw new RuntimeException('There is no customer message to answer.');
        }
        $options = ['model' => config('messenger_bot.model'), 'effort' => config('messenger_bot.effort'), 'max_tokens' => config('messenger_bot.max_tokens')];
        $instructions = $this->instructions->current();

        for ($step = 0; $step < $cfg['max_steps']; $step++) {
            // The system prompt is rebuilt each step so it shows what the tools just saved.
            $result = $client->send(BotPrompt::live($instructions, $conversation->refresh()), self::tools(), $messages, $options);
            $content = $result['content'];
            $calls = array_values(array_filter($content, fn ($b) => ($b['type'] ?? '') === 'tool_use'));

            if (($result['stop_reason'] ?? null) !== 'tool_use' || ! $calls) {
                if (($result['stop_reason'] ?? null) === 'refusal') {
                    throw new RuntimeException('Claude declined to answer this message.');
                }
                $text = trim(collect($content)->where('type', 'text')->pluck('text')->implode("\n\n"));
                if ($text === '') {
                    throw new RuntimeException('Claude gave an empty reply.');
                }

                return $text;
            }

            $messages[] = ['role' => 'assistant', 'content' => array_map(function (array $block) {
                if (($block['type'] ?? '') === 'tool_use') {
                    $block['input'] = ($block['input'] ?? []) ?: new \stdClass;
                }

                return $block;
            }, $content)];
            $messages[] = ['role' => 'user', 'content' => array_map(function (array $call) use ($conversation) {
                [$text, $isError] = $this->runTool($conversation, $call['name'], is_array($call['input'] ?? null) ? $call['input'] : []);

                return ['type' => 'tool_result', 'tool_use_id' => $call['id'], 'content' => $text, 'is_error' => $isError];
            }, $calls)];
        }

        throw new RuntimeException('The bot took too many steps without replying.');
    }

    /**
     * The chat as Claude messages. Customer = user; the bot's and the staff's replies = assistant
     * (to the customer both are "the Page"). Each picture is numbered so the tools can name it.
     */
    private function history(MessengerConversation $conversation): array
    {
        $cfg = config('messenger_bot.conversation');
        $rows = $conversation->messages()->get()->slice(-$cfg['history_messages'])->values();
        $shown = $rows->whereNotNull('image_path')->pluck('id')->slice(-$cfg['history_images'])->all();

        $out = [];
        foreach ($rows as $row) {
            $role = $row->sender === 'customer' ? 'user' : 'assistant';
            if ($out === [] && $role === 'assistant') {
                continue; // The API needs the first message to be the customer's.
            }
            $blocks = [];
            if ($row->image_path !== null) {
                if ($role === 'user' && in_array($row->id, $shown, true) && Storage::disk('local')->exists($row->image_path)) {
                    $blocks[] = ['type' => 'text', 'text' => "[Picture #{$row->id} from the customer:]"];
                    $blocks[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $row->image_media_type, 'data' => base64_encode(Storage::disk('local')->get($row->image_path))]];
                } else {
                    $blocks[] = ['type' => 'text', 'text' => "[Picture #{$row->id} was sent here earlier.]"];
                }
            }
            if ($row->text !== null) {
                $blocks[] = ['type' => 'text', 'text' => $row->text];
            }
            if ($out !== [] && $out[count($out) - 1]['role'] === $role) {
                array_push($out[count($out) - 1]['content'], ...$blocks);
            } else {
                $out[] = ['role' => $role, 'content' => $blocks];
            }
        }
        // Nothing to answer unless the customer spoke last.
        return $out !== [] && end($out)['role'] === 'user' ? $out : [];
    }

    /** @return array{0: string, 1: bool} the result text for Claude, and whether it is an error */
    private function runTool(MessengerConversation $conversation, string $name, array $input): array
    {
        try {
            return [match ($name) {
                'save_details' => $this->toolSaveDetails($conversation, $input),
                'submit_application' => $this->toolSubmit($conversation, $input),
                'ask_team' => $this->toolAskTeam($conversation, $input),
                default => throw new RuntimeException("Unknown tool: {$name}"),
            }, false];
        } catch (RuntimeException $e) {
            return [$e->getMessage(), true];
        }
    }

    private function toolSaveDetails(MessengerConversation $conversation, array $input): string
    {
        $details = $conversation->details ?? [];
        foreach (self::DETAIL_KEYS as $key) {
            if (isset($input[$key]) && is_scalar($input[$key]) && trim((string) $input[$key]) !== '') {
                $details[$key] = mb_substr(trim((string) $input[$key]), 0, $key === 'address' ? 500 : ($key === 'phone' ? 30 : 255));
            }
        }
        $conversation->update(['details' => $details]);
        $missing = array_diff(self::DETAIL_KEYS, array_keys($details));

        return 'Saved.'.($missing ? ' Still missing: '.implode(', ', $missing).'.' : ' All four details are saved.');
    }

    private function toolSubmit(MessengerConversation $conversation, array $input): string
    {
        $details = $conversation->details ?? [];
        if (empty($details['store_name'])) {
            throw new RuntimeException('Save the store name with save_details first.');
        }
        $ids = fn ($v) => array_values(array_unique(array_map('intval', is_array($v) ? $v : [])));
        $permitId = isset($input['permit_picture']) ? (int) $input['permit_picture'] : null;
        $photoIds = array_values(array_diff($ids($input['store_pictures'] ?? []), [$permitId]));
        if ($photoIds === []) {
            throw new RuntimeException('At least one store picture is needed. Ask the customer for a photo of the store.');
        }
        $photoIds = array_slice($photoIds, 0, config('messenger_bot.photo_check.max_store_photos'));

        $existing = $conversation->application;
        if ($existing && $existing->status !== 'new') {
            return 'This customer\'s application was already decided by the team. Do not submit again; say the team will follow up.';
        }

        $load = function (int $id) use ($conversation) {
            $row = $conversation->messages()->where('sender', 'customer')->whereNotNull('image_path')->find($id);
            if (! $row || ! Storage::disk('local')->exists($row->image_path)) {
                throw new RuntimeException("Picture #{$id} is not one of this customer's pictures.");
            }

            return ['media_type' => $row->image_media_type, 'data' => base64_encode(Storage::disk('local')->get($row->image_path))];
        };
        $photos = array_map($load, $photoIds);
        $permit = $permitId ? $load($permitId) : null;

        // Sending again replaces the earlier, still undecided application.
        if ($existing) {
            $this->applications->delete($existing);
        }
        $application = $this->applications->create([
            'store_name' => $details['store_name'],
            'owner_name' => $details['owner_name'] ?? $conversation->customer_name,
            'phone' => $details['phone'] ?? null,
            'address' => $details['address'] ?? null,
            'messenger_url' => $conversation->chat_url,
            'external_id' => "conversation:{$conversation->id}",
            'notes' => "From Messenger conversation #{$conversation->id}.",
        ], $photos, $permit, 'messenger');
        $conversation->update(['store_application_id' => $application->id]);

        return 'The application is saved for the team to review'.($permit ? '.' : ' (no permit yet; the customer may still send one, then submit again).')
            .' Tell the customer it was received and that the team will review it. Do not say it is approved.';
    }

    private function toolAskTeam(MessengerConversation $conversation, array $input): string
    {
        $reason = is_scalar($input['reason'] ?? null) ? mb_substr(trim((string) $input['reason']), 0, 500) : '';
        $conversation->update(['needs_human' => true, 'human_reason' => $reason !== '' ? $reason : 'The bot asked for a team member.']);

        return 'The team has been alerted. Tell the customer honestly that a team member will reply here, and keep helping with anything else you can.';
    }

    public static function tools(): array
    {
        $string = fn (string $description) => ['type' => 'string', 'description' => $description];

        return [
            [
                'name' => 'save_details',
                'description' => 'Save the applicant\'s details as soon as the customer gives them. Call it again to correct or add a detail. Only pass what the customer actually said.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'store_name' => $string('Name of the store'),
                    'owner_name' => $string('Full name of the owner or contact person'),
                    'phone' => $string('Mobile number'),
                    'address' => $string('Complete address of the store'),
                ]],
            ],
            [
                'name' => 'submit_application',
                'description' => 'Send the free-trial application to the team once you have the store name and at least one clear picture of the store. Pictures are named by their number, as in "[Picture #12 from the customer:]". Call it again if the customer later sends a better picture or the permit.',
                'inputSchema' => ['type' => 'object', 'required' => ['store_pictures'], 'properties' => [
                    'store_pictures' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Numbers of the pictures that show the store (front, inside, shelves)'],
                    'permit_picture' => ['type' => 'integer', 'description' => 'Number of the picture that shows the business permit or ID, if one was sent'],
                ]],
            ],
            [
                'name' => 'ask_team',
                'description' => 'Alert a human team member when the owner\'s instructions say to hand over, when you cannot answer from the instructions, or when the customer asks for a person or is upset. You keep chatting after calling it.',
                'inputSchema' => ['type' => 'object', 'required' => ['reason'], 'properties' => [
                    'reason' => $string('One sentence for the team: what the customer needs'),
                ]],
            ],
        ];
    }

    private function client(): object
    {
        // Tests bind a fake client here.
        if (app()->bound('messenger_bot.client')) {
            return app('messenger_bot.client');
        }
        $key = config('assistant.api_key');
        if (! $key) {
            throw new RuntimeException('The Claude API key is not set. Put ANTHROPIC_API_KEY=... in backend/.env, then restart the server.');
        }

        return new ClaudeClient($key);
    }
}
