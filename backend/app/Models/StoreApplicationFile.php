<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A store photo or permit sent with an application, kept on the private disk. */
class StoreApplicationFile extends Model
{
    public const KINDS = ['store_photo', 'permit'];

    protected $fillable = ['store_application_id', 'kind', 'path', 'media_type'];

    protected $hidden = ['path'];
}
