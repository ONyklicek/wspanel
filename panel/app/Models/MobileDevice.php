<?php

namespace App\Models;

use App\Enums\DeviceAbility;
use App\Services\Mobile\PushRelay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A phone paired with the panel: acts as its user, within its ability. The
 * panel keeps only its public keys; the private ones never leave the phone.
 * A removed device stays as a row (revoked_at), so the phone can be told.
 */
class MobileDevice extends Model
{
    use HasUuids;

    /** How long a scanned phone waits to be confirmed in the panel. */
    public const PENDING_MINUTES = 10;

    protected $fillable = ['user_id', 'name', 'platform', 'model', 'app_version', 'ability', 'public_key', 'confirm_key',
        'verification_code', 'approved_at', 'revoked_at', 'last_used_at', 'last_ip',
        'push_relay', 'push_id', 'push_key', 'push_secret', 'push_events', 'push_sent_at', 'push_error'];

    protected $hidden = ['push_key', 'push_secret'];

    /** What a phone without notifications has stored. */
    public const NO_PUSH = ['push_relay' => null, 'push_id' => null, 'push_key' => null, 'push_secret' => null, 'push_events' => null];

    protected function casts(): array
    {
        return ['ability' => DeviceAbility::class, 'approved_at' => 'datetime', 'revoked_at' => 'datetime', 'last_used_at' => 'datetime',
            'push_key' => 'encrypted', 'push_secret' => 'encrypted', 'push_events' => 'array', 'push_sent_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('owner', function (Builder $q) {
            if (auth()->check()) {
                $q->where('user_id', auth()->id());
            }
        });
    }

    /**
     * Past the owner scope: a phone's request is matched before anybody is
     * known, keys must not repeat across accounts, and a password change or
     * the module's count concern phones that are not the signed-in user's.
     *
     * @return Builder<self>
     */
    public static function acrossUsers(): Builder
    {
        return self::withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isPending(): bool
    {
        return $this->approved_at === null && ! $this->isRevoked();
    }

    /** Removed, or scanned and not confirmed in time. */
    public function isRevoked(): bool
    {
        return $this->revoked_at !== null
            || ($this->approved_at === null && $this->created_at->lt(now()->subMinutes(self::PENDING_MINUTES)));
    }

    /** Notifications can be sent to it: registered with the relay the panel uses now. */
    public function hasPush(): bool
    {
        return $this->push_id !== null && $this->push_relay !== null && $this->push_relay === PushRelay::url();
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at')->whereNotNull('approved_at');
    }

    /** @param  Builder<self>  $query */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('revoked_at')->whereNull('approved_at')->where('created_at', '>=', now()->subMinutes(self::PENDING_MINUTES));
    }
}
