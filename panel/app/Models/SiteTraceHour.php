<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One hour of one endpoint's traced requests. */
class SiteTraceHour extends Model
{
    public $timestamps = false;

    protected $fillable = ['site_id', 'hour', 'endpoint', 'requests', 'ms', 'by_type', 'queries', 'hosts', 'n1'];

    protected function casts(): array
    {
        return ['hour' => 'datetime', 'by_type' => 'array', 'queries' => 'array', 'hosts' => 'array', 'n1' => 'array'];
    }
}
