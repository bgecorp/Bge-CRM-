<?php

namespace App\Http\Controllers;

use App\Models\MessengerConversation;
use App\Services\MessengerBot\Conversations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * Where ManyChat posts a tap on a button of the bot. There is no sign-in on this address: the long
 * random code of the customer's own chat, which the button carries, is what ties the tap to one chat.
 *
 * One of the three "who are you" buttons (Sari-Sari Store, Grocery, Agent ng Distributor): what this
 * answers is sent to the customer by ManyChat, the button that opens the form for that kind of customer.
 *
 * An order button (how many packs, is the address right): the tap is kept as the customer's message
 * and the answer here is "nothing to send". The bot writes its reply after this response has gone back.
 */
class ManyChatChoiceController extends Controller
{
    public function __invoke(Request $request, Conversations $conversations)
    {
        $code = $request->input('code') ?? $request->input('payload.code');
        $type = $request->input('type') ?? $request->input('payload.type');
        $conversation = is_string($code) && preg_match('/^[A-Za-z0-9]{40}$/', $code)
            ? MessengerConversation::where('form_token', $code)->where('channel', 'manychat')->first()
            : null;
        $order = $request->input('order') ?? $request->input('payload.order');
        if ($conversation !== null && $order !== null) {
            return $this->orderButton($conversation, $order, $conversations);
        }
        if ($conversation === null || ! is_string($type) || ! isset(Conversations::CUSTOMER_TYPES[$type])) {
            // Shows what ManyChat actually sent (names only, never the code) if a tap is not understood.
            Log::warning('ManyChat choice not understood', ['fields' => array_keys($request->all()), 'type' => is_string($type) ? mb_substr($type, 0, 20) : null]);

            return response()->json(['message' => 'Not found.'], 404);
        }

        $answer = $conversations->chose($conversation, $type);
        $message = ['type' => 'text', 'text' => $answer['text']];
        if ($answer['button'] !== null) {
            $message['buttons'] = [['type' => 'url', 'caption' => $answer['button']['caption'], 'url' => $answer['button']['url'], 'webview_size' => 'full']];
        }

        return response()->json(['version' => 'v2', 'content' => ['messages' => [$message], 'actions' => [], 'quick_replies' => []]]);
    }

    private function orderButton(MessengerConversation $conversation, mixed $order, Conversations $conversations)
    {
        $nothing = response()->json(['version' => 'v2', 'content' => ['messages' => [], 'actions' => [], 'quick_replies' => []]]);
        // One person tapping over and over must not run up the Claude bill (the same count as their messages).
        $limit = 'manychat-in:'.$conversation->external_id;
        if (RateLimiter::tooManyAttempts($limit, config('messenger_bot.manychat.max_messages_per_minute'))) {
            return $nothing;
        }
        RateLimiter::hit($limit, 60);
        try {
            $message = $conversations->orderButtonTapped($conversation, is_string($order) ? $order : '');
        } catch (RuntimeException) {
            Log::warning('ManyChat order button not understood', ['conversation' => $conversation->id]);

            return response()->json(['message' => 'Not found.'], 404);
        }
        if ($message !== null) {
            // The reply is written after this response has gone back, so ManyChat is not kept waiting.
            // The every-minute job answers it if this does not.
            $id = $conversation->id;
            app()->terminating(function () use ($id, $conversations) {
                ignore_user_abort(true);
                $fresh = MessengerConversation::find($id);
                if ($fresh) {
                    $conversations->answer($fresh);
                }
            });
        }

        return $nothing;
    }
}
