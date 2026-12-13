<?php

namespace App\Services\MessengerBot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Downloads a picture the customer sent in Messenger. The link arrives from outside, so only
 * https links on Meta's and ManyChat's own picture hosts are fetched, with a size limit.
 */
class IncomingPictures
{
    private const HOSTS = ['fbcdn.net', 'fbsbx.com', 'facebook.com', 'cdninstagram.com', 'manychat.com', 'many.chat', 'mnc.ht'];

    private const TYPES = ['image/jpeg' => 'image/jpeg', 'image/jpg' => 'image/jpeg', 'image/png' => 'image/png', 'image/webp' => 'image/webp'];

    private const MAX_BYTES = 12_000_000;

    // Longest side after shrinking: plenty for reading a storefront or a permit.
    private const MAX_SIDE = 1800;

    public static function allowed(string $url): bool
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['port'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        // ManyChat's own file storage.
        if (preg_match('/^manybot-[a-z0-9-]+\.s3[.-][a-z0-9-]+\.amazonaws\.com$/', $host)) {
            return true;
        }
        foreach (self::HOSTS as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{media_type: string, data: string} base64 picture, shrunk if it was large */
    public function fetch(string $url): array
    {
        if (! self::allowed($url)) {
            throw new RuntimeException('The picture link is not from Messenger.');
        }
        try {
            // No redirects: a redirect could point somewhere that is not on the list.
            $response = Http::timeout(15)->withoutRedirecting()->withOptions(['stream' => true])->get($url);
        } catch (ConnectionException) {
            throw new RuntimeException('The picture could not be downloaded.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('The picture could not be downloaded.');
        }
        $body = $response->toPsrResponse()->getBody();
        $bytes = '';
        while (! $body->eof()) {
            $bytes .= $body->read(65536);
            if (strlen($bytes) > self::MAX_BYTES) {
                throw new RuntimeException('The picture is too large.');
            }
        }

        // Trust what the bytes are, not what the server says they are.
        $info = @getimagesizefromstring($bytes);
        $type = self::TYPES[$info['mime'] ?? ''] ?? null;
        if (! $info || ! $type) {
            throw new RuntimeException('The file is not a JPEG, PNG or WebP picture.');
        }

        return $this->shrink($bytes, $type, $info[0], $info[1]);
    }

    private function shrink(string $bytes, string $type, int $width, int $height): array
    {
        $limit = (int) (config('messenger_bot.photo_check.max_image_chars') * 0.7);
        $small = max($width, $height) <= self::MAX_SIDE && strlen($bytes) <= $limit;
        if ($small || ! function_exists('imagecreatefromstring') || $width * $height > 60_000_000) {
            if (strlen($bytes) > $limit) {
                throw new RuntimeException('The picture is too large.');
            }

            return ['media_type' => $type, 'data' => base64_encode($bytes)];
        }

        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            throw new RuntimeException('The picture could not be read.');
        }
        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($w, $h);
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        ob_start();
        imagejpeg($target, null, 85);
        $out = ob_get_clean();

        return ['media_type' => 'image/jpeg', 'data' => base64_encode($out)];
    }
}
