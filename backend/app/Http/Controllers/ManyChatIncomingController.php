<?php

namespace App\Http\Controllers;

use App\Models\MessengerConversation;
use App\Services\MessengerBot\Conversations;
use App\Services\MessengerBot\IncomingPictures;
use App\Services\MessengerBot\ManyChatSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * Where ManyChat posts each customer message (its Default Reply runs an External Request to
 * here). There is no sign-in on this address: the shared secret in the X-BGE-Secret header is
 * what proves the request comes from the owner's ManyChat account.
 */
class ManyChatIncomingController extends Controller
{
    public function __construct(private ManyChatSettings $settings, private Conversations $conversations, private IncomingPictures $pictures) {}

    public function __invoke(Request $request)
    {
        if (! $this->settings->secretMatches($request->header('X-BGE-Secret'))) {
            return response()->json(['message' => 'Not allowed.'], 401);
        }

        // Two shapes are accepted: ManyChat's "Full Contact Data" (id, name, last_input_text, …)
        // and a short hand-written body (subscriber_id, name, text).
        $data = $request->validate([
            'subscriber_id' => ['required_without:id', 'regex:/^[0-9]{5,30}$/'],
            'id' => ['required_without:subscriber_id', 'regex:/^[0-9]{5,30}$/'],
            'page_id' => ['nullable', 'regex:/^[0-9]{5,30}$/'],
            'name' => ['nullable', 'string', 'max:255'],
            'text' => ['nullable', 'string', 'max:5000'],
            'last_input_text' => ['nullable', 'string', 'max:5000'],
            'image_url' => ['nullable', 'string', 'max:2000'],
            'live_chat_url' => ['nullable', 'string', 'max:500'],
            'message_id' => ['nullable', 'string', 'max:120'],
        ]);
        $subscriber = (string) ($data['subscriber_id'] ?? $data['id']);
        // A message for another Page's ManyChat account is not ours.
        $pageId = $this->settings->pageId();
        if (isset($data['page_id']) && $pageId && (string) $data['page_id'] !== $pageId) {
            return response()->json(['message' => 'Not allowed.'], 401);
        }

        // One person flooding the chat must not run up the Claude bill.
        $limit = 'manychat-in:'.$subscriber;
        if (RateLimiter::tooManyAttempts($limit, config('messenger_bot.manychat.max_messages_per_minute'))) {
            return response()->json(['ok' => true, 'ignored' => 'too many messages']);
        }
        RateLimiter::hit($limit, 60);

        $text = self::clean($data['text'] ?? null) ?? self::clean($data['last_input_text'] ?? null);
        $imageUrl = self::clean($data['image_url'] ?? null);
        // ManyChat hands over a picture the customer sent as a link in the text.
        if ($text !== null && preg_match('#^https://\S+$#', $text)) {
            if (IncomingPictures::allowed($text)) {
                $imageUrl ??= $text;
                $text = null;
            } else {
                // Shows which host to add if ManyChat serves pictures from somewhere new.
                Log::info('ManyChat sent a link that is not a known picture host', ['host' => parse_url($text, PHP_URL_HOST)]);
            }
        }
        if ($imageUrl !== null && ! IncomingPictures::allowed($imageUrl)) {
            $imageUrl = null;
        }

        $image = null;
        if ($imageUrl !== null) {
            try {
                $image = $this->pictures->fetch($imageUrl);
            } catch (RuntimeException $e) {
                Log::info('ManyChat picture not saved', ['subscriber' => $subscriber, 'error' => $e->getMessage()]);
                // The bot still needs to know a picture came, so it can ask for it again.
                $text = trim(($text ?? '').' [The customer sent a picture, but it could not be opened: '.$e->getMessage().']');
            }
        }
        if ($text === null && $image === null) {
            return response()->json(['ok' => true, 'ignored' => 'empty message']);
        }

        $name = self::clean($data['name'] ?? null);
        $conversation = $this->conversations->start('manychat', $subscriber, $name);
        $this->remember($conversation, $name, $subscriber, $data['live_chat_url'] ?? null);

        $messageId = isset($data['message_id']) ? 'manychat:'.$data['message_id'] : null;
        if ($messageId === null && $this->sameAsLast($conversation, $text, $image !== null)) {
            return response()->json(['ok' => true, 'ignored' => 'repeat']);
        }
        $this->conversations->customerMessage($conversation, $text, $image, $messageId);

        // The reply is written after this response has gone back, so ManyChat is not kept waiting.
        // The every-minute job answers it if this does not.
        $id = $conversation->id;
        app()->terminating(function () use ($id) {
            // ManyChat stops waiting after 10 seconds; the reply must still be written and sent.
            ignore_user_abort(true);
            $fresh = MessengerConversation::find($id);
            if ($fresh) {
                $this->conversations->answer($fresh);
                $this->conversations->runPendingChecks(1);
            }
        });

        return response()->json(['ok' => true]);
    }

    /** Keeps the customer's name and the links to their chat up to date. */
    private function remember(MessengerConversation $conversation, ?string $name, string $subscriber, ?string $liveChatUrl): void
    {
        $changes = [];
        if ($name !== null && $conversation->customer_name !== $name) {
            $changes['customer_name'] = $name;
        }
        if ($conversation->chat_url === null) {
            $given = is_string($liveChatUrl) && preg_match('#^https://(app\.)?manychat\.com/fb[0-9]+/chat/[0-9]+#i', $liveChatUrl) ? $liveChatUrl : null;
            $pageId = $this->settings->pageId();
            $changes['chat_url'] = $given ?? ($pageId ? "https://app.manychat.com/fb{$pageId}/chat/{$subscriber}" : null);
        }
        if ($changes) {
            $conversation->update($changes);
        }
    }

    /** ManyChat sends no message number, so an identical message seconds later is taken as a repeat delivery. */
    private function sameAsLast(MessengerConversation $conversation, ?string $text, bool $hasImage): bool
    {
        $last = $conversation->messages()->where('sender', 'customer')->latest('id')->first();

        return $last !== null && ! $hasImage && $last->image_path === null && $last->text === $text
            && $last->created_at !== null && $last->created_at->gt(now()->subSeconds(4));
    }

    /** ManyChat sends an empty or unfilled {{field}} when it has no value. */
    private static function clean(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' || preg_match('/^\{\{.*\}\}$/s', $value) ? null : $value;
    }
}
