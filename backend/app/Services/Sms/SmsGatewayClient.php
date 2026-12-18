<?php

namespace App\Services\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The cloud server of the phone app "SMS Gateway for Android": this site hands it a text, and
 * it passes the text to the owner's phone, which sends it from its SIM. It also tells the phone
 * where to post the texts that arrive. Signed in with the username and password the app shows.
 *
 * With a passphrase (the same one typed into the app), the text and the number are scrambled
 * here and unscrambled only on the phone, so the cloud server in between cannot read them.
 */
class SmsGatewayClient
{
    private const PBKDF2_ROUNDS = 75000;

    public function __construct(private string $username, #[\SensitiveParameter] private string $password, #[\SensitiveParameter] private ?string $passphrase = null, private ?string $baseUrl = null) {}

    /**
     * The phones signed in to this account, the one seen most recently first.
     *
     * @return list<array{id: string, name: ?string, seen_at: ?string}>
     */
    public function devices(): array
    {
        // A phone that was removed from the account, or switched off in it, cannot send.
        $rows = array_values(array_filter($this->call('get', '/devices'), fn ($d) => is_array($d) && empty($d['deletedAt']) && ($d['state'] ?? 'Active') === 'Active'));
        $devices = array_map(fn (array $d) => [
            'id' => (string) ($d['id'] ?? ''),
            'name' => isset($d['name']) && is_string($d['name']) ? mb_substr($d['name'], 0, 120) : null,
            'seen_at' => isset($d['lastSeen']) && is_string($d['lastSeen']) ? $d['lastSeen'] : null,
        ], $rows);
        $devices = array_values(array_filter($devices, fn (array $d) => $d['id'] !== ''));
        usort($devices, fn (array $a, array $b) => strcmp((string) $b['seen_at'], (string) $a['seen_at']));

        return $devices;
    }

    /**
     * Hands one text to the phone. Returns the number the server gave it, when it gave one.
     *
     * @param  array{device_id?: ?string, ttl?: int, priority?: int}  $options
     */
    public function send(string $phone, string $text, array $options = []): ?string
    {
        $secret = $this->passphrase !== null && $this->passphrase !== '';
        $body = array_filter([
            'textMessage' => ['text' => $secret ? $this->encrypt($text) : $text],
            'phoneNumbers' => [$secret ? $this->encrypt($phone) : $phone],
            'deviceId' => $options['device_id'] ?? null,
            'ttl' => $options['ttl'] ?? null,
            'priority' => $options['priority'] ?? null,
            'isEncrypted' => $secret ?: null,
        ], fn ($v) => $v !== null);
        $data = $this->call('post', '/messages', $body);

        return isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null;
    }

    /** @return list<array{id: string, url: string, event: string}> */
    public function webhooks(): array
    {
        return array_values(array_map(
            fn (array $w) => ['id' => (string) ($w['id'] ?? ''), 'url' => (string) ($w['url'] ?? ''), 'event' => (string) ($w['event'] ?? '')],
            array_filter($this->call('get', '/webhooks'), 'is_array'),
        ));
    }

    /** Tells the phone to post one kind of event (a text that arrived) to an address on this site. */
    public function registerWebhook(string $url, string $event = 'sms:received', ?string $deviceId = null): ?string
    {
        $data = $this->call('post', '/webhooks', array_filter(['url' => $url, 'event' => $event, 'deviceId' => $deviceId]));

        return isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null;
    }

    public function deleteWebhook(string $id): void
    {
        $this->call('delete', '/webhooks/'.rawurlencode($id));
    }

    /**
     * The app's own passphrase format: a key made from the passphrase (PBKDF2, SHA-1), AES-256-CBC,
     * and the random salt doubling as the starting block. Written to match the app's PHP library.
     */
    public function encrypt(string $data): string
    {
        $salt = random_bytes(16);
        $key = hash_pbkdf2('sha1', (string) $this->passphrase, $salt, self::PBKDF2_ROUNDS, 32, true);

        return sprintf('$aes-256-cbc/pbkdf2-sha1$i=%d$%s$%s', self::PBKDF2_ROUNDS, base64_encode($salt), openssl_encrypt($data, 'aes-256-cbc', $key, 0, $salt));
    }

    /** The other way round. Only the tests use it, to see that what was scrambled can be read again. */
    public function decrypt(string $data): string
    {
        $parts = explode('$', $data);
        if (count($parts) !== 5 || $parts[1] !== 'aes-256-cbc/pbkdf2-sha1' || ! preg_match('/^i=(\d+)$/', $parts[2], $m)) {
            throw new RuntimeException('Not a scrambled text.');
        }
        $salt = base64_decode($parts[3], true);
        $key = hash_pbkdf2('sha1', (string) $this->passphrase, (string) $salt, (int) $m[1], 32, true);
        $plain = openssl_decrypt($parts[4], 'aes-256-cbc', $key, 0, (string) $salt);
        if ($plain === false) {
            throw new RuntimeException('The passphrase does not fit this text.');
        }

        return $plain;
    }

    private function call(string $method, string $path, array $body = []): array
    {
        $url = ($this->baseUrl ?? config('sms.gateway.base_url')).$path;
        try {
            $request = Http::withBasicAuth($this->username, $this->password)->acceptJson()->timeout(20);
            $response = $method === 'get' ? $request->get($url) : ($method === 'delete' ? $request->delete($url) : $request->asJson()->post($url, $body));
        } catch (ConnectionException) {
            throw new RuntimeException('Could not reach the SMS server. Check the internet connection.');
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new RuntimeException('The SMS server refused the username and password. Save them again in Settings > Text messages (SMS).');
        }
        $json = $response->json();
        if (! $response->successful()) {
            $why = is_array($json) ? ($json['message'] ?? $json['error'] ?? null) : null;
            throw new RuntimeException('SMS server error: '.mb_substr(is_string($why) ? $why : 'HTTP '.$response->status(), 0, 300));
        }

        return is_array($json) ? $json : [];
    }
}
