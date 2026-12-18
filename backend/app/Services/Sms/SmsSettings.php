<?php

namespace App\Services\Sms;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The connection to the phone that sends and receives the texts, kept in the settings table
 * (not in CrmSettings, so it never appears on the general settings screen). The phone app's
 * password, the passphrase, the signing key and the code in the incoming address are stored
 * encrypted with the app key and are never sent back to the browser.
 */
class SmsSettings
{
    private const KEYS = [
        'sms_enabled', 'sms_started_at', 'sms_username', 'sms_password', 'sms_passphrase', 'sms_signing_key',
        'sms_webhook_token', 'sms_webhook_id', 'sms_device_id', 'sms_device_name', 'sms_device_seen_at',
    ];

    private const ENCRYPTED = ['sms_password', 'sms_passphrase', 'sms_signing_key', 'sms_webhook_token'];

    /** Whether texts go out and the bot answers the ones that come in. Off until the owner turns it on. */
    public function enabled(): bool
    {
        return (bool) ($this->all()['sms_enabled'] ?? false);
    }

    /**
     * When the owner last switched texts on. Applications from before that get no automatic
     * text, so switching on never sends a pile of old ones.
     */
    public function startedAt(): ?Carbon
    {
        $at = $this->all()['sms_started_at'] ?? null;

        return $at ? Carbon::parse($at) : null;
    }

    public function username(): ?string
    {
        return $this->all()['sms_username'] ?? null;
    }

    public function password(): ?string
    {
        return $this->all()['sms_password'] ?? null;
    }

    public function passphrase(): ?string
    {
        return $this->all()['sms_passphrase'] ?? null;
    }

    public function signingKey(): ?string
    {
        return $this->all()['sms_signing_key'] ?? null;
    }

    public function deviceId(): ?string
    {
        return $this->all()['sms_device_id'] ?? null;
    }

    public function webhookId(): ?string
    {
        return $this->all()['sms_webhook_id'] ?? null;
    }

    /** What the Settings screen may see: never the password, the passphrase, the key or the code. */
    public function status(): array
    {
        $all = $this->all();

        return [
            'enabled' => (bool) ($all['sms_enabled'] ?? false),
            'has_account' => ! empty($all['sms_username']) && ! empty($all['sms_password']),
            'username' => $all['sms_username'] ?? null,
            'device_name' => $all['sms_device_name'] ?? null,
            'device_seen_at' => $all['sms_device_seen_at'] ?? null,
            'receiving' => ! empty($all['sms_webhook_id']) && ! empty($all['sms_webhook_token']),
            'has_passphrase' => ! empty($all['sms_passphrase']),
            'has_signing_key' => ! empty($all['sms_signing_key']),
        ];
    }

    public function setEnabled(bool $on): void
    {
        $was = $this->enabled();
        $this->put('sms_enabled', $on);
        if ($on && ! $was) {
            $this->put('sms_started_at', now()->toIso8601String());
        }
    }

    public function setAccount(string $username, #[\SensitiveParameter] string $password): void
    {
        $this->put('sms_username', $username);
        $this->put('sms_password', $password);
        // Another account means another phone: it is looked up and connected again.
        $this->setDevice(null, null, null);
        $this->put('sms_webhook_id', null);
    }

    public function setDevice(?string $id, ?string $name, ?string $seenAt): void
    {
        $this->put('sms_device_id', $id);
        $this->put('sms_device_name', $name);
        $this->put('sms_device_seen_at', $seenAt);
    }

    public function setPassphrase(#[\SensitiveParameter] ?string $passphrase): void
    {
        $this->put('sms_passphrase', $passphrase);
    }

    public function setSigningKey(#[\SensitiveParameter] ?string $key): void
    {
        $this->put('sms_signing_key', $key);
    }

    public function setWebhookId(?string $id): void
    {
        $this->put('sms_webhook_id', $id);
    }

    /** Makes a new code for the incoming address. The phone must be given the new address after this. */
    public function newWebhookToken(): string
    {
        $token = Str::random(40);
        $this->put('sms_webhook_token', $token);

        return $token;
    }

    /** True when the code in the address the phone posted to is ours. */
    public function tokenMatches(#[\SensitiveParameter] ?string $given): bool
    {
        $token = $this->all()['sms_webhook_token'] ?? null;

        return is_string($token) && $token !== '' && is_string($given) && hash_equals($token, $given);
    }

    /** The sender for the saved account (or for one being checked before it is saved). */
    public function client(?string $username = null, #[\SensitiveParameter] ?string $password = null): object
    {
        // Tests bind a fake sender here.
        if (app()->bound('sms.client')) {
            return app('sms.client');
        }
        $username ??= $this->username();
        $password ??= $this->password();
        if (! $username || ! $password) {
            throw new RuntimeException('The phone is not connected yet (Settings > Text messages (SMS)).');
        }

        return new SmsGatewayClient($username, $password, $this->passphrase());
    }

    /** Read fresh every time: the every-minute job runs for a long while and must see a switch-off at once. */
    private function all(): array
    {
        $all = [];
        foreach (DB::table('settings')->whereIn('key', self::KEYS)->pluck('value', 'key') as $key => $json) {
            $value = json_decode($json, true);
            if (in_array($key, self::ENCRYPTED, true) && is_string($value)) {
                try {
                    $value = Crypt::decryptString($value);
                } catch (DecryptException) {
                    $value = null; // The app key changed; the owner has to enter it again.
                }
            }
            $all[$key] = $value;
        }

        return $all;
    }

    private function put(string $key, mixed $value): void
    {
        if ($value === null || $value === '') {
            DB::table('settings')->where('key', $key)->delete();
        } else {
            if (in_array($key, self::ENCRYPTED, true)) {
                $value = Crypt::encryptString((string) $value);
            }
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]);
        }
    }
}
