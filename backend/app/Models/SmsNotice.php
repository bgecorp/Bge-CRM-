<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One text the system sent on its own (or skipped, or could not send), so it never goes out twice. */
class SmsNotice extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['phone', 'store_application_id', 'kind', 'status'];
}
