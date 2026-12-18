<?php

namespace App\Services\MessengerBot;

use App\Models\MessengerConversation;
use App\Models\WebOrder;
use App\Services\CrmSettings;
use App\Services\TrialCheckIns;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Orders the bot takes in a chat. They land on the Web Orders page as "new", for the team to
 * confirm and ship. The price and the minimum come from Settings, never from the bot or the
 * customer: the bot only passes how many packs, where to, and how the customer wants to pay.
 */
class ChatOrders
{
    public const PRODUCT = 'LongLife Corn Coffee';

    /** Every way to pay the system knows. The owner ticks the ones the bot may take in Settings. */
    public const PAYMENTS = [
        'cod' => 'Cash on delivery', 'gcash' => 'GCash', 'qrph' => 'QR Ph', 'card' => 'Credit card',
        'shopeepay' => 'ShopeePay', 'spaylater' => 'SPayLater', 'other' => 'Other',
    ];

    /** The first line of the order summary the customer gets; the chat history given to the bot leaves those out. */
    public const SUMMARY_TITLE = '📋 ORDER SUMMARY';

    /** The first words of the short order summary that goes out by text message. */
    public const SMS_SUMMARY_TITLE = 'LongLife ORDER';

    /** How the customer reads where the order is, on the order summary. A cancelled order has no summary. */
    public const SUMMARY_STATUSES = [
        'new' => 'For confirmation ng LongLife team', 'confirmed' => 'Confirmed na ng LongLife team',
        'shipped' => 'Naipadala na', 'delivered' => 'Na-deliver na',
    ];

    /** The two buttons under "does it go to your saved address?". */
    public const ADDRESS_BUTTONS = ['address:same' => 'Tama ang address', 'address:other' => 'Iba ang address'];

    /** More packs than this in one chat order is for a person to look at first. */
    public const MAX_PACKS = 1000;

    public function __construct(private CrmSettings $settings, private TrialCheckIns $checkIns) {}

    public function on(): bool
    {
        return (bool) $this->settings->get('messenger_orders');
    }

    public function price(): int
    {
        return (int) $this->settings->get('messenger_order_pack_price');
    }

    public function minimum(): int
    {
        return (int) $this->settings->get('messenger_order_min_packs');
    }

    /** @return array<string, string> the ways to pay the bot may take now, with their names */
    public function payments(): array
    {
        return array_intersect_key(self::PAYMENTS, array_flip((array) $this->settings->get('messenger_order_payments'))) ?: ['cod' => self::PAYMENTS['cod']];
    }

    /**
     * Test chats take orders even while the switch is off, so the owner can try it before real customers get it.
     * An agent of a distributor talks prices and terms with the team, unless the team made them a customer.
     */
    public function openFor(MessengerConversation $conversation): bool
    {
        return ($this->on() || $conversation->channel === 'test') && ($conversation->customer_type !== 'agent' || $conversation->application?->store_id !== null);
    }

    /**
     * Saves the order, or changes the one still waiting for the team.
     *
     * @return array{0: WebOrder, 1: bool} the order, and whether an earlier one was changed
     */
    public function place(MessengerConversation $conversation, array $input): array
    {
        if (! $this->openFor($conversation)) {
            throw new RuntimeException('Orders are not taken in this chat. Leave the order for the team with ask_team and say the team will confirm.');
        }
        $packs = filter_var($input['packs'] ?? null, FILTER_VALIDATE_INT);
        if ($packs === false || $packs < 1) {
            throw new RuntimeException('Say how many packs, as a whole number.');
        }
        if ($packs < $this->minimum()) {
            throw new RuntimeException("Nothing was saved: the minimum order is {$this->minimum()} packs (₱".number_format($this->minimum() * $this->price()).'). Tell the customer kindly and invite them to make it at least that many.');
        }
        if ($packs > self::MAX_PACKS) {
            throw new RuntimeException('Nothing was saved: an order this big is for the team. Make sure of the number with the customer, then leave it with ask_team.');
        }
        $payment = $input['payment_method'] ?? null;
        if (! is_string($payment) || ! isset(self::PAYMENTS[$payment])) {
            throw new RuntimeException('Ask the customer how they want to pay first.');
        }
        if (! isset($this->payments()[$payment])) {
            throw new RuntimeException('Nothing was saved: the only way to pay for now is '.implode(', ', $this->payments()).'. Tell the customer kindly and ask if that is OK.');
        }

        // A change keeps what the earlier order had (a typed address, a note) unless the customer gives something new.
        $another = filter_var($input['another_order'] ?? false, FILTER_VALIDATE_BOOL);
        $open = $another ? null : WebOrder::where('messenger_conversation_id', $conversation->id)->whereIn('status', ['new', 'confirmed'])->latest('id')->first();
        if ($open?->status === 'confirmed') {
            throw new RuntimeException("Order {$open->order_number} is already confirmed by the team, so it cannot be changed here. If the customer wants to change it, leave that for the team with ask_team. If this is one more order on top of it, call place_order again with another_order set to true.");
        }

        $details = $conversation->details ?? [];
        $given = fn (string $key, int $max) => is_scalar($input[$key] ?? null) && trim((string) $input[$key]) !== '' ? mb_substr(trim((string) $input[$key]), 0, $max) : null;
        $newAddress = $given('address', 500);
        $order = [
            'customer_name' => $given('customer_name', 255) ?? $open?->customer_name ?? (($details['owner_name'] ?? null) ?: $conversation->customer_name),
            'phone' => $given('phone', 30) ?? $open?->phone ?? ($details['phone'] ?? null),
            'address' => $newAddress ?? $open?->address ?? ($details['address'] ?? null),
        ];
        $missing = array_keys(array_filter([
            'full name' => ! $order['customer_name'], 'contact number' => ! $order['phone'], 'complete delivery address' => ! $order['address'],
        ]));
        if ($missing) {
            throw new RuntimeException('Nothing was saved yet. Still needed for the order: '.implode(', ', $missing).'. Ask the customer for it here in the chat.');
        }
        if (strlen(preg_replace('/\D/', '', $order['phone'])) < 7) {
            throw new RuntimeException('Nothing was saved yet: the contact number is not complete. Ask the customer for it again.');
        }

        $store = $details['store_name'] ?? null;
        $note = $given('note', 600);
        $order += [
            // The form's address line already names the city; a newly typed address is kept as typed.
            'city' => $newAddress !== null ? '' : ($open?->city ?? mb_substr((string) ($details['city'] ?? ''), 0, 120)),
            'notes' => $open && $note === null ? $open->notes : (implode(' · ', array_filter([$store ? "Store: {$store}" : null, $note])) ?: null),
            'items' => [[
                'offer' => 'chat-corn-coffee', 'name' => self::PRODUCT, 'deal' => '₱'.number_format($this->price()).' per pack',
                'packs' => 1, 'price' => $this->price(), 'quantity' => $packs, 'subtotal' => $packs * $this->price(),
            ]],
            'total' => $packs * $this->price(),
            'price_to_confirm' => false,
            'payment_method' => $payment,
        ];

        if ($open) {
            $open->update($order);

            return [$open, true];
        }
        $storeId = $conversation->application?->store_id;
        $new = WebOrder::create($order + [
            'source' => match ($conversation->channel) {
                'test' => 'test_chat',
                'sms' => 'sms',
                default => 'messenger',
            },
            'messenger_conversation_id' => $conversation->id,
            'store_id' => $storeId,
        ]);
        if ($storeId) {
            // The customer ordered: nobody needs to invite them to a first order anymore.
            $this->checkIns->closeIfOrdered($storeId);
        }

        return [$new, false];
    }

    /**
     * Whether the bot may put order buttons under its replies here. Only where it takes orders, and
     * never in a text message, which cannot carry them. Like orders themselves, a test chat has them
     * even while the owner's switch is off, so they can be tried first.
     */
    public function buttonsFor(MessengerConversation $conversation): bool
    {
        return $this->openFor($conversation) && $conversation->channel !== 'sms'
            && ((bool) $this->settings->get('messenger_order_buttons') || $conversation->channel === 'test');
    }

    /** The address an order from this chat goes to unless the customer gives another. */
    public function savedAddress(MessengerConversation $conversation): ?string
    {
        $open = WebOrder::where('messenger_conversation_id', $conversation->id)->where('status', 'new')->latest('id')->first();
        $address = $open?->address ?? ($conversation->details['address'] ?? null);

        return is_string($address) && trim($address) !== '' ? trim($address) : null;
    }

    /**
     * The buttons the customer taps in place of typing, under a reply of the bot. The numbers on
     * them come from Settings, never from the bot.
     *
     * @return list<array{caption: string, value: string}>
     */
    public function buttons(MessengerConversation $conversation, string $kind): array
    {
        if (! $this->buttonsFor($conversation)) {
            throw new RuntimeException('There are no order buttons in this chat. Ask the customer to type their answer.');
        }
        if ($kind === 'packs') {
            return array_map(fn (int $times) => ['caption' => $this->packsCaption($this->minimum() * $times), 'value' => 'packs:'.($this->minimum() * $times)], [1, 2, 3]);
        }
        if ($kind === 'address') {
            if ($this->savedAddress($conversation) === null) {
                throw new RuntimeException('No buttons were added: no delivery address is saved for this customer. Ask them to type their complete delivery address.');
            }

            return [['caption' => self::ADDRESS_BUTTONS['address:same'], 'value' => 'address:same'], ['caption' => self::ADDRESS_BUTTONS['address:other'], 'value' => 'address:other']];
        }

        throw new RuntimeException('Unknown kind of buttons. Use "packs" or "address".');
    }

    /** What a tapped button says, or null when it is not one of ours. */
    public function tapCaption(string $value): ?string
    {
        if (preg_match('/^packs:([1-9][0-9]{0,3})$/', $value, $m)) {
            return $this->packsCaption((int) $m[1]);
        }

        return self::ADDRESS_BUTTONS[$value] ?? null;
    }

    /** Messenger shows 20 characters on a button: the total is left off when it does not fit. */
    private function packsCaption(int $packs): string
    {
        $full = "{$packs} packs ₱".number_format($packs * $this->price());

        return mb_strlen($full) <= 20 ? $full : "{$packs} packs";
    }

    /** The customer changed their mind before the team confirmed: the order stays on the page, marked cancelled. */
    public function cancel(MessengerConversation $conversation): WebOrder
    {
        $order = WebOrder::where('messenger_conversation_id', $conversation->id)->whereIn('status', ['new', 'confirmed', 'shipped'])->latest('id')->first();
        if (! $order) {
            throw new RuntimeException('There is no open order from this chat to cancel.');
        }
        if ($order->status !== 'new') {
            throw new RuntimeException("Order {$order->order_number} is already {$order->status} by the team, so it cannot be cancelled here. Leave the request for the team with ask_team and tell the customer the team will answer it.");
        }
        $order->update(['status' => 'cancelled', 'admin_notes' => 'Cancelled by the customer in the chat.']);

        return $order;
    }

    /** The order whose summary the customer asks to see again: the one they name, or else their latest one that is not cancelled. */
    public function toShowAgain(MessengerConversation $conversation, ?string $number = null): WebOrder
    {
        $orders = WebOrder::where('messenger_conversation_id', $conversation->id)->latest('id');
        $order = $number !== null ? $orders->where('order_number', $number)->first() : $orders->where('status', '!=', 'cancelled')->first();
        if (! $order) {
            throw new RuntimeException($number !== null
                ? "There is no order {$number} from this chat. Look at \"Orders from this chat\" in the saved lines."
                : 'There is no order from this chat to show a summary of. Tell the customer kindly and help them order.');
        }
        if ($order->status === 'cancelled') {
            throw new RuntimeException("Order {$order->order_number} is cancelled, so it has no summary. Tell the customer kindly.");
        }

        return $order;
    }

    public static function summaryStatus(WebOrder $order): string
    {
        return self::SUMMARY_STATUSES[$order->status] ?? self::SUMMARY_STATUSES['new'];
    }

    /**
     * The order on one neat page, sent to the customer right after the bot's reply. It is written
     * here from the saved order, never by the bot, so every number on it is the real one.
     */
    public function summary(WebOrder $order, bool $changed = false): string
    {
        $item = $order->items[0];
        $line = '━━━━━━━━━━━━━━';

        return implode("\n", [
            self::SUMMARY_TITLE.($changed ? ' (UPDATED)' : ''),
            self::PRODUCT,
            $line,
            "Order No.: {$order->order_number}",
            'Date: '.$order->created_at->timezone('Asia/Manila')->format('F j, Y'),
            '',
            "Name: {$order->customer_name}",
            "Contact No.: {$order->phone}",
            "Deliver to: {$order->address}",
            '',
            "Item: {$item['name']}",
            "Quantity: {$item['quantity']} packs",
            'Price: ₱'.number_format((float) $item['price']).' per pack',
            'Shipping: FREE',
            $line,
            'TOTAL: ₱'.number_format((float) $order->total),
            'Payment: '.(self::PAYMENTS[$order->payment_method] ?? $order->payment_method).($order->payment_method === 'cod' ? ' (COD)' : ''),
            'Status: '.self::summaryStatus($order),
            $line,
            'Paki-check po kung tama ang lahat. Kung may babaguhin, i-message lang po kami dito. Salamat po! ☕',
        ]);
    }

    /**
     * The same order for a text message: a few plain lines, no peso sign or symbols (those turn a
     * text into the costly kind), and still every number from the saved order.
     */
    public function smsSummary(WebOrder $order, bool $changed = false): string
    {
        $item = $order->items[0];

        return implode("\n", [
            self::SMS_SUMMARY_TITLE." {$order->order_number}".($changed ? ' (UPDATED)' : ''),
            "{$item['quantity']} packs {$item['name']}, P".number_format((float) $order->total).', '.($order->payment_method === 'cod' ? 'COD' : (self::PAYMENTS[$order->payment_method] ?? $order->payment_method)).', free shipping',
            "Para kay: {$order->customer_name}, {$order->phone}",
            "Ipapadala sa: {$order->address}",
            'Status: '.self::summaryStatus($order),
            'Reply lang po kung may babaguhin. Salamat po!',
        ]);
    }

    /** The customer's latest orders from this chat, newest first, as the bot reads them. */
    public function lines(MessengerConversation $conversation): Collection
    {
        $status = ['new' => 'received, waiting for the team to confirm', 'confirmed' => 'confirmed by the team', 'shipped' => 'shipped', 'delivered' => 'delivered', 'cancelled' => 'cancelled'];

        return WebOrder::where('messenger_conversation_id', $conversation->id)->latest('id')->limit(3)->get()->map(fn (WebOrder $o) => "order {$o->order_number} of {$o->created_at->timezone('Asia/Manila')->format('M j')}: "
            .collect($o->items)->map(fn ($i) => "{$i['quantity']} packs of {$i['name']}")->implode(', ')
            .', ₱'.number_format((float) $o->total).', '.(self::PAYMENTS[$o->payment_method] ?? $o->payment_method).", to {$o->address}. Status: ".($status[$o->status] ?? $o->status));
    }
}
