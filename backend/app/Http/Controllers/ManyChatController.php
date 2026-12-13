<?php

namespace App\Http\Controllers;

use App\Services\MessengerBot\ManyChatClient;
use App\Services\MessengerBot\ManyChatSettings;
use Illuminate\Http\Request;
use RuntimeException;

/** Settings > ManyChat connection. The key and the secret go in, and never come back out. */
class ManyChatController extends Controller
{
    public function __construct(private ManyChatSettings $settings) {}

    public function show()
    {
        return $this->settings->status();
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'api_key' => ['sometimes', 'string', 'min:10', 'max:300'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('api_key', $data)) {
            // Only a key ManyChat accepts is saved.
            try {
                $page = $this->client($data['api_key'])->page();
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage(), 'errors' => ['api_key' => [$e->getMessage()]]], 422);
            }
            $this->settings->setApiKey($data['api_key']);
            $this->settings->setPage($page['id'], $page['name']);
        }

        if (array_key_exists('enabled', $data)) {
            if ($data['enabled'] && (! $this->settings->apiKey() || ! $this->settings->secret())) {
                return response()->json(['message' => 'Save the ManyChat API key and make the secret first.'], 422);
            }
            $this->settings->setEnabled((bool) $data['enabled']);
        }

        return $this->settings->status();
    }

    /** Makes a new shared secret. This response is the only time it is shown. */
    public function secret()
    {
        return array_merge($this->settings->status(), ['secret' => $this->settings->newSecret(), 'has_secret' => true]);
    }

    /** Asks ManyChat whether the saved key still works. */
    public function check()
    {
        $key = $this->settings->apiKey();
        if (! $key) {
            return response()->json(['message' => 'No ManyChat API key is saved yet.'], 422);
        }
        try {
            $page = $this->client($key)->page();
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->settings->setPage($page['id'], $page['name']);

        return $this->settings->status();
    }

    private function client(string $key): object
    {
        // Tests bind a fake here.
        return app()->bound('manychat.client') ? app('manychat.client') : new ManyChatClient($key);
    }
}
