<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One hour of a site's application errors. */
class SiteErrorHour extends Model
{
    public $timestamps = false;

    protected $fillable = ['site_id', 'hour', 'errors', 'warnings'];

    protected function casts(): array
    {
        return ['hour' => 'datetime'];
    }
}
