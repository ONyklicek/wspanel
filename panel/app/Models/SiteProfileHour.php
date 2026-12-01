<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One hour of one endpoint's sampled call stacks (continuous profiling). */
class SiteProfileHour extends Model
{
    public $timestamps = false;

    protected $fillable = ['site_id', 'hour', 'endpoint', 'requests', 'ms', 'samples', 'stacks'];

    protected function casts(): array
    {
        return ['hour' => 'datetime', 'stacks' => 'array'];
    }
}
