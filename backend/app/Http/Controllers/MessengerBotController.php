<?php

namespace App\Http\Controllers;

use App\Models\BotInstructionVersion;
use App\Services\Assistant\ClaudeClient;
use App\Services\MessengerBot\BotInstructions;
use App\Services\MessengerBot\BotPrompt;
use App\Services\MessengerBot\PhotoCheck;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/** Settings > Messenger Bot: the bot's instructions, their versions, and a test chat. */
class MessengerBotController extends Controller
{
    public function __construct(private BotInstructions $instructions) {}

    public function show()
    {
        return $this->state();
    }

    public function update(Request $request)
    {
        $data = $request->validate(BotInstructions::rules());
        $this->instructions->save($data, $request->user()?->id);

        return $this->state();
    }

    public function restore(Request $request, BotInstructionVersion $version)
    {
        $this->instructions->restore($version, $request->user()?->id);

        return $this->state();
    }

    /** One reply from the bot, using the instructions on screen (saved or not). */
    public function test(Request $request)
    {
        $max = config('messenger_bot.test_max_messages');
        $data = $request->validate(array_merge(
            ['instructions' => ['required', 'array']],
            collect(BotInstructions::rules())->mapWithKeys(fn ($r, $k) => ["instructions.$k" => $r])->all(),
            [
                'messages' => ['required', 'array', 'min:1', 'max:'.$max],
                'messages.*.role' => ['required', Rule::in(['user', 'assistant'])],
                'messages.*.text' => ['required', 'string', 'max:4000'],
            ],
        ));

        $messages = array_map(fn ($m) => ['role' => $m['role'], 'content' => $m['text']], $data['messages']);
        if ($messages[0]['role'] !== 'user' || end($messages)['role'] !== 'user') {
            return response()->json(['message' => 'The test chat must start and end with a customer message.'], 422);
        }

        try {
            $result = $this->client()->send(BotPrompt::build($data['instructions']), [], $messages, [
                'model' => config('messenger_bot.model'),
                'effort' => config('messenger_bot.effort'),
                'max_tokens' => config('messenger_bot.max_tokens'),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        if ($result['stop_reason'] === 'refusal') {
            return response()->json(['message' => 'Claude declined to answer this message.'], 422);
        }

        $text = collect($result['content'])->where('type', 'text')->pluck('text')->implode("\n\n");

        return ['reply' => trim($text) !== '' ? trim($text) : '(No reply)'];
    }

    /** Checks store photos and a permit with the instructions on screen. Nothing is saved. */
    public function photoCheck(Request $request, PhotoCheck $check)
    {
        $cfg = config('messenger_bot.photo_check');
        $image = fn (string $key) => [
            "$key.media_type" => ['required', Rule::in(['image/jpeg', 'image/png', 'image/webp'])],
            "$key.data" => ['required', 'string', 'max:'.$cfg['max_image_chars'], 'regex:/^[A-Za-z0-9+\/]+=*$/'],
        ];
        $data = $request->validate(array_merge(
            ['instructions' => ['required', 'array']],
            collect(BotInstructions::rules())->mapWithKeys(fn ($r, $k) => ["instructions.$k" => $r])->all(),
            ['store_photos' => ['required', 'array', 'min:1', 'max:'.$cfg['max_store_photos']]],
            $image('store_photos.*'),
            ['permit' => ['nullable', 'array']],
            $request->filled('permit') ? $image('permit') : [],
        ));

        try {
            return $check->run($this->client(), $data['instructions'], $data['store_photos'], $data['permit'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    private function state(): array
    {
        $latest = $this->instructions->latest();

        return [
            'instructions' => $this->instructions->current(),
            'is_draft' => $latest === null,
            'version_id' => $latest?->id,
            'sections' => config('messenger_bot.sections'),
            'limits' => [
                'section' => config('messenger_bot.section_max_chars'),
                'detailed' => config('messenger_bot.detailed_max_chars'),
            ],
            'versions' => $this->instructions->history(),
            'photo_check' => ['max_store_photos' => config('messenger_bot.photo_check.max_store_photos')],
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
