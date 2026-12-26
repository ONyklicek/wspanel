<?php

namespace App\Models;

use App\Enums\DeviceAbility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One QR code: pairs one phone, once, within a few minutes. */
class MobilePairing extends Model
{
    public const MINUTES = 5;

    protected $fillable = ['user_id', 'code_hash', 'ability', 'device_id', 'expires_at', 'used_at'];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return ['ability' => DeviceAbility::class, 'expires_at' => 'datetime', 'used_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
