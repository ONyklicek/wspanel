<?php

namespace App\Models;

use App\Models\Concerns\FollowsParentOwner;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One bug of a site's application: the same error however often it happens. */
class SiteErrorIssue extends Model
{
    use FollowsParentOwner;

    protected static string $ownerRelation = 'site';

    protected $fillable = ['site_id', 'fingerprint', 'level', 'type', 'message', 'location', 'source', 'trace', 'count',
        'first_seen', 'last_seen', 'first_release', 'last_release', 'status', 'resolved_at'];

    protected function casts(): array
    {
        return ['trace' => 'array', 'count' => 'integer', 'first_seen' => 'datetime', 'last_seen' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
