<?php

namespace App\Services\MessengerBot;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The ManyChat connection's settings, kept in the settings table (not in CrmSettings, so they
 * never appear on the general settings screen). The API key and the shared secret are stored
 * encrypted with the app key and are never sent back to the browser.
 */
class ManyChatSettings
{
    private const KEYS = ['manychat_enabled', 'manychat_api_key', 'manychat_secret', 'manychat_page_id', 'manychat_page_name'];

    private const ENCRYPTED = ['manychat_api_key', 'manychat_secret'];

    /** Whether real Messenger chats are answered by the bot. Off until the owner turns it on. */
    public function enabled(): bool
    {
        return (bool) ($this->all()['manychat_enabled'] ?? false);
    }

    public function apiKey(): ?string
    {
        return $this->all()['manychat_api_key'] ?? null;
    }

    public function secret(): ?string
    {
        return $this->all()['manychat_secret'] ?? null;
    }

    public function pageId(): ?string
    {
        return $this->all()['manychat_page_id'] ?? null;
    }

    /** What the Settings screen may see: never the key or the secret themselves. */
    public function status(): array
    {
        $all = $this->all();

        return [
            'enabled' => (bool) ($all['manychat_enabled'] ?? false),
            'has_api_key' => ! empty($all['manychat_api_key']),
            'has_secret' => ! empty($all['manychat_secret']),
            'page_id' => $all['manychat_page_id'] ?? null,
            'page_name' => $all['manychat_page_name'] ?? null,
            'incoming_url' => url('/api/manychat/incoming'),
        ];
    }

    public function setEnabled(bool $on): void
    {
        $this->put('manychat_enabled', $on);
    }

    public function setApiKey(?string $key): void
    {
        $this->put('manychat_api_key', $key);
        // A new key may belong to another Page; the page is looked up again on the next check.
        $this->put('manychat_page_id', null);
        $this->put('manychat_page_name', null);
    }

    public function setPage(?string $id, ?string $name): void
    {
        $this->put('manychat_page_id', $id);
        $this->put('manychat_page_name', $name);
    }

    /** Makes a new shared secret and returns it once, for the owner to paste into ManyChat. */
    public function newSecret(): string
    {
        $secret = Str::random(48);
        $this->put('manychat_secret', $secret);

        return $secret;
    }

    /** True when the request carried the shared secret. */
    public function secretMatches(?string $given): bool
    {
        $secret = $this->secret();

        return $secret !== null && $given !== null && $given !== '' && hash_equals($secret, $given);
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
