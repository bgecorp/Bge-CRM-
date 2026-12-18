<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One customer's chat with the Page: the bot's, the staff's and the customer's messages. */
class MessengerConversation extends Model
{
    protected $fillable = [
        'channel', 'external_id', 'customer_name', 'customer_type', 'chat_url', 'form_token', 'form_sent_at', 'form_submitted_at', 'details', 'needs_human', 'human_reason', 'bot_paused',
        'last_customer_at', 'last_staff_at', 'last_bot_at', 'answer_due_at', 'answering_at', 'bot_error', 'store_application_id',
        'follow_up_due_at', 'follow_ups_sent', 'follow_ups_stopped',
        'sms_extra_replies', 'sms_extended_at',
    ];

    protected $casts = [
        'details' => 'array', 'needs_human' => 'boolean', 'bot_paused' => 'boolean',
        'last_customer_at' => 'datetime', 'last_staff_at' => 'datetime', 'last_bot_at' => 'datetime',
        'answer_due_at' => 'datetime', 'answering_at' => 'datetime',
        'form_sent_at' => 'datetime', 'form_submitted_at' => 'datetime',
        'follow_up_due_at' => 'datetime', 'follow_ups_sent' => 'integer', 'follow_ups_stopped' => 'boolean',
        'sms_extra_replies' => 'integer', 'sms_extended_at' => 'datetime',
    ];

    protected $hidden = ['external_id', 'answering_at', 'form_token'];

    public function messages()
    {
        return $this->hasMany(MessengerMessage::class)->orderBy('id');
    }

    /** The team's notes, newest first. */
    public function notes()
    {
        return $this->hasMany(ConversationNote::class)->orderByDesc('id');
    }

    public function application()
    {
        return $this->belongsTo(StoreApplication::class, 'store_application_id');
    }
}
