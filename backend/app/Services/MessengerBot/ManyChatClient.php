<?php

namespace App\Services\MessengerBot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** ManyChat's public API: send the bot's replies into Messenger, and check the key. */
class ManyChatClient
{
    private const BASE = 'https://api.manychat.com';

    // Messenger refuses text messages longer than this.
    private const MAX_TEXT = 2000;

    public function __construct(private string $apiKey) {}

    /** The Page this key belongs to: ['id' => ..., 'name' => ...]. */
    public function page(): array
    {
        $data = $this->call('get', '/fb/page/getInfo');

        return ['id' => isset($data['id']) ? (string) $data['id'] : null, 'name' => $data['name'] ?? null];
    }

    /** Sends a text reply to one Messenger contact, split into pieces Messenger accepts. */
    public function sendText(string $subscriberId, string $text): void
    {
        $messages = array_map(fn ($part) => ['type' => 'text', 'text' => $part], self::split($text));
        // ManyChat allows up to 10 messages in one send.
        foreach (array_chunk($messages, 10) as $chunk) {
            $this->call('post', '/fb/sending/sendContent', [
                'subscriber_id' => (int) $subscriberId,
                'data' => ['version' => 'v2', 'content' => ['messages' => $chunk, 'actions' => [], 'quick_replies' => []]],
            ]);
        }
    }

    /**
     * Sends pictures to one Messenger contact. Messenger fetches each one from its address,
     * so the addresses must be reachable from the internet (JPG or PNG).
     *
     * @param  list<string>  $urls
     */
    public function sendImages(string $subscriberId, array $urls): void
    {
        $messages = array_map(fn (string $url) => ['type' => 'image', 'url' => $url, 'buttons' => []], array_values($urls));
        foreach (array_chunk($messages, 10) as $chunk) {
            $this->call('post', '/fb/sending/sendContent', [
                'subscriber_id' => (int) $subscriberId,
                'data' => ['version' => 'v2', 'content' => ['messages' => $chunk, 'actions' => [], 'quick_replies' => []]],
            ]);
        }
    }

    /** Sends a short message with one button that opens a web page inside Messenger. */
    public function sendButton(string $subscriberId, string $text, string $caption, string $url): void
    {
        $this->sendButtons($subscriberId, $text, [['caption' => $caption, 'url' => $url]]);
    }

    /**
     * Sends a short message with up to three buttons that open nothing: a tap makes ManyChat post
     * the button's payload to $url on this site, and what that answers is sent to the customer
     * (nothing, for an order button: the bot's reply to the tap goes out as its own message).
     *
     * @param  list<array{caption: string, payload: array<string, string>}>  $buttons
     */
    public function sendChoice(string $subscriberId, string $text, string $url, array $buttons): void
    {
        $this->call('post', '/fb/sending/sendContent', [
            'subscriber_id' => (int) $subscriberId,
            'data' => ['version' => 'v2', 'content' => [
                'messages' => [[
                    'type' => 'text', 'text' => mb_substr($text, 0, 640),
                    'buttons' => array_map(
                        fn (array $b) => ['type' => 'dynamic_block_callback', 'caption' => mb_substr($b['caption'], 0, 20), 'url' => $url, 'method' => 'post', 'payload' => $b['payload']],
                        array_slice(array_values($buttons), 0, 3),
                    ),
                ]],
                'actions' => [], 'quick_replies' => [],
            ]],
        ]);
    }

    /**
     * Sends a short message with up to three buttons, each opening a web page inside Messenger.
     *
     * @param  list<array{caption: string, url: string}>  $buttons
     */
    public function sendButtons(string $subscriberId, string $text, array $buttons): void
    {
        $this->call('post', '/fb/sending/sendContent', [
            'subscriber_id' => (int) $subscriberId,
            'data' => ['version' => 'v2', 'content' => [
                'messages' => [[
                    // Messenger allows 640 characters of text above the buttons, 3 buttons, and 20 characters on each.
                    'type' => 'text', 'text' => mb_substr($text, 0, 640),
                    'buttons' => array_map(
                        fn (array $b) => ['type' => 'url', 'caption' => mb_substr($b['caption'], 0, 20), 'url' => $b['url'], 'webview_size' => 'full'],
                        array_slice(array_values($buttons), 0, 3),
                    ),
                ]],
                'actions' => [], 'quick_replies' => [],
            ]],
        ]);
    }

    /** @return list<string> */
    public static function split(string $text): array
    {
        $parts = [];
        $text = trim($text);
        while (mb_strlen($text) > self::MAX_TEXT) {
            $cut = mb_substr($text, 0, self::MAX_TEXT);
            // Break at a paragraph, then a line, then a space, so words stay whole.
            $at = max(mb_strrpos($cut, "\n\n") ?: 0, 0);
            if ($at < self::MAX_TEXT / 2) {
                $at = max(mb_strrpos($cut, "\n") ?: 0, mb_strrpos($cut, ' ') ?: 0);
            }
            if ($at < self::MAX_TEXT / 2) {
                $at = self::MAX_TEXT;
            }
            $parts[] = trim(mb_substr($text, 0, $at));
            $text = trim(mb_substr($text, $at));
        }
        if ($text !== '') {
            $parts[] = $text;
        }

        return $parts;
    }

    private function call(string $method, string $path, array $body = []): array
    {
        try {
            $response = Http::withToken($this->apiKey)->acceptJson()->timeout(20)->{$method}(self::BASE.$path, $body);
        } catch (ConnectionException) {
            throw new RuntimeException('Could not reach ManyChat. Check the internet connection.');
        }
        $json = $response->json() ?? [];
        if ($response->status() === 401 || $response->status() === 403) {
            throw new RuntimeException('ManyChat refused the API key. Save a new key in Settings > ManyChat connection.');
        }
        if (! $response->successful() || ($json['status'] ?? null) === 'error') {
            $why = $json['message'] ?? $json['details']['messages'][0]['message'] ?? ('HTTP '.$response->status());
            throw new RuntimeException('ManyChat error: '.mb_substr(is_string($why) ? $why : json_encode($why), 0, 300));
        }

        return $json['data'] ?? [];
    }
}
