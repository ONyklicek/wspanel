<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Actions\Mobile\ManageMobileDevices;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

#[Fillable(['name', 'email', 'password', 'role', 'client_id', 'locale'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    use PasskeyAuthenticatable;
    use TwoFactorAuthenticatable;

    /** Signing in hashes the same password again (PanelUserProvider): not a new password. */
    public bool $rehashing = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
        ];
    }

    /**
     * A signed-in person changes only their own password. Password resets
     * (nobody signed in), console commands and new accounts are unaffected.
     */
    protected static function booted(): void
    {
        static::updating(function (User $user): void {
            $actor = auth()->id();
            if ($user->isDirty('password') && $actor !== null && $actor !== $user->id) {
                throw new AuthorizationException(__('Heslo jiného uživatele měnit nelze. Ať si ho změní sám, případně přes „Zapomenuté heslo“.'));
            }
            // With another address the password can be reset: an open browser alone must not be enough.
            if ($user->isDirty('email') && $actor === $user->id && ! self::passwordConfirmed()) {
                $message = __('Změnu e-mailu potvrďte heslem: otevřete :url a pak uložte znovu.', ['url' => route('password.confirm')]);
                throw ValidationException::withMessages(['email' => $message, 'data.email' => $message]);
            }
        });
        // Whoever knew the old password may have paired a phone or made an API
        // token with it: a new password (or signing out everywhere) removes both.
        static::updated(function (User $user): void {
            if ($user->wasChanged('password') && ! $user->rehashing) {
                app(ManageMobileDevices::class)->revokeAll($user);
                ApiToken::withoutGlobalScopes()->where('user_id', $user->id)->delete();
            }
        });
    }

    private static function passwordConfirmed(): bool
    {
        return now()->unix() - (int) session('auth.password_confirmed_at', 0) < (int) config('auth.password_timeout', 10800);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** Admins see and manage everything; clients only what they own. */
    public function isAdmin(): bool
    {
        return $this->role === null || $this->role === UserRole::Admin;
    }
}
