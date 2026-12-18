<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MessengerMessage extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['messenger_conversation_id', 'sender', 'text', 'image_path', 'image_media_type', 'image_label', 'has_form', 'has_choice', 'follow_up', 'external_id', 'buttons'];

    protected $casts = ['has_form' => 'boolean', 'has_choice' => 'boolean', 'follow_up' => 'boolean', 'buttons' => 'array'];

    protected $hidden = ['image_path', 'external_id'];

    protected $appends = ['has_image'];

    public function getHasImageAttribute(): bool
    {
        return $this->image_path !== null;
    }

    public function conversation()
    {
        return $this->belongsTo(MessengerConversation::class, 'messenger_conversation_id');
    }
}
