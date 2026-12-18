<?php

namespace App\Services;

use App\Models\FollowUp;
use App\Models\MessengerConversation;
use App\Models\Order;
use App\Models\StoreApplication;
use App\Models\WebOrder;
use Carbon\CarbonImmutable;

/**
 * The free-trial check-in: some days after a store owner filled in the form, their free packs
 * should have arrived and some should be sold. A reminder then appears on the Follow-ups page
 * for a person to ask how sales are going and to invite a first order. Luzon gets it sooner
 * than Visayas and Mindanao, where delivery takes longer (the days are in Settings).
 *
 * A person sends it, not the bot: Messenger lets a Page write on its own only within 24 hours
 * of the customer's last message, but a person may still reply for 7 days.
 */
class TrialCheckIns
{
    public const TYPE = 'trial_check_in';

    /** Days after the customer's last message during which a person may still reply in Messenger. */
    public const MESSENGER_REPLY_DAYS = 7;

    /** Approvals older than this get no new reminder (the check-in day is long past). */
    private const LOOK_BACK_DAYS = 21;

    // The first two digits of a province's code are its region.
    private const LUZON = ['01', '02', '03', '04', '05', '13', '14', '17'];

    private const VISAYAS = ['06', '07', '08', '18'];

    private const LABELS = ['luzon' => 'Luzon', 'visayas' => 'Visayas', 'mindanao' => 'Mindanao'];

    public function __construct(private CrmSettings $settings, private Places $places) {}

    /** Makes the reminder for one approved application, or moves its date when the days in Settings changed. */
    public function sync(StoreApplication $application): void
    {
        if ($application->status !== 'approved' || $application->store_id === null) {
            return;
        }
        // An approved application is always a store's own form (a distributor agent's form makes none),
        // so it gets its check-in even when the chat was later tagged "agent".
        // The chat the form came from, not the store's text-message chat.
        $conversation = MessengerConversation::where('store_application_id', $application->id)->where('channel', '!=', 'sms')->first();

        $island = $this->island($application, $conversation);
        $days = (int) $this->settings->get($island === 'luzon' ? 'trial_check_in_days_luzon' : 'trial_check_in_days_vismin');
        $filled = CarbonImmutable::parse($conversation?->form_submitted_at ?? $application->created_at);
        $where = $island ? self::LABELS[$island] : 'island not known';
        $attributes = [
            'due_date' => $filled->addDays($days)->toDateString(),
            'reason' => mb_substr("Free-trial check-in ({$where}: {$days} days after the form of {$filled->format('M j')}). Ask how the free packs are selling and invite them to order at least 12 packs, free shipping.", 0, 255),
        ];

        // A customer who already ordered needs no invitation to order: the first-order reminder takes over.
        if ($this->orderedOn($application->store_id)) {
            $this->closeIfOrdered($application->store_id);

            return;
        }

        $existing = FollowUp::where('store_id', $application->store_id)->where('type', self::TYPE)->latest('id')->first();
        if ($existing) {
            // One a person already closed stays closed; an open one follows the days in Settings.
            if ($existing->status === 'pending') {
                $existing->update($attributes);
            }

            return;
        }
        if ($filled->lt(now()->subDays(self::LOOK_BACK_DAYS))) {
            return;
        }
        FollowUp::create($attributes + [
            'store_id' => $application->store_id,
            'sales_rep_id' => $application->store?->sales_rep_id,
            'type' => self::TYPE,
            'status' => 'pending',
            'next_action' => 'message',
        ]);
    }

    /**
     * The customer ordered before the check-in was done: the open reminder is closed, and the bot
     * stops raising it. Free packs recorded as an order at ₱0 do not count as an order.
     */
    public function closeIfOrdered(int $storeId): void
    {
        $ordered = $this->orderedOn($storeId);
        if ($ordered === null) {
            return;
        }
        FollowUp::where('store_id', $storeId)->where('type', self::TYPE)->where('status', 'pending')->get()->each->update([
            'status' => 'cancelled',
            'outcome_notes' => 'Closed automatically: the customer already ordered ('.$ordered->format('M j').'), so the first-order reminder takes over.',
        ]);
    }

    /** The day of the first paid order: one recorded for the store, or one the bot took in the chat. */
    public function orderedOn(int $storeId): ?CarbonImmutable
    {
        $delivered = Order::where('store_id', $storeId)->where('amount', '>', 0)->min('delivered_at');
        $chat = WebOrder::where('store_id', $storeId)->where('status', '!=', 'cancelled')->min('created_at');
        $day = $delivered ?? $chat;

        return $day === null ? null : CarbonImmutable::parse($day);
    }

    /** Every recently approved application: a missed one gets its reminder, open ones get today's rules. */
    public function syncRecent(): int
    {
        $count = 0;
        StoreApplication::where('status', 'approved')->whereNotNull('store_id')
            ->where('reviewed_at', '>=', now()->subDays(self::LOOK_BACK_DAYS + 40))
            ->with('store:id,sales_rep_id')->orderBy('id')
            ->each(function (StoreApplication $application) use (&$count) {
                $this->sync($application);
                $count++;
            });

        return $count;
    }

    /** "luzon", "visayas" or "mindanao", from the province picked on the form or named in the address. */
    public function island(StoreApplication $application, ?MessengerConversation $conversation = null): ?string
    {
        $code = (string) ($conversation?->details['province_code'] ?? '');
        if (! preg_match('/^[0-9]{9}$/', $code)) {
            $code = $this->provinceInAddress((string) $application->address);
        }
        if ($code === '') {
            return null;
        }
        $region = substr($code, 0, 2);

        return match (true) {
            in_array($region, self::LUZON, true) => 'luzon',
            in_array($region, self::VISAYAS, true) => 'visayas',
            default => 'mindanao',
        };
    }

    /** The province named in a typed address: the longest name wins ("Davao del Sur" over "Davao"). */
    private function provinceInAddress(string $address): string
    {
        $best = ['', 0];
        foreach ($this->places->provinces() as $province) {
            $length = mb_strlen($province['name']);
            if ($length > $best[1] && preg_match('/(?<![\pL])'.preg_quote($province['name'], '/').'(?![\pL])/iu', $address)) {
                $best = [$province['code'], $length];
            }
        }

        return $best[0];
    }

    /**
     * For the Follow-ups page: until when a person may still reply to each store's customer in
     * Messenger, and the customer's name there (to find the chat in Meta Business Suite's inbox,
     * which cannot be opened on one customer by a link).
     *
     * @param  list<int>  $storeIds
     * @return array<int, array{until: string, name: ?string, staff_at: ?string}> by store id; times are ISO 8601
     */
    public function messengerReply(array $storeIds): array
    {
        if ($storeIds === []) {
            return [];
        }
        $applications = StoreApplication::whereIn('store_id', $storeIds)->pluck('store_id', 'id');
        $out = [];
        MessengerConversation::whereIn('store_application_id', $applications->keys())->where('channel', '!=', 'sms')->whereNotNull('last_customer_at')
            ->get(['store_application_id', 'last_customer_at', 'last_staff_at', 'customer_name'])
            ->each(function (MessengerConversation $c) use ($applications, &$out) {
                $out[$applications[$c->store_application_id]] = [
                    'until' => $c->last_customer_at->copy()->addDays(self::MESSENGER_REPLY_DAYS)->toIso8601String(),
                    'name' => $c->customer_name,
                    // The last message from the team that this site knows of: typed here, or pasted in after sending it elsewhere.
                    'staff_at' => $c->last_staff_at?->toIso8601String(),
                ];
            });

        return $out;
    }

    /** Whether a check-in is waiting for this store today or earlier (the bot raises it when the customer writes). */
    /** The message a staff member copies and sends for a check-in: the owner's wording from Settings, with this store's names in it. */
    public function readyMessage(?string $storeName, ?string $ownerName): string
    {
        $text = strtr((string) $this->settings->get('trial_check_in_message'), [
            '{store}' => trim((string) $storeName) ?: "tindahan n'yo",
            '{name}' => trim((string) $ownerName),
        ]);

        // A missing name must not leave a gap such as "Hello po, !".
        return trim(preg_replace(['/ +([,!?.])/', '/ {2,}/'], ['$1', ' '], $text));
    }

    /** The Messenger chat of the customer behind this store, when the store came from the bot's form. */
    public function conversationFor(int $storeId): ?MessengerConversation
    {
        $applications = StoreApplication::where('store_id', $storeId)->pluck('id');

        return $applications->isEmpty() ? null : MessengerConversation::whereIn('store_application_id', $applications)->where('channel', '!=', 'sms')->latest('last_customer_at')->first();
    }

    public function dueFor(int $storeId): ?FollowUp
    {
        return FollowUp::where('store_id', $storeId)->where('type', self::TYPE)->where('status', 'pending')
            ->whereDate('due_date', '<=', today())->first();
    }
}
