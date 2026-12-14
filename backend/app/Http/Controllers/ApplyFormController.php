<?php

namespace App\Http\Controllers;

use App\Models\MessengerConversation;
use App\Models\Store;
use App\Services\MessengerBot\Conversations;
use App\Services\MessengerBot\PhotoCheck;
use App\Services\Places;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The application form a customer opens from the button the bot sends in Messenger.
 * It is public: the long random code in the link is what ties it to one customer's chat.
 */
class ApplyFormController extends Controller
{
    private const FIELDS = ['store_name', 'store_type', 'owner_name', 'phone', 'province', 'city', 'barangay', 'house', 'street', 'landmark'];

    // What an agent of a distributor fills in instead.
    private const AGENT_FIELDS = ['owner_name', 'company', 'phone', 'area'];

    public function __construct(private Conversations $conversations, private Places $places) {}

    private const NOT_FOUND = 'Hindi po mabuksan ang form na ito. Pakibuksan ulit mula sa button sa Messenger.';

    /**
     * The form's page with the answer to its first question already inside, so a phone gets the
     * page and this customer's details in one trip to the server instead of two.
     */
    public function page(string $token)
    {
        $html = self::pageHtml();
        abort_if($html === null, 404);

        $conversation = preg_match('/^[A-Za-z0-9]{40}$/', $token) ? MessengerConversation::where('form_token', $token)->first() : null;
        $info = $conversation
            ? ['ok' => true, 'status' => 200, 'data' => $this->info($conversation)]
            : ['ok' => false, 'status' => 404, 'data' => ['message' => self::NOT_FOUND]];
        // Written with < > & ' " as codes, so nothing a customer typed can end the script or start a tag.
        $script = '<script>window.__applyInfo=Promise.resolve('.json_encode($info, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).');</script>';
        // In front of the page's own scripts: they use this answer and ask the server nothing.
        $at = strpos($html, '<script');
        $html = $at === false ? $html : substr_replace($html, $script, $at, 0);

        // It holds what this customer filled in before: never kept by a browser or anything in between.
        return response($html)->header('Content-Type', 'text/html; charset=UTF-8')->header('Cache-Control', 'no-store, private');
    }

    /** The built form page: in the web root on the live site, in the frontend's build folder on a developer's computer. */
    private static function pageHtml(): ?string
    {
        foreach (array_filter([config('messenger_bot.form.page_file'), public_path('apply.html'), base_path('../frontend/dist/apply.html')]) as $path) {
            if (is_file($path)) {
                return (string) file_get_contents($path);
            }
        }

        return null;
    }

    public function show(string $token)
    {
        return response()->json($this->info($this->find($token)));
    }

    /** What the form needs to open for this customer. */
    private function info(MessengerConversation $conversation): array
    {
        $details = $conversation->details ?? [];

        $filled = null;
        if ($conversation->form_submitted_at !== null) {
            $filled = $conversation->customer_type === 'agent'
                ? ['owner_name' => $details['owner_name'] ?? '', 'phone' => $details['phone'] ?? '', 'company' => $details['agent_company'] ?? '', 'area' => $details['agent_area'] ?? '']
                : array_merge(array_intersect_key($details, array_flip(self::FIELDS)), ['province' => $details['province_code'] ?? '']);
        }

        return [
            'open' => $this->conversations->formOpen($conversation),
            'submitted' => $conversation->form_submitted_at !== null,
            // Who the customer said they are (sari_sari, grocery, agent), when we know.
            'customer_type' => $conversation->customer_type ?? Conversations::customerTypeOf($details['store_type'] ?? null),
            'store_types' => array_map(fn ($key) => ['value' => $key, 'label' => PhotoCheck::LABELS[$key]], Store::CATEGORIES),
            'provinces' => $this->places->provinces(),
            // Only what this customer typed into the form before, so they can correct it.
            'filled' => $filled,
            // Which pictures they already uploaded with the form (they need not upload them again).
            'pictures' => $this->conversations->formPictures($conversation),
        ];
    }

    /** The cities/municipalities of one province, each with its barangays. */
    public function places(string $province)
    {
        $data = $this->places->province($province);
        abort_if($data === null, 404, 'Province not found.');

        return response()->json($data)->header('Cache-Control', 'public, max-age=86400');
    }

    public function submit(Request $request, string $token)
    {
        $conversation = $this->find($token);
        abort_unless($this->conversations->formOpen($conversation), 422, 'Na-review na po ng team ang application na ito. I-message po kami sa Messenger kung may babaguhin.');

        // Tidy the typing first, so "  Aling  Nena " and "0917-123 4567" pass as they should.
        $request->merge(array_map(
            fn ($v) => is_string($v) ? trim(preg_replace('/\s+/u', ' ', $v)) : $v,
            $request->only(array_merge(self::FIELDS, self::AGENT_FIELDS)),
        ));
        if ($request->input('customer_type') === 'agent') {
            return $this->submitAgent($request, $conversation);
        }
        $data = $request->validate([
            'store_name' => ['required', 'string', 'min:2', 'max:120'],
            'store_type' => ['required', Rule::in(Store::CATEGORIES)],
            'owner_name' => ['required', 'string', 'max:120', 'regex:/^\S+(\s\S+)+$/u'],
            'phone' => ['required', 'string', 'max:30'],
            'province' => ['required', 'string', 'regex:/^[0-9]{9}$/'],
            'city' => ['required', 'string', 'max:120'],
            'barangay' => ['required', 'string', 'max:120'],
            // "Unit / House / Lot Number & Building / Subdivision / Purok": every store has at least one of these.
            'house' => ['required', 'string', 'max:100'],
            // Many stores in the provinces have no street name, so this one may be left empty.
            'street' => ['nullable', 'string', 'max:100'],
            'landmark' => ['required', 'string', 'min:3', 'max:200'],
        ], [
            'store_name.*' => 'Ilagay po ang pangalan ng tindahan.',
            'store_type.*' => 'Pumili po ng klase ng tindahan.',
            'owner_name.*' => 'Ilagay po ang buong pangalan (pangalan at apelyido).',
            'phone.*' => self::PHONE_HELP,
            'province.*' => 'Pumili po ng probinsya.',
            'city.*' => 'Pumili po ng city o municipality.',
            'barangay.*' => 'Pumili po ng barangay.',
            'house.*' => 'Ilagay po ang unit, house o lot number, o ang building, subdivision o purok.',
            'street.*' => 'Paikliin po ang street name.',
            'landmark.*' => 'Ilagay po ang landmark na malapit sa tindahan.',
        ]);

        $phone = self::mobile($data['phone']);
        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => self::PHONE_HELP]);
        }
        // The form asks for the store picture itself; a form sent without one is still taken, and the bot asks for it in the chat.
        $pictures = array_filter(['store_photo' => $this->picture($request, 'store_photo'), 'permit' => $this->picture($request, 'permit')]);
        $place = $this->places->find($data['province'], $data['city'], $data['barangay']);
        if ($place === null) {
            throw ValidationException::withMessages(['barangay' => 'Pumili po ulit ng probinsya, city o municipality, at barangay mula sa listahan.']);
        }

        $this->conversations->formSubmitted($conversation, [
            'store_name' => $data['store_name'], 'store_type' => $data['store_type'], 'owner_name' => $data['owner_name'],
            'phone' => $phone, 'house' => $data['house'], 'street' => $data['street'] ?? '', 'landmark' => $data['landmark'],
        ] + $place + ['province_code' => $data['province']], $pictures);

        return $this->answerAfterwards($conversation);
    }

    /**
     * A picture uploaded with the form, as {media_type, data (base64)}. What the bytes really are
     * is what counts, not what the form says they are.
     *
     * @return array{media_type: string, data: string}|null
     */
    private function picture(Request $request, string $key): ?array
    {
        $value = $request->input($key);
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        $data = is_array($value) ? ($value['data'] ?? null) : null;
        if (is_string($data) && strlen($data) > config('messenger_bot.photo_check.max_image_chars')) {
            throw ValidationException::withMessages([$key => 'Masyado pong malaki ang picture na ito. Pakisubukan ang iba.']);
        }
        $bytes = is_string($data) ? base64_decode($data, true) : false;
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        $type = $info ? (['image/jpeg' => 'image/jpeg', 'image/png' => 'image/png', 'image/webp' => 'image/webp'][$info['mime']] ?? null) : null;
        if (! $type) {
            throw ValidationException::withMessages([$key => 'Hindi po mabasa ang picture na ito. Pakisubukan ang iba.']);
        }

        return ['media_type' => $type, 'data' => base64_encode($bytes)];
    }

    /** The shorter form for an agent of a distributor: no store, no address lists. */
    private function submitAgent(Request $request, MessengerConversation $conversation)
    {
        $data = $request->validate([
            'owner_name' => ['required', 'string', 'max:120', 'regex:/^\S+(\s\S+)+$/u'],
            'company' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['required', 'string', 'max:30'],
            'area' => ['required', 'string', 'min:3', 'max:200'],
        ], [
            'owner_name.*' => 'Ilagay po ang buong pangalan (pangalan at apelyido).',
            'company.*' => 'Ilagay po ang pangalan ng company ninyo.',
            'phone.*' => self::PHONE_HELP,
            'area.*' => 'Ilagay po ang lugar na sakop ninyo.',
        ]);
        $phone = self::mobile($data['phone']);
        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => self::PHONE_HELP]);
        }

        $this->conversations->agentFormSubmitted($conversation, ['phone' => $phone] + $data);

        return $this->answerAfterwards($conversation);
    }

    /** The bot's next message is written after this answer has gone back to the customer's phone. */
    private function answerAfterwards(MessengerConversation $conversation)
    {
        $id = $conversation->id;
        app()->terminating(function () use ($id) {
            ignore_user_abort(true);
            $fresh = MessengerConversation::find($id);
            if ($fresh) {
                $this->conversations->answer($fresh);
            }
        });

        return response()->json(['ok' => true]);
    }

    private const PHONE_HELP = 'Ilagay po ang tamang cellphone number: 11 numero na nagsisimula sa 09 (halimbawa 09171234567).';

    /**
     * A Philippine mobile number as 09XXXXXXXXX, or null when it is not one.
     * Accepts 0917 123 4567, 0917-123-4567, +63 917 123 4567 and 639171234567.
     */
    public static function mobile(string $typed): ?string
    {
        if (! preg_match('/^\+?[0-9 ()\-.]+$/', $typed)) {
            return null;
        }
        $digits = preg_replace('/[^0-9]/', '', $typed);
        if (str_starts_with($typed, '+') && ! str_starts_with($digits, '63')) {
            return null;
        }
        if (strlen($digits) === 12 && str_starts_with($digits, '639')) {
            $digits = '0'.substr($digits, 2);
        }

        return preg_match('/^09[0-9]{9}$/', $digits) ? $digits : null;
    }

    private function find(string $token): MessengerConversation
    {
        $conversation = preg_match('/^[A-Za-z0-9]{40}$/', $token) ? MessengerConversation::where('form_token', $token)->first() : null;
        abort_if($conversation === null, 404, self::NOT_FOUND);

        return $conversation;
    }
}
