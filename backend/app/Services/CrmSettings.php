<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Owner-tunable forecast rules, stored as key/value rows with safe defaults. */
class CrmSettings
{
    public const DEFAULTS = [
        // Give recent order intervals more weight when estimating daily consumption.
        'recent_weighting' => false,
        // With weighting on, an interval this many days old counts half as much as a current one.
        'weighting_half_life_days' => 30,
        // Buying pattern: ordering at least this often (average days between orders) is "frequent"…
        'frequent_max_days' => 7,
        // …at least this often is "moderate"; less often is "occasional".
        'moderate_max_days' => 14,
        // Follow-up reminder this many days after a customer's first order of a product.
        'first_order_follow_up_days' => 5,
        // Free-trial check-in: a reminder this many days after a store owner filled in the form,
        // when the free packs should have arrived and some should be sold. Delivery to Visayas
        // and Mindanao takes longer than to Luzon.
        // Day 6 everywhere (owner, 2026-12-14): a person may message in Messenger for 7 days after the
        // customer's last message, and that is often the day of the form, so day 6 is still inside.
        'trial_check_in_days_luzon' => 6,
        'trial_check_in_days_vismin' => 6,
        // The ready message a staff member copies for that check-in. {store} becomes the store's name,
        // {name} the owner's name. No price in it: prices live in the bot's instructions.
        'trial_check_in_message' => "Hello po! Kumusta po ang benta ng free packs ng LongLife Corn Coffee sa {store}? Kung nagustuhan po ng mga suki n'yo, pwede na po kayong mag-order, 12 packs pataas, free shipping na po. Ilang packs po ang ipapadala namin?",
        // Messenger: when a staff member is in a chat, the bot gives them this many seconds
        // to answer a new customer message before it answers itself.
        'messenger_staff_wait_seconds' => 60,
        // Messenger: while a customer has not filled in the form, the bot writes to them again
        // after they go quiet. Off until the owner switches it on.
        'messenger_follow_ups' => false,
        // Minutes to wait before each follow-up, one after the other: after the bot's last
        // reply, then after the first follow-up, and so on. One number per follow-up.
        'messenger_follow_up_minutes' => '10, 30, 60, 120, 240',
        // No follow-ups between these hours (Manila time, 0-23). The same hour twice = no quiet hours.
        'messenger_follow_up_quiet_from' => 21,
        'messenger_follow_up_quiet_to' => 7,
        // Applications: a Messenger application whose AI check found nothing to look at is approved
        // without waiting for a person. Off until the owner switches it on.
        'applications_auto_approve' => false,
        // No more than this many automatic approvals in one day (Manila time); the rest wait for a person.
        'applications_auto_approve_daily_limit' => 20,
        // The bot tells the customer in Messenger, right after an automatic approval, that they are approved.
        'applications_approved_message_on' => false,
        // The owner's wording for it. {store} becomes the store's name, {name} the owner's name.
        // No number of packs, price or delivery date in it: those live in the bot's instructions.
        'applications_approved_message' => "Good news po! 🎉 Approved na po ang {store} para sa free packs ng LongLife Corn Coffee. Ihahanda na po namin at ipapadala sa address na nilagay n'yo sa form. Kung may tanong po kayo, i-message lang kami dito. Salamat po! ☕",
        // Orders in the chat: the bot takes an order itself and puts it on the Web Orders page.
        // Off until the owner switches it on. The price and the minimum used for the order are these.
        'messenger_orders' => false,
        'messenger_order_pack_price' => 68,
        'messenger_order_min_packs' => 12,
        // The ways to pay the bot may offer and save (keys of ChatOrders::PAYMENTS).
        'messenger_order_payments' => ['cod'],
        // Tap buttons in Messenger for the number of packs and "is the address right". Off until the owner switches it on.
        'messenger_order_buttons' => false,
        // Text messages (SMS), sent from the phone connected in Settings > Text messages (SMS).
        // A text right after a store's application comes in. {store} and {name} as above.
        'sms_received_on' => true,
        'sms_received_message' => 'Hi po {name}! LongLife Corn Coffee ito. Natanggap na namin ang application ng {store}. Ire-review namin sa loob ng isang araw. Reply lang po dito kung may tanong.',
        // A text when the application is approved (by a person or by the AI check).
        'sms_approved_on' => true,
        'sms_approved_message' => "Good news po! Approved na ang {store} para sa free packs ng LongLife Corn Coffee. Ihahanda na namin at ipapadala sa address n'yo. Reply lang po dito kung may tanong. Salamat po!",
        // Follow-up texts the AI writes to an approved store that has not ordered yet. Off until the owner switches it on.
        'sms_follow_ups' => false,
        // Days after the approval, one number per follow-up.
        'sms_follow_up_days' => '6, 10, 15',
        // No automatic texts between these hours (Manila time, 0-23). An answer to a customer's own text goes out at any hour.
        'sms_quiet_from' => 20,
        'sms_quiet_to' => 8,
        // Texts from a number that is not on an application or a customer: off = saved for the team, the bot does not answer.
        'sms_answer_unknown' => false,
        // No more automatic texts than this in one day (Manila time), so the SIM never looks like a spammer.
        'sms_daily_limit' => 200,
    ];

    public const RULES = [
        'recent_weighting' => ['boolean'],
        'weighting_half_life_days' => ['integer', 'min:1', 'max:365'],
        'frequent_max_days' => ['integer', 'min:1', 'max:90'],
        'moderate_max_days' => ['integer', 'min:1', 'max:365'],
        'first_order_follow_up_days' => ['integer', 'min:1', 'max:60'],
        'trial_check_in_days_luzon' => ['integer', 'min:1', 'max:60'],
        'trial_check_in_days_vismin' => ['integer', 'min:1', 'max:60'],
        // Messenger refuses a message longer than 2,000 characters.
        'trial_check_in_message' => ['string', 'min:10', 'max:1000'],
        'messenger_staff_wait_seconds' => ['integer', 'min:0', 'max:3600'],
        'messenger_follow_ups' => ['boolean'],
        // Up to ten waiting times, each 1 to 1440 minutes, separated by commas.
        'messenger_follow_up_minutes' => ['string', 'max:80', 'regex:/^\s*(?:[1-9]\d{0,2}|1[0-3]\d{2}|14[0-3]\d|1440)(?:\s*,\s*(?:[1-9]\d{0,2}|1[0-3]\d{2}|14[0-3]\d|1440)){0,9}\s*$/'],
        'messenger_follow_up_quiet_from' => ['integer', 'min:0', 'max:23'],
        'messenger_follow_up_quiet_to' => ['integer', 'min:0', 'max:23'],
        'applications_auto_approve' => ['boolean'],
        'applications_auto_approve_daily_limit' => ['integer', 'min:1', 'max:500'],
        'applications_approved_message_on' => ['boolean'],
        'applications_approved_message' => ['string', 'min:10', 'max:1000'],
        'messenger_orders' => ['boolean'],
        'messenger_order_pack_price' => ['integer', 'min:1', 'max:10000'],
        'messenger_order_min_packs' => ['integer', 'min:1', 'max:1000'],
        'messenger_order_payments' => ['array', 'min:1', 'in:cod,gcash,qrph,card,shopeepay,spaylater'],
        'messenger_order_buttons' => ['boolean'],
        'sms_received_on' => ['boolean'],
        // Three parts of a plain text at most, before the names go in.
        'sms_received_message' => ['string', 'min:10', 'max:400'],
        'sms_approved_on' => ['boolean'],
        'sms_approved_message' => ['string', 'min:10', 'max:400'],
        'sms_follow_ups' => ['boolean'],
        // Up to six follow-ups, each 1 to 90 days after the approval, separated by commas.
        'sms_follow_up_days' => ['string', 'max:40', 'regex:/^\s*(?:[1-9]|[1-8]\d|90)(?:\s*,\s*(?:[1-9]|[1-8]\d|90)){0,5}\s*$/'],
        'sms_quiet_from' => ['integer', 'min:0', 'max:23'],
        'sms_quiet_to' => ['integer', 'min:0', 'max:23'],
        'sms_answer_unknown' => ['boolean'],
        'sms_daily_limit' => ['integer', 'min:1', 'max:2000'],
    ];

    private ?array $cache = null;

    public function all(): array
    {
        if ($this->cache === null) {
            $stored = DB::table('settings')->pluck('value', 'key')->map(fn ($v) => json_decode($v, true))->all();
            $this->cache = array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
        }

        return $this->cache;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key];
    }

    public function update(array $values): array
    {
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            settype($value, gettype(self::DEFAULTS[$key]));
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]);
        }
        $this->cache = null;

        return $this->all();
    }
}
