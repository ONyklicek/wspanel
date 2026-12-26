<?php

namespace App\Http\Middleware;

use App\Enums\DeviceAbility;
use App\Models\MobileDevice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the paired phone needs for a route (read, operate, manage). Every
 * route of a paired phone names it (MobileApiTest checks). What its user may
 * do is still decided by the gates and owner scopes, as in the panel.
 */
class DeviceMay
{
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $needed = DeviceAbility::from($ability);
        $device = $request->attributes->get(AuthenticateDevice::ATTRIBUTE);
        if (! $device instanceof MobileDevice || ! $device->ability->allows($needed)) {
            return AuthenticateDevice::refuse(403, 'ability_required', 'This device may not do that.', ['ability' => $needed->value]);
        }

        return $next($request);
    }
}
