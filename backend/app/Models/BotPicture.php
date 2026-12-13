<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A picture the bot can send in Messenger, with the owner's line on when to send it. */
class BotPicture extends Model
{
    public const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png'];

    protected $fillable = ['name', 'send_when', 'image_path', 'image_media_type', 'code'];

    protected $hidden = ['image_path', 'image_media_type', 'code'];

    protected $appends = ['file'];

    /** The last part of the picture's address: the code and the kind of picture. */
    public function getFileAttribute(): string
    {
        return $this->code.'.'.(self::EXTENSIONS[$this->image_media_type] ?? 'jpg');
    }

    /** The full address Messenger fetches the picture from. */
    public function url(): string
    {
        return config('messenger_bot.pictures.base_url').'/'.$this->file;
    }
}
