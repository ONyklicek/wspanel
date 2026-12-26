<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use SensitiveParameter;

/**
 * Tells the one write of a password that is no change of it: signing in
 * hashes the same password again when the hashing settings are newer. Every
 * other one removes the user's phones (User::booted()), signing out the other
 * browsers ($force) included.
 */
class PanelUserProvider extends EloquentUserProvider
{
    public function rehashPasswordIfRequired(Authenticatable $user, #[SensitiveParameter] array $credentials, bool $force = false): void
    {
        if (! $user instanceof User || $force) {
            parent::rehashPasswordIfRequired($user, $credentials, $force);

            return;
        }
        $user->rehashing = true;
        try {
            parent::rehashPasswordIfRequired($user, $credentials);
        } finally {
            $user->rehashing = false;
        }
    }
}
