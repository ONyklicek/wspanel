<?php

namespace App\Models;

use App\Models\Concerns\FollowsParentOwner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One bug of a site's application: the same error however often it happens.
 *
 * A deleted one leaves an empty row (status 'deleted', seen by no query)
 * until it would be pruned anyway: when the error happens again it is new,
 * but not one of the release running then, so the deploy watch does not
 * blame that deploy for it.
 */
class SiteErrorIssue extends Model
{
    use FollowsParentOwner;

    protected static string $ownerRelation = 'site';

    protected $fillable = ['site_id', 'fingerprint', 'level', 'type', 'message', 'location', 'source', 'trace', 'count',
        'first_seen', 'last_seen', 'first_release', 'last_release', 'status', 'resolved_at'];

    public const DELETED = 'deleted';

    protected static function booted(): void
    {
        static::addGlobalScope('kept', fn (Builder $q) => $q->where($q->qualifyColumn('status'), '!=', self::DELETED));
    }

    protected function casts(): array
    {
        return ['trace' => 'array', 'count' => 'integer', 'first_seen' => 'datetime', 'last_seen' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
