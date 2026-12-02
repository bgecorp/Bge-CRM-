<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One saved version of the Messenger bot's instructions. The newest is in use. */
class BotInstructionVersion extends Model
{
    protected $fillable = ['content', 'saved_by', 'restored_from'];

    protected $casts = ['content' => 'array'];

    public function savedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saved_by');
    }
}
