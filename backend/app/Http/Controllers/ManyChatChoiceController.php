<?php

namespace App\Http\Controllers;

use App\Models\MessengerConversation;
use App\Services\MessengerBot\Conversations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Where ManyChat posts a tap on one of the three "who are you" buttons (Sari-Sari Store, Grocery,
 * Agent ng Distributor). What this answers is sent to the customer by ManyChat: the button that
 * opens the form for that kind of customer. There is no sign-in on this address: the long random
 * code of the customer's own chat, which the button carries, is what ties the tap to one chat.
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
}
