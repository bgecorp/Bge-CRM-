<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A store owner's free-trial application, waiting for or holding a person's decision. */
class StoreApplication extends Model
{
    public const STATUSES = ['new', 'approved', 'rejected'];

    protected $fillable = [
        'source', 'status', 'store_name', 'owner_name', 'phone', 'address', 'messenger_url', 'external_id', 'notes',
        'check', 'checked_at', 'check_error', 'category', 'stated_category', 'review_notes', 'reviewed_by', 'reviewed_at', 'auto_approved', 'approved_message', 'store_id',
    ];

    protected $casts = ['check' => 'array', 'checked_at' => 'datetime', 'reviewed_at' => 'datetime', 'auto_approved' => 'boolean'];

    protected $hidden = ['external_id'];

    public function files()
    {
        return $this->hasMany(StoreApplicationFile::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
}
