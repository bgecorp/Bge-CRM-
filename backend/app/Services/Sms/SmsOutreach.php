<?php

namespace App\Services\Sms;

use App\Models\MessengerConversation;
use App\Models\SmsNotice;
use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\WebOrder;
use App\Services\CrmSettings;
use App\Services\MessengerBot\ChatOrders;
use App\Services\MessengerBot\Conversations;
use App\Services\TrialCheckIns;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * The texts the system sends on its own, from the phone connected in Settings > Text messages (SMS):
 *  - "we received your application", a few minutes after it comes in;
 *  - "you are approved", when a person or the AI check approves it;
 *  - follow-ups the AI writes, some days after the approval, to a store that has not ordered yet.
 *
 * Each goes out once (a row in sms_notices), only for applications from after the owner switched
 * texts on, never in the quiet hours, a few a minute at most, and never to a number that said STOP.
 * A text that would arrive a day late is skipped instead. Every text is kept in the chat of that
 * number on the Conversations page, where the bot answers when the customer texts back.
 */
class SmsOutreach
{
    // While this is set, the automatic texts wait: the phone or the SMS server just refused one.
    private const PAUSED = 'sms-outreach-paused';

    // How the chat's error line starts when an automatic text could not be handed over (Conversations::deliverSms).
    private const NOT_SENT = 'A text message could not be sent.';

    private bool $failed = false;

    public function __construct(private SmsSettings $sms, private CrmSettings $settings, private Conversations $conversations, private TrialCheckIns $checkIns) {}

    /** Looks once for texts that are due. Returns how many went out. */
    public function run(): int
    {
        $since = $this->sms->startedAt();
        if (! $this->sms->enabled() || $since === null || $this->quietNow() || Cache::has(self::PAUSED)) {
            return 0;
        }
        $this->failed = false;
        $left = min((int) config('sms.automatic_per_run'), $this->leftToday());
        $sent = 0;
        foreach (['received', 'approved', 'followUps'] as $kind) {
            // After one text the phone did not take, the rest wait: nothing is gained by trying them all.
            if ($left - $sent > 0 && ! $this->failed) {
                $sent += $this->{$kind}($since, $left - $sent);
            }
        }

        return $sent;
    }

    /** How many automatic texts may still go out today (Manila time). */
    public function leftToday(): int
    {
        $today = now(config('sms.timezone'))->startOfDay()->timezone(config('app.timezone'));

        return max(0, (int) $this->settings->get('sms_daily_limit') - SmsNotice::where('status', 'sent')->where('created_at', '>=', $today)->count());
    }

    private function received(Carbon $since, int $limit): int
    {
        if (! $this->settings->get('sms_received_on')) {
            return 0;
        }
        $sent = 0;
        // Three minutes old at least: an application the AI check approves right away gets one text (approved), not two.
        $due = StoreApplication::where('status', 'new')->where('created_at', '>=', $this->notBefore($since))->where('created_at', '<=', now()->subMinutes(3))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('sms_notices')->whereColumn('sms_notices.store_application_id', 'store_applications.id')->where('kind', 'received'))
            ->orderBy('id')->limit(20)->get();
        foreach ($due as $application) {
            if ($sent >= $limit || $this->failed) {
                break;
            }
            $phone = $this->textable($application, 'received');
            if ($phone === null) {
                continue;
            }
            // A customer who sends the form again (a better picture, the permit) makes a new application: one text is enough.
            if (SmsNotice::where('phone', $phone)->where('kind', 'received')->whereIn('status', ['sent', 'sending'])->where('created_at', '>=', now()->subDays((int) config('sms.received_again_days')))->exists()) {
                $this->note($application, $phone, 'received', 'skipped');

                continue;
            }
            $sent += $this->ready($application, $phone, 'received', (string) $this->settings->get('sms_received_message')) ? 1 : 0;
        }

        return $sent;
    }

    private function approved(Carbon $since, int $limit): int
    {
        if (! $this->settings->get('sms_approved_on')) {
            return 0;
        }
        $sent = 0;
        $due = StoreApplication::where('status', 'approved')->where('reviewed_at', '>=', $this->notBefore($since))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('sms_notices')->whereColumn('sms_notices.store_application_id', 'store_applications.id')->where('kind', 'approved'))
            ->orderBy('id')->limit(20)->get();
        foreach ($due as $application) {
            if ($sent >= $limit || $this->failed) {
                break;
            }
            $phone = $this->textable($application, 'approved');
            if ($phone !== null) {
                $sent += $this->ready($application, $phone, 'approved', (string) $this->settings->get('sms_approved_message')) ? 1 : 0;
            }
        }

        return $sent;
    }

    /**
     * The follow-ups the AI writes, counted in days from the approval. Each has one day to go out;
     * a store gets follow-up 2 only after follow-up 1 had its turn, so switching follow-ups on
     * later never starts a store in the middle (or at the goodbye).
     */
    private function followUps(Carbon $since, int $limit): int
    {
        $steps = $this->steps();
        if (! $this->settings->get('sms_follow_ups')) {
            return 0;
        }
        $sent = 0;
        $notice = fn (string $kind) => fn ($q) => $q->selectRaw('1')->from('sms_notices')->whereColumn('sms_notices.store_application_id', 'store_applications.id')->where('kind', $kind);
        foreach ($steps as $index => $days) {
            $number = $index + 1;
            $kind = "follow_up_{$number}";
            $earliest = now()->subDays($days)->subHours((int) config('sms.late_hours'));
            $due = StoreApplication::where('status', 'approved')->whereNotNull('store_id')
                ->where('reviewed_at', '>=', $since->gt($earliest) ? $since : $earliest)->where('reviewed_at', '<=', now()->subDays($days))
                ->whereNotExists($notice($kind))
                ->when($number > 1, fn ($q) => $q->whereExists($notice('follow_up_'.($number - 1))))
                ->orderBy('reviewed_at')->limit(50)->get();
            foreach ($due as $application) {
                if ($sent >= $limit || $this->failed) {
                    break 2;
                }
                $phone = $this->textable($application, $kind);
                if ($phone === null) {
                    continue;
                }
                if ($this->checkIns->orderedOn($application->store_id) !== null) {
                    // The store already ordered: nothing to follow up.
                    $this->note($application, $phone, $kind, 'skipped');

                    continue;
                }
                $chat = $this->chatFor($application, $phone);
                // A customer in the middle of texting with us is not interrupted; and a try that did not work waits a while.
                if ($chat->last_customer_at?->gt(now()->subHours(6)) || ! Cache::add("sms-follow-up:{$application->id}:{$number}", 1, now()->addMinutes(15))) {
                    continue;
                }
                $claim = $this->claim($application, $phone, $kind);
                if ($claim === null) {
                    continue; // Another run has this one.
                }
                if (str_starts_with((string) $chat->bot_error, self::NOT_SENT)) {
                    $chat->update(['bot_error' => null]);
                }
                $first = ! SmsNotice::where('phone', $phone)->where('status', 'sent')->exists();
                $went = $this->conversations->writeOnCue($chat, $this->cue($application, $number, count($steps), $first));
                if ($went === null) {
                    $claim->delete(); // Not written this time (the AI was busy, the chat is paused or being answered): tried again later.
                } elseif ($went) {
                    $claim->update(['status' => 'sent']);
                    $sent++;
                } elseif (str_starts_with((string) $chat->fresh()->bot_error, self::NOT_SENT)) {
                    $this->notHandedOver($claim);
                } else {
                    $claim->update(['status' => 'skipped']); // The bot found the customer wants none, or the customer wrote meanwhile.
                }
            }
        }

        return $sent;
    }

    /** One ready text (the owner's wording): sent, kept in the chat, and noted so it never goes twice. */
    private function ready(StoreApplication $application, string $phone, string $kind, string $wording): bool
    {
        // The row is written first: a second run looking at the same moment finds it and leaves this text alone.
        $claim = $this->claim($application, $phone, $kind);
        if ($claim === null) {
            return false;
        }
        $text = SmsTexts::fill($wording, $application->store_name, $application->owner_name);
        if (! SmsNotice::where('phone', $phone)->where('status', 'sent')->exists()) {
            // Room is kept for the line, so a long wording never pushes it off the end.
            $hint = (string) config('sms.stop_hint');
            $text = SmsTexts::plain($text, (int) config('sms.max_chars') - mb_strlen($hint) - 1).' '.$hint;
        }
        try {
            $went = $this->conversations->announce($this->chatFor($application, $phone), $text);
        } catch (RuntimeException) {
            // The wording itself cannot be sent (nothing in it a text can carry): trying again changes nothing.
            $claim->update(['status' => 'failed']);

            return false;
        }
        $went ? $claim->update(['status' => 'sent']) : $this->notHandedOver($claim);

        return $went;
    }

    /**
     * The phone (or the SMS server) did not take a text. The automatic texts wait a few minutes,
     * and this one is tried again then; after a few tries it is given up, so one bad number
     * cannot hold up the rest for good.
     */
    private function notHandedOver(SmsNotice $claim): void
    {
        $this->failed = true;
        Cache::put(self::PAUSED, 1, now()->addMinutes((int) config('sms.pause_minutes_after_failure')));
        $tries = "sms-notice-tries:{$claim->store_application_id}:{$claim->kind}";
        Cache::add($tries, 0, now()->addDay());
        Cache::increment($tries) >= (int) config('sms.tries') ? $claim->update(['status' => 'failed']) : $claim->delete();
    }

    /**
     * The number to text for this application, or null when it gets none: no mobile number, an
     * application from a test chat, or a number that said STOP. The reason is noted once.
     */
    private function textable(StoreApplication $application, string $kind): ?string
    {
        $phone = SmsTexts::mobile($application->phone);
        $test = preg_match('/^conversation:(\d+)$/', (string) $application->external_id, $m)
            && MessengerConversation::whereKey((int) $m[1])->value('channel') === 'test';
        if ($phone === null || $test || MessengerConversation::where('channel', 'sms')->where('external_id', $phone)->where('follow_ups_stopped', true)->exists()) {
            $this->note($application, $phone ?? '', $kind, 'skipped');

            return null;
        }

        return $phone;
    }

    /** Takes this text for this run. Null when another run already has it (the database allows one row for each). */
    private function claim(StoreApplication $application, string $phone, string $kind, string $status = 'sending'): ?SmsNotice
    {
        try {
            return SmsNotice::create(['phone' => $phone, 'store_application_id' => $application->id, 'kind' => $kind, 'status' => $status]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function note(StoreApplication $application, string $phone, string $kind, string $status): void
    {
        $this->claim($application, $phone, $kind, $status);
    }

    /** The text-message chat of this application's number, with what the bot should know about the store. */
    public function chatFor(StoreApplication $application, string $phone): MessengerConversation
    {
        $chat = $this->conversations->start('sms', $phone, null);
        $details = array_merge($chat->details ?? [], array_filter([
            'store_name' => $application->store_name, 'owner_name' => $application->owner_name,
            'phone' => SmsTexts::local($phone), 'address' => $application->address,
        ]));
        $changes = ['store_application_id' => $application->id, 'customer_name' => $application->owner_name ?: $application->store_name];
        if (! empty($details['sms_unknown'])) {
            // The number texted us before it was on an application; the bot was held back then.
            unset($details['sms_unknown']);
            $changes += ['bot_paused' => false];
        }
        $chat->update($changes + ['details' => $details]);

        return $chat->refresh();
    }

    /**
     * A text came in: ties the chat to what the CRM knows about that number (the newest
     * application, or a customer). True when the number is known.
     */
    public function recognise(MessengerConversation $chat): bool
    {
        $phone = (string) $chat->external_id;
        // The stored number may be written with spaces, dashes, dots or brackets: they are taken out before comparing.
        $bare = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')";
        $same = fn ($query) => $query->whereNotNull('phone')->whereRaw("{$bare} LIKE ?", ['%'.substr($phone, -10)])->orderByDesc('id')->limit(50)->get()
            ->first(fn ($row) => SmsTexts::mobile($row->phone) === $phone);

        if ($application = $same(StoreApplication::query())) {
            if ($chat->store_application_id !== $application->id || empty($chat->details['store_name'])) {
                $this->chatFor($application, $phone);
                $chat->refresh();
            }

            return true;
        }
        if ($store = $same(Store::query())) {
            if (empty($chat->details['store_name'])) {
                $chat->update([
                    'customer_name' => $chat->customer_name ?: ($store->contact_person ?: $store->name),
                    'details' => array_merge($chat->details ?? [], array_filter([
                        'store_name' => $store->name, 'owner_name' => $store->contact_person, 'phone' => SmsTexts::local($phone), 'address' => $store->address,
                    ])),
                ]);
            }

            return true;
        }

        // Someone who ordered before, or whom we texted first.
        return $same(WebOrder::query()) !== null || $chat->messages()->where('sender', '!=', 'customer')->exists();
    }

    /** What the bot is told when it writes a follow-up text: there is no new customer message to answer. */
    private function cue(StoreApplication $application, int $number, int $of, bool $first = false): string
    {
        $days = (int) $application->reviewed_at->diffInDays(now());
        $orders = app(ChatOrders::class);
        $offer = $orders->on() ? ' at least '.$orders->minimum().' packs' : '';
        $last = $number >= $of ? ' This is the last follow-up text, so make it a warm goodbye that leaves the door open.' : '';
        $stop = $first ? ' This is the first text this number gets from us, so end it with exactly: '.config('sms.stop_hint') : '';

        return "[Note from the system, not from the customer. This store was approved for the free packs {$days} days ago and has not ordered yet. "
            ."Write follow-up text {$number} of {$of}: ".($number === 1
                ? "ask how the free packs are selling in their store, and invite them to order{$offer}. "
                : "win them to a first order{$offer}, from a different angle than every text already sent in this chat (what their suki said, a benefit, the artistas, how fast it sells, a playful line, a question about their store). ")
            .'One or two short sentences, under 300 characters, plain letters only, in your usual tone: lively, makulit and mambola the charming way, never rude, and never scold them for not replying. Say it is LongLife in the text. '
            .'Prices and terms come only from your instructions. '
            .'If the customer already said in this chat that they are not interested, or asked for no more texts, call stop_follow_ups and write only "OK": nothing is sent then.'
            .$last.$stop.']';
    }

    /** @return list<int> days after the approval for each follow-up, in order */
    private function steps(): array
    {
        $days = array_values(array_filter(array_map('intval', explode(',', (string) $this->settings->get('sms_follow_up_days'))), fn (int $d) => $d > 0));
        sort($days);

        return $days;
    }

    /** Nothing older than a day gets an automatic text, and nothing from before texts were switched on. */
    private function notBefore(Carbon $since): Carbon
    {
        $late = now()->subHours((int) config('sms.late_hours'));

        return $since->gt($late) ? $since : $late;
    }

    /** Inside the owner's quiet hours (Manila time) no automatic text goes out. The same hour twice = no quiet hours. */
    public function quietNow(): bool
    {
        $from = (int) $this->settings->get('sms_quiet_from');
        $to = (int) $this->settings->get('sms_quiet_to');
        $hour = now(config('sms.timezone'))->hour;

        return $from < $to ? ($hour >= $from && $hour < $to) : ($from > $to && ($hour >= $from || $hour < $to));
    }
}
