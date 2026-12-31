<?php

namespace App\Livewire\Concerns;

use App\Support\Toast;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** The password again: a panel left open must not be enough to pair a phone or to make a token. */
trait AsksForPassword
{
    private function passwordAgrees(string $purpose, string $password): bool
    {
        $user = auth()->user();
        $key = $purpose.':'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            Toast::error(__('Příliš mnoho pokusů'), __('Zkuste to znovu za chvíli.'));

            return false;
        }
        if (! Hash::check($password, (string) $user->password)) {
            RateLimiter::hit($key, 300);
            Toast::error(__('Heslo nesouhlasí'));

            return false;
        }
        RateLimiter::clear($key);

        return true;
    }
}
