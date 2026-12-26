<?php

namespace App\Support;

use App\Actions\Clients\Impersonation;
use App\Models\User;
use Illuminate\Support\Facades\Context;

/**
 * Who a privileged operation is done for, as the agent's audit log keeps it:
 * the signed-in user, and the phone or the API token they came with. The
 * latter travels with queued jobs (Context), so what runs in the background
 * is still known by it.
 */
final class Actor
{
    private const VIA = 'actor_via';

    public static function via(string $what): void
    {
        Context::addHidden(self::VIA, $what);
    }

    /** Empty for the scheduler and commands: nobody asked. */
    public static function describe(): string
    {
        // hasUser: never signs anyone in from here (no query, no recursion).
        $user = auth()->hasUser() ? auth()->user() : null;
        if (! $user instanceof User) {
            return '';
        }
        $out = $user->email.' (#'.$user->id.')';
        $request = request();
        if ($request->hasSession() && ($admin = $request->session()->get(Impersonation::SESSION_KEY)) !== null) {
            $out .= ' · admin #'.$admin;
        }
        $via = Context::getHidden(self::VIA);

        return is_string($via) && $via !== '' ? $out.' · '.$via : $out;
    }
}
