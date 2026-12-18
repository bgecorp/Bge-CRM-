<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A note the team wrote on a chat, for the team only. It is never sent and the bot never reads it. */
class ConversationNote extends Model
{
    protected $fillable = ['messenger_conversation_id', 'user_id', 'text'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
