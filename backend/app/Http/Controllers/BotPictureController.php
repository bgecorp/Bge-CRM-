<?php

namespace App\Http\Controllers;

use App\Models\BotPicture;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Settings > Pictures the bot can send, and the address Messenger fetches a picture from. */
class BotPictureController extends Controller
{
    private const DIR = 'bot-pictures';

    public function index()
    {
        return $this->state();
    }

    public function store(Request $request)
    {
        $cfg = config('messenger_bot.pictures');
        $data = $request->validate(array_merge(self::textRules(), [
            'image' => ['required', 'array'],
            'image.media_type' => ['required', Rule::in(array_keys(BotPicture::EXTENSIONS))],
            'image.data' => ['required', 'string', 'max:'.$cfg['max_image_chars'], 'regex:/^[A-Za-z0-9+\/]+=*$/'],
        ]));
        if (BotPicture::count() >= $cfg['max']) {
            return response()->json(['message' => "The bot can keep up to {$cfg['max']} pictures. Remove one first."], 422);
        }
        // What the file really is decides how it is served, not what the browser said it was.
        $bytes = base64_decode($data['image']['data'], true);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        $type = $info ? $info['mime'] : null;
        if (! isset(BotPicture::EXTENSIONS[$type])) {
            return response()->json(['message' => 'That file is not a JPG or PNG picture.', 'errors' => ['image' => ['That file is not a JPG or PNG picture.']]], 422);
        }
        $code = Str::random(40);
        $path = self::DIR.'/'.$code.'.'.BotPicture::EXTENSIONS[$type];
        Storage::disk('local')->put($path, $bytes);
        BotPicture::create(['name' => trim($data['name']), 'send_when' => trim($data['send_when']), 'image_path' => $path, 'image_media_type' => $type, 'code' => $code]);

        return $this->state();
    }

    public function update(Request $request, BotPicture $picture)
    {
        $data = $request->validate(self::textRules());
        $picture->update(['name' => trim($data['name']), 'send_when' => trim($data['send_when'])]);

        return $this->state();
    }

    public function destroy(BotPicture $picture)
    {
        Storage::disk('local')->delete($picture->image_path);
        $picture->delete();

        return $this->state();
    }

    /** Public: the picture itself. Messenger fetches it from here; the long random code is the check. */
    public function file(string $file)
    {
        $picture = BotPicture::where('code', Str::before($file, '.'))->first();
        abort_unless($picture && $picture->file === $file && Storage::disk('local')->exists($picture->image_path), 404);

        return response(Storage::disk('local')->get($picture->image_path), 200, [
            'Content-Type' => $picture->image_media_type,
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function textRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'send_when' => ['required', 'string', 'max:300'],
        ];
    }

    private function state(): array
    {
        $cfg = config('messenger_bot.pictures');

        return ['pictures' => BotPicture::orderBy('id')->get(), 'max' => $cfg['max'], 'per_reply' => $cfg['per_reply']];
    }
}
