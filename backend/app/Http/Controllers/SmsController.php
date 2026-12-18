<?php

namespace App\Http\Controllers;

use App\Services\Sms\SmsOutreach;
use App\Services\Sms\SmsSettings;
use App\Services\Sms\SmsTexts;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Settings > Text messages (SMS): the phone that sends and receives. The app's password, the
 * passphrase and the signing key go in, and never come back out.
 */
class SmsController extends Controller
{
    public function __construct(private SmsSettings $settings) {}

    public function show(SmsOutreach $outreach)
    {
        return $this->status($outreach);
    }

    public function update(Request $request, SmsOutreach $outreach)
    {
        $data = $request->validate([
            'username' => ['sometimes', 'required_with:password', 'string', 'min:3', 'max:100'],
            'password' => ['sometimes', 'required_with:username', 'string', 'min:6', 'max:200'],
            // The same passphrase as typed into the phone app; empty takes it away.
            'passphrase' => ['sometimes', 'nullable', 'string', 'min:8', 'max:100'],
            'signing_key' => ['sometimes', 'nullable', 'string', 'min:8', 'max:200'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['username'], $data['password'])) {
            // Only an account the SMS server accepts is saved, and the phone signed in to it is remembered.
            try {
                $devices = $this->settings->client(trim($data['username']), $data['password'])->devices();
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage(), 'errors' => ['username' => [$e->getMessage()]]], 422);
            }
            $this->settings->setAccount(trim($data['username']), $data['password']);
            if ($devices) {
                $this->settings->setDevice($devices[0]['id'], $devices[0]['name'], $devices[0]['seen_at']);
            }
        }
        if (array_key_exists('passphrase', $data)) {
            $this->settings->setPassphrase($data['passphrase']);
        }
        if (array_key_exists('signing_key', $data)) {
            $this->settings->setSigningKey($data['signing_key']);
        }
        if (array_key_exists('enabled', $data)) {
            $status = $this->settings->status();
            if ($data['enabled'] && (! $status['has_account'] || ! $status['receiving'])) {
                return response()->json(['message' => 'Save the phone app\'s username and password, and connect receiving, first.'], 422);
            }
            $this->settings->setEnabled((bool) $data['enabled']);
        }

        return $this->status($outreach);
    }

    /** Asks the SMS server which phone is signed in and when it was last seen. */
    public function check(SmsOutreach $outreach)
    {
        try {
            $devices = $this->settings->client()->devices();
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        // The phone already chosen stays chosen while it is still there.
        $device = collect($devices)->firstWhere('id', $this->settings->deviceId()) ?? ($devices[0] ?? null);
        $this->settings->setDevice($device['id'] ?? null, $device['name'] ?? null, $device['seen_at'] ?? null);
        if (! $device) {
            return response()->json(['message' => 'The account works, but no phone is signed in to it yet. Open the app on the phone and switch on "Cloud server".'], 422);
        }

        return $this->status($outreach);
    }

    /**
     * Tells the phone where to post the texts that arrive: a new address on this site with a new
     * random code, replacing any earlier one. The owner never sees or copies the code.
     */
    public function connect(SmsOutreach $outreach)
    {
        try {
            $client = $this->settings->client();
            $base = config('sms.incoming_url');
            foreach ($client->webhooks() as $hook) {
                if ($hook['id'] !== '' && str_starts_with($hook['url'], $base.'/')) {
                    $client->deleteWebhook($hook['id']);
                }
            }
            $id = $client->registerWebhook($base.'/'.$this->settings->newWebhookToken(), 'sms:received', $this->settings->deviceId());
        } catch (RuntimeException $e) {
            $this->settings->setWebhookId(null);

            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->settings->setWebhookId($id ?? 'registered');

        return $this->status($outreach);
    }

    /** Sends one test text, to the number the owner typed. */
    public function test(Request $request)
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:30']]);
        $phone = SmsTexts::mobile($data['phone']);
        if ($phone === null) {
            return response()->json(['message' => 'Type a Philippine mobile number, like 0917 123 4567.', 'errors' => ['phone' => ['Not a mobile number.']]], 422);
        }
        try {
            $this->settings->client()->send($phone, config('sms.test_text'), ['device_id' => $this->settings->deviceId(), 'ttl' => 600, 'priority' => 10]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return ['ok' => true, 'phone' => SmsTexts::local($phone)];
    }

    private function status(SmsOutreach $outreach): array
    {
        return $this->settings->status() + [
            'left_today' => $outreach->leftToday(),
            'quiet_now' => $outreach->quietNow(),
        ];
    }
}
