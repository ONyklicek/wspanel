<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One slow request kept whole: its SQL, HTTP, cache and view spans. */
class SiteTrace extends Model
{
    public $timestamps = false;

    protected $fillable = ['site_id', 'endpoint', 'at', 'ms', 'status', 'memory', 'spans'];

    protected function casts(): array
    {
        return ['at' => 'datetime', 'spans' => 'array'];
    }
}
