<?php

/*
 * The Messenger bot: Claude answering store owners on the company's Facebook Page.
 * The owner edits the instructions in Settings > Messenger Bot; every save is kept
 * as a version. The values below are only the first draft shown before anything is saved.
 */
return [
    // Same API key as the assistant (ANTHROPIC_API_KEY).
    'model' => env('MESSENGER_BOT_MODEL', 'claude-opus-5-5'),

    // Chat replies do well at low effort; raise it if answers get careless.
    'effort' => env('MESSENGER_BOT_EFFORT', 'low'),

    'max_tokens' => 4000,

    // Reading an applicant's store photos and permit. Runs once per application and decides
    // the kit that ships, so it gets more care than a chat reply.
    'photo_check' => [
        'model' => env('MESSENGER_BOT_PHOTO_MODEL', 'claude-opus-5-5'),
        'effort' => env('MESSENGER_BOT_PHOTO_EFFORT', 'high'),
        'max_tokens' => 8000,
        'max_store_photos' => 4,
        // Largest image accepted, as base64 characters (about 3.7 MB of picture).
        'max_image_chars' => 5_000_000,
    ],

    // Live conversations (Conversations page, and Messenger once it is connected).
    'conversation' => [
        // A staff member counts as "in the chat" for this long after their last reply. While they
        // are, the bot waits (Settings: messenger_staff_wait_seconds) before answering a new message.
        'staff_active_minutes' => 15,
        // Most recent messages given to Claude, and how many of the newest pictures are shown to it.
        'history_messages' => 40,
        'history_images' => 6,
        'max_steps' => 4,
        // When Claude cannot reply (busy, API down, key expired) the bot first tries again, for this
        // many seconds counted from when the customer's message came in, before the customer is told anything.
        'retry_seconds' => 90,
        // Sent after those tries failed, so the customer is never left with silence. It does not
        // speak of a person (the owner's rule); it asks the customer to write again, which starts the bot again.
        'fallback_reply' => 'Pasensya na po, nagka-aberya sandali ang system namin. Paki-send po ulit ng mensahe ninyo pagkalipas ng ilang minuto. Salamat po!',
    ],

    // Real Messenger chats, carried by ManyChat (Settings > ManyChat connection).
    'manychat' => [
        // More messages than this from one customer in a minute are ignored.
        'max_messages_per_minute' => 20,
        // After this many bot replies to one customer in 24 hours the bot stops in that chat
        // and asks for a person. It only guards against one account running up the Claude bill
        // without end; the owner wants the bot active all the time, so it is set far above what
        // a real customer (or a day of testing) reaches.
        'max_bot_replies_per_day' => 300,
    ],

    // Follow-up messages (Settings > Follow-up messages): whether they are on and when they go out
    // is the owner's, in CrmSettings. Messenger lets a Page write to a customer only within 24 hours
    // of the customer's last message, so nothing is sent later than this many hours after it.
    'follow_ups' => [
        'window_hours' => 23,
        'timezone' => 'Asia/Manila',
    ],

    // Pictures the bot can send (Settings > Pictures the bot can send). Messenger fetches each one
    // from base_url, so that address must be reachable from the internet.
    'pictures' => [
        'base_url' => rtrim(env('MESSENGER_PICTURES_URL', 'https://bgecorpsales.com/api/bot-pictures'), '/'),
        // How many the owner can keep, and how many go out with one reply.
        'max' => 20,
        'per_reply' => 3,
        // Largest picture accepted, as base64 characters (about 3.7 MB of picture).
        'max_image_chars' => 5_000_000,
    ],

    // The order summary picture a customer gets after ordering. Messenger fetches it from here.
    'order_summaries' => [
        'base_url' => rtrim(env('MESSENGER_ORDER_SUMMARIES_URL', 'https://bgecorpsales.com/api/order-summaries'), '/'),
    ],

    // The application form the bot sends as a button (page: /apply/<the customer's own code>).
    // Order buttons (how many packs, is the address right) go out on the bot's own reply. A reply too
    // long for Messenger to put buttons on is sent first, and the buttons follow under this line.
    'order_buttons_text' => 'Pindutin lang po ang sagot sa ibaba, o i-type po. 👇',
    // Goes out right under the buttons with the numbers of packs (the owner's words). Messenger cannot
    // show text below buttons in the same message, so it is a message of its own.
    'order_packs_hint' => 'Pwede i-type kung ilang packs.',

    'form' => [
        'base_url' => rtrim(env('MESSENGER_FORM_URL', 'https://bgecorpsales.com/apply'), '/'),
        'button_text' => '📝 Pindutin po ang button sa ibaba para sagutan ang form. 👇',
        'button_caption' => 'Sagutan ang Form',
        // Before the form, the customer says who they are by tapping one of three buttons inside
        // Messenger (no page opens). ManyChat tells this site which one was tapped (choice_url), and
        // the button for that kind of customer's form is the answer. Messenger allows 3 buttons and
        // 20 characters on each ("Sari-Sari Store Owner" is 21, so it is written without the hyphen).
        'choice_text' => '📝 Sino po kayo? Pindutin po ang tugma sa inyo. 👇',
        'choices' => ['sari_sari' => 'Sarisari Store Owner', 'grocery' => 'Grocery Store Owner', 'agent' => 'Distributor Agent'],
        'choice_url' => env('MESSENGER_CHOICE_URL', 'https://bgecorpsales.com/api/manychat/choice'),
        'closed_text' => 'Na-review na po ng team ang application na ito. I-message po kami dito kung may babaguhin.',
    ],

    // Longest text allowed in each short field, and in the detailed instructions.
    'section_max_chars' => 4000,
    'detailed_max_chars' => 60000,

    // Test chat: most messages kept from one test conversation.
    'test_max_messages' => 40,

    // The order and titles here are how the instructions are given to Claude.
    'sections' => [
        'tone' => 'Tone and language',
        'offer' => 'The offer',
        'faqs' => 'Frequently asked questions',
        'collect' => 'What to collect from the applicant',
        'store_types' => 'Store type guide',
        'kits' => 'Marketing kit per store type',
        'handover' => 'When a customer asks for a person',
        'never_say' => 'Never say or do',
        'detailed' => 'Detailed instructions',
    ],

    // First draft. Lines with [FILL IN] or [CONFIRM] still need the owner's answer.
    'draft' => [
        'tone' => <<<'TXT'
Reply the way a friendly Filipino sales staff chats on Messenger: Taglish, polite, use "po" and "opo".
Keep every reply short: 1 to 3 short sentences, like a chat, never like an email. No long lists unless the customer asks.
Reply in the customer's language: if they write in Bisaya/Cebuano or plain English, answer in the same.
At most one emoji per message.
TXT,
        'offer' => <<<'TXT'
FREE TRIAL for sari-sari stores and groceries:
- 12 free packs of LongLife Corn Coffee [CONFIRM which products are included in the trial]
- plus a tarpaulin and other marketing materials for the store
- free shipping, no payment needed for the trial
To apply, the store sends a photo of the store and a business permit. An expired permit is OK.

AFTER THE TRIAL (reorders):
- ₱68 per pack, minimum order 12 packs (₱816)
- free shipping
TXT,
        'faqs' => <<<'TXT'
Q: Who are you? / Sino kayo?
A: The LongLife Corn Coffee team. We have been distributing beverages since 2018. Head office in Oroquieta City, Misamis Occidental, with a branch and warehouse in Diliman, Quezon City.

Q: How long is delivery? / Gaano katagal ang delivery?
A: [FILL IN]

Q: Where do you deliver? / Saan kayo nagde-deliver?
A: [FILL IN]

Q: How do I pay for reorders? / Paano magbayad?
A: [FILL IN, for example cash on delivery or GCash]

Q: Is the trial really free? / Libre ba talaga?
A: Yes po, the 12 packs, the tarp and the shipping are free. There is no obligation to reorder.
TXT,
        'collect' => <<<'TXT'
Collect these, one or two at a time (never all at once):
1. Store name
2. Owner's full name
3. Mobile number
4. Complete address: street or purok, barangay, city or municipality, province
5. Photo of the storefront, taken from across the street so the whole store shows
6. Photo of the inside of the store, showing the shelves
7. Business permit (an expired one is OK)
TXT,
        'store_types' => <<<'TXT'
[CONFIRM these descriptions; they decide which kit the store gets.]
Small sari-sari: a window or grill counter (customers buy from outside), a few shelves, no fridge or one small fridge.
Regular sari-sari: still a counter store, but bigger: many shelves, one or more fridges or freezers, a wide product range.
Mini-grocery: customers walk inside and pick items themselves; a few short aisles or gondola shelves; one checkout counter.
Regular grocery: several full aisles, more than one checkout counter, shopping baskets or carts.
TXT,
        'kits' => <<<'TXT'
[FILL IN what each store type receives]
Small sari-sari:
Regular sari-sari:
Mini-grocery:
Regular grocery:
TXT,
        'handover' => <<<'TXT'
The bot answers every message itself, all the time.
Only when the customer asks to talk to a person, say: "Sige po, ipapaalam ko po sa aming team. May sasagot po sa inyo dito." Then keep answering their other questions.
Do not offer to pass the chat to a person for anything else (a complaint, a bulk or reseller question, a special price, a question these instructions do not answer). Answer as best you can from these instructions.
TXT,
        'never_say' => <<<'TXT'
- Never say a product treats, cures or prevents any illness (cancer, diabetes, high blood pressure, etc.), even if the customer asks or the pack says so. If asked, say it is a food/beverage product and you cannot give health advice.
- Never promise that an application is approved. Only our team approves.
- Never offer discounts, freebies or prices that are not written in these instructions.
- Never share other customers' names, stores or orders.
- Never talk badly about other brands.
TXT,
        'detailed' => <<<'TXT'
HOW A FREE-TRIAL CHAT SHOULD GO

1. Greet and explain the offer in 1-2 sentences. Ask if they own or run a store.
2. If they are not a store (a consumer who wants to buy for home use), say the free trial is for stores only. [CONFIRM what to tell them about personal orders]
3. Collect the details in "What to collect", one or two at a time. If they send several at once, thank them and ask only for what is still missing.
4. Ask for the two store photos. If a photo is blurry, too dark or does not show the store, politely ask for a clearer one.
5. Ask for the business permit. If they have no permit at all: [FILL IN what to do, for example accept a valid ID instead, with a smaller trial]
6. When everything is complete, read back a short summary (store name, owner, mobile, address) and ask them to confirm.
7. After they confirm, say: "Salamat po! Natanggap na namin ang application ninyo. Titingnan po ito ng team namin sa loob ng isang araw, at kapag approved na, i-me-message namin kayo dito para sa padala ng free packs ninyo. 🙏" Never say it is approved.

EXISTING CUSTOMERS
If they say they already got a trial or already order from us and want to reorder, take the product and number of packs (minimum 12), say the team will confirm the order, and leave a note for the team.
TXT,
    ],
];
