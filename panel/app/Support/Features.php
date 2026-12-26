<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Optional parts of the panel, chosen at installation (install.sh) and
 * switched later on the Moduly page. The panel's choice wins over the
 * installer's default once made.
 */
final class Features
{
    public static function clients(): bool
    {
        return (bool) Setting::get('feature.clients', (bool) config('panel.clients'));
    }

    public static function setClients(bool $on): void
    {
        Setting::put('feature.clients', $on);
    }

    /** Game servers (Minecraft, Factorio): off unless chosen. */
    public static function games(): bool
    {
        return (bool) Setting::get('feature.games', (bool) config('panel.games'));
    }

    public static function setGames(bool $on): void
    {
        Setting::put('feature.games', $on);
    }

    /** The mobile app's API and the pairing of phones: off unless chosen. */
    public static function mobile(): bool
    {
        return (bool) Setting::get('feature.mobile', false);
    }

    public static function setMobile(bool $on): void
    {
        Setting::put('feature.mobile', $on);
    }
}
