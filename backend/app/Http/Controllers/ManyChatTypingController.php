<?php

namespace App\Http\Controllers;

/**
 * Ends the "typing…" step of the ManyChat flow without sending the customer anything.
 *
 * Messenger shows "typing…" only while ManyChat runs a Delay block, and ManyChat does not allow a
 * Delay to be the last block of a message. So the flow's message is: Delay (typing), then a Dynamic
 * block that asks this address for content. The answer is always "nothing to send": the bot's real
 * reply goes out through the ManyChat API as before. No sign-in and no secret: it reads nothing
 * and changes nothing.
 */
class ManyChatTypingController extends Controller
{
    public function __invoke()
    {
        return response()->json([
            'version' => 'v2',
            'content' => ['messages' => [], 'actions' => [], 'quick_replies' => []],
        ]);
    }
}
