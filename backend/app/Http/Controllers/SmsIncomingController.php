<?php

namespace App\Http\Controllers;

use App\Models\MessengerConversation;
use App\Services\CrmSettings;
use App\Services\MessengerBot\Conversations;
use App\Services\Sms\SmsOutreach;
use App\Services\Sms\SmsSettings;
use App\Services\Sms\SmsTexts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Where the phone posts each text message that arrives on its SIM. There is no sign-in on this
 * address: the long random code at its end is the check (this site made it and gave it to the
 * phone), and when the owner saved the app's signing key, the request's signature is checked too.
 */
class SmsIncomingController extends Controller
{
    // The phone tries again for about two days when this site was down, with the first try's time.
    private const OLDEST_SECONDS = 3 * 86400;

    public function __construct(private SmsSettings $settings, private CrmSettings $crm, private Conversations $conversations, private SmsOutreach $outreach) {}

    public function __invoke(Request $request, #[\SensitiveParameter] string $token)
    {
        if (! $this->settings->tokenMatches($token) || ! $this->signed($request)) {
            return response()->json(['message' => 'Not allowed.'], 401);
        }

        $data = $request->validate([
            'id' => ['nullable', 'string', 'max:120'],
            'event' => ['required', 'string', 'max:40'],
            'payload' => ['nullable', 'array'],
            'payload.message' => ['nullable', 'string', 'max:5000'],
            'payload.sender' => ['nullable', 'string', 'max:40'],
            'payload.phoneNumber' => ['nullable', 'string', 'max:40'],
            'payload.messageId' => ['nullable', 'string', 'max:120'],
        ]);
        if ($data['event'] !== 'sms:received') {
            return response()->json(['ok' => true, 'ignored' => 'another event']);
        }
        // Networks, banks and shops text from short codes and names. Only a person's mobile number is a customer.
        $from = SmsTexts::mobile($data['payload']['sender'] ?? $data['payload']['phoneNumber'] ?? null);
        $text = trim((string) ($data['payload']['message'] ?? ''));
        if ($from === null || $text === '') {
            return response()->json(['ok' => true, 'ignored' => $from === null ? 'not a mobile number' : 'empty message']);
        }

        // One number flooding the SIM must not run up the Claude bill.
        $limit = 'sms-in:'.$from;
        if (RateLimiter::tooManyAttempts($limit, (int) config('sms.max_messages_per_minute'))) {
            return response()->json(['ok' => true, 'ignored' => 'too many messages']);
        }
        RateLimiter::hit($limit, 60);

        $new = ! MessengerConversation::where('channel', 'sms')->where('external_id', $from)->exists();
        $chat = $this->conversations->start('sms', $from, null);
        $known = $this->outreach->recognise($chat);
        $chat->refresh();
        if ($chat->customer_name === null) {
            // Nobody the CRM knows by name: the number is what the team sees in the list.
            $chat->update(['customer_name' => SmsTexts::local($from)]);
        }
        // The phone repeats a text it could not hand over, with the same number: it is kept once.
        $messageId = isset($data['id']) ? 'sms:'.$data['id'] : (isset($data['payload']['messageId']) ? 'sms:'.$data['payload']['messageId'] : null);

        if ($new && ! $known && ! $this->crm->get('sms_answer_unknown')) {
            // A number the CRM has never seen: it may be anybody (or an advert). A person looks first.
            $chat->update([
                'bot_paused' => true, 'needs_human' => true,
                'details' => array_merge($chat->details ?? [], ['sms_unknown' => true]),
                'human_reason' => 'A text from a number that is not on any application or customer, so the bot did not answer it. Reply yourself, or resume the bot in this chat to let it answer.',
            ]);
            $chat->refresh();
        }

        if (SmsTexts::isStop($text)) {
            $this->conversations->stopped($chat, $text, $messageId);

            return response()->json(['ok' => true]);
        }
        $this->conversations->customerMessage($chat, $text, null, $messageId);

        // The reply is written after this response has gone back, so the phone is not kept waiting.
        // The every-minute job answers it if this does not.
        $id = $chat->id;
        app()->terminating(function () use ($id) {
            ignore_user_abort(true);
            $fresh = MessengerConversation::find($id);
            if ($fresh) {
                $this->conversations->answer($fresh);
            }
        });

        return response()->json(['ok' => true]);
    }

    /** With a signing key saved, the request must carry the app's signature: HMAC-SHA256 of the body and the time. */
    private function signed(Request $request): bool
    {
        $key = $this->settings->signingKey();
        if ($key === null || $key === '') {
            return true;
        }
        $signature = (string) $request->header('X-Signature');
        $time = (string) $request->header('X-Timestamp');
        if ($signature === '' || ! ctype_digit($time) || (int) $time > time() + 300 || (int) $time < time() - self::OLDEST_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $request->getContent().$time, $key), strtolower($signature));
    }
}
