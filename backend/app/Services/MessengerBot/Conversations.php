<?php

namespace App\Services\MessengerBot;

use App\Models\BotPicture;
use App\Models\MessengerConversation;
use App\Models\MessengerMessage;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\WebOrder;
use App\Services\Assistant\ClaudeClient;
use App\Services\CrmSettings;
use App\Services\Sms\SmsSettings;
use App\Services\Sms\SmsTexts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The live Messenger conversations. The rule that shapes everything here: a customer is
 * never left with silence. Every customer message is answered, by a staff member or by
 * the bot. When a staff member is in the chat, the bot gives them a short head start
 * (Settings: messenger_staff_wait_seconds) and answers itself if they have not replied.
 *
 * This class does not know how messages travel. A channel (the test chat, Messenger through
 * ManyChat, text messages through the phone) calls customerMessage() and staffMessage(), and
 * deliver() hands replies back.
 */
class Conversations
{
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const DETAIL_KEYS = ['store_name', 'owner_name', 'phone', 'address'];

    // Where the numbers of the pictures uploaded with the form are kept, inside the chat's saved details.
    public const FORM_PICTURES = ['store_photo' => 'form_store_picture', 'permit' => 'form_permit_picture'];

    /** How the "limit reached" text (config sms.limit_reply) starts: this finds it in a chat. */
    public const SMS_LIMIT_START = 'Pasensya na po, naabot na ang limit ng text replies';

    private const SMS_LIMIT_REASON = 'The bot used up its ';

    /** Who the customer says they are, and how the team reads it. */
    public const CUSTOMER_TYPES = ['sari_sari' => 'Sari-sari store owner', 'grocery' => 'Grocery store owner', 'agent' => 'Distributor agent'];

    /** Set by the send_form tool while a reply is being written: attach the form button to it. */
    private bool $formAsked = false;

    /**
     * Set by the send_pictures tool while a reply is being written: the owner's pictures that go
     * out right after it, by picture id.
     *
     * @var array<int, BotPicture>
     */
    private array $picturesAsked = [];

    /**
     * Set by the place_order and send_order_summary tools while a reply is being written: the order
     * summary that goes out right after it.
     *
     * @var array{text: string, order: WebOrder, changed: bool}|null
     */
    private ?array $orderSummary = null;

    /**
     * Set by the send_order_buttons tool while a reply is being written: the buttons that go out on it.
     *
     * @var list<array{caption: string, value: string}>|null
     */
    private ?array $buttonsAsked = null;

    /** Set by the stop_follow_ups tool while a reply is being written. */
    private bool $followUpsStopped = false;

    public function __construct(private BotInstructions $instructions, private StoreApplications $applications, private CrmSettings $settings, private ManyChatSettings $manychat, private SmsSettings $sms) {}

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
        // The customer wrote: the follow-ups that were waiting are off, and a new round starts after the answer.
        $conversation->update(['last_customer_at' => $now, 'answer_due_at' => $due, 'follow_up_due_at' => null, 'follow_ups_sent' => 0]);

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
        $conversation->update(['last_staff_at' => now(), 'answer_due_at' => null, 'needs_human' => false, 'human_reason' => null, 'follow_up_due_at' => null]);
        // The owner's rule: only the customer stops the follow-ups. The next one is counted from this reply.
        $this->scheduleFollowUp($conversation->refresh());

        return $message;
    }

    /** Test chats are always answered. Real chats only while the owner has the bot switched on. */
    private function botAnswers(MessengerConversation $conversation): bool
    {
        return $conversation->channel === 'test' || ($conversation->channel === 'manychat' && $this->manychat->enabled())
            || ($conversation->channel === 'sms' && $this->sms->enabled());
    }

    /** Messenger counts the last 24 hours. Text messages count from midnight (the owner's rule), so the bot answers again the next day. */
    private function overDailyLimit(MessengerConversation $conversation): bool
    {
        if ($conversation->channel === 'sms') {
            $today = $this->smsReplies($conversation);

            return $today['used'] >= $today['limit'];
        }

        return $conversation->channel !== 'test'
            && $conversation->messages()->where('sender', 'bot')->where('created_at', '>=', now()->subDay())->count() >= config('messenger_bot.manychat.max_bot_replies_per_day');
    }

    /**
     * The bot's texts in this chat today, and how many it may send: the normal limit plus what
     * staff added today. The "limit reached" text itself does not count.
     *
     * @return array{used: int, limit: int, more: int}
     */
    public function smsReplies(MessengerConversation $conversation): array
    {
        $extended = $conversation->sms_extended_at !== null && $conversation->sms_extended_at->gte($this->smsDayStart());

        return [
            'used' => $conversation->messages()->where('sender', 'bot')->where('created_at', '>=', $this->smsDayStart())
                ->where(fn ($q) => $q->whereNull('text')->orWhere('text', 'not like', self::SMS_LIMIT_START.'%'))->count(),
            'limit' => (int) config('sms.max_bot_replies_per_day') + ($extended ? $conversation->sms_extra_replies : 0),
            'more' => (int) config('sms.extra_bot_replies'),
        ];
    }

    /**
     * Staff let the bot go on in a text chat today. It gets a full new set from here, and answers
     * what the customer asked after the limit was reached. After midnight the normal limit is back.
     */
    public function extendSmsLimit(MessengerConversation $conversation): void
    {
        $today = $this->smsReplies($conversation);
        $conversation->update([
            'sms_extra_replies' => max($today['used'], $today['limit']) + $today['more'] - (int) config('sms.max_bot_replies_per_day'),
            'sms_extended_at' => now(),
        ]);
        if (str_starts_with((string) $conversation->human_reason, self::SMS_LIMIT_REASON)) {
            $conversation->update(['needs_human' => false, 'human_reason' => null]);
        }
        // The "limit reached" text came after the customer's question, but did not answer it.
        $answered = (int) $conversation->messages()->where('sender', '!=', 'customer')
            ->where(fn ($q) => $q->whereNull('text')->orWhere('text', 'not like', self::SMS_LIMIT_START.'%'))->max('id');
        if (! $conversation->bot_paused && $conversation->answer_due_at === null && $this->botAnswers($conversation)
            && $conversation->messages()->where('sender', 'customer')->where('id', '>', $answered)->exists()) {
            $conversation->update(['answer_due_at' => now()]);
        }
    }

    private function smsDayStart(): Carbon
    {
        return now(config('sms.timezone'))->startOfDay()->timezone(config('app.timezone'));
    }

    /** Tells the customer that the bot's texts for today are used up: once a day, and once more after staff added texts and those ran out too. */
    private function tellSmsLimit(MessengerConversation $conversation): void
    {
        $dayStart = $this->smsDayStart();
        $since = $conversation->sms_extended_at?->gt($dayStart) ? $conversation->sms_extended_at : $dayStart;
        if (! $conversation->messages()->where('sender', 'bot')->where('text', 'like', self::SMS_LIMIT_START.'%')->where('created_at', '>=', $since)->exists()) {
            $this->announce($conversation, config('sms.limit_reply'));
        }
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
        if ($conversation->channel === 'sms') {
            // What goes out is what is kept: a text carries plain characters only.
            $text = SmsTexts::plain($text);
            if ($text === '') {
                throw new RuntimeException('A text message cannot carry this (only plain letters, numbers and punctuation).');
            }
            $this->sendSms($conversation, $text);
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
            $sms = $conversation->channel === 'sms';
            // Whoever clears the waiting answer first handles it, so the customer is not told twice.
            $mine = MessengerConversation::whereKey($conversation->id)->whereNotNull('answer_due_at')->update(['answer_due_at' => null]);
            $conversation->refresh()->update([
                'needs_human' => true,
                'human_reason' => $sms
                    ? self::SMS_LIMIT_REASON.$this->smsReplies($conversation)['limit'].' texts for today in this chat. It answers again when the customer texts after midnight. To let it go on now, press "Give '.config('sms.extra_bot_replies').' more texts today", or reply here yourself.'
                    : 'The bot has answered this customer very many times today, so it stopped. Please take over this chat.',
            ]);
            if ($sms && $mine) {
                $this->tellSmsLimit($conversation);
            }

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
        // The first reply to a customer whose details are not in yet carries the form button.
        $offerForm = $this->formDue($conversation);
        $this->formAsked = false;
        $this->picturesAsked = [];
        $this->orderSummary = null;
        $this->buttonsAsked = null;
        $this->followUpsStopped = false;
        try {
            $reply = $this->forChannel($conversation, self::withoutCompanyName($this->reply($conversation, $offerForm)));
        } catch (RuntimeException $e) {
            Log::warning('Messenger bot could not reply', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
            $error = mb_substr($e->getMessage(), 0, 500);
            // Often it is a passing problem (Claude busy, the connection). The message stays waiting and the
            // every-minute job tries again; the customer is told only if it still fails after a while.
            // (A test chat shows the problem at once, so whoever is testing sees it.)
            if ($conversation->channel !== 'test' && $conversation->answer_due_at->gt(now()->subSeconds(config('messenger_bot.conversation.retry_seconds')))) {
                $conversation->update(['answering_at' => null, 'bot_error' => $error]);

                return false;
            }
            $reply = $this->forChannel($conversation, config('messenger_bot.conversation.fallback_reply'));
            $this->buttonsAsked = null; // The standard holding message carries no buttons either.
        }

        // The standard holding message never carries the form or pictures.
        [$formUrl, $pictures] = $this->record($conversation, $reply, ! $error && ($offerForm || $this->formAsked), ! $error);
        $newer = $conversation->messages()->where('sender', 'customer')->where('id', '>', $lastSeen)->exists();
        $conversation->update(array_merge([
            'last_bot_at' => now(),
            'answering_at' => null,
            // The customer wrote again while the reply was being written: answer that next.
            'answer_due_at' => $newer && ! $error ? now() : null,
            'bot_error' => $error,
        ], $error ? ['needs_human' => true, 'human_reason' => 'The bot could not reply, so it sent the standard holding message.'] : []));

        $this->deliver($conversation, $reply, $formUrl, $pictures, false, $this->orderSummary, $this->buttonsAsked);
        // The customer may now go quiet: the first follow-up of this round gets its time.
        if (! $error && ! $newer) {
            $this->scheduleFollowUp($conversation->refresh());
        }

        return true;
    }

    /**
     * Saves a reply of the bot in the chat, with the form button and the pictures that go with it.
     *
     * @return array{0: ?string, 1: list<BotPicture>} the form's address when its button goes out, and the pictures
     */
    private function record(MessengerConversation $conversation, string $reply, bool $withForm, bool $withPictures, bool $followUp = false): array
    {
        $conversation->refresh();
        $formUrl = null;
        if ($withForm && $this->formOpen($conversation)) {
            $conversation->update(['form_token' => $conversation->form_token ?: Str::random(40), 'form_sent_at' => now()]);
            $formUrl = $this->formUrl($conversation);
        }
        // Until we know who the customer is, the three buttons go out; after that, the button for their form.
        $choice = $formUrl !== null && $conversation->customer_type === null;
        $message = $this->store($conversation, 'bot', $reply, null, null, $formUrl !== null && ! $choice, $choice);
        if ($followUp) {
            $message->update(['follow_up' => true]);
        }
        // Order buttons ride on the reply itself. A reply that saved the order needs none, and a text message cannot carry any.
        if ($this->orderSummary !== null || $conversation->channel === 'sms') {
            $this->buttonsAsked = null;
        }
        if ($this->buttonsAsked !== null) {
            // The buttons carry the chat's own long random code, which ties a tap to this chat.
            $conversation->update(['form_token' => $conversation->form_token ?: Str::random(40)]);
            $message->update(['buttons' => $this->buttonsAsked]);
        }
        if ($this->orderSummary !== null) {
            $this->store($conversation, 'bot', $this->orderSummary['text']);
        }
        // The pictures the bot picked follow its reply, each as a message of its own.
        $pictures = $withPictures ? array_values($this->picturesAsked) : [];
        foreach ($pictures as $picture) {
            $conversation->messages()->create(['sender' => 'bot', 'image_path' => $picture->image_path, 'image_media_type' => $picture->image_media_type, 'image_label' => $picture->name]);
        }

        return [$formUrl, $pictures];
    }

    /** Sends every follow-up whose time has come. Returns how many went out. */
    public function followUpDue(): int
    {
        $count = 0;
        // A few at a time: customers waiting for an answer come first, and this runs again within seconds.
        $ids = MessengerConversation::whereNotNull('follow_up_due_at')->where('follow_up_due_at', '<=', now())
            ->where('channel', '!=', 'sms')->whereNull('answer_due_at')->orderBy('follow_up_due_at')->limit(3)->pluck('id');
        foreach ($ids as $id) {
            $count += $this->followUp(MessengerConversation::find($id)) ? 1 : 0;
        }

        return $count;
    }

    /**
     * Writes and sends one follow-up to a customer who went quiet without filling in the form.
     * A follow-up is a bonus, never a duty: when anything is in the way it is skipped quietly.
     */
    public function followUp(MessengerConversation $conversation): bool
    {
        if ($conversation->follow_up_due_at === null || $conversation->follow_up_due_at->isFuture() || $conversation->answer_due_at !== null) {
            return false;
        }
        $steps = $this->followUpSteps();
        if (! $this->followUpWanted($conversation) || ! isset($steps[$conversation->follow_ups_sent])
            || ! $this->insideMessagingWindow($conversation, now()) || $this->overDailyLimit($conversation)) {
            $conversation->update(['follow_up_due_at' => null]);

            return false;
        }
        // Same claim as answer(): the scheduler and a web request never write to one chat together.
        $claimed = MessengerConversation::whereKey($conversation->id)
            ->where(fn ($q) => $q->whereNull('answering_at')->orWhere('answering_at', '<', now()->subMinutes(3)))
            ->update(['answering_at' => now()]);
        if (! $claimed) {
            return false;
        }

        $lastSeen = (int) $conversation->messages()->max('id');
        $number = $conversation->follow_ups_sent + 1;
        $this->formAsked = false;
        $this->picturesAsked = [];
        $this->orderSummary = null;
        $this->buttonsAsked = null;
        $this->followUpsStopped = false;
        $reply = null;
        try {
            $reply = self::withoutCompanyName($this->reply($conversation, false, $this->followUpNote($conversation, $number, count($steps))));
        } catch (RuntimeException $e) {
            // This one is skipped; the next one still gets its turn.
            Log::warning('Messenger bot could not write a follow-up', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
        }

        $conversation->refresh();
        $wrote = $conversation->messages()->where('sender', '!=', 'bot')->where('id', '>', $lastSeen)->exists();
        if ($reply === null || $wrote || $this->followUpsStopped || ! $this->followUpWanted($conversation)) {
            // Nothing goes out: it could not be written, the customer or the team wrote meanwhile,
            // the customer filled in the form, or the bot saw the customer wants no more messages.
            $conversation->update(['answering_at' => null, 'follow_ups_sent' => $wrote ? $conversation->follow_ups_sent : $number, 'follow_up_due_at' => null]);
            if ($reply === null && ! $wrote) {
                $this->scheduleFollowUp($conversation->refresh());
            }

            return false;
        }

        [$formUrl, $pictures] = $this->record($conversation, $reply, $this->formAsked, true, true);
        $conversation->update(['last_bot_at' => now(), 'answering_at' => null, 'follow_ups_sent' => $number, 'follow_up_due_at' => null]);
        if ($this->deliver($conversation, $reply, $formUrl, $pictures, true, $this->orderSummary, $this->buttonsAsked)) {
            $this->scheduleFollowUp($conversation->refresh());
        }

        return true;
    }

    /** Gives the chat the time of its next follow-up, or none when no follow-up should go out. */
    private function scheduleFollowUp(MessengerConversation $conversation): void
    {
        $due = null;
        $minutes = $this->followUpSteps()[$conversation->follow_ups_sent] ?? null;
        if ($minutes !== null && $this->followUpWanted($conversation)) {
            $at = $this->afterQuietHours(now()->addMinutes($minutes));
            $due = $this->insideMessagingWindow($conversation, $at) ? $at : null;
        }
        if ($due !== null || $conversation->follow_up_due_at !== null) {
            $conversation->update(['follow_up_due_at' => $due]);
        }
    }

    /**
     * Follow-ups are for a customer who has not filled in the form, in a real chat the bot is answering.
     * Test chats get none: nobody is waiting in them, and every follow-up is a paid reply.
     */
    private function followUpWanted(MessengerConversation $conversation): bool
    {
        return $this->settings->get('messenger_follow_ups')
            && $conversation->channel === 'manychat' && $this->manychat->enabled()
            // The owner's rule: only the customer stops them (follow_ups_stopped). A note for the team
            // ("Needs a person") or a reply from a team member does not.
            && ! $conversation->bot_paused && ! $conversation->follow_ups_stopped
            && $conversation->last_customer_at !== null
            && $conversation->form_submitted_at === null && $conversation->store_application_id === null;
    }

    /** @return list<int> minutes to wait before each follow-up, in order */
    private function followUpSteps(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) $this->settings->get('messenger_follow_up_minutes'))), fn (int $m) => $m > 0));
    }

    /** Messenger lets a Page write to a customer only for 24 hours after the customer's last message. */
    private function insideMessagingWindow(MessengerConversation $conversation, \DateTimeInterface $at): bool
    {
        return $conversation->last_customer_at !== null
            && $conversation->last_customer_at->copy()->addHours(config('messenger_bot.follow_ups.window_hours'))->gt($at);
    }

    /** A time that falls in the owner's quiet hours moves to the hour they end. */
    private function afterQuietHours(Carbon $at): Carbon
    {
        $from = (int) $this->settings->get('messenger_follow_up_quiet_from');
        $to = (int) $this->settings->get('messenger_follow_up_quiet_to');
        $local = $at->copy()->setTimezone(config('messenger_bot.follow_ups.timezone'));
        $hour = $local->hour;
        $quiet = $from < $to ? ($hour >= $from && $hour < $to) : ($from > $to && ($hour >= $from || $hour < $to));
        if (! $quiet) {
            return $at;
        }
        // Late in the evening the quiet hours end tomorrow; after midnight, today.
        $end = $local->copy()->setTime($to, 0);
        if ($from > $to && $hour >= $from) {
            $end->addDay();
        }

        return $end->setTimezone($at->getTimezone());
    }

    /** What the bot is told when it writes a follow-up: there is no new customer message to answer. */
    private function followUpNote(MessengerConversation $conversation, int $number, int $of): string
    {
        $minutes = (int) max(1, ($conversation->last_bot_at ?? $conversation->last_customer_at)->diffInMinutes(now()));
        $quiet = $minutes < 90 ? "about {$minutes} minute".($minutes === 1 ? '' : 's') : 'about '.round($minutes / 60).' hours';
        $last = $number >= $of ? ' This is the last follow-up for now, so make it a warm goodbye that leaves the door open.' : '';

        return "[Note from the system, not from the customer. The customer has been quiet for {$quiet} and has not filled in the form yet. "
            ."Write follow-up message {$number} of {$of} to win them back: one or two short sentences, in your usual tone, that make them want to reply or fill in the form. "
            .'Be pushy and makulit, the charming way: lively, mambola, do not give up on them, but never rude, and never scold them for not replying. '
            .'Take a different angle from every message you already sent in this chat (a benefit, the artistas, how many packs were sold, a playful line, a question about their store), and do not repeat yourself. '
            .'Call send_form if the form button would help now'.(BotPicture::exists() ? ', and send_pictures if a picture fits' : '').'. '
            .'If the customer already said in this chat that they are not interested, or asked you to stop messaging them, call stop_follow_ups and write only "OK": nothing is sent then.'
            .$last.']';
    }

    /** Runs Claude's photo and permit check for Messenger applications that have none yet. */
    public function runPendingChecks(int $limit = 3): int
    {
        $pending = StoreApplication::where('source', 'messenger')->where('status', 'new')
            ->whereNull('checked_at')->whereNull('check_error')->with('files')->limit($limit)->get();
        foreach ($pending as $application) {
            $this->applications->check($application, $this->client());
            // Real Messenger chats only: an approval in a test chat would make a customer out of a test.
            $conversation = MessengerConversation::where('store_application_id', $application->id)->where('channel', '!=', 'sms')->first();
            if ($conversation?->channel === 'manychat' && $this->applications->autoApprove($application)) {
                // Nobody on the team approved it, so the chat tells them what is left to do.
                $this->noteForTeam($conversation, $application->approved_message === 'waiting'
                    ? 'Approved automatically by the AI check. The bot tells the customer; send the free packs.'
                    : 'Approved automatically by the AI check. Message the customer that they are approved and send the free packs.');
            }
        }
        $this->sendApprovedMessages();

        return $pending->count();
    }

    /**
     * Tells the customers the AI check approved that they are approved, in the owner's wording
     * (Settings > Automatic approval). It waits while the bot still owes the chat an answer, so the
     * good news never lands in front of the bot's "we received your form". Each application gets one try.
     */
    public function sendApprovedMessages(int $limit = 5): int
    {
        $sent = 0;
        foreach (StoreApplication::where('status', 'approved')->where('approved_message', 'waiting')->limit($limit)->get() as $application) {
            $conversation = MessengerConversation::where('store_application_id', $application->id)->where('channel', '!=', 'sms')->first();
            if ($conversation === null || $conversation->channel !== 'manychat') {
                $application->update(['approved_message' => 'skipped']);

                continue;
            }
            $why = match (true) {
                ! $this->insideMessagingWindow($conversation, now()) => 'more than a day passed since the customer last wrote',
                $conversation->bot_paused => 'the bot is paused in this chat',
                ! $this->botAnswers($conversation) => 'the bot is switched off',
                default => null,
            };
            if ($why !== null) {
                $application->update(['approved_message' => 'skipped']);
                $this->noteForTeam($conversation, "Approved automatically, but the customer was not told ({$why}). Message them that they are approved and send the free packs.");

                continue;
            }
            if ($conversation->answer_due_at !== null || $conversation->answering_at?->gt(now()->subMinutes(3))) {
                continue; // The bot answers the customer first; the next look sends this.
            }

            $text = self::withoutCompanyName(strtr((string) $this->settings->get('applications_approved_message'), [
                '{store}' => trim((string) $application->store_name) ?: "tindahan n'yo",
                '{name}' => trim((string) $application->owner_name),
            ]));
            // A missing name must not leave a gap such as "Good news po, !".
            $text = trim(preg_replace(['/ +([,!?.])/', '/,(?=[!?.])/', '/ {2,}/'], ['$1', '', ' '], $text));
            $this->store($conversation, 'bot', $text);
            $conversation->update(['last_bot_at' => now()]);
            if ($this->deliver($conversation, $text)) {
                $application->update(['approved_message' => 'sent']);
                $sent++;
            } else {
                $application->update(['approved_message' => 'failed']);
                $this->noteForTeam($conversation->refresh(), 'Approved automatically, but the approved message could not be sent. Message the customer that they are approved and send the free packs.');
            }
        }

        return $sent;
    }

    /** The form can be filled in (again) until the team has decided the application. */
    public function formOpen(MessengerConversation $conversation): bool
    {
        $application = $conversation->application;

        return $application === null || $application->status === 'new';
    }

    public function formUrl(MessengerConversation $conversation): string
    {
        return config('messenger_bot.form.base_url').'/'.$conversation->form_token;
    }

    /** The form's address for one kind of customer (or the plain form when we do not know the kind). */
    public function formUrlFor(MessengerConversation $conversation, ?string $type): string
    {
        return $this->formUrl($conversation).($type !== null ? "?as={$type}" : '');
    }

    /**
     * The customer tapped one of the three "who are you" buttons in Messenger. The kind is saved,
     * the tap and the answer are kept in the chat for staff, and the answer is returned: the
     * button that opens the form for that kind of customer. The bot is not asked; this is instant.
     *
     * @return array{text: string, button: array{caption: string, url: string}|null}
     */
    public function chose(MessengerConversation $conversation, string $type): array
    {
        if (! isset(self::CUSTOMER_TYPES[$type])) {
            throw new RuntimeException('Unknown kind of customer.');
        }
        $form = config('messenger_bot.form');
        $open = $this->formOpen($conversation);
        // A tap says who they are until a form is in; after that, only sending a form changes it.
        if ($open && $conversation->form_submitted_at === null) {
            $this->setCustomerType($conversation, $type);
        }
        $answer = $open
            ? ['text' => $form['button_text'], 'button' => ['caption' => $form['button_caption'], 'url' => '']]
            : ['text' => $form['closed_text'], 'button' => null];

        $tap = "[The customer tapped the button: {$form['choices'][$type]}]";
        // A second tap on the same button gets the same answer, but is not written down twice.
        $repeat = $conversation->messages()->reorder('id', 'desc')->limit(2)->pluck('text')->contains($tap);
        if (! $repeat) {
            $this->store($conversation, 'customer', $tap);
            $this->store($conversation, 'bot', $answer['text'], null, null, $open);
        }
        $conversation->update(array_merge(
            ['last_customer_at' => now(), 'last_bot_at' => now()],
            $open ? ['form_token' => $conversation->form_token ?: Str::random(40), 'form_sent_at' => now()] : [],
        ));
        if ($open) {
            $answer['button']['url'] = $this->formUrlFor($conversation, $type);
        }

        return $answer;
    }

    /**
     * The customer tapped an order button (how many packs, is the address right). The tap is kept
     * in the chat as their message, and the bot answers it like any other message.
     *
     * @return MessengerMessage|null null when it is the same tap again, seconds later
     */
    public function orderButtonTapped(MessengerConversation $conversation, string $value): ?MessengerMessage
    {
        $caption = app(ChatOrders::class)->tapCaption($value);
        if ($caption === null) {
            throw new RuntimeException('Unknown button.');
        }
        $tap = "[The customer tapped the button: {$caption}]";
        $last = $conversation->messages()->reorder('id', 'desc')->first();
        if ($last !== null && $last->sender === 'customer' && $last->text === $tap && $last->created_at?->gt(now()->subSeconds(15))) {
            return null;
        }

        return $this->customerMessage($conversation, $tap);
    }

    /** Saves who the customer says they are. Anything that is not one of the three kinds is ignored. */
    public function setCustomerType(MessengerConversation $conversation, ?string $type): bool
    {
        if ($type === null || ! isset(self::CUSTOMER_TYPES[$type])) {
            return false;
        }
        if ($conversation->customer_type !== $type) {
            $conversation->update(['customer_type' => $type]);
        }

        return true;
    }

    /** The kind of customer a store type belongs to. */
    public static function customerTypeOf(?string $storeType): ?string
    {
        return match ($storeType) {
            'small_sari_sari', 'regular_sari_sari' => 'sari_sari',
            'mini_grocery', 'regular_grocery' => 'grocery',
            default => null,
        };
    }

    /** True until the button has gone out once, for a customer whose details are still missing. */
    private function formDue(MessengerConversation $conversation): bool
    {
        return in_array($conversation->channel, ['test', 'manychat'], true)
            && $conversation->form_sent_at === null && $conversation->form_submitted_at === null
            && $this->formOpen($conversation)
            && array_diff(self::DETAIL_KEYS, array_keys(array_filter($conversation->details ?? []))) !== [];
    }

    /**
     * The customer sent the form. The details are saved and the bot is told, so it can ask for what
     * is still missing. Pictures uploaded with the form (the store, the business permit) go into the
     * chat as the customer's own pictures, and the application is sent to the team straight away:
     * no reply from the bot is needed for it to reach Applications.
     *
     * @param  array{store_name: string, store_type: string, owner_name: string, phone: string, province: string, city: string, barangay: string, house: string, street: string, landmark: string}  $form
     * @param  array{store_photo?: array{media_type: string, data: string}, permit?: array{media_type: string, data: string}}  $pictures
     */
    public function formSubmitted(MessengerConversation $conversation, array $form, array $pictures = []): void
    {
        // One line the way an address is written: house, street, barangay, city, province, then the landmark.
        $form['address'] = implode(', ', array_filter([
            $form['house'] ?? '', $form['street'] ?? '', "Brgy. {$form['barangay']}", $form['city'], $form['province'],
        ]))." (Landmark: {$form['landmark']})";
        $details = array_merge($conversation->details ?? [], $form);
        $conversation->update([
            'details' => $details, 'form_submitted_at' => now(),
            'customer_type' => self::customerTypeOf($form['store_type']) ?? $conversation->customer_type,
        ]);

        $said = fn (string $key) => isset($pictures[$key]) ? 'uploaded with this form (it follows this message)'
            : (isset($details[self::FORM_PICTURES[$key]]) ? 'uploaded with the form earlier' : 'not uploaded');
        $type = PhotoCheck::LABELS[$form['store_type']] ?? $form['store_type'];
        $this->customerMessage($conversation, "[The customer filled in the application form]\nStore: {$form['store_name']}\nType of store: {$type}\nFull name: {$form['owner_name']}\nContact number: {$form['phone']}\nAddress: {$form['address']}\nPicture of the store: {$said('store_photo')}\nPicture of the business permit: {$said('permit')}");

        foreach (['store_photo' => 'picture of the store', 'permit' => 'picture of the business permit'] as $key => $what) {
            if (isset($pictures[$key])) {
                $details[self::FORM_PICTURES[$key]] = $this->store($conversation, 'customer', "[Uploaded with the application form: {$what}]", $pictures[$key])->id;
            }
        }
        $conversation->update(['details' => $details]);

        $application = $conversation->application;
        if ($application && $application->status !== 'new') {
            return; // Decided by the team (the form is closed by then anyway).
        }
        // New pictures make a new application. What the form did not bring is kept from the one still waiting.
        $kept = fn (string $kind) => $application
            ? $application->files->where('kind', $kind)->map(fn ($f) => ['media_type' => $f->media_type, 'data' => base64_encode(Storage::disk('local')->get($f->path))])->values()->all()
            : [];
        $storePicture = $this->pictureOf($conversation, $details[self::FORM_PICTURES['store_photo']] ?? null);
        $photos = $storePicture ? [$storePicture] : $kept('store_photo');
        if ($pictures !== [] && $photos !== []) {
            $permit = $this->pictureOf($conversation, $details[self::FORM_PICTURES['permit']] ?? null) ?? ($kept('permit')[0] ?? null);
            $this->sendApplication($conversation, $photos, $permit);
        } elseif ($application) {
            $application->update([
                'store_name' => $form['store_name'], 'owner_name' => $form['owner_name'], 'phone' => $form['phone'],
                'address' => $form['address'], 'stated_category' => $form['store_type'],
            ]);
        }
    }

    /** Whether the customer uploaded each picture with the form (now or an earlier time). */
    public function formPictures(MessengerConversation $conversation): array
    {
        $details = $conversation->details ?? [];

        return array_map(fn (string $key) => $this->pictureOf($conversation, $details[$key] ?? null) !== null, self::FORM_PICTURES);
    }

    /** One of this customer's own pictures, by the number of its message. */
    private function pictureOf(MessengerConversation $conversation, mixed $id): ?array
    {
        $row = is_numeric($id) ? $conversation->messages()->where('sender', 'customer')->whereNotNull('image_path')->find((int) $id) : null;
        if (! $row || ! Storage::disk('local')->exists($row->image_path)) {
            return null;
        }

        return ['media_type' => $row->image_media_type, 'data' => base64_encode(Storage::disk('local')->get($row->image_path))];
    }

    /**
     * Puts the application in front of the team. One still waiting for a decision is replaced.
     *
     * @param  array<int, array{media_type: string, data: string}>  $photos
     */
    private function sendApplication(MessengerConversation $conversation, array $photos, ?array $permit): StoreApplication
    {
        $details = $conversation->details ?? [];
        if ($conversation->application) {
            $this->applications->delete($conversation->application);
            $conversation->unsetRelation('application');
        }
        $application = $this->applications->create([
            'store_name' => $details['store_name'],
            'owner_name' => $details['owner_name'] ?? $conversation->customer_name,
            'phone' => $details['phone'] ?? null,
            'address' => $details['address'] ?? null,
            'messenger_url' => $conversation->chat_url,
            'stated_category' => in_array($details['store_type'] ?? null, Store::CATEGORIES, true) ? $details['store_type'] : null,
            'external_id' => "conversation:{$conversation->id}",
            'notes' => "From Messenger conversation #{$conversation->id}.",
        ], $photos, $permit, 'messenger');
        $conversation->update(['store_application_id' => $application->id]);

        return $application;
    }

    /**
     * An agent of a distributor sent their form. Agents do not apply for the free packs, so nothing
     * goes to Applications: the details are saved and the chat is flagged for the team to see.
     * The bot keeps answering; the customer is not told about a person.
     *
     * @param  array{owner_name: string, company: string, phone: string, area: string}  $form
     */
    public function agentFormSubmitted(MessengerConversation $conversation, array $form): void
    {
        $conversation->update([
            'details' => array_merge($conversation->details ?? [], [
                'owner_name' => $form['owner_name'], 'phone' => $form['phone'],
                'agent_company' => $form['company'], 'agent_area' => $form['area'],
            ]),
            'form_submitted_at' => now(),
            'customer_type' => 'agent',
            'needs_human' => true,
            'human_reason' => 'A distributor agent filled in the form. Their details are in this chat; the bot keeps answering them.',
        ]);

        $this->customerMessage($conversation, "[The customer filled in the agent form]\nFull name: {$form['owner_name']}\nCompany: {$form['company']}\nContact number: {$form['phone']}\nArea covered: {$form['area']}");
    }

    public function delete(MessengerConversation $conversation): void
    {
        Storage::disk('local')->deleteDirectory("conversations/{$conversation->id}");
        $conversation->delete();
    }

    /**
     * The owner's rule: customers never see the company's name, only LongLife. The bot is told so;
     * this makes sure of it, whatever the bot wrote. (Web addresses and order numbers are left alone.)
     */
    public static function withoutCompanyName(string $text): string
    {
        return preg_replace('/\bBGE(?:\s+Corp(?:oration|\.)?)?(?![\w-])/iu', 'LongLife', $text) ?? $text;
    }

    /** Hands a reply to the channel. The test chat only shows it on screen. */
    /** @param  list<BotPicture>  $pictures  the owner's pictures that follow the reply */
    private function deliver(MessengerConversation $conversation, string $text, ?string $formUrl = null, array $pictures = [], bool $followUp = false, ?array $orderSummary = null, ?array $buttons = null): bool
    {
        if ($conversation->channel === 'test') {
            return true;
        }
        if ($conversation->channel === 'sms') {
            return $this->deliverSms($conversation, $text, $followUp, $orderSummary);
        }
        if ($conversation->channel !== 'manychat') {
            Log::info('Messenger reply not delivered: no connection for this channel', ['conversation' => $conversation->id, 'channel' => $conversation->channel]);

            return false;
        }
        try {
            $client = $this->manyChatClient();
            $this->sendReply($client, $conversation, $text, $buttons);
            if ($orderSummary !== null) {
                $this->sendOrderSummary($client, $conversation, $orderSummary);
            }
            if ($pictures) {
                try {
                    $client->sendImages((string) $conversation->external_id, array_map(fn (BotPicture $p) => $p->url(), $pictures));
                } catch (RuntimeException $e) {
                    // The reply itself went out; only its pictures did not. The reason stays on the chat for the team.
                    Log::warning('ManyChat could not send the pictures of a reply', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
                    $conversation->update(['bot_error' => mb_substr('The reply was sent, but its pictures were not. '.$e->getMessage(), 0, 500)]);
                }
            }
            $form = config('messenger_bot.form');
            if ($formUrl !== null && $conversation->customer_type === null) {
                // Tap buttons: nothing opens. ManyChat posts the tapped one to choice_url (ManyChatChoiceController).
                try {
                    $client->sendChoice((string) $conversation->external_id, $form['choice_text'], $form['choice_url'], array_map(
                        fn (string $type, string $caption) => ['caption' => $caption, 'payload' => ['code' => $conversation->form_token, 'type' => $type]],
                        array_keys($form['choices']), array_values($form['choices']),
                    ));
                } catch (RuntimeException $e) {
                    // ManyChat would not send the tap buttons: the customer still gets the form, with all store types.
                    Log::warning('ManyChat refused the three choice buttons; the plain form button was sent instead', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
                    $client->sendButton((string) $conversation->external_id, $form['button_text'], $form['button_caption'], $this->formUrl($conversation));
                }
            } elseif ($formUrl !== null) {
                $client->sendButton((string) $conversation->external_id, $form['button_text'], $form['button_caption'], $this->formUrlFor($conversation, $conversation->customer_type));
            }
        } catch (RuntimeException $e) {
            Log::warning('ManyChat could not deliver the reply', ['conversation' => $conversation->id, 'error' => $e->getMessage(), 'follow_up' => $followUp]);
            if ($followUp) {
                // Nobody is waiting for a follow-up: no person is called, and this round of follow-ups ends.
                $conversation->update(['bot_error' => mb_substr('A follow-up message could not be sent. '.$e->getMessage(), 0, 500)]);

                return false;
            }
            // The reply is saved here but the customer did not get it: a person must step in.
            $conversation->update([
                'bot_error' => mb_substr($e->getMessage(), 0, 500),
                'needs_human' => true,
                'human_reason' => 'The bot\'s reply could not be sent through ManyChat, so the customer has not received it. Please reply to them yourself.',
            ]);

            return false;
        }

        return true;
    }

    /**
     * The reply itself, with its order buttons when it has any. When the bot put the question in a
     * paragraph of its own (the address, after the total), that paragraph goes out as its own message
     * with the buttons on it, after the rest. Messenger puts buttons on a message
     * of up to 640 characters: a longer reply goes out first and the buttons follow under a short line.
     * If ManyChat will not send the buttons, the customer still gets the reply and types their answer.
     *
     * @param  list<array{caption: string, value: string}>|null  $buttons
     */
    private function sendReply(object $client, MessengerConversation $conversation, string $text, ?array $buttons): void
    {
        $subscriber = (string) $conversation->external_id;
        if (! $buttons) {
            $client->sendText($subscriber, $text);

            return;
        }
        $parts = preg_split('/\n\s*\n/', trim($text));
        if (count($parts) === 1 && str_starts_with($buttons[0]['value'], 'address:')) {
            $parts = $this->addressQuestionApart($conversation, $parts[0]);
        }
        if (count($parts) > 1 && mb_strlen(end($parts)) <= 640) {
            $text = array_pop($parts);
            $client->sendText($subscriber, implode("\n\n", $parts));
        }
        $fits = mb_strlen($text) <= 640;
        if (! $fits) {
            $client->sendText($subscriber, $text);
        }
        try {
            // Tap buttons: nothing opens. ManyChat posts the tapped one to choice_url (ManyChatChoiceController).
            $client->sendChoice($subscriber, $fits ? $text : config('messenger_bot.order_buttons_text'), config('messenger_bot.form.choice_url'), array_map(
                fn (array $b) => ['caption' => $b['caption'], 'payload' => ['code' => $conversation->form_token, 'order' => $b['value']]],
                $buttons,
            ));
        } catch (RuntimeException $e) {
            Log::warning('ManyChat refused the order buttons; the reply went out without them', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
            if ($fits) {
                $client->sendText($subscriber, $text);
            }

            return;
        }
        if (str_starts_with($buttons[0]['value'], 'packs:')) {
            try {
                $client->sendText($subscriber, config('messenger_bot.order_packs_hint'));
            } catch (RuntimeException $e) {
                // The question and its buttons did arrive: nobody needs to step in for this one line.
                Log::warning('The line under the order buttons did not go out', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * The bot wrote the total and the address question in one paragraph: cuts it where the sentence
     * that names the saved address begins. Left whole when that place cannot be told for sure.
     *
     * @return list<string>
     */
    private function addressQuestionApart(MessengerConversation $conversation, string $text): array
    {
        // The first two words of the address are enough to find it: the bot may write it a little differently ("12B Mabuhay St").
        preg_match_all('/[\p{L}\p{N}]+/u', (string) app(ChatOrders::class)->savedAddress($conversation), $words);
        if (count($words[0]) < 2) {
            return [$text];
        }
        $start = '\b'.preg_quote($words[0][0], '/').'[^\p{L}\p{N}]+'.preg_quote($words[0][1], '/').'\b';
        // Everything up to the last end of a sentence before the address, with an emoji after it if there is one.
        if (! preg_match("/^(.*[.!?…][^\\p{L}\\p{N}₱]*\\s)((?:(?![.!?…]\\s).)*?{$start}.*)$/isu", $text, $m)) {
            return [$text];
        }

        return [trim($m[1]), trim($m[2])];
    }

    /** The customer gets the designed picture; if it cannot be made or sent, the same summary goes out as text. */
    private function sendOrderSummary(object $client, MessengerConversation $conversation, array $summary): void
    {
        try {
            $client->sendImages((string) $conversation->external_id, [app(OrderSummaryPicture::class)->url($summary['order'], $summary['changed'])]);
        } catch (Throwable $e) {
            Log::warning('The order summary went out as text, its picture could not be made or sent', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
            $client->sendText((string) $conversation->external_id, $summary['text']);
        }
    }

    /**
     * A reply as a text message: the words, then the short order summary when there is one.
     * No pictures and no buttons: a text cannot carry them, and the bot is told so.
     */
    private function deliverSms(MessengerConversation $conversation, string $text, bool $automatic, ?array $orderSummary): bool
    {
        try {
            $this->sendSms($conversation, $text, $automatic);
            if ($orderSummary !== null) {
                $this->sendSms($conversation, $orderSummary['text'], $automatic);
            }
        } catch (RuntimeException $e) {
            Log::warning('The text message could not be handed to the phone', ['conversation' => $conversation->id, 'error' => $e->getMessage(), 'automatic' => $automatic]);
            if ($automatic) {
                // Nobody is waiting for a text the system sends on its own: no person is called.
                $conversation->update(['bot_error' => mb_substr('A text message could not be sent. '.$e->getMessage(), 0, 500)]);

                return false;
            }
            $conversation->update([
                'bot_error' => mb_substr($e->getMessage(), 0, 500),
                'needs_human' => true,
                'human_reason' => 'The bot\'s reply could not be sent as a text, so the customer has not received it. Please check the phone, then reply to them yourself.',
            ]);

            return false;
        }

        return true;
    }

    private function sendSms(MessengerConversation $conversation, string $text, bool $automatic = false): void
    {
        // The owner's switch covers every text, a staff member's reply included.
        if (! $this->sms->enabled()) {
            throw new RuntimeException('Text messages are switched off (Settings > Text messages (SMS)).');
        }
        $this->smsClient()->send((string) $conversation->external_id, $text, [
            'device_id' => $this->sms->deviceId(),
            'ttl' => $automatic ? $this->automaticSmsTtl() : (int) config('sms.gateway.reply_ttl'),
            // An answer to a waiting customer leaves the phone before the texts the system sends on its own.
            'priority' => $automatic ? 0 : 10,
        ]);
    }

    private function smsClient(): object
    {
        return $this->sms->client();
    }

    /**
     * How long a text the system sends on its own may wait for the phone, in seconds. A phone that
     * was offline must not send it once the quiet hours have begun: it is dropped instead.
     */
    private function automaticSmsTtl(): int
    {
        $ttl = (int) config('sms.gateway.automatic_ttl');
        $from = (int) $this->settings->get('sms_quiet_from');
        if ($from === (int) $this->settings->get('sms_quiet_to')) {
            return $ttl; // No quiet hours.
        }
        $now = now(config('sms.timezone'));
        $quiet = $now->copy()->setTime($from, 0);
        if ($quiet->lte($now)) {
            $quiet->addDay();
        }

        return max(5, min($ttl, (int) $now->diffInSeconds($quiet)));
    }

    /**
     * The customer texted the usual word for "no more texts" (STOP). It is kept, the texts the
     * system sends on its own end for this number, and one short line confirms it. The bot is
     * not asked. The customer is still answered whenever they text something else.
     */
    public function stopped(MessengerConversation $conversation, string $text, ?string $externalId = null): void
    {
        if ($externalId !== null && MessengerMessage::where('external_id', $externalId)->exists()) {
            return;
        }
        $this->store($conversation, 'customer', $text, null, $externalId);
        $already = $conversation->follow_ups_stopped;
        $conversation->update(['last_customer_at' => now(), 'follow_ups_stopped' => true, 'follow_up_due_at' => null, 'answer_due_at' => null]);
        // A number the CRM does not know gets nothing back: it may be anybody, or a machine.
        if (! $already && $this->botAnswers($conversation) && empty($conversation->details['sms_unknown'])) {
            $this->announce($conversation, config('sms.stop_reply'));
        }
    }

    /** A reply the way its channel can carry it. A text message holds plain characters only. */
    private function forChannel(MessengerConversation $conversation, string $text): string
    {
        if ($conversation->channel !== 'sms') {
            return $text;
        }
        $plain = SmsTexts::plain($text);
        if ($plain === '') {
            throw new RuntimeException('The reply had nothing a text message can carry.');
        }

        return $plain;
    }

    /**
     * A message the system sends on its own, in the owner's ready wording (not an answer the bot
     * wrote): it is kept in the chat and handed to the channel. True when it went out.
     */
    public function announce(MessengerConversation $conversation, string $text, bool $followUp = false): bool
    {
        $text = $this->forChannel($conversation, self::withoutCompanyName($text));
        $message = $this->store($conversation, 'bot', $text);
        if ($followUp) {
            $message->update(['follow_up' => true]);
        }
        if (! $this->deliver($conversation, $text, null, [], true)) {
            // It never left, so it is not kept in the chat as if it had.
            $message->delete();

            return false;
        }
        $conversation->update(['last_bot_at' => now()]);

        return true;
    }

    /**
     * The bot writes one message on the system's cue (nobody wrote; the note says what the message
     * is for) and it is sent. True when it went out, false when the bot decided nothing should go
     * (the customer wants no more messages) or the customer wrote meanwhile, null when it could not
     * be written or the chat is busy, so the caller may try again later.
     */
    public function writeOnCue(MessengerConversation $conversation, string $note): ?bool
    {
        if ($conversation->bot_paused || $conversation->answer_due_at !== null || ! $this->botAnswers($conversation) || $this->overDailyLimit($conversation)) {
            return null;
        }
        $claimed = MessengerConversation::whereKey($conversation->id)
            ->where(fn ($q) => $q->whereNull('answering_at')->orWhere('answering_at', '<', now()->subMinutes(3)))
            ->update(['answering_at' => now()]);
        if (! $claimed) {
            return null;
        }

        $lastSeen = (int) $conversation->messages()->max('id');
        $this->formAsked = false;
        $this->picturesAsked = [];
        $this->orderSummary = null;
        $this->buttonsAsked = null;
        $this->followUpsStopped = false;
        try {
            $reply = $this->forChannel($conversation, self::withoutCompanyName($this->reply($conversation, false, $note)));
        } catch (RuntimeException $e) {
            Log::warning('The bot could not write a message on cue', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
            $conversation->update(['answering_at' => null]);

            return null;
        }

        $conversation->refresh();
        $wrote = $conversation->messages()->where('sender', '!=', 'bot')->where('id', '>', $lastSeen)->exists();
        if ($wrote || $this->followUpsStopped) {
            $conversation->update(['answering_at' => null]);

            return false;
        }

        $this->record($conversation, $reply, false, false, true);
        $conversation->update(['last_bot_at' => now(), 'answering_at' => null]);

        $went = $this->deliver($conversation, $reply, null, [], true, $this->orderSummary, $this->buttonsAsked);
        if (! $went && $conversation->channel === 'sms') {
            // The phone did not take it: it is not kept in the chat as if it had gone out.
            $conversation->messages()->where('sender', 'bot')->where('id', '>', $lastSeen)->delete();
        }

        return $went;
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

    private function store(MessengerConversation $conversation, string $sender, ?string $text, ?array $image = null, ?string $externalId = null, bool $hasForm = false, bool $hasChoice = false): MessengerMessage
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
            'image_media_type' => $image['media_type'] ?? null, 'has_form' => $hasForm, 'has_choice' => $hasChoice, 'external_id' => $externalId,
        ]);
    }

    /** One turn of the bot: Claude reads the chat, may use its tools, and writes the reply. */
    private function reply(MessengerConversation $conversation, bool $formAttached = false, ?string $note = null): string
    {
        $client = $this->client();
        $cfg = config('messenger_bot.conversation');
        $messages = $this->history($conversation, $note === null);
        if ($messages === [] && $note === null) {
            throw new RuntimeException('There is no customer message to answer.');
        }
        if ($note !== null) {
            // A follow-up: nobody wrote, so the note stands where a customer message would.
            if ($messages !== [] && end($messages)['role'] === 'user') {
                $messages[count($messages) - 1]['content'][] = ['type' => 'text', 'text' => $note];
            } else {
                $messages[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => $note]]];
            }
        }
        $options = ['model' => config('messenger_bot.model'), 'effort' => config('messenger_bot.effort'), 'max_tokens' => config('messenger_bot.max_tokens')];
        // One set of instructions for the whole reply. Claude ties its thinking to the instructions it
        // was given: rewriting them between two steps of the same reply gets the next step rejected
        // ("The block is bound to a different conversation"). What a tool changes is told to the bot
        // as a note after the tool's result instead.
        // The owner's pictures are read once: the list in the instructions and the tool must agree.
        $library = BotPicture::orderBy('id')->get();
        $sms = $conversation->channel === 'sms';
        $orders = app(ChatOrders::class)->openFor($conversation);
        $payments = array_keys(app(ChatOrders::class)->payments());
        // A text message carries no pictures, no buttons and no form, and its follow-ups can always be stopped.
        $tools = $sms
            ? array_values(array_filter(self::tools(false, true, $orders, $payments), fn (array $t) => ! in_array($t['name'], ['submit_application', 'send_form', 'send_pictures'], true)))
            : self::tools($library->isNotEmpty(), (bool) $this->settings->get('messenger_follow_ups'), $orders, $payments);
        if (! app(ChatOrders::class)->buttonsFor($conversation)) {
            $tools = array_values(array_filter($tools, fn (array $t) => $t['name'] !== 'send_order_buttons'));
        }
        $system = $sms
            ? BotPrompt::sms($this->instructions->current(), $conversation->refresh(), $this->manychat->status()['page_name'] ?? null)
            : BotPrompt::live($this->instructions->current(), $conversation->refresh(), $formAttached || $this->formAsked, $library);
        $stateOf = fn (MessengerConversation $c) => $sms ? BotPrompt::smsState($c) : BotPrompt::state($c, $formAttached || $this->formAsked);
        $state = $stateOf($conversation);

        for ($step = 0; $step < $cfg['max_steps']; $step++) {
            $result = $client->send($system, $tools, $messages, $options);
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
            $results = array_map(function (array $call) use ($conversation) {
                [$text, $isError] = $this->runTool($conversation, $call['name'], is_array($call['input'] ?? null) ? $call['input'] : []);

                return ['type' => 'tool_result', 'tool_use_id' => $call['id'], 'content' => $text, 'is_error' => $isError];
            }, $calls);
            $now = $stateOf($conversation->refresh());
            if ($now !== $state) {
                $state = $now;
                $results[] = ['type' => 'text', 'text' => "[Note from the system, not from the customer. The tools above changed what is saved. Saved for this customer now, in place of the list in your instructions:]\n{$now}"];
            }
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        throw new RuntimeException('The bot took too many steps without replying.');
    }

    /**
     * The chat as Claude messages. Customer = user; the bot's and the staff's replies = assistant
     * (to the customer both are "the Page"). Each picture is numbered so the tools can name it.
     */
    private function history(MessengerConversation $conversation, bool $customerLast = true): array
    {
        $cfg = config('messenger_bot.conversation');
        $rows = $conversation->messages()->get()->slice(-$cfg['history_messages'])->values();
        $shown = $rows->where('sender', 'customer')->whereNotNull('image_path')->pluck('id')->slice(-$cfg['history_images'])->all();

        $out = [];
        foreach ($rows as $row) {
            if ($row->sender !== 'customer' && $row->image_label !== null) {
                continue; // One of the owner's pictures the bot sent. The saved lines list those ("Pictures already sent").
            }
            if ($row->sender === 'bot' && (str_starts_with((string) $row->text, ChatOrders::SUMMARY_TITLE) || str_starts_with((string) $row->text, ChatOrders::SMS_SUMMARY_TITLE))) {
                continue; // The system wrote it, not the bot. The saved lines list the order ("Orders from this chat").
            }
            if ($row->sender === 'bot' && $conversation->channel === 'sms' && str_starts_with((string) $row->text, self::SMS_LIMIT_START)) {
                continue; // The system's "limit reached" text. It answered nothing, and the bot should not repeat it.
            }
            $role = $row->sender === 'customer' ? 'user' : 'assistant';
            if ($out === [] && $role === 'assistant') {
                if ($conversation->channel !== 'sms') {
                    continue; // The API needs the first message to be the customer's.
                }
                // A text chat usually starts with a text from us. The bot must know what the customer is answering.
                $out[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => '[Note from the system, not from the customer. The text message(s) below were sent to this customer before they wrote anything.]']]];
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

        // Nothing to answer unless the customer spoke last. (A follow-up is written after the bot's own message.)
        return $out !== [] && (! $customerLast || end($out)['role'] === 'user') ? $out : [];
    }

    /** @return array{0: string, 1: bool} the result text for Claude, and whether it is an error */
    private function runTool(MessengerConversation $conversation, string $name, array $input): array
    {
        try {
            return [match ($name) {
                'save_details' => $this->toolSaveDetails($conversation, $input),
                'submit_application' => $this->toolSubmit($conversation, $input),
                'ask_team' => $this->toolAskTeam($conversation, $input),
                'place_order' => $this->toolPlaceOrder($conversation, $input),
                'cancel_order' => $this->toolCancelOrder($conversation),
                'send_order_summary' => $this->toolSendOrderSummary($conversation, $input),
                'send_order_buttons' => $this->toolSendOrderButtons($conversation, $input),
                'send_form' => $this->toolSendForm($conversation),
                'send_pictures' => $this->toolSendPictures($input),
                'stop_follow_ups' => $this->toolStopFollowUps($conversation),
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
        $typed = is_string($input['customer_type'] ?? null) && $this->setCustomerType($conversation, $input['customer_type']);
        if ($conversation->customer_type === 'agent') {
            return 'Saved. This customer is an agent of a distributor: they fill in the agent form, not the free-packs application.';
        }
        $missing = array_diff(self::DETAIL_KEYS, array_keys($details));

        return 'Saved.'.($typed ? ' The kind of customer is saved too.' : '').($missing ? ' Still missing: '.implode(', ', $missing).'.' : ' All four details are saved.');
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

        $load = fn (int $id) => $this->pictureOf($conversation, $id) ?? throw new RuntimeException("Picture #{$id} is not one of this customer's pictures.");
        $photos = array_map($load, $photoIds);
        $permit = $permitId ? $load($permitId) : null;
        $this->sendApplication($conversation, $photos, $permit);

        return 'The application is saved for the team to review'.($permit ? '.' : ' (no permit yet; the customer may still send one, then submit again).')
            .' Tell the customer it was received, that the team will review it within a day, and that once it is approved we will message them here in Messenger about sending their free packs. Do not say it is approved.';
    }

    private function toolAskTeam(MessengerConversation $conversation, array $input): string
    {
        $reason = is_scalar($input['reason'] ?? null) ? mb_substr(trim((string) $input['reason']), 0, 500) : '';
        $this->noteForTeam($conversation, $reason !== '' ? $reason : 'The bot asked for a team member.');

        return 'The note is saved for the team; the customer does not see it. Keep answering the customer yourself. Only if the customer asked to talk to a person, tell them a team member will reply here; otherwise do not mention a person or passing the chat.';
    }

    private function toolPlaceOrder(MessengerConversation $conversation, array $input): string
    {
        [$order, $changed] = app(ChatOrders::class)->place($conversation, $input);
        $this->orderSummary = ['text' => $this->summaryText($conversation, $order, $changed), 'order' => $order, 'changed' => $changed];
        $packs = $order->items[0]['quantity'];
        $payment = ChatOrders::PAYMENTS[$order->payment_method];

        return ($changed ? 'The order the team had not confirmed yet is changed.' : 'The order is saved for the team.')
            ." Order number {$order->order_number}: {$packs} packs, ₱".number_format((float) $order->total).", {$payment}, to {$order->address}."
            .' The system sends the customer a complete order summary (order number, name, address, packs, total, payment) right under your reply, so do not repeat those details or write a summary yourself. In one or two short sentences, thank them, say their order summary is below so they can check it, and that the LongLife team will confirm it here in the chat.'
            .($order->payment_method === 'cod' ? ' They pay when it arrives.' : ' The team will send how to pay here in the chat; never ask for card numbers, PINs or codes.')
            .' Do not promise a delivery date. The team already sees the order, so it needs no note; if the customer asks something about it that you cannot answer (for example when it arrives), that question does go to the team with ask_team.';
    }

    private function toolCancelOrder(MessengerConversation $conversation): string
    {
        $order = app(ChatOrders::class)->cancel($conversation);
        $this->orderSummary = null;

        return "Order {$order->order_number} is cancelled; the team had not confirmed it yet and sees that the customer cancelled. Tell the customer kindly that it is cancelled. Do not leave a note with ask_team for it.";
    }

    /** The customer asks to see their order summary again. It shows the order as it is now. */
    private function toolSendOrderSummary(MessengerConversation $conversation, array $input): string
    {
        $number = is_scalar($input['order_number'] ?? null) ? ltrim(trim((string) $input['order_number']), '#') : '';
        $order = app(ChatOrders::class)->toShowAgain($conversation, $number !== '' ? $number : null);
        // An order saved or changed in this same reply already has its summary on the way.
        if ($this->orderSummary === null || ! $this->orderSummary['order']->is($order)) {
            $this->orderSummary = ['text' => $this->summaryText($conversation, $order, false), 'order' => $order, 'changed' => false];
        }

        return "The summary of order {$order->order_number} is sent right under your reply. Do not repeat its details or write a summary yourself: in one short sentence, say it is below.";
    }

    /** Buttons under the reply being written: the numbers of packs, or "is the saved address right". */
    private function toolSendOrderButtons(MessengerConversation $conversation, array $input): string
    {
        $orders = app(ChatOrders::class);
        $kind = is_string($input['kind'] ?? null) ? $input['kind'] : '';
        $this->buttonsAsked = $orders->buttons($conversation, $kind);
        $captions = '"'.implode('", "', array_column($this->buttonsAsked, 'caption')).'"';

        return $kind === 'packs'
            ? "These buttons go out right under your reply: {$captions}. In your reply, ask how many packs in one or two short sentences and say they can tap one below. The system adds a line under the buttons that they can also type the number, so do not say that yourself. Do not list the three choices or their totals in your text."
            : "These buttons go out right under your reply: {$captions}. Your reply must name the saved address, which is \"{$orders->savedAddress($conversation)}\", and ask if the order goes there. Do not ask them to type it again. Write two paragraphs with an empty line between them: first the number of packs and the total, then only the address question. The customer gets the second one as its own message, with the buttons on it.";
    }

    /** The order summary the way this chat can carry it: the full page in Messenger, a few plain lines in a text. */
    private function summaryText(MessengerConversation $conversation, WebOrder $order, bool $changed): string
    {
        // A name or an address the customer typed may hold an emoji or a curly quote: a text carries plain characters only.
        return $conversation->channel === 'sms'
            ? SmsTexts::plain(app(ChatOrders::class)->smsSummary($order, $changed), 900)
            : app(ChatOrders::class)->summary($order, $changed);
    }

    /** Flags the chat "Needs a person" with this note. Notes the team has not handled yet are kept. */
    private function noteForTeam(MessengerConversation $conversation, string $reason): void
    {
        // The new note goes in front; a repeat is not added twice.
        $earlier = $conversation->needs_human ? trim((string) $conversation->human_reason) : '';
        if ($earlier !== '') {
            $reason = str_contains($earlier, $reason) ? $earlier : mb_substr($reason.' | '.$earlier, 0, 500);
        }
        $conversation->update(['needs_human' => true, 'human_reason' => $reason]);
    }

    private function toolStopFollowUps(MessengerConversation $conversation): string
    {
        $this->followUpsStopped = true;
        $conversation->update(['follow_ups_stopped' => true, 'follow_up_due_at' => null]);

        return 'No more follow-up messages will go to this customer. You still answer whenever they write. If you are answering a message of theirs now, reply kindly and do not push.';
    }

    private function toolSendPictures(array $input): string
    {
        $asked = $input['pictures'] ?? [];
        $ids = array_values(array_unique(array_map('intval', array_filter(is_array($asked) ? $asked : [$asked], 'is_numeric'))));
        if ($ids === []) {
            throw new RuntimeException('Name at least one picture by its number, from "Pictures you can send" in your instructions.');
        }
        $found = BotPicture::whereIn('id', $ids)->get()->keyBy('id');
        $missing = array_values(array_diff($ids, $found->keys()->all()));
        if ($missing) {
            throw new RuntimeException('There is no picture #'.implode(', #', $missing).'. Use only the numbers under "Pictures you can send".');
        }
        $max = config('messenger_bot.pictures.per_reply');
        $left = [];
        foreach ($ids as $id) {
            if (isset($this->picturesAsked[$id]) || count($this->picturesAsked) < $max) {
                $this->picturesAsked[$id] = $found[$id];
            } else {
                $left[] = '"'.$found[$id]->name.'"';
            }
        }
        $names = '"'.implode('", "', array_map(fn (BotPicture $p) => $p->name, $this->picturesAsked)).'"';

        return "These go out right after your reply: {$names}. In your reply, point to them in a few words (for example \"Ito po 👇\"); do not describe what is in them."
            .($left ? " Only {$max} pictures can go with one reply, so these were left out: ".implode(', ', $left).'.' : '');
    }

    private function toolSendForm(MessengerConversation $conversation): string
    {
        if (! $this->formOpen($conversation)) {
            throw new RuntimeException('The team already decided this application, so the form is closed. Say the team will follow up.');
        }
        $this->formAsked = true;

        return $conversation->customer_type === null
            ? 'The three buttons (who they are) will be sent right under your reply. Ask the customer to tap the one that fits them; the button for their form comes right after the tap.'
            : 'The form button ("'.config('messenger_bot.form.button_caption').'") will be sent right under your reply. Ask the customer to tap it and fill in the form.';
    }

    /**
     * @param  bool  $pictures  whether the owner has added pictures the bot can send
     * @param  bool  $followUps  whether the owner has follow-up messages switched on
     * @param  bool  $orders  whether the bot takes orders in this chat
     * @param  array<int, string>  $payments  the ways to pay it may take
     */
    public static function tools(bool $pictures = false, bool $followUps = false, bool $orders = false, array $payments = ['cod']): array
    {
        $string = fn (string $description) => ['type' => 'string', 'description' => $description];

        return array_merge($orders ? [[
            'name' => 'place_order',
            'description' => 'Save the customer\'s order of LongLife Corn Coffee packs for the team. Call it only when the customer has told you, in this chat, how many packs they want, and that the delivery address is right, and how they want to pay if there is more than one way. The system works out the price. Call it again if they change the number, the address or the payment before the team confirms.',
            'inputSchema' => ['type' => 'object', 'required' => ['packs', 'payment_method'], 'properties' => [
                'packs' => ['type' => 'integer', 'description' => 'How many packs'],
                'payment_method' => ['type' => 'string', 'enum' => $payments, 'description' => 'How the customer pays (cod = cash on delivery)'],
                'address' => $string('Complete delivery address, only when it is not the saved one'),
                'customer_name' => $string('Full name of the person receiving, only when it is not the saved one'),
                'phone' => $string('Contact number for the delivery, only when it is not the saved one'),
                'note' => $string('Anything the team must know about this order, in one short sentence'),
                'another_order' => ['type' => 'boolean', 'description' => 'True only when the customer wants one more order on top of the one they already have'],
            ]],
        ], [
            'name' => 'cancel_order',
            'description' => 'Cancel the customer\'s latest order from this chat, while the team has not confirmed it yet. Call it only when the customer clearly says they do not want the order anymore. To change the number of packs, the address or the payment, use place_order instead.',
            'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
        ], [
            'name' => 'send_order_summary',
            'description' => 'Send the customer the order summary of an order they already have in this chat, once more. Call it when they ask for their summary or a copy of their order, want to see or check their order, or say they did not get the summary. Not needed right after place_order: the summary then goes out by itself.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'order_number' => $string('Only when the customer means an order other than their latest one'),
            ]],
        ], [
            'name' => 'send_order_buttons',
            'description' => 'Put buttons right under your reply, so the customer taps their answer in place of typing it. kind "packs": three buttons with the usual numbers of packs and their totals; use it in the reply where you ask how many packs. kind "address": the buttons "Tama ang address" and "Iba ang address"; use it in the reply where you name the saved address and ask if the order goes there. The system writes the buttons. A tap comes back to you as the customer\'s next message.',
            'inputSchema' => ['type' => 'object', 'required' => ['kind'], 'properties' => [
                'kind' => ['type' => 'string', 'enum' => ['packs', 'address'], 'description' => 'Which buttons to send'],
            ]],
        ]] : [], $followUps ? [[
            'name' => 'stop_follow_ups',
            'description' => 'Stop the follow-up messages for this customer. Call it when the customer says they are not interested, asks you to stop messaging them, or is annoyed by your messages. You still answer whenever they write.',
            'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
        ]] : [], $pictures ? [[
            'name' => 'send_pictures',
            'description' => 'Send pictures from the owner\'s list ("Pictures you can send" in your instructions). They go out right after your reply. Use it when a picture fits what the customer asked or what you are telling them. Name the pictures by number.',
            'inputSchema' => ['type' => 'object', 'required' => ['pictures'], 'properties' => [
                'pictures' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Numbers of the pictures to send, from "Pictures you can send"'],
            ]],
        ]] : [], [
            [
                'name' => 'save_details',
                'description' => 'Save the applicant\'s details as soon as the customer gives them. Call it again to correct or add a detail. Only pass what the customer actually said.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'store_name' => $string('Name of the store'),
                    'owner_name' => $string('Full name of the owner or contact person'),
                    'phone' => $string('Mobile number'),
                    'address' => $string('Complete address of the store'),
                    'customer_type' => ['type' => 'string', 'enum' => array_keys(self::CUSTOMER_TYPES), 'description' => 'Who the customer says they are: owner of a sari-sari store, owner of a grocery, or agent of a distributor company'],
                ]],
            ],
            [
                'name' => 'submit_application',
                'description' => 'Send the free-trial application to the team once you have the store name, at least one clear picture of the store and the picture of the business permit (an expired permit will do). Send it without the permit only when the customer has none to give now. Pictures are named by their number, as in "[Picture #12 from the customer:]". Call it again if the customer later sends a better picture or the permit.',
                'inputSchema' => ['type' => 'object', 'required' => ['store_pictures'], 'properties' => [
                    'store_pictures' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Numbers of the pictures that show the store (front, inside, shelves)'],
                    'permit_picture' => ['type' => 'integer', 'description' => 'Number of the picture that shows the business permit or ID, if one was sent'],
                ]],
            ],
            [
                'name' => 'send_form',
                'description' => 'Send the form again, under your reply: the three buttons while we do not know who the customer is, or the one button for their form once we do. Use it when the customer asks for the form, cannot find the buttons, has just told you in the chat who they are, or wants to correct what they filled in. The first reply to a new customer already carries the buttons, so do not call it then.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
            ],
            [
                'name' => 'ask_team',
                'description' => 'Leave a note for the team in their own screen. The customer does not see it and the chat is not handed over: you keep answering every message. Use it when the customer asks to talk to a person, when the team must do something you cannot (confirm an order, act on a complaint), and every time you tell the customer that the team will confirm something or that you do not have a detail about LongLife yet: then the note is the customer\'s question in one short sentence. Do not tell the customer about it unless they asked for a person.',
                'inputSchema' => ['type' => 'object', 'required' => ['reason'], 'properties' => [
                    'reason' => $string('One sentence for the team: what the customer needs'),
                ]],
            ],
        ]);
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
