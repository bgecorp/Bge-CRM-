<?php

namespace App\Http\Controllers;

use App\Models\ConversationNote;
use App\Models\MessengerConversation;
use App\Models\MessengerMessage;
use App\Models\WebOrder;
use App\Services\CrmSettings;
use App\Services\MessengerBot\Conversations;
use App\Services\MessengerBot\ManyChatSettings;
use App\Services\Sms\SmsTexts;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;

/** The Conversations page: every chat the bot handles, plus a test chat to try it without Messenger. */
class ConversationController extends Controller
{
    public function __construct(private Conversations $conversations, private CrmSettings $settings, private ManyChatSettings $manychat) {}

    public function index(Request $request)
    {
        $filter = $request->query('filter');
        $list = MessengerConversation::query()
            ->when($filter === 'needs_human', fn ($q) => $q->where('needs_human', true))
            ->when($filter === 'paused', fn ($q) => $q->where('bot_paused', true))
            ->with('application:id,status,store_name')
            ->addSelect(['last_text' => MessengerMessage::select('text')->whereColumn('messenger_conversation_id', 'messenger_conversations.id')->latest('id')->limit(1)])
            ->addSelect(['last_sender' => MessengerMessage::select('sender')->whereColumn('messenger_conversation_id', 'messenger_conversations.id')->latest('id')->limit(1)])
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(300)->get();

        return [
            'conversations' => $this->together($list),
            'counts' => [
                'all' => MessengerConversation::count(),
                'needs_human' => MessengerConversation::where('needs_human', true)->count(),
                'paused' => MessengerConversation::where('bot_paused', true)->count(),
            ],
            'staff_wait_seconds' => (int) $this->settings->get('messenger_staff_wait_seconds'),
            // Whether the bot is answering real Messenger chats (Settings > ManyChat connection).
            'messenger_on' => $this->manychat->enabled(),
        ];
    }

    public function show(MessengerConversation $conversation)
    {
        return $this->full($conversation);
    }

    /**
     * Keeps one customer's chats next to each other, whatever they wrote on (Messenger, text
     * messages). Two chats are the same customer's when they hang on the same application or carry
     * the same mobile number. The customer's chats sit where their newest one belongs, newest first,
     * and each carries `customer_group`, the same number for all of them (null for a chat on its own).
     * Test chats always stay on their own.
     */
    private function together(Collection $list): Collection
    {
        $chats = $list->values();
        $groupOfKey = [];
        $members = [];
        foreach ($chats as $position => $chat) {
            $keys = $this->customerKeys($chat);
            $found = array_values(array_unique(array_intersect_key($groupOfKey, array_flip($keys))));
            $group = $found[0] ?? $position;
            // This chat ties two groups together (one by its application, one by its number): they become one.
            foreach (array_slice($found, 1) as $other) {
                $members[$group] = array_merge($members[$group], $members[$other]);
                unset($members[$other]);
                $groupOfKey = array_map(fn ($g) => $g === $other ? $group : $g, $groupOfKey);
            }
            $members[$group][] = $position;
            foreach ($keys as $key) {
                $groupOfKey[$key] = $group;
            }
        }

        // The list came newest first, so a group's smallest position is its newest chat.
        $ordered = collect($members)->map(fn (array $positions) => collect($positions)->sort()->values())->sortBy(fn ($positions) => $positions[0]);
        $number = 0;

        return $ordered->flatMap(function ($positions) use ($chats, &$number) {
            $shared = $positions->count() > 1 ? ++$number : null;

            return $positions->map(fn (int $position) => $chats[$position]->setAttribute('customer_group', $shared));
        })->values();
    }

    /** What ties a chat to a customer: its application, and the last ten digits of its mobile number. */
    private function customerKeys(MessengerConversation $chat): array
    {
        if ($chat->channel === 'test') {
            return [];
        }
        $keys = $chat->store_application_id ? ["application:{$chat->store_application_id}"] : [];
        $digits = preg_replace('/\D/', '', (string) ($chat->channel === 'sms' ? $chat->external_id : ($chat->details['phone'] ?? '')));
        if (strlen($digits) >= 10) {
            $keys[] = 'phone:'.substr($digits, -10);
        }

        return $keys;
    }

    /** Starts a test chat: you play the customer (and the staff member) to try the bot. */
    public function startTest(Request $request)
    {
        $data = $request->validate(['customer_name' => ['nullable', 'string', 'max:255']]);

        return response()->json($this->full($this->conversations->start('test', null, $data['customer_name'] ?? 'Test customer')), 201);
    }

    /** Test chat only: a message (text, a picture, or both) as the customer. */
    /** In a test chat, a tap on one of the three "who are you" buttons or on an order button. Real chats tap them in Messenger. */
    public function choose(Request $request, MessengerConversation $conversation)
    {
        $this->testOnly($conversation);
        $data = $request->validate([
            'customer_type' => ['required_without:order_button', Rule::in(array_keys(Conversations::CUSTOMER_TYPES))],
            'order_button' => ['required_without:customer_type', 'string', 'max:30'],
        ]);
        if (isset($data['order_button'])) {
            try {
                $this->conversations->orderButtonTapped($conversation, $data['order_button']);
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return $this->full($conversation);
        }
        $this->conversations->chose($conversation, $data['customer_type']);

        return $this->full($conversation);
    }

    public function customerMessage(Request $request, MessengerConversation $conversation)
    {
        $this->testOnly($conversation);
        $data = $request->validate([
            'text' => ['nullable', 'required_without:image', 'string', 'max:4000'],
            'image' => ['nullable', 'array'],
            'image.media_type' => ['required_with:image', Rule::in(['image/jpeg', 'image/png', 'image/webp'])],
            'image.data' => ['required_with:image', 'string', 'max:'.config('messenger_bot.photo_check.max_image_chars'), 'regex:/^[A-Za-z0-9+\/]+=*$/'],
        ]);

        try {
            $this->conversations->customerMessage($conversation, $data['text'] ?? null, $data['image'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->full($conversation);
    }

    /**
     * A reply as a staff member. In a test chat it only appears on screen. In a real chat it is
     * sent to the customer through ManyChat, and the bot then gives staff their head start.
     */
    public function staffMessage(Request $request, MessengerConversation $conversation)
    {
        abort_unless(in_array($conversation->channel, ['test', 'manychat', 'sms'], true), 422, 'Replies cannot be sent to this chat from here.');
        // Messenger refuses longer messages, and a staff reply should arrive as one message. A text message is shorter still.
        $data = $request->validate(['text' => ['required', 'string', 'max:'.match ($conversation->channel) {
            'test' => 4000,
            'sms' => (int) config('sms.max_chars'),
            default => 2000,
        }]]);
        try {
            $this->conversations->staffReply($conversation, $data['text']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => 'Your reply was not sent. '.$e->getMessage()], 422);
        }

        return $this->full($conversation);
    }

    /**
     * Lets the bot answer this chat if its waiting time is over. The page calls this while a
     * chat is open, so the test chat works even before the server's every-minute job is set up.
     */
    public function answer(MessengerConversation $conversation)
    {
        $this->conversations->answer($conversation);
        // The photo check is slow, so it runs after this response has been sent.
        app()->terminating(fn () => $this->conversations->runPendingChecks(1));

        return $this->full($conversation);
    }

    public function update(Request $request, MessengerConversation $conversation)
    {
        $data = $request->validate([
            'bot_paused' => ['sometimes', 'boolean'],
            'needs_human' => ['sometimes', 'boolean', 'declined'],
            'extend_sms_limit' => ['sometimes', 'accepted'],
        ]);
        if (array_key_exists('bot_paused', $data)) {
            $this->conversations->setPaused($conversation, (bool) $data['bot_paused']);
        }
        if (array_key_exists('needs_human', $data)) {
            $conversation->update(['needs_human' => false, 'human_reason' => null]);
        }
        if (array_key_exists('extend_sms_limit', $data)) {
            abort_unless($conversation->channel === 'sms', 422, 'Only text message chats have this daily limit.');
            $this->conversations->extendSmsLimit($conversation);
        }

        return $this->full($conversation);
    }

    /** A note for the team only: it is not sent, and the bot does not read it. */
    public function addNote(Request $request, MessengerConversation $conversation)
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:2000']]);
        $conversation->notes()->create(['user_id' => $request->user()->id, 'text' => $data['text']]);

        return response()->json($this->full($conversation), 201);
    }

    public function deleteNote(MessengerConversation $conversation, ConversationNote $note)
    {
        abort_unless($note->messenger_conversation_id === $conversation->id, 404);
        $note->delete();

        return $this->full($conversation);
    }

    public function destroy(MessengerConversation $conversation)
    {
        $this->conversations->delete($conversation);

        return response()->noContent();
    }

    /** A picture the customer sent. Signed-in super admins only. */
    public function image(MessengerConversation $conversation, MessengerMessage $message)
    {
        abort_unless(
            $message->messenger_conversation_id === $conversation->id && $message->image_path && Storage::disk('local')->exists($message->image_path),
            404,
        );

        return response(Storage::disk('local')->get($message->image_path), 200, [
            'Content-Type' => $message->image_media_type,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function testOnly(MessengerConversation $conversation): void
    {
        abort_unless($conversation->channel === 'test', 422, 'Only test chats can be typed into here. Real chats are answered in Meta Business Suite.');
    }

    private function full(MessengerConversation $conversation): array
    {
        $conversation = $conversation->fresh()->load(['messages', 'application:id,status,store_name,checked_at,check_error,created_at,reviewed_at', 'notes.user:id,name']);

        return array_merge($conversation->toArray(), [
            'staff_wait_seconds' => (int) $this->settings->get('messenger_staff_wait_seconds'),
            // A text-message chat: the customer's mobile number, the way people write it (0917...).
            'mobile' => $conversation->channel === 'sms' ? SmsTexts::local((string) $conversation->external_id) : null,
            // The bot's texts in this chat today, and how many it may send.
            'sms_replies' => $conversation->channel === 'sms' ? $this->conversations->smsReplies($conversation) : null,
            'notes' => $conversation->notes->map(fn (ConversationNote $n) => ['id' => $n->id, 'text' => $n->text, 'by' => $n->user?->name, 'created_at' => $n->created_at]),
            // Opens the customer's form on this same site, so staff can see what the customer sees.
            'form_path' => $conversation->form_token ? '/apply/'.$conversation->form_token.($conversation->customer_type ? '?as='.$conversation->customer_type : '') : null,
            // Orders the bot took in this chat, newest first.
            'orders' => WebOrder::where('messenger_conversation_id', $conversation->id)->latest('id')->get()
                ->map(fn (WebOrder $o) => $o->only(['order_number', 'status', 'total']) + ['packs' => collect($o->items)->sum('quantity')]),
            'server_time' => now()->toIso8601String(),
        ]);
    }
}
